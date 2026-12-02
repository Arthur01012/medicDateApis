<?php
declare(strict_types=1);

/**
 * API: Cierre de sesión y revocación de token en base de datos
 * Ruta: apisWeb/auth/logout.php
 * Método: POST
 * Conexión: Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

try {
    $conexion = conectarBD();
    $token = obtenerTokenSesion();

    if ($token === null || $token === '') {
        cerrarBD($conexion);
        responderJson(401, [
            'exito' => false,
            'codigo' => 'AUTENTICACION_REQUERIDA',
            'mensaje' => 'No se proporcionó un token de sesión válido.'
        ]);
    }

    $hash = hash('sha256', $token);
    $stmtSel = mysqli_prepare(
        $conexion,
        "SELECT id_sesion, id_usuario
         FROM sesion_usuario
         WHERE token_hash = ? AND fecha_revocacion IS NULL
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtSel, 's', $hash);
    mysqli_stmt_execute($stmtSel);
    $resSel = mysqli_stmt_get_result($stmtSel);
    $sesion = mysqli_fetch_assoc($resSel);
    mysqli_stmt_close($stmtSel);

    if ($sesion) {
        $idSesion = (int) $sesion['id_sesion'];
        $idUsuario = (int) $sesion['id_usuario'];

        $stmtRev = mysqli_prepare(
            $conexion,
            "UPDATE sesion_usuario
             SET fecha_revocacion = NOW()
             WHERE id_sesion = ? AND fecha_revocacion IS NULL"
        );
        mysqli_stmt_bind_param($stmtRev, 'i', $idSesion);
        mysqli_stmt_execute($stmtRev);
        mysqli_stmt_close($stmtRev);

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'acceso',
            'logout_exitoso',
            'sesion_usuario',
            (string) $idSesion,
            'correcto',
            'Cierre de sesión web y revocación de token.'
        );
    }

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'mensaje' => 'Sesión cerrada correctamente.'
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
    error_log('Error en auth/logout.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al cerrar la sesión.'
    ]);
}
