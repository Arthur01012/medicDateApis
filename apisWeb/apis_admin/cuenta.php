<?php
declare(strict_types=1);

/**
 * API: Configuración de cuenta del administrador (contraseña y pregunta secreta)
 * Ruta: apisWeb/apis_admin/cuenta.php
 * Métodos: GET, POST
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

$enTransaccion = false;

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();
    $usuario = validarUsuarioPorRol($conexion, ['administrador'], $entrada);
    $idUsuario = (int) $usuario['id_usuario'];
    $idSesionActual = (int) $usuario['id_sesion'];

    // GET: lista de preguntas y la que tiene el usuario
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $resultado = mysqli_query($conexion, "SELECT id_pregunta_secreta, texto FROM pregunta_secreta WHERE activo = 1 ORDER BY id_pregunta_secreta ASC");
        $preguntas = $resultado ? mysqli_fetch_all($resultado, MYSQLI_ASSOC) : [];
        if ($resultado) {
            mysqli_free_result($resultado);
        }

        $stmt = mysqli_prepare($conexion, "SELECT id_pregunta_secreta FROM usuario_pregunta_secreta WHERE id_usuario = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
        mysqli_stmt_execute($stmt);
        $resPreg = mysqli_stmt_get_result($stmt);
        $fila = mysqli_fetch_assoc($resPreg);
        mysqli_stmt_close($stmt);

        cerrarBD($conexion);
        responderJson(200, [
            'exito' => true,
            'preguntas' => $preguntas,
            'pregunta_actual' => isset($fila['id_pregunta_secreta']) ? (int) $fila['id_pregunta_secreta'] : 0
        ]);
    }

    // POST: las dos acciones piden la contraseña actual
    $accion = strtolower(trim((string) ($entrada['accion'] ?? '')));
    $claveActual = (string) ($entrada['clave_actual'] ?? '');

    if (!in_array($accion, ['clave', 'pregunta'], true)) {
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'ACCION_INVALIDA',
            'mensaje' => 'Acción no válida.'
        ]);
    }

    $stmt = mysqli_prepare($conexion, "SELECT password_hash FROM usuario WHERE id_usuario = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
    mysqli_stmt_execute($stmt);
    $resPass = mysqli_stmt_get_result($stmt);
    $fila = mysqli_fetch_assoc($resPass);
    mysqli_stmt_close($stmt);

    if (!$fila || !password_verify($claveActual, (string) $fila['password_hash'])) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'cuenta_admin',
            'verificacion_clave_fallida',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Contraseña actual incorrecta al intentar modificar cuenta.'
        );
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'CLAVE_ACTUAL_INCORRECTA',
            'mensaje' => 'La contraseña actual no es correcta.'
        ]);
    }

    // Cambiar contraseña
    if ($accion === 'clave') {
        $claveNueva = (string) ($entrada['clave_nueva'] ?? '');

        if (strlen($claveNueva) < 8) {
            cerrarBD($conexion);
            responderJson(400, [
                'exito' => false,
                'codigo' => 'CLAVE_CORTA',
                'mensaje' => 'La contraseña nueva debe tener mínimo 8 caracteres.'
            ]);
        }

        $hash = password_hash($claveNueva, PASSWORD_DEFAULT);

        mysqli_begin_transaction($conexion);
        $enTransaccion = true;

        $stmtUpd = mysqli_prepare($conexion, "UPDATE usuario SET password_hash = ? WHERE id_usuario = ?");
        mysqli_stmt_bind_param($stmtUpd, 'si', $hash, $idUsuario);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        // Revocar todas las demás sesiones activas, conservando la sesión actual
        $stmtRev = mysqli_prepare(
            $conexion,
            "UPDATE sesion_usuario
             SET fecha_revocacion = NOW()
             WHERE id_usuario = ?
               AND id_sesion <> ?
               AND fecha_revocacion IS NULL"
        );
        mysqli_stmt_bind_param($stmtRev, 'ii', $idUsuario, $idSesionActual);
        mysqli_stmt_execute($stmtRev);
        mysqli_stmt_close($stmtRev);

        mysqli_commit($conexion);
        $enTransaccion = false;

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'cuenta_admin',
            'cambiar_contrasena',
            'usuario',
            (string) $idUsuario,
            'correcto',
            'Contraseña actualizada y otras sesiones activas revocadas.'
        );
        cerrarBD($conexion);
        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Contraseña actualizada.'
        ]);
    }

    // Cambiar pregunta secreta
    $idPregunta = enteroPositivo($entrada['id_pregunta'] ?? null);
    $respuesta = trim((string) ($entrada['respuesta'] ?? ''));

    if ($idPregunta === null || $respuesta === '') {
        cerrarBD($conexion);
        responderJson(400, [
            'exito' => false,
            'codigo' => 'DATOS_REQUERIDOS',
            'mensaje' => 'Elige una pregunta y escribe tu respuesta.'
        ]);
    }

    // Verificar que la pregunta secreta exista y esté activa
    $stmtVerPreg = mysqli_prepare(
        $conexion,
        "SELECT id_pregunta_secreta FROM pregunta_secreta WHERE id_pregunta_secreta = ? AND activo = 1 LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtVerPreg, 'i', $idPregunta);
    mysqli_stmt_execute($stmtVerPreg);
    $resVerPreg = mysqli_stmt_get_result($stmtVerPreg);
    $preguntaValida = mysqli_fetch_assoc($resVerPreg);
    mysqli_stmt_close($stmtVerPreg);

    if (!$preguntaValida) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'PREGUNTA_INVALIDA',
            'mensaje' => 'La pregunta secreta seleccionada no es válida o no está activa.'
        ]);
    }

    // Minúsculas y sin acentos
    $respuestaNorm = mb_strtolower($respuesta, 'UTF-8');
    $respuestaNorm = strtr($respuestaNorm, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u'
    ]);
    $hashResp = password_hash($respuestaNorm, PASSWORD_DEFAULT);

    mysqli_begin_transaction($conexion);
    $enTransaccion = true;

    $stmtDel = mysqli_prepare($conexion, "DELETE FROM usuario_pregunta_secreta WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmtDel, 'i', $idUsuario);
    mysqli_stmt_execute($stmtDel);
    mysqli_stmt_close($stmtDel);

    $stmtIns = mysqli_prepare(
        $conexion,
        "INSERT INTO usuario_pregunta_secreta (id_usuario, id_pregunta_secreta, respuesta_hash) VALUES (?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmtIns, 'iis', $idUsuario, $idPregunta, $hashResp);
    mysqli_stmt_execute($stmtIns);
    mysqli_stmt_close($stmtIns);

    mysqli_commit($conexion);
    $enTransaccion = false;

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'cuenta_admin',
        'actualizar_pregunta_secreta',
        'usuario_pregunta_secreta',
        (string) $idUsuario,
        'correcto',
        'Pregunta secreta actualizada.'
    );
    cerrarBD($conexion);
    responderJson(200, [
        'exito' => true,
        'mensaje' => 'Pregunta secreta actualizada.'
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
    error_log('Error en apis_admin/cuenta.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al procesar la configuración de la cuenta.'
    ]);
}
