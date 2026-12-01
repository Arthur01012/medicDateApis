<?php
require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

$conexion = conectarBD();

// Los primeros 6 servicios publicados
$resultado = mysqli_query($conexion, "SELECT nombre, resumen FROM tipo_atencion
    WHERE activo = 1 AND publicado_web = 1
    ORDER BY orden ASC
    LIMIT 6");
$servicios = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

// Promedio y total de reseñas publicadas
$resultado = mysqli_query($conexion, "SELECT ROUND(AVG(estrellas), 1) AS promedio, COUNT(*) AS total FROM resena WHERE publicada = 1");
$calificacion = mysqli_fetch_assoc($resultado);

// Las 3 reseñas más recientes
$resultado = mysqli_query($conexion, "SELECT nombre_autor, estrellas, texto FROM resena
    WHERE publicada = 1
    ORDER BY fecha_registro DESC
    LIMIT 3");
$resenas = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

// Datos del centro
$resultado = mysqli_query($conexion, "SELECT direccion, telefono, horario FROM centro_medico WHERE id_centro = 1");
$centro = mysqli_fetch_assoc($resultado);

cerrarBD($conexion);

responderJson(200, [
    'exito'        => true,
    'servicios'    => $servicios,
    'calificacion' => $calificacion,
    'resenas'      => $resenas,
    'centro'       => $centro
]);