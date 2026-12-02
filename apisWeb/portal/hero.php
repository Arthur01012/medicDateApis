<?php
require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

$conexion = conectarBD();
$entrada  = leerEntradaApi();

// Portal público: solo los activos, sin sesión
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($entrada['modo'] ?? '') === 'publico') {
    $resultado = mysqli_query($conexion, "SELECT * FROM hero_slide WHERE activo = 1 ORDER BY orden ASC");
    $slides = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'slides' => $slides]);
}

// Todo lo demás es solo para el administrador
validarUsuarioPorRol($conexion, ['administrador']);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $idSlide = (int) ($entrada['id_slide'] ?? 0);

    // Un solo slide (para editar o eliminar)
    if ($idSlide > 0) {
        $stmt = mysqli_prepare($conexion, "SELECT * FROM hero_slide WHERE id_slide = ?");
        mysqli_stmt_bind_param($stmt, 'i', $idSlide);
        mysqli_stmt_execute($stmt);
        $slide = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        cerrarBD($conexion);
        responderJson(200, ['exito' => true, 'slide' => $slide]);
    }

    // Todos
    $resultado = mysqli_query($conexion, "SELECT * FROM hero_slide ORDER BY orden ASC");
    $slides = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'slides' => $slides]);
}

$accion  = $entrada['accion'] ?? '';
$idSlide = (int) ($entrada['id_slide'] ?? 0);

// Agregar o editar
if ($accion === 'guardar') {
    $titulo     = trim((string) ($entrada['titulo'] ?? ''));
    $texto      = trim((string) ($entrada['texto'] ?? ''));
    $botonTexto = trim((string) ($entrada['boton_texto'] ?? ''));
    $enlace     = trim((string) ($entrada['enlace'] ?? ''));
    $imagenRuta = trim((string) ($entrada['imagen_ruta'] ?? ''));
    $colorFondo = (string) ($entrada['color_fondo'] ?? '#004085');
    $orden      = (int) ($entrada['orden'] ?? 1);
    $activo     = (int) ($entrada['activo'] ?? 0);

    if ($titulo === '' || $texto === '') {
        responderJson(400, ['exito' => false, 'mensaje' => 'Escribe el título y el texto.']);
    }
    if (mb_strlen($titulo) > 60 || mb_strlen($texto) > 160 || mb_strlen($botonTexto) > 24) {
        responderJson(400, ['exito' => false, 'mensaje' => 'Título máx. 60, texto máx. 160 y botón máx. 24 caracteres.']);
    }

    if ($idSlide > 0) {
        if ($imagenRuta === '') {
            $stmtPrev = mysqli_prepare($conexion, "SELECT imagen_ruta FROM hero_slide WHERE id_slide = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtPrev, 'i', $idSlide);
            mysqli_stmt_execute($stmtPrev);
            $filaPrev = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtPrev));
            mysqli_stmt_close($stmtPrev);
            if ($filaPrev && !empty($filaPrev['imagen_ruta'])) {
                $imagenRuta = (string) $filaPrev['imagen_ruta'];
            }
        }
        $stmt = mysqli_prepare($conexion, "UPDATE hero_slide
            SET titulo = ?, texto = ?, boton_texto = ?, enlace = ?, imagen_ruta = ?, color_fondo = ?, orden = ?, activo = ?
            WHERE id_slide = ?");
        mysqli_stmt_bind_param($stmt, 'ssssssiii', $titulo, $texto, $botonTexto, $enlace, $imagenRuta, $colorFondo, $orden, $activo, $idSlide);
    } else {
        $stmt = mysqli_prepare($conexion, "INSERT INTO hero_slide (titulo, texto, boton_texto, enlace, imagen_ruta, color_fondo, orden, activo)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($stmt, 'ssssssii', $titulo, $texto, $botonTexto, $enlace, $imagenRuta, $colorFondo, $orden, $activo);
    }
    mysqli_stmt_execute($stmt);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'mensaje' => 'La imagen se guardó.']);
}

// Eliminar
if ($accion === 'eliminar') {
    $stmt = mysqli_prepare($conexion, "DELETE FROM hero_slide WHERE id_slide = ?");
    mysqli_stmt_bind_param($stmt, 'i', $idSlide);
    mysqli_stmt_execute($stmt);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'mensaje' => 'La imagen se eliminó.']);
}

responderJson(400, ['exito' => false, 'mensaje' => 'Acción no válida.']);
