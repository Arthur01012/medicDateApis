<?php
declare(strict_types=1);

/**
 * API: Recuperación de contraseña por pregunta secreta (3 pasos)
 * Ruta: apisWeb/auth/recuperar.php
 * Método: POST
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

function normalizarRespuestaSecreta(string $respuesta): string
{
    $norm = mb_strtolower(trim($respuesta), 'UTF-8');
    return strtr($norm, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u'
    ]);
}

function verificarRespuestaSecreta(string $respuestaNorm, string $hashGuardado, bool &$esLegacySha256): bool
{
    if (strlen($hashGuardado) === 64 && ctype_xdigit($hashGuardado)) {
        $esLegacySha256 = true;
        return hash_equals(strtolower($hashGuardado), hash('sha256', $respuestaNorm));
    }
    $esLegacySha256 = false;
    return password_verify($respuestaNorm, $hashGuardado);
}

function registrarFalloPreguntaSecreta(
    mysqli $conexion,
    int $idUsuario,
    int $intentosActuales,
    string $claveIntentos
): void {
    $nuevosIntentos = $intentosActuales + 1;

    if ($nuevosIntentos >= 3) {
        $stmtLock = mysqli_prepare(
            $conexion,
            "UPDATE usuario_pregunta_secreta
             SET intentos_fallidos = 0,
                 bloqueado_hasta = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
             WHERE id_usuario = ?"
        );
        mysqli_stmt_bind_param($stmtLock, 'i', $idUsuario);
        mysqli_stmt_execute($stmtLock);
        mysqli_stmt_close($stmtLock);

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'recuperacion',
            'recuperar_bloqueo_aplicado',
            'usuario_pregunta_secreta',
            (string) $idUsuario,
            'rechazado',
            'Bloqueo temporal de 15 minutos por 3 respuestas secretas incorrectas.'
        );
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'recuperacion',
            'recuperar_fallo',
            'recuperacion_intento',
            $claveIntentos,
            'rechazado',
            'Respuesta secreta incorrecta (bloqueo aplicado).'
        );
        cerrarBD($conexion);

        responderJson(429, [
            'exito' => false,
            'codigo' => 'RECUPERACION_BLOQUEADA',
            'mensaje' => 'Has alcanzado el máximo de 3 intentos fallidos. Tu recuperación quedó bloqueada por 15 minutos.'
        ]);
    }

    $stmtInc = mysqli_prepare(
        $conexion,
        "UPDATE usuario_pregunta_secreta
         SET intentos_fallidos = ?
         WHERE id_usuario = ?"
    );
    mysqli_stmt_bind_param($stmtInc, 'ii', $nuevosIntentos, $idUsuario);
    mysqli_stmt_execute($stmtInc);
    mysqli_stmt_close($stmtInc);

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'recuperacion',
        'recuperar_fallo',
        'recuperacion_intento',
        $claveIntentos,
        'rechazado',
        'Respuesta secreta incorrecta (intento ' . $nuevosIntentos . ' de 3).'
    );
    cerrarBD($conexion);

    responderJson(400, [
        'exito' => false,
        'codigo' => 'RESPUESTA_INCORRECTA',
        'mensaje' => 'La respuesta no es correcta.'
    ]);
}

$enTransaccion = false;

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $paso = (int) ($entrada['paso'] ?? 0);
    $correo = strtolower(trim((string) ($entrada['correo'] ?? '')));
    $respuesta = trim((string) ($entrada['respuesta'] ?? ''));

    if (!in_array($paso, [1, 2, 3], true)) {
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'PASO_INVALIDO',
            'mensaje' => 'Paso no válido.'
        ]);
    }

    if ($correo === '' || filter_var($correo, FILTER_VALIDATE_EMAIL) === false) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CORREO_INVALIDO',
            'mensaje' => 'Escribe un correo electrónico válido.'
        ]);
    }

    $ipCliente = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    $claveIntentos = hash('sha256', $correo . '|' . $ipCliente);

    // Control de tasa previo a la consulta por IP + correo (anti-enumeración / fuerza bruta)
    $stmtRate = mysqli_prepare(
        $conexion,
        "SELECT COUNT(*) AS total
         FROM auditoria
         WHERE modulo = 'recuperacion'
           AND accion = 'recuperar_fallo'
           AND entidad = 'recuperacion_intento'
           AND id_registro = ?
           AND fecha_evento >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
    );
    mysqli_stmt_bind_param($stmtRate, 's', $claveIntentos);
    mysqli_stmt_execute($stmtRate);
    $resRate = mysqli_stmt_get_result($stmtRate);
    $filaRate = mysqli_fetch_assoc($resRate);
    mysqli_stmt_close($stmtRate);

    if ((int) ($filaRate['total'] ?? 0) >= 5) {
        cerrarBD($conexion);
        responderJson(429, [
            'exito' => false,
            'codigo' => 'DEMASIADOS_INTENTOS',
            'mensaje' => 'Demasiados intentos de recuperación. Espera 15 minutos antes de intentar nuevamente.'
        ]);
    }

    // Buscar al usuario del personal por nombre de rol y validar estado activo
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            u.id_usuario,
            ups.id_pregunta_secreta,
            ups.respuesta_hash,
            ups.intentos_fallidos,
            (ups.bloqueado_hasta IS NOT NULL AND ups.bloqueado_hasta > NOW()) AS esta_bloqueado,
            ps.texto AS pregunta
         FROM usuario u
         INNER JOIN usuario_rol ur ON ur.id_usuario = u.id_usuario
         INNER JOIN rol r ON r.id_rol = ur.id_rol
            AND LOWER(TRIM(r.nombre)) IN ('administrador', 'medico', 'asistente')
         LEFT JOIN empleado e ON e.id_persona = u.id_persona
         LEFT JOIN usuario_pregunta_secreta ups ON ups.id_usuario = u.id_usuario
         LEFT JOIN pregunta_secreta ps ON ps.id_pregunta_secreta = ups.id_pregunta_secreta AND ps.activo = 1
         WHERE LOWER(u.correo_acceso) = ?
           AND u.estado = 'activa'
           AND (e.id_empleado IS NULL OR e.estado = 'activo')
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 's', $correo);
    mysqli_stmt_execute($stmt);
    $resUsuario = mysqli_stmt_get_result($stmt);
    $usuario = mysqli_fetch_assoc($resUsuario);
    mysqli_stmt_close($stmt);

    // Respuesta genérica para evitar enumeración de usuarios o preguntas no configuradas
    if (!$usuario || empty($usuario['id_pregunta_secreta']) || empty($usuario['pregunta'])) {
        registrarAuditoria(
            $conexion,
            $usuario ? (int) $usuario['id_usuario'] : null,
            'recuperacion',
            'recuperar_fallo',
            'recuperacion_intento',
            $claveIntentos,
            'rechazado',
            'Solicitud de recuperación rechazada sin detalle para evitar enumeración.'
        );
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'RECUPERACION_NO_DISPONIBLE',
            'mensaje' => 'No fue posible verificar los datos de recuperación. Verifica tu correo o contacta al administrador.'
        ]);
    }

    $idUsuario = (int) $usuario['id_usuario'];
    $intentosActuales = (int) ($usuario['intentos_fallidos'] ?? 0);
    $hashGuardado = (string) $usuario['respuesta_hash'];

    // Paso 1: regresar la pregunta secreta
    if ($paso === 1) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'recuperacion',
            'recuperar_paso1',
            'usuario',
            (string) $idUsuario,
            'correcto',
            'Pregunta secreta consultada en recuperación.'
        );
        cerrarBD($conexion);
        responderJson(200, [
            'exito' => true,
            'pregunta' => (string) $usuario['pregunta']
        ]);
    }

    // Pasos 2 y 3: verificar bloqueo temporal activo
    if ((int) ($usuario['esta_bloqueado'] ?? 0) === 1) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'recuperacion',
            'recuperar_bloqueado',
            'usuario_pregunta_secreta',
            (string) $idUsuario,
            'rechazado',
            'Intento durante bloqueo temporal de recuperación.'
        );
        cerrarBD($conexion);
        responderJson(429, [
            'exito' => false,
            'codigo' => 'RECUPERACION_BLOQUEADA',
            'mensaje' => 'Superaste el máximo de intentos permitidos. Intenta de nuevo en 15 minutos.'
        ]);
    }

    $respuestaNorm = normalizarRespuestaSecreta($respuesta);
    $esLegacySha256 = false;

    // Paso 2: validar pregunta secreta y emitir token de recuperación de un solo uso
    if ($paso === 2) {
        if ($respuestaNorm === '' || !verificarRespuestaSecreta($respuestaNorm, $hashGuardado, $esLegacySha256)) {
            registrarFalloPreguntaSecreta($conexion, $idUsuario, $intentosActuales, $claveIntentos);
        }

        $tokenRecuperacion = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $tokenRecuperacion);

        mysqli_begin_transaction($conexion);
        $enTransaccion = true;

        if ($esLegacySha256) {
            $nuevoHashResp = password_hash($respuestaNorm, PASSWORD_DEFAULT);
            $stmtResetUps = mysqli_prepare(
                $conexion,
                "UPDATE usuario_pregunta_secreta
                 SET intentos_fallidos = 0, bloqueado_hasta = NULL, respuesta_hash = ?
                 WHERE id_usuario = ?"
            );
            mysqli_stmt_bind_param($stmtResetUps, 'si', $nuevoHashResp, $idUsuario);
        } else {
            $stmtResetUps = mysqli_prepare(
                $conexion,
                "UPDATE usuario_pregunta_secreta
                 SET intentos_fallidos = 0, bloqueado_hasta = NULL
                 WHERE id_usuario = ?"
            );
            mysqli_stmt_bind_param($stmtResetUps, 'i', $idUsuario);
        }
        mysqli_stmt_execute($stmtResetUps);
        mysqli_stmt_close($stmtResetUps);

        // Invalidar tokens previos no consumidos
        $stmtRevTok = mysqli_prepare(
            $conexion,
            "UPDATE token_recuperacion
             SET fecha_consumo = NOW()
             WHERE id_usuario = ?
               AND proposito = 'recuperacion_contrasena'
               AND fecha_consumo IS NULL"
        );
        mysqli_stmt_bind_param($stmtRevTok, 'i', $idUsuario);
        mysqli_stmt_execute($stmtRevTok);
        mysqli_stmt_close($stmtRevTok);

        $stmtInsTok = mysqli_prepare(
            $conexion,
            "INSERT INTO token_recuperacion (id_usuario, token_hash, proposito, fecha_expiracion)
             VALUES (?, ?, 'recuperacion_contrasena', DATE_ADD(NOW(), INTERVAL 15 MINUTE))"
        );
        mysqli_stmt_bind_param($stmtInsTok, 'is', $idUsuario, $tokenHash);
        mysqli_stmt_execute($stmtInsTok);
        mysqli_stmt_close($stmtInsTok);

        mysqli_commit($conexion);
        $enTransaccion = false;

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'recuperacion',
            'recuperar_paso2_ok',
            'usuario',
            (string) $idUsuario,
            'correcto',
            'Pregunta secreta validada y token de recuperación emitido.'
        );
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'token_recuperacion' => $tokenRecuperacion
        ]);
    }

    // Paso 3: validar prueba de Paso 2 (token_recuperacion o respuesta protegida por bloqueo) y actualizar contraseña
    $tokenRec = trim((string) ($entrada['token_recuperacion'] ?? ''));
    $claveNueva = (string) ($entrada['clave_nueva'] ?? '');
    $usaToken = $tokenRec !== '';

    if ($usaToken) {
        $tokenHashRec = hash('sha256', $tokenRec);
        $stmtTok = mysqli_prepare(
            $conexion,
            "SELECT id_token
             FROM token_recuperacion
             WHERE id_usuario = ?
               AND token_hash = ?
               AND proposito = 'recuperacion_contrasena'
               AND fecha_consumo IS NULL
               AND fecha_expiracion > NOW()
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtTok, 'is', $idUsuario, $tokenHashRec);
        mysqli_stmt_execute($stmtTok);
        $resTok = mysqli_stmt_get_result($stmtTok);
        $filaTok = mysqli_fetch_assoc($resTok);
        mysqli_stmt_close($stmtTok);

        if (!$filaTok) {
            registrarAuditoria(
                $conexion,
                $idUsuario,
                'recuperacion',
                'recuperar_fallo',
                'token_recuperacion',
                (string) $idUsuario,
                'rechazado',
                'Token de recuperación inválido, expirado o ya utilizado.'
            );
            cerrarBD($conexion);
            responderJson(400, [
                'exito' => false,
                'codigo' => 'TOKEN_RECUPERACION_INVALIDO',
                'mensaje' => 'Tu sesión de recuperación expiró o no es válida. Reinicia el proceso.'
            ]);
        }
    } else {
        if ($respuestaNorm === '' || !verificarRespuestaSecreta($respuestaNorm, $hashGuardado, $esLegacySha256)) {
            registrarFalloPreguntaSecreta($conexion, $idUsuario, $intentosActuales, $claveIntentos);
        }
    }

    if (strlen($claveNueva) < 8) {
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'CLAVE_CORTA',
            'mensaje' => 'La contraseña debe tener mínimo 8 caracteres.'
        ]);
    }

    mysqli_begin_transaction($conexion);
    $enTransaccion = true;

    if ($usaToken) {
        $tokenHashRec = hash('sha256', $tokenRec);
        $stmtTokLock = mysqli_prepare(
            $conexion,
            "SELECT id_token
             FROM token_recuperacion
             WHERE id_usuario = ?
               AND token_hash = ?
               AND proposito = 'recuperacion_contrasena'
               AND fecha_consumo IS NULL
               AND fecha_expiracion > NOW()
             LIMIT 1
             FOR UPDATE"
        );
        mysqli_stmt_bind_param($stmtTokLock, 'is', $idUsuario, $tokenHashRec);
        mysqli_stmt_execute($stmtTokLock);
        $resTokLock = mysqli_stmt_get_result($stmtTokLock);
        $filaTokLock = mysqli_fetch_assoc($resTokLock);
        mysqli_stmt_close($stmtTokLock);

        if (!$filaTokLock) {
            mysqli_rollback($conexion);
            $enTransaccion = false;
            cerrarBD($conexion);
            responderJson(400, [
                'exito' => false,
                'codigo' => 'TOKEN_RECUPERACION_INVALIDO',
                'mensaje' => 'Tu sesión de recuperación expiró o no es válida. Reinicia el proceso.'
            ]);
        }
    }

    $hashClave = password_hash($claveNueva, PASSWORD_DEFAULT);
    $stmtUpdPass = mysqli_prepare($conexion, "UPDATE usuario SET password_hash = ? WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmtUpdPass, 'si', $hashClave, $idUsuario);
    mysqli_stmt_execute($stmtUpdPass);
    mysqli_stmt_close($stmtUpdPass);

    // Revocar TODAS las sesiones activas del usuario al restablecer contraseña
    $stmtRevSes = mysqli_prepare(
        $conexion,
        "UPDATE sesion_usuario
         SET fecha_revocacion = NOW()
         WHERE id_usuario = ? AND fecha_revocacion IS NULL"
    );
    mysqli_stmt_bind_param($stmtRevSes, 'i', $idUsuario);
    mysqli_stmt_execute($stmtRevSes);
    mysqli_stmt_close($stmtRevSes);

    // Consumir todos los tokens de recuperación pendientes del usuario
    $stmtConsTok = mysqli_prepare(
        $conexion,
        "UPDATE token_recuperacion
         SET fecha_consumo = NOW()
         WHERE id_usuario = ?
           AND proposito = 'recuperacion_contrasena'
           AND fecha_consumo IS NULL"
    );
    mysqli_stmt_bind_param($stmtConsTok, 'i', $idUsuario);
    mysqli_stmt_execute($stmtConsTok);
    mysqli_stmt_close($stmtConsTok);

    if (!$usaToken && $esLegacySha256) {
        $nuevoHashResp = password_hash($respuestaNorm, PASSWORD_DEFAULT);
        $stmtResetUps = mysqli_prepare(
            $conexion,
            "UPDATE usuario_pregunta_secreta
             SET intentos_fallidos = 0, bloqueado_hasta = NULL, respuesta_hash = ?
             WHERE id_usuario = ?"
        );
        mysqli_stmt_bind_param($stmtResetUps, 'si', $nuevoHashResp, $idUsuario);
    } else {
        $stmtResetUps = mysqli_prepare(
            $conexion,
            "UPDATE usuario_pregunta_secreta
             SET intentos_fallidos = 0, bloqueado_hasta = NULL
             WHERE id_usuario = ?"
        );
        mysqli_stmt_bind_param($stmtResetUps, 'i', $idUsuario);
    }
    mysqli_stmt_execute($stmtResetUps);
    mysqli_stmt_close($stmtResetUps);

    mysqli_commit($conexion);
    $enTransaccion = false;

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'recuperacion',
        'recuperar_contrasena_exitoso',
        'usuario',
        (string) $idUsuario,
        'correcto',
        'Contraseña restablecida y todas las sesiones activas revocadas.'
    );
    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'mensaje' => 'Contraseña actualizada.'
    ]);
} catch (RuntimeException $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        if ($enTransaccion) {
            try {
                mysqli_rollback($conexion);
            } catch (Throwable $ignored) {
            }
        }
        cerrarBD($conexion);
    }
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        if ($enTransaccion) {
            try {
                mysqli_rollback($conexion);
            } catch (Throwable $ignored) {
            }
        }
        cerrarBD($conexion);
    }
    error_log('Error en auth/recuperar.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al procesar la recuperación de contraseña.'
    ]);
}
