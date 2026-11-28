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
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CREDENCIALES_REQUERIDAS',
            'mensaje' => 'Escribe tu correo y contraseña.'
        ]);
    }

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

    if (!$usuario || !password_verify($clave, (string) $usuario['password_hash'])) {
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
        responderJson(403, [
            'exito' => false,
            'codigo' => 'ROL_NO_AUTORIZADO',
            'mensaje' => 'Tu cuenta no cuenta con permisos de administrador, médico o asistente para acceder al panel del personal.'
        ]);
    }

    // Determinar rol principal por jerarquía
    $rolPrincipal = $rolesAutorizados[0];
    if (in_array('administrador', $rolesAutorizados, true)) {
        $rolPrincipal = 'administrador';
    } elseif (in_array('medico', $rolesAutorizados, true)) {
        $rolPrincipal = 'medico';
    } elseif (in_array('asistente', $rolesAutorizados, true)) {
        $rolPrincipal = 'asistente';
    }

    // Crear sesión en sesion_usuario y actualizar ultimo_acceso
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $idSesion = null;

    try {
        $stmtSes = mysqli_prepare(
            $conexion,
            "INSERT INTO sesion_usuario (id_usuario, token_hash, plataforma, fecha_expiracion)
             VALUES (?, ?, 'web', DATE_ADD(NOW(), INTERVAL 12 HOUR))"
        );
        mysqli_stmt_bind_param($stmtSes, 'is', $idUsuario, $tokenHash);
        mysqli_stmt_execute($stmtSes);
        $idSesion = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmtSes);

        $stmtAcc = mysqli_prepare($conexion, "UPDATE usuario SET ultimo_acceso = NOW() WHERE id_usuario = ?");
        mysqli_stmt_bind_param($stmtAcc, 'i', $idUsuario);
        mysqli_stmt_execute($stmtAcc);
        mysqli_stmt_close($stmtAcc);
    } catch (Throwable $e) {
        error_log('Aviso al registrar sesion_usuario: ' . $e->getMessage());
    }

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
            'id_empleado' => $usuario['id_empleado'] !== null ? (int) $usuario['id_empleado'] : null,
            'nombre' => trim((string) $usuario['nombre_completo']),
            'correo' => (string) $usuario['correo_acceso'],
            'rol' => $rolPrincipal,
            'roles' => $rolesAutorizados
        ],
        'sesion' => [
            'id_sesion' => $idSesion,
            'token' => $token
        ]
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en auth/login.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al procesar el inicio de sesión.'
    ]);
}
