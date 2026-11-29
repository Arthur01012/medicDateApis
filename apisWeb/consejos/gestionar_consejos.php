<?php
declare(strict_types=1);

/**
 * API: Gestión de Consejos de salud y noticias (SOLO ESCRITURA - POST)
 * Ruta: apisWeb/consejos/gestionar_consejos.php
 * Método: POST
 * Acciones:
 *  - accion = 'guardar' (alta y edición de consejo o noticia)
 *  - accion = 'eliminar' (baja de consejo o noticia)
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'administrador'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

function generarSlugContenido(string $titulo): string
{
    $texto = mb_strtolower(trim($titulo), 'UTF-8');
    $reemplazos = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ü' => 'u', 'ñ' => 'n'
    ];
    $texto = strtr($texto, $reemplazos);
    $texto = preg_replace('/[^a-z0-9]+/', '-', $texto) ?? 'publicacion';
    $texto = trim($texto, '-');
    if ($texto === '') {
        $texto = 'publicacion';
    }
    $base = substr($texto, 0, 130);
    return $base . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    // Verificar estrictamente que el usuario tenga rol 'administrador'
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    // =========================================================================
    // 1. ELIMINAR PUBLICACIÓN
    // =========================================================================
    if ($accion === 'eliminar') {
        $idContenido = enteroPositivo($entrada['id_contenido'] ?? ($entrada['id'] ?? null));
        if ($idContenido === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_REQUERIDO',
                'mensaje' => 'Indica el identificador de la publicación a eliminar.'
            ]);
        }

        $stmtVer = mysqli_prepare(
            $conexion,
            "SELECT id_contenido, titulo
             FROM contenido_informativo
             WHERE id_contenido = ? AND tipo IN ('consejo', 'noticia')
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtVer, 'i', $idContenido);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existente = mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existente) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PUBLICACION_NO_ENCONTRADA',
                'mensaje' => 'No se encontró la publicación solicitada.'
            ]);
        }

        $stmtDel = mysqli_prepare(
            $conexion,
            "DELETE FROM contenido_informativo WHERE id_contenido = ? AND tipo IN ('consejo', 'noticia')"
        );
        mysqli_stmt_bind_param($stmtDel, 'i', $idContenido);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'consejos_noticias',
            'eliminar_publicacion',
            'contenido_informativo',
            (string) $idContenido,
            'correcto',
            'Publicación eliminada: ' . $existente['titulo']
        );

        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Registro eliminado.',
            'id_contenido' => $idContenido
        ]);
    }

    // =========================================================================
    // 2. GUARDAR (AGREGAR O EDITAR PUBLICACIÓN)
    // =========================================================================
    $idContenido = enteroPositivo($entrada['id_contenido'] ?? ($entrada['id'] ?? null));
    $tipoRaw = strtolower(trim((string) ($entrada['tipo'] ?? '')));
    $titulo = trim((string) ($entrada['titulo'] ?? ''));
    $resumen = trim((string) ($entrada['resumen'] ?? ''));
    $contenido = trim((string) ($entrada['contenido'] ?? ($entrada['cuerpo'] ?? '')));
    $fecha = trim((string) ($entrada['fecha'] ?? date('Y-m-d')));

    if (!in_array($tipoRaw, ['consejo', 'noticia'], true)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo: Tipo.'
        ]);
    }
    if ($titulo === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo: Título.'
        ]);
    }
    if (mb_strlen($titulo) > 200) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'LONGITUD_EXCEDIDA',
            'mensaje' => 'El título puede tener máximo 200 caracteres.'
        ]);
    }
    if ($resumen === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo: Resumen.'
        ]);
    }
    if (mb_strlen($resumen) > 300) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'LONGITUD_EXCEDIDA',
            'mensaje' => 'El resumen puede tener máximo 300 caracteres.'
        ]);
    }
    if ($contenido === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo: Contenido.'
        ]);
    }
    if (!esFechaValida($fecha)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'FECHA_INVALIDA',
            'mensaje' => 'Completa el campo: Fecha (formato YYYY-MM-DD).'
        ]);
    }

    $publicada = filter_var($entrada['publicada'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $estadoBd = $publicada ? 'publicado' : 'borrador';
    if (isset($entrada['estado_bd']) && in_array($entrada['estado_bd'], ['borrador', 'publicado', 'archivado'], true)) {
        $estadoBd = (string) $entrada['estado_bd'];
    }

    $fechaPublicacion = $fecha . ' 12:00:00';

    if ($idContenido !== null) {
        // Verificar existencia previa antes de actualizar
        $stmtVer = mysqli_prepare(
            $conexion,
            "SELECT id_contenido
             FROM contenido_informativo
             WHERE id_contenido = ? AND tipo IN ('consejo', 'noticia')
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtVer, 'i', $idContenido);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existeRegistro = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existeRegistro) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PUBLICACION_NO_ENCONTRADA',
                'mensaje' => 'No se encontró la publicación que intentas editar.'
            ]);
        }

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE contenido_informativo
             SET tipo = ?,
                 titulo = ?,
                 resumen = ?,
                 cuerpo = ?,
                 estado = ?,
                 fecha_publicacion = ?
             WHERE id_contenido = ? AND tipo IN ('consejo', 'noticia')"
        );
        mysqli_stmt_bind_param(
            $stmtUpd,
            'ssssssi',
            $tipoRaw,
            $titulo,
            $resumen,
            $contenido,
            $estadoBd,
            $fechaPublicacion,
            $idContenido
        );
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'consejos_noticias',
            'editar_publicacion',
            'contenido_informativo',
            (string) $idContenido,
            'correcto',
            'Publicación actualizada: ' . $titulo
        );

        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Cambios guardados.',
            'id_contenido' => $idContenido
        ]);
    }

    $slug = generarSlugContenido($titulo);
    $stmtIns = mysqli_prepare(
        $conexion,
        "INSERT INTO contenido_informativo
            (slug, tipo, titulo, resumen, cuerpo, estado, id_usuario_autor, fecha_publicacion)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param(
        $stmtIns,
        'ssssssis',
        $slug,
        $tipoRaw,
        $titulo,
        $resumen,
        $contenido,
        $estadoBd,
        $idUsuario,
        $fechaPublicacion
    );
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'consejos_noticias',
        'crear_publicacion',
        'contenido_informativo',
        (string) $nuevoId,
        'correcto',
        'Nueva publicación creada: ' . $titulo
    );

    cerrarBD($conexion);

    responderJson(201, [
        'exito' => true,
        'mensaje' => 'Registro agregado.',
        'id_contenido' => $nuevoId
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en consejos/gestionar_consejos.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al procesar los cambios de la publicación.'
    ]);
}
