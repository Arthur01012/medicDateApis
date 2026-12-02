<?php
declare(strict_types=1);

/**
 * API: Consulta de Consejos de salud, noticias y publicaciones dinámicas (SOLO LECTURA - GET)
 * Ruta: apisWeb/consejos/consejos.php
 * Método: GET
 * Tablas: contenido_informativo, tipo_publicacion
 * Conexión: Procedimental (mysqli_*) con verificación de permisos en modo=admin.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

function sincronizarVigenciaPublicaciones(mysqli $conexion): void
{
    // 1. Publicar automáticamente las programadas cuya fecha de publicación ya llegó y no han vencido
    @mysqli_query(
        $conexion,
        "UPDATE contenido_informativo
         SET estado = 'publicado'
         WHERE estado = 'programado'
           AND fecha_publicacion IS NOT NULL
           AND fecha_publicacion <= NOW()
           AND (fecha_baja IS NULL OR fecha_baja > NOW())"
    );

    // 2. Dar de baja automáticamente las publicaciones cuya fecha_baja ya se cumplió
    @mysqli_query(
        $conexion,
        "UPDATE contenido_informativo
         SET estado = 'archivado'
         WHERE estado IN ('publicado', 'programado')
           AND fecha_baja IS NOT NULL
           AND fecha_baja <= NOW()"
    );
}

function obtenerTiposPublicacion(mysqli $conexion, bool $incluirInactivos = false): array
{
    $where = $incluirInactivos ? '' : 'WHERE activo = 1';
    $sql = "SELECT id_tipo_publicacion, slug, nombre, color_badge, activo
            FROM tipo_publicacion
            $where
            ORDER BY id_tipo_publicacion ASC";
    $res = mysqli_query($conexion, $sql);
    $lista = [];
    if ($res) {
        while ($f = mysqli_fetch_assoc($res)) {
            $lista[] = [
                'id_tipo_publicacion' => (int) $f['id_tipo_publicacion'],
                'slug' => (string) $f['slug'],
                'nombre' => (string) $f['nombre'],
                'color_badge' => (string) ($f['color_badge'] ?: 'azul'),
                'activo' => (int) $f['activo'] === 1
            ];
        }
        mysqli_free_result($res);
    }
    return $lista;
}

function formatearDatetimeInput(?string $dt): string
{
    if ($dt === null || trim($dt) === '') {
        return '';
    }
    return str_replace(' ', 'T', substr(trim($dt), 0, 16));
}

function formatearFilaConsejo(array $fila): array
{
    $tipoSlug = strtolower(trim((string) ($fila['tipo_slug'] ?? ($fila['tipo'] ?? 'consejo'))));
    $tipoNombre = trim((string) ($fila['tipo_nombre'] ?? ''));
    if ($tipoNombre === '') {
        $mapa = [
            'consejo' => 'Consejo',
            'noticia' => 'Noticia',
            'aviso' => 'Aviso',
            'recomendacion' => 'Recomendación',
            'campana' => 'Campaña de salud'
        ];
        $tipoNombre = $mapa[$tipoSlug] ?? ucfirst($tipoSlug);
    }

    $colorBadge = trim((string) ($fila['color_badge'] ?? ''));
    if ($colorBadge === '') {
        $colorBadge = $tipoSlug === 'noticia' ? 'verde' : ($tipoSlug === 'aviso' ? 'ambar' : 'azul');
    }

    $estadoBd = strtolower(trim((string) ($fila['estado'] ?? 'borrador')));
    $etiquetasEstado = [
        'publicado' => 'Publicada',
        'programado' => 'Programada',
        'borrador' => 'Borrador',
        'archivado' => 'Finalizada'
    ];
    $estadoEtiqueta = $etiquetasEstado[$estadoBd] ?? ucfirst($estadoBd);
    $publicada = $estadoBd === 'publicado';

    $fechaPub = isset($fila['fecha_publicacion']) && $fila['fecha_publicacion'] !== null
        ? (string) $fila['fecha_publicacion']
        : (string) ($fila['fecha_creacion'] ?? date('Y-m-d H:i:s'));
    $fechaBaja = isset($fila['fecha_baja']) && $fila['fecha_baja'] !== null
        ? (string) $fila['fecha_baja']
        : null;

    return [
        'id_contenido' => (int) $fila['id_contenido'],
        'id' => (int) $fila['id_contenido'],
        'slug' => (string) ($fila['slug'] ?? ''),
        'id_tipo_publicacion' => isset($fila['id_tipo_publicacion']) && $fila['id_tipo_publicacion'] !== null
            ? (int) $fila['id_tipo_publicacion']
            : null,
        'tipo_bd' => $tipoSlug,
        'tipo_slug' => $tipoSlug,
        'tipo' => $tipoNombre,
        'color_badge' => $colorBadge,
        'titulo' => (string) ($fila['titulo'] ?? ''),
        'resumen' => (string) ($fila['resumen'] ?? ''),
        'contenido' => (string) ($fila['cuerpo'] ?? ''),
        'imagen_ruta' => (string) ($fila['imagen_ruta'] ?? ''),
        'fecha' => substr($fechaPub, 0, 10),
        'fecha_publicacion' => $fechaPub,
        'fecha_publicacion_input' => formatearDatetimeInput($fechaPub),
        'fecha_baja' => $fechaBaja,
        'fecha_baja_input' => formatearDatetimeInput($fechaBaja),
        'estado_bd' => $estadoBd,
        'publicada' => $publicada,
        'estado_etiqueta' => $estadoEtiqueta
    ];
}

try {
    $conexion = conectarBD();
    sincronizarZonaHorariaBD($conexion);
    $entrada = leerEntradaApi();

    $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
    $idContenido = enteroPositivo($entrada['id_contenido'] ?? ($entrada['id'] ?? null));
    $tipoFiltro = strtolower(trim((string) ($entrada['tipo'] ?? '')));
    $idTipoFiltro = enteroPositivo($entrada['id_tipo_publicacion'] ?? null);

    $usuarioAdmin = null;
    if ($modo === 'admin') {
        $usuarioAdmin = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'ver_contenido_admin');
    }

    // Actualizar automáticamente publicaciones programadas y dadas de baja por fecha
    sincronizarVigenciaPublicaciones($conexion);

    $tiposPublicacion = obtenerTiposPublicacion($conexion, false);
    $tiposPublicacionTodos = $modo === 'admin' ? obtenerTiposPublicacion($conexion, true) : $tiposPublicacion;

    // 1. Consulta de detalle individual (?id_contenido=X)
    if ($idContenido !== null) {
        $condicionVigencia = $modo === 'admin'
            ? ''
            : "AND ci.estado = 'publicado'
               AND (ci.fecha_publicacion IS NULL OR ci.fecha_publicacion <= NOW())
               AND (ci.fecha_baja IS NULL OR ci.fecha_baja > NOW())";

        $stmt = mysqli_prepare(
            $conexion,
            "SELECT
                ci.id_contenido,
                ci.slug,
                ci.tipo,
                ci.id_tipo_publicacion,
                tp.slug AS tipo_slug,
                tp.nombre AS tipo_nombre,
                tp.color_badge,
                ci.titulo,
                ci.resumen,
                ci.cuerpo,
                ci.imagen_ruta,
                ci.estado,
                ci.fecha_publicacion,
                ci.fecha_baja,
                ci.fecha_creacion
             FROM contenido_informativo ci
             LEFT JOIN tipo_publicacion tp ON tp.id_tipo_publicacion = ci.id_tipo_publicacion
             WHERE ci.id_contenido = ?
               $condicionVigencia
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'i', $idContenido);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $fila = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt);
        cerrarBD($conexion);

        if (!$fila) {
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PUBLICACION_NO_ENCONTRADA',
                'mensaje' => 'No se encontró la publicación solicitada.'
            ]);
        }

        $respDetalle = [
            'exito' => true,
            'tipos_publicacion' => $tiposPublicacion,
            'publicacion' => formatearFilaConsejo($fila)
        ];
        if ($modo === 'admin') {
            $respDetalle['tipos_publicacion_todos'] = $tiposPublicacionTodos;
        }
        responderJson(200, $respDetalle);
    }

    // 2. Consulta de listado (público o administrador)
    $condiciones = ['1 = 1'];
    $tiposSql = '';
    $parametros = [];

    if ($modo !== 'admin') {
        $condiciones[] = "ci.estado = 'publicado'";
        $condiciones[] = "(ci.fecha_publicacion IS NULL OR ci.fecha_publicacion <= NOW())";
        $condiciones[] = "(ci.fecha_baja IS NULL OR ci.fecha_baja > NOW())";
    }

    if ($idTipoFiltro !== null) {
        $condiciones[] = 'ci.id_tipo_publicacion = ?';
        $tiposSql .= 'i';
        $parametros[] = $idTipoFiltro;
    } elseif ($tipoFiltro !== '' && $tipoFiltro !== 'todos') {
        $condiciones[] = '(LOWER(ci.tipo) = ? OR LOWER(COALESCE(tp.slug, "")) = ?)';
        $tiposSql .= 'ss';
        $parametros[] = $tipoFiltro;
        $parametros[] = $tipoFiltro;
    }

    $sql = "SELECT
                ci.id_contenido,
                ci.slug,
                ci.tipo,
                ci.id_tipo_publicacion,
                tp.slug AS tipo_slug,
                tp.nombre AS tipo_nombre,
                tp.color_badge,
                ci.titulo,
                ci.resumen,
                ci.cuerpo,
                ci.imagen_ruta,
                ci.estado,
                ci.fecha_publicacion,
                ci.fecha_baja,
                ci.fecha_creacion
            FROM contenido_informativo ci
            LEFT JOIN tipo_publicacion tp ON tp.id_tipo_publicacion = ci.id_tipo_publicacion
            WHERE " . implode(' AND ', $condiciones) . "
            ORDER BY COALESCE(ci.fecha_publicacion, ci.fecha_creacion) DESC, ci.id_contenido DESC";

    $stmt = mysqli_prepare($conexion, $sql);
    if ($tiposSql !== '') {
        mysqli_stmt_bind_param($stmt, $tiposSql, ...$parametros);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $publicaciones = [];
    while ($fila = mysqli_fetch_assoc($res)) {
        $publicaciones[] = formatearFilaConsejo($fila);
    }
    mysqli_stmt_close($stmt);
    cerrarBD($conexion);

    $respuesta = [
        'exito' => true,
        'total' => count($publicaciones),
        'tipos_publicacion' => $tiposPublicacion,
        'publicaciones' => $publicaciones
    ];

    if ($usuarioAdmin !== null) {
        $respuesta['tipos_publicacion_todos'] = $tiposPublicacionTodos;
        $respuesta['usuario'] = [
            'id_usuario' => $usuarioAdmin['id_usuario'],
            'nombre' => $usuarioAdmin['nombre_completo'],
            'correo' => $usuarioAdmin['correo'],
            'roles' => $usuarioAdmin['roles']
        ];
    }

    responderJson(200, $respuesta);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en consejos/consejos.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar las publicaciones.'
    ]);
}
