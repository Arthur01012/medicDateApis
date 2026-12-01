<?php
require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

$conexion = conectarBD();
validarUsuarioPorRol($conexion, ['administrador']);

// Totales del panel
$resultado = mysqli_query($conexion, "SELECT
    (SELECT COUNT(*) FROM cita WHERE DATE(inicio) = CURDATE()) AS citas_hoy,
    (SELECT COUNT(*) FROM cita WHERE estado IN ('pendiente', 'confirmada', 'en_progreso')) AS programadas,
    (SELECT COUNT(*) FROM cita WHERE estado = 'completada') AS atendidas,
    (SELECT COUNT(*) FROM cita WHERE estado IN ('cancelada', 'inasistencia')) AS canceladas,
    (SELECT COUNT(*) FROM paciente WHERE estado = 'activo') AS pacientes,
    (SELECT COUNT(*) FROM empleado e INNER JOIN doctor d ON d.id_empleado = e.id_empleado WHERE e.estado = 'activo') AS medicos,
    (SELECT COUNT(DISTINCT ur.id_usuario) FROM usuario_rol ur INNER JOIN usuario u ON u.id_usuario = ur.id_usuario
     WHERE u.estado = 'activa' AND ur.id_rol IN (1, 2, 3)) AS usuarios");
$totales = mysqli_fetch_assoc($resultado);

// Los 5 médicos con más citas
$resultado = mysqli_query($conexion, "SELECT CONCAT(p.nombres, ' ', p.apellido_paterno) AS nombre, COUNT(*) AS total
    FROM cita c
    INNER JOIN empleado e ON e.id_empleado = c.id_empleado
    INNER JOIN persona p ON p.id_persona = e.id_persona
    GROUP BY c.id_empleado
    ORDER BY total DESC
    LIMIT 5");
$medicos = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

cerrarBD($conexion);

responderJson(200, [
    'exito'   => true,
    'totales' => $totales,
    'medicos' => $medicos
]);
