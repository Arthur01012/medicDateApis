<?php
declare(strict_types=1);

/**
 * API: Validación y renovación de sesión activa (ventana deslizante)
 * Ruta: apisWeb/auth/sesion.php
 * Método: GET
 * Conexión: Procedimental (mysqli_*).
 * Verifica el token contra sesion_usuario, consulta en tiempo real el estado
 * del usuario, empleado y roles, y renueva fecha_expiracion.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    // Valida token vigente, cuenta activa, empleado activo y rol de personal autorizado
    $contexto = validarUsuarioPorRol($conexion, ROLES_PERSONAL_AUTORIZADO, $entrada);

    $idSesion = (int) $contexto['id_sesion'];
    $duracionHoras = 12;

    // Renovar ventana deslizante de la sesión
    $stmtRen = mysqli_prepare(
        $conexion,
        "UPDATE sesion_usuario
         SET fecha_expiracion = DATE_ADD(NOW(), INTERVAL ? HOUR)
         WHERE id_sesion = ? AND fecha_revocacion IS NULL"
    );
    mysqli_stmt_bind_param($stmtRen, 'ii', $duracionHoras, $idSesion);
    mysqli_stmt_execute($stmtRen);
    mysqli_stmt_close($stmtRen);

    $stmtExp = mysqli_prepare(
        $conexion,
        "SELECT fecha_expiracion FROM sesion_usuario WHERE id_sesion = ? LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtExp, 'i', $idSesion);
    mysqli_stmt_execute($stmtExp);
    $resExp = mysqli_stmt_get_result($stmtExp);
    $filaExp = mysqli_fetch_assoc($resExp);
    mysqli_stmt_close($stmtExp);

    $fechaExpiracion = (string) ($filaExp['fecha_expiracion'] ?? $contexto['fecha_expiracion']);

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'activa' => true,
        'usuario' => [
            'id_usuario' => $contexto['id_usuario'],
            'id_persona' => $contexto['id_persona'],
            'id_empleado' => $contexto['id_empleado'],
            'nombre' => $contexto['nombre_completo'],
            'correo' => $contexto['correo'],
            'rol' => $contexto['rol'],
            'roles' => $contexto['roles']
        ],
        'sesion' => [
            'id_sesion' => $idSesion,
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
    error_log('Error en auth/sesion.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al validar la sesión.'
    ]);
}
