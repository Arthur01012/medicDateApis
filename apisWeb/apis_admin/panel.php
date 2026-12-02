<?php
declare(strict_types=1);

/**
 * API: Resumen general del panel de administración
 * Ruta: apisWeb/apis_admin/panel.php
 * Método: GET
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    validarUsuarioPorRol($conexion, ['administrador'], $entrada);

    // Totales del panel (uniendo rol por nombre)
    $resultadoTotales = mysqli_query(
        $conexion,
        "SELECT
            (SELECT COUNT(*) FROM cita WHERE DATE(inicio) = CURDATE()) AS citas_hoy,
            (SELECT COUNT(*) FROM cita WHERE estado IN ('pendiente', 'confirmada', 'en_progreso')) AS programadas,
            (SELECT COUNT(*) FROM cita WHERE estado = 'completada') AS atendidas,
            (SELECT COUNT(*) FROM cita WHERE estado IN ('cancelada', 'inasistencia')) AS canceladas,
            (SELECT COUNT(*) FROM paciente WHERE estado = 'activo') AS pacientes,
            (SELECT COUNT(*) FROM empleado e INNER JOIN doctor d ON d.id_empleado = e.id_empleado WHERE e.estado = 'activo') AS medicos,
            (SELECT COUNT(DISTINCT ur.id_usuario)
             FROM usuario_rol ur
             INNER JOIN rol r ON r.id_rol = ur.id_rol
             INNER JOIN usuario u ON u.id_usuario = ur.id_usuario
             WHERE u.estado = 'activa'
               AND LOWER(TRIM(r.nombre)) IN ('administrador', 'medico', 'asistente')) AS usuarios"
    );
    $totalesFila = $resultadoTotales ? mysqli_fetch_assoc($resultadoTotales) : null;
    if ($resultadoTotales) {
        mysqli_free_result($resultadoTotales);
    }

    $totales = [
        'citas_hoy' => (int) ($totalesFila['citas_hoy'] ?? 0),
        'programadas' => (int) ($totalesFila['programadas'] ?? 0),
        'atendidas' => (int) ($totalesFila['atendidas'] ?? 0),
        'canceladas' => (int) ($totalesFila['canceladas'] ?? 0),
        'pacientes' => (int) ($totalesFila['pacientes'] ?? 0),
        'medicos' => (int) ($totalesFila['medicos'] ?? 0),
        'usuarios' => (int) ($totalesFila['usuarios'] ?? 0),
    ];

    // Los 5 médicos con más citas (compatible con ONLY_FULL_GROUP_BY)
    $resultadoMedicos = mysqli_query(
        $conexion,
        "SELECT CONCAT_WS(' ', p.nombres, p.apellido_paterno) AS nombre, COUNT(*) AS total
         FROM cita c
         INNER JOIN empleado e ON e.id_empleado = c.id_empleado
         INNER JOIN persona p ON p.id_persona = e.id_persona
         GROUP BY c.id_empleado, p.nombres, p.apellido_paterno
         ORDER BY total DESC
         LIMIT 5"
    );
    $medicos = [];
    if ($resultadoMedicos) {
        while ($fila = mysqli_fetch_assoc($resultadoMedicos)) {
            $medicos[] = [
                'nombre' => trim((string) ($fila['nombre'] ?? '')),
                'total' => (int) ($fila['total'] ?? 0),
            ];
        }
        mysqli_free_result($resultadoMedicos);
    }

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'totales' => $totales,
        'medicos' => $medicos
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
    error_log('Error en apis_admin/panel.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar el panel de administración.'
    ]);
}
