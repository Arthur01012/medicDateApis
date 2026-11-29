<?php
declare(strict_types=1);

/**
 * API: Consulta de Consejos de salud y noticias (SOLO LECTURA - GET)
 * Ruta: apisWeb/consejos/consejos.php
 * Método: GET
 * Tabla: contenido_informativo (tipo IN ('consejo', 'noticia'))
 * Conexión: Procedimental (mysqli_*) con verificación de permisos en modo=admin.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

function formatearFilaConsejo(array $fila): array
{
    $tipoBd = strtolower((string) ($fila['tipo'] ?? 'consejo'));
    $tipoEtiqueta = $tipoBd === 'noticia' ? 'Noticia' : 'Consejo';
    $estadoBd = strtolower((string) ($fila['estado'] ?? 'borrador'));
    $publicada = $estadoBd === 'publicado';

    return [
        'id_contenido' => (int) $fila['id_contenido'],
        'id' => (int) $fila['id_contenido'],
        'slug' => (string) ($fila['slug'] ?? ''),
        'tipo_bd' => $tipoBd,
        'tipo' => $tipoEtiqueta,
        'titulo' => (string) ($fila['titulo'] ?? ''),
        'resumen' => (string) ($fila['resumen'] ?? ''),
        'contenido' => (string) ($fila['cuerpo'] ?? ''),
        'fecha' => (string) ($fila['fecha'] ?? date('Y-m-d')),
        'estado_bd' => $estadoBd,
        'publicada' => $publicada,
        'estado_etiqueta' => $publicada ? 'Publicada' : 'Oculta'
    ];
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
    $idContenido = enteroPositivo($entrada['id_contenido'] ?? ($entrada['id'] ?? null));
    $tipoFiltro = strtolower(trim((string) ($entrada['tipo'] ?? '')));

    $usuarioAdmin = null;
    if ($modo === 'admin') {
        // Verificar estrictamente que quien consulta borradores/ocultos sea administrador
        $usuarioAdmin = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'ver_contenido_admin');
    }

    // 1. Consulta de detalle individual (?id_contenido=X)
    if ($idContenido !== null) {
        $condicionEstado = $modo === 'admin' ? '' : "AND estado = 'publicado'";
        $stmt = mysqli_prepare(
            $conexion,
            "SELECT
                id_contenido,
                slug,
                tipo,
                titulo,
                resumen,
                cuerpo,
                estado,
                DATE(COALESCE(fecha_publicacion, fecha_creacion)) AS fecha
             FROM contenido_informativo
             WHERE id_contenido = ?
               AND tipo IN ('consejo', 'noticia')
               $condicionEstado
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

        responderJson(200, [
            'exito' => true,
            'publicacion' => formatearFilaConsejo($fila)
        ]);
    }

    // 2. Consulta de listado (público o administrador)
    $condiciones = ["tipo IN ('consejo', 'noticia')"];
    $tipos = '';
    $parametros = [];

    if ($modo !== 'admin') {
        $condiciones[] = "estado = 'publicado'";
    }

    if (in_array($tipoFiltro, ['consejo', 'noticia'], true)) {
        $condiciones[] = 'tipo = ?';
        $tipos .= 's';
        $parametros[] = $tipoFiltro;
    }

    $sql = "SELECT
                id_contenido,
                slug,
                tipo,
                titulo,
                resumen,
                cuerpo,
                estado,
                DATE(COALESCE(fecha_publicacion, fecha_creacion)) AS fecha
            FROM contenido_informativo
            WHERE " . implode(' AND ', $condiciones) . "
            ORDER BY COALESCE(fecha_publicacion, fecha_creacion) DESC, id_contenido DESC";

    $stmt = mysqli_prepare($conexion, $sql);
    if ($tipos !== '') {
        mysqli_stmt_bind_param($stmt, $tipos, ...$parametros);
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
        'publicaciones' => $publicaciones
    ];

    if ($usuarioAdmin !== null) {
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
