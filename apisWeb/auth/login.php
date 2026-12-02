<?php
declare(strict_types=1);

/**
 * API: Autenticación del personal (Administrador, Médico, Asistente)
 * Ruta: apisWeb/auth/login.php
 * Método: POST
 * Utiliza conexión procedimental MySQLi y verifica que el usuario tenga
 * estrictamente un rol de personal autorizado (administrador, medico o asistente).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $correo = isset($entrada['correo'])
        ? strtolower(trim((string) $entrada['correo']))
        : (isset($entrada['correo_acceso']) ? strtolower(trim((string) $entrada['correo_acceso'])) : '');
    $clave = isset($entrada['clave'])
        ? (string) $entrada['clave']
        : (isset($entrada['password']) ? (string) $entrada['password'] : '');

    if ($correo === '' || $clave === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CREDENCIALES_REQUERIDAS',
            'mensaje' => 'Escribe tu correo y contraseña.'
        ]);
    }

    $ipCliente = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    $claveThrottle = hash('sha256', $correo . '|' . $ipCliente);

    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            u.id_usuario,
            u.id_persona,
            u.correo_acceso,
            u.password_hash,
            u.estado AS estado_usuario,
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
            e.id_empleado,
            e.estado AS estado_empleado
         FROM usuario u
         INNER JOIN persona p ON p.id_persona = u.id_persona
         LEFT JOIN empleado e ON e.id_persona = u.id_persona
         WHERE LOWER(u.correo_acceso) = ?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 's', $correo);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $usuario = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);

    // Verificar límite de 5 intentos fallidos en los últimos 15 minutos desde el último login exitoso
    $desdeVentana = '1970-01-01 00:00:00';
    if ($usuario) {
        $idUsuarioCheck = (int) $usuario['id_usuario'];
        $stmtUltOk = mysqli_prepare(
            $conexion,
            "SELECT MAX(fecha_evento) AS ultimo_ok
             FROM auditoria
             WHERE id_usuario = ?
               AND modulo = 'acceso'
               AND accion = 'login_exitoso'
               AND resultado = 'correcto'"
        );
        mysqli_stmt_bind_param($stmtUltOk, 'i', $idUsuarioCheck);
        mysqli_stmt_execute($stmtUltOk);
        $resUltOk = mysqli_stmt_get_result($stmtUltOk);
        $filaUltOk = mysqli_fetch_assoc($resUltOk);
        mysqli_stmt_close($stmtUltOk);
        if (!empty($filaUltOk['ultimo_ok'])) {
            $desdeVentana = (string) $filaUltOk['ultimo_ok'];
        }
    }

    $stmtFail = mysqli_prepare(
        $conexion,
        "SELECT COUNT(*) AS total
         FROM auditoria
         WHERE modulo = 'acceso'
           AND accion = 'login_fallido'
           AND entidad = 'login_intento'
           AND id_registro = ?
           AND fecha_evento >= GREATEST(DATE_SUB(NOW(), INTERVAL 15 MINUTE), ?)"
    );
    mysqli_stmt_bind_param($stmtFail, 'ss', $claveThrottle, $desdeVentana);
    mysqli_stmt_execute($stmtFail);
    $resFail = mysqli_stmt_get_result($stmtFail);
    $filaFail = mysqli_fetch_assoc($resFail);
    mysqli_stmt_close($stmtFail);

    if ((int) ($filaFail['total'] ?? 0) >= 5) {
        cerrarBD($conexion);
        responderJson(429, [
            'exito' => false,
            'codigo' => 'DEMASIADOS_INTENTOS',
            'mensaje' => 'Has superado el límite de intentos fallidos. Espera unos minutos antes de intentar de nuevo.'
        ]);
    }

    if (!$usuario || !password_verify($clave, (string) $usuario['password_hash'])) {
        registrarAuditoria(
            $conexion,
            $usuario ? (int) $usuario['id_usuario'] : null,
            'acceso',
            'login_fallido',
            'login_intento',
            $claveThrottle,
            'rechazado',
            $usuario ? 'Contraseña incorrecta.' : 'Correo no registrado.'
        );
        cerrarBD($conexion);
        responderJson(401, [
            'exito' => false,
            'codigo' => 'CREDENCIALES_INVALIDAS',
            'mensaje' => 'Correo o contraseña incorrectos.'
        ]);
    }

    $idUsuario = (int) $usuario['id_usuario'];

    if ($usuario['estado_usuario'] !== 'activa') {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'acceso',
            'login_cuenta_inactiva',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Intento de inicio de sesión con cuenta en estado: ' . $usuario['estado_usuario']
        );
        cerrarBD($conexion);
        responderJson(403, [
            'exito' => false,
            'codigo' => 'CUENTA_INACTIVA',
            'mensaje' => 'Tu cuenta está desactivada o bloqueada. Habla con el administrador.'
        ]);
    }

    // Obtener roles del usuario
    $stmtRoles = mysqli_prepare(
        $conexion,
        "SELECT LOWER(TRIM(r.nombre)) AS nombre_rol
         FROM usuario_rol ur
         INNER JOIN rol r ON r.id_rol = ur.id_rol
         WHERE ur.id_usuario = ?"
    );
    mysqli_stmt_bind_param($stmtRoles, 'i', $idUsuario);
    mysqli_stmt_execute($stmtRoles);
    $resRoles = mysqli_stmt_get_result($stmtRoles);

    $roles = [];
    while ($filaRol = mysqli_fetch_assoc($resRoles)) {
        $roles[] = (string) $filaRol['nombre_rol'];
    }
    mysqli_stmt_close($stmtRoles);

    // Verificar que tenga al menos un rol de personal (administrador, medico, asistente)
    $rolesAutorizados = array_values(array_intersect($roles, ROLES_PERSONAL_AUTORIZADO));
    if (count($rolesAutorizados) === 0) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'acceso',
            'login_rol_no_autorizado',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Un usuario sin rol de personal (' . implode(', ', $roles) . ') intentó acceder al panel web.'
        );
        cerrarBD($conexion);
        responderJson(403, [
            'exito' => false,
            'codigo' => 'ROL_NO_AUTORIZADO',
            'mensaje' => 'Tu cuenta no cuenta con permisos de administrador, médico o asistente para acceder al panel del personal.'
        ]);
    }

    // Verificar estado de empleado si la cuenta está vinculada a uno
    $idEmpleado = $usuario['id_empleado'] !== null ? (int) $usuario['id_empleado'] : null;
    if ($idEmpleado !== null && isset($usuario['estado_empleado']) && $usuario['estado_empleado'] !== 'activo') {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'acceso',
            'login_empleado_inactivo',
            'empleado',
            (string) $idEmpleado,
            'rechazado',
            'Intento de inicio de sesión con perfil de empleado en estado: ' . $usuario['estado_empleado']
        );
        cerrarBD($conexion);
        responderJson(403, [
            'exito' => false,
            'codigo' => 'EMPLEADO_INACTIVO',
            'mensaje' => 'Tu perfil de empleado se encuentra inactivo. Habla con el administrador.'
        ]);
    }

    // Determinar rol principal por jerarquía
    $rolPrincipal = determinarRolPrincipal($rolesAutorizados);

    // Crear sesión en sesion_usuario y actualizar ultimo_acceso (sin silenciar errores)
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $duracionHoras = 12;

    $stmtSes = mysqli_prepare(
        $conexion,
        "INSERT INTO sesion_usuario (id_usuario, token_hash, plataforma, fecha_expiracion)
         VALUES (?, ?, 'web', DATE_ADD(NOW(), INTERVAL ? HOUR))"
    );
    mysqli_stmt_bind_param($stmtSes, 'isi', $idUsuario, $tokenHash, $duracionHoras);
    mysqli_stmt_execute($stmtSes);
    $idSesion = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtSes);

    if ($idSesion <= 0) {
        cerrarBD($conexion);
        responderJson(500, [
            'exito' => false,
            'codigo' => 'ERROR_CREAR_SESION',
            'mensaje' => 'No fue posible registrar la sesión de usuario.'
        ]);
    }

    $stmtExp = mysqli_prepare(
        $conexion,
        "SELECT fecha_expiracion FROM sesion_usuario WHERE id_sesion = ? LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtExp, 'i', $idSesion);
    mysqli_stmt_execute($stmtExp);
    $resExp = mysqli_stmt_get_result($stmtExp);
    $filaExp = mysqli_fetch_assoc($resExp);
    mysqli_stmt_close($stmtExp);
    $fechaExpiracion = (string) ($filaExp['fecha_expiracion'] ?? date('Y-m-d H:i:s', time() + ($duracionHoras * 3600)));

    $stmtAcc = mysqli_prepare($conexion, "UPDATE usuario SET ultimo_acceso = NOW() WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmtAcc, 'i', $idUsuario);
    mysqli_stmt_execute($stmtAcc);
    mysqli_stmt_close($stmtAcc);

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'acceso',
        'login_exitoso',
        'usuario',
        (string) $idUsuario,
        'correcto',
        'Inicio de sesión web con rol: ' . $rolPrincipal
    );

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'mensaje' => 'Sesión iniciada correctamente.',
        'usuario' => [
            'id_usuario' => $idUsuario,
            'id_persona' => (int) $usuario['id_persona'],
            'id_empleado' => $idEmpleado,
            'nombre' => trim((string) $usuario['nombre_completo']),
            'correo' => (string) $usuario['correo_acceso'],
            'rol' => $rolPrincipal,
            'roles' => $rolesAutorizados
        ],
        'sesion' => [
            'id_sesion' => $idSesion,
            'token' => $token,
            'fecha_expiracion' => $fechaExpiracion,
            'expira_en_segundos' => $duracionHoras * 3600
        ]
    ]);
} catch (RuntimeException $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        cerrarBD($conexion);
    }
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        cerrarBD($conexion);
    }
    error_log('Error en auth/login.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al procesar el inicio de sesión.'
    ]);
}
