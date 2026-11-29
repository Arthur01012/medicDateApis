<?php
declare(strict_types=1);

/**
 * API Portal: Diapositivas del Hero (GET público / admin, POST admin)
 * Ruta: apisWeb/portal/hero.php
 * Métodos: GET, POST
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

function esEnlaceHeroSeguro(string $enlace): bool
{
    if ($enlace === '') {
        return true;
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $enlace)) {
        return false;
    }
    // Anclas internas (#servicios) o rutas relativas seguras sin esquema peligroso
    if (str_starts_with($enlace, '#')) {
        return (bool) preg_match('/^#[A-Za-z0-9_\-]+$/', $enlace);
    }
    if (preg_match('#^https?://#i', $enlace)) {
        return filter_var($enlace, FILTER_VALIDATE_URL) !== false;
    }
    // Rechazar esquemas como javascript:, data:, vbscript:, etc.
    if (preg_match('/^[a-z][a-z0-9+\-.]*:/i', $enlace)) {
        return false;
    }
    if (str_contains($enlace, '..')) {
        return false;
    }
    return true;
}

function esRutaImagenHeroSegura(string $ruta): bool
{
    if ($ruta === '' || str_contains($ruta, '..') || preg_match('/[\x00-\x1F\x7F"\'<>]/', $ruta)) {
        return false;
    }
    if (preg_match('/^[a-z][a-z0-9+\-.]*:/i', $ruta)) {
        return false;
    }
    return (bool) preg_match('#^img/(hero/)?[A-Za-z0-9_\-]+\.(jpg|jpeg|png|webp)$#i', $ruta);
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($metodo === 'GET') {
        $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
        $idSlide = enteroPositivo($entrada['id_slide'] ?? null);

        if ($modo === 'admin') {
            validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');

            if ($idSlide !== null) {
                $stmt = mysqli_prepare(
                    $conexion,
                    "SELECT id_slide, titulo, texto, boton_texto, enlace, imagen_ruta, color_fondo, orden, activo
                     FROM hero_slide
                     WHERE id_slide = ?
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmt, 'i', $idSlide);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                $slide = mysqli_fetch_assoc($res);
                mysqli_stmt_close($stmt);
                cerrarBD($conexion);

                if (!$slide) {
                    responderJson(404, [
                        'exito' => false,
                        'codigo' => 'SLIDE_NO_ENCONTRADO',
                        'mensaje' => 'No se encontró la diapositiva solicitada.'
                    ]);
                }

                responderJson(200, [
                    'exito' => true,
                    'slide' => $slide
                ]);
            }

            $res = mysqli_query(
                $conexion,
                "SELECT id_slide, titulo, texto, boton_texto, enlace, imagen_ruta, color_fondo, orden, activo
                 FROM hero_slide
                 ORDER BY orden ASC, id_slide ASC"
            );
            $slides = [];
            while ($fila = mysqli_fetch_assoc($res)) {
                $slides[] = $fila;
            }
            mysqli_free_result($res);
            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'slides' => $slides
            ]);
        }

        // Modo público: solo slides activos
        $res = mysqli_query(
            $conexion,
            "SELECT titulo, texto, boton_texto, enlace, imagen_ruta, color_fondo
             FROM hero_slide
             WHERE activo = 1
             ORDER BY orden ASC, id_slide ASC"
        );
        $slides = [];
        while ($fila = mysqli_fetch_assoc($res)) {
            $slides[] = $fila;
        }
        mysqli_free_result($res);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'slides' => $slides
        ]);
    }

    // POST: solo administrador autenticado
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    if ($accion === 'eliminar') {
        $idSlide = enteroPositivo($entrada['id_slide'] ?? null);
        if ($idSlide === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_REQUERIDO',
                'mensaje' => 'Debes indicar el identificador de la diapositiva.'
            ]);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_slide, titulo FROM hero_slide WHERE id_slide = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idSlide);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existente = mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existente) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'SLIDE_NO_ENCONTRADO',
                'mensaje' => 'No se encontró la diapositiva a eliminar.'
            ]);
        }

        $stmtDel = mysqli_prepare($conexion, "DELETE FROM hero_slide WHERE id_slide = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idSlide);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria($conexion, $idUsuario, 'portal_hero', 'eliminar_slide', 'hero_slide', (string) $idSlide, 'correcto', 'Slide eliminado: ' . $existente['titulo']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'La imagen se eliminó.'
        ]);
    }

    // Guardar (crear o editar)
    $idSlide = enteroPositivo($entrada['id_slide'] ?? null);
    $titulo = trim((string) ($entrada['titulo'] ?? ''));
    $texto = trim((string) ($entrada['texto'] ?? ''));
    $botonTexto = trim((string) ($entrada['boton_texto'] ?? ''));
    $enlace = trim((string) ($entrada['enlace'] ?? ''));
    $imagenRuta = trim((string) ($entrada['imagen_ruta'] ?? ''));
    $colorFondo = trim((string) ($entrada['color_fondo'] ?? '#004085'));
    $orden = max(1, (int) ($entrada['orden'] ?? 1));
    $activo = !empty($entrada['activo']) ? 1 : 0;

    if ($titulo === '') {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CAMPO_REQUERIDO', 'mensaje' => 'Escribe el título.']);
    }
    if (mb_strlen($titulo) > 80) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El título puede tener máximo 80 caracteres.']);
    }
    if (!esEnlaceHeroSeguro($enlace)) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'ENLACE_INVALIDO', 'mensaje' => 'El enlace debe ser una URL http/https válida, una ruta relativa o un ancla (#seccion).']);
    }
    if (!esRutaImagenHeroSegura($imagenRuta)) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'IMAGEN_INVALIDA', 'mensaje' => 'La ruta de la imagen no es válida.']);
    }
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $colorFondo)) {
        $colorFondo = '#004085';
    }

    if ($idSlide !== null) {
        $stmtVer = mysqli_prepare($conexion, "SELECT id_slide FROM hero_slide WHERE id_slide = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idSlide);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'SLIDE_NO_ENCONTRADO', 'mensaje' => 'No se encontró la diapositiva que intentas editar.']);
        }

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE hero_slide
             SET titulo = ?, texto = ?, boton_texto = ?, enlace = ?, imagen_ruta = ?, color_fondo = ?, orden = ?, activo = ?
             WHERE id_slide = ?"
        );
        mysqli_stmt_bind_param($stmtUpd, 'ssssssiii', $titulo, $texto, $botonTexto, $enlace, $imagenRuta, $colorFondo, $orden, $activo, $idSlide);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'portal_hero', 'editar_slide', 'hero_slide', (string) $idSlide, 'correcto', 'Slide actualizado: ' . $titulo);
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La imagen se guardó.', 'id_slide' => $idSlide]);
    }

    $stmtIns = mysqli_prepare(
        $conexion,
        "INSERT INTO hero_slide (titulo, texto, boton_texto, enlace, imagen_ruta, color_fondo, orden, activo)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmtIns, 'ssssssii', $titulo, $texto, $botonTexto, $enlace, $imagenRuta, $colorFondo, $orden, $activo);
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria($conexion, $idUsuario, 'portal_hero', 'crear_slide', 'hero_slide', (string) $nuevoId, 'correcto', 'Slide creado: ' . $titulo);
    cerrarBD($conexion);

    responderJson(201, ['exito' => true, 'mensaje' => 'La imagen se guardó.', 'id_slide' => $nuevoId]);
} catch (RuntimeException $e) {
    responderJson(503, ['exito' => false, 'codigo' => 'ERROR_CONEXION_BD', 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Error en portal/hero.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar las imágenes del hero.']);
}
