<?php
declare(strict_types=1);

/**
 * API: Gestión de Consejos de salud, noticias y tipos de publicación (SOLO ESCRITURA - POST)
 * Ruta: apisWeb/consejos/gestionar_consejos.php
 * Método: POST
 * Acciones:
 *  - accion = 'guardar' (alta/edición con tipo dinámico, imagen, publicación programada y fecha de baja)
 *  - accion = 'eliminar' (baja definitiva de publicación)
 *  - accion = 'crear_tipo' (alta de tipo de publicación en tipo_publicacion)
 *  - accion = 'eliminar_tipo' (desactivación/eliminación de tipo de publicación)
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'administrador'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

function generarSlugTexto(string $texto, bool $conSufijoUnico = false): string
{
    $limpio = mb_strtolower(trim($texto), 'UTF-8');
    $reemplazos = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ü' => 'u', 'ñ' => 'n'
    ];
    $limpio = strtr($limpio, $reemplazos);
    $limpio = preg_replace('/[^a-z0-9]+/', '-', $limpio) ?? '';
    $limpio = trim($limpio, '-');
    if ($limpio === '') {
        $limpio = 'publicacion';
    }
    if (!$conSufijoUnico) {
        return substr($limpio, 0, 58);
    }
    return substr($limpio, 0, 130) . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
}

function normalizarFechaHoraApi(?string $cruda, bool $finDeDiaSiSoloFecha = false): ?string
{
    if ($cruda === null) {
        return null;
    }
    $v = trim($cruda);
    if ($v === '') {
        return null;
    }
    $v = str_replace('T', ' ', $v);

    // YYYY-MM-DD
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$dt || $dt->format('Y-m-d') !== $v) {
            return null;
        }
        return $v . ($finDeDiaSiSoloFecha ? ' 23:59:59' : ' 00:00:00');
    }

    // YYYY-MM-DD HH:MM
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v) === 1) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $v);
        if (!$dt || $dt->format('Y-m-d H:i') !== $v) {
            return null;
        }
        return $v . ':00';
    }

    // YYYY-MM-DD HH:MM:SS
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) === 1) {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v);
        if (!$dt || $dt->format('Y-m-d H:i:s') !== $v) {
            return null;
        }
        return $v;
    }

    return null;
}

function esRutaImagenNoticiaSegura(string $ruta): bool
{
    $limpia = ltrim(trim($ruta), '/');
    if ($limpia === '') {
        return true;
    }
    if (str_contains($limpia, '..') || str_contains($limpia, '\\')) {
        return false;
    }
    return preg_match('#^img/noticias/[A-Za-z0-9._-]+\.(?:jpg|jpeg|png|webp)$#i', $limpia) === 1;
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    // =========================================================================
    // 1. CREAR TIPO DE PUBLICACIÓN DINÁMICO
    // =========================================================================
    if ($accion === 'crear_tipo') {
        $nombreTipo = trim((string) ($entrada['nombre'] ?? ($entrada['nombre_tipo'] ?? '')));
        $colorBadge = strtolower(trim((string) ($entrada['color_badge'] ?? 'azul')));
        if (!in_array($colorBadge, ['azul', 'verde', 'ambar', 'gris', 'rojo'], true)) {
            $colorBadge = 'azul';
        }

        if ($nombreTipo === '' || mb_strlen($nombreTipo) > 80) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'TIPO_INVALIDO',
                'mensaje' => 'Escribe un nombre válido para el tipo de publicación (máximo 80 caracteres).'
            ]);
        }

        $slugTipo = generarSlugTexto($nombreTipo, false);

        // Verificar si ya existe (si estaba inactivo, reactivarlo)
        $stmtBus = mysqli_prepare(
            $conexion,
            "SELECT id_tipo_publicacion, activo FROM tipo_publicacion WHERE slug = ? OR LOWER(nombre) = LOWER(?) LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtBus, 'ss', $slugTipo, $nombreTipo);
        mysqli_stmt_execute($stmtBus);
        $existente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtBus));
        mysqli_stmt_close($stmtBus);

        if ($existente) {
            $idTipoExist = (int) $existente['id_tipo_publicacion'];
            if ((int) $existente['activo'] === 1) {
                cerrarBD($conexion);
                responderJson(409, [
                    'exito' => false,
                    'codigo' => 'TIPO_DUPLICADO',
                    'mensaje' => 'Ya existe un tipo de publicación con ese nombre.'
                ]);
            }

            $stmtRea = mysqli_prepare(
                $conexion,
                "UPDATE tipo_publicacion SET nombre = ?, color_badge = ?, activo = 1 WHERE id_tipo_publicacion = ?"
            );
            mysqli_stmt_bind_param($stmtRea, 'ssi', $nombreTipo, $colorBadge, $idTipoExist);
            mysqli_stmt_execute($stmtRea);
            mysqli_stmt_close($stmtRea);

            registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'reactivar_tipo_publicacion', 'tipo_publicacion', (string) $idTipoExist, 'correcto', 'Tipo reactivado: ' . $nombreTipo);
            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'mensaje' => 'Tipo de publicación habilitado.',
                'tipo_publicacion' => [
                    'id_tipo_publicacion' => $idTipoExist,
                    'slug' => $slugTipo,
                    'nombre' => $nombreTipo,
                    'color_badge' => $colorBadge
                ]
            ]);
        }

        $stmtIns = mysqli_prepare(
            $conexion,
            "INSERT INTO tipo_publicacion (slug, nombre, color_badge, activo) VALUES (?, ?, ?, 1)"
        );
        mysqli_stmt_bind_param($stmtIns, 'sss', $slugTipo, $nombreTipo, $colorBadge);
        mysqli_stmt_execute($stmtIns);
        $nuevoIdTipo = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmtIns);

        registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'crear_tipo_publicacion', 'tipo_publicacion', (string) $nuevoIdTipo, 'correcto', 'Nuevo tipo de publicación: ' . $nombreTipo);
        cerrarBD($conexion);

        responderJson(201, [
            'exito' => true,
            'mensaje' => 'Tipo de publicación agregado.',
            'tipo_publicacion' => [
                'id_tipo_publicacion' => $nuevoIdTipo,
                'slug' => $slugTipo,
                'nombre' => $nombreTipo,
                'color_badge' => $colorBadge
            ]
        ]);
    }

    // =========================================================================
    // 2. ELIMINAR / DESACTIVAR TIPO DE PUBLICACIÓN
    // =========================================================================
    if ($accion === 'eliminar_tipo') {
        $idTipo = enteroPositivo($entrada['id_tipo_publicacion'] ?? null);
        if ($idTipo === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_TIPO_REQUERIDO',
                'mensaje' => 'Indica el tipo de publicación a desactivar.'
            ]);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_tipo_publicacion, nombre, slug FROM tipo_publicacion WHERE id_tipo_publicacion = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idTipo);
        mysqli_stmt_execute($stmtVer);
        $tipoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$tipoRow) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'TIPO_NO_ENCONTRADO',
                'mensaje' => 'No se encontró el tipo de publicación.'
            ]);
        }

        // Baja lógica para no romper publicaciones históricas
        $stmtUpd = mysqli_prepare($conexion, "UPDATE tipo_publicacion SET activo = 0 WHERE id_tipo_publicacion = ?");
        mysqli_stmt_bind_param($stmtUpd, 'i', $idTipo);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'desactivar_tipo_publicacion', 'tipo_publicacion', (string) $idTipo, 'correcto', 'Tipo desactivado: ' . $tipoRow['nombre']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Tipo de publicación desactivado.'
        ]);
    }

    // =========================================================================
    // 2.B REACTIVAR TIPO DE PUBLICACIÓN PREVIAMENTE DESACTIVADO
    // =========================================================================
    if ($accion === 'activar_tipo') {
        $idTipo = enteroPositivo($entrada['id_tipo_publicacion'] ?? null);
        if ($idTipo === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_TIPO_REQUERIDO',
                'mensaje' => 'Indica el tipo de publicación a activar.'
            ]);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_tipo_publicacion, nombre FROM tipo_publicacion WHERE id_tipo_publicacion = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idTipo);
        mysqli_stmt_execute($stmtVer);
        $tipoRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$tipoRow) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'TIPO_NO_ENCONTRADO',
                'mensaje' => 'No se encontró el tipo de publicación.'
            ]);
        }

        $stmtAct = mysqli_prepare($conexion, "UPDATE tipo_publicacion SET activo = 1 WHERE id_tipo_publicacion = ?");
        mysqli_stmt_bind_param($stmtAct, 'i', $idTipo);
        mysqli_stmt_execute($stmtAct);
        mysqli_stmt_close($stmtAct);

        registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'activar_tipo_publicacion', 'tipo_publicacion', (string) $idTipo, 'correcto', 'Tipo reactivado: ' . $tipoRow['nombre']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Tipo de publicación activado nuevamente.'
        ]);
    }

    // =========================================================================
    // 3. ELIMINAR PUBLICACIÓN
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
            "SELECT id_contenido, titulo FROM contenido_informativo WHERE id_contenido = ? LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtVer, 'i', $idContenido);
        mysqli_stmt_execute($stmtVer);
        $existente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$existente) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PUBLICACION_NO_ENCONTRADA',
                'mensaje' => 'No se encontró la publicación solicitada.'
            ]);
        }

        $stmtDel = mysqli_prepare($conexion, "DELETE FROM contenido_informativo WHERE id_contenido = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idContenido);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'eliminar_publicacion', 'contenido_informativo', (string) $idContenido, 'correcto', 'Publicación eliminada: ' . $existente['titulo']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Registro eliminado.',
            'id_contenido' => $idContenido
        ]);
    }

    // =========================================================================
    // 4. GUARDAR (AGREGAR O EDITAR PUBLICACIÓN)
    // =========================================================================
    $idContenido = enteroPositivo($entrada['id_contenido'] ?? ($entrada['id'] ?? null));
    $idTipoPublicacion = enteroPositivo($entrada['id_tipo_publicacion'] ?? null);
    $tipoRaw = strtolower(trim((string) ($entrada['tipo'] ?? '')));
    $titulo = trim((string) ($entrada['titulo'] ?? ''));
    $resumen = trim((string) ($entrada['resumen'] ?? ''));
    $contenido = trim((string) ($entrada['contenido'] ?? ($entrada['cuerpo'] ?? '')));
    $imagenRuta = ltrim(trim((string) ($entrada['imagen_ruta'] ?? '')), '/');
    $quitarImagen = filter_var($entrada['quitar_imagen'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($quitarImagen) {
        $imagenRuta = '';
    }
    $fechaPubRaw = trim((string) ($entrada['fecha_publicacion'] ?? ($entrada['fecha'] ?? '')));
    $fechaBajaRaw = trim((string) ($entrada['fecha_baja'] ?? ''));

    // Resolver tipo de publicación desde tabla tipo_publicacion
    $tipoFila = null;
    if ($idTipoPublicacion !== null) {
        $stmtTp = mysqli_prepare($conexion, "SELECT id_tipo_publicacion, slug, nombre FROM tipo_publicacion WHERE id_tipo_publicacion = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtTp, 'i', $idTipoPublicacion);
        mysqli_stmt_execute($stmtTp);
        $tipoFila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTp));
        mysqli_stmt_close($stmtTp);
    } elseif ($tipoRaw !== '') {
        $stmtTp = mysqli_prepare($conexion, "SELECT id_tipo_publicacion, slug, nombre FROM tipo_publicacion WHERE slug = ? OR LOWER(nombre) = LOWER(?) LIMIT 1");
        mysqli_stmt_bind_param($stmtTp, 'ss', $tipoRaw, $tipoRaw);
        mysqli_stmt_execute($stmtTp);
        $tipoFila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTp));
        mysqli_stmt_close($stmtTp);
    }

    if (!$tipoFila) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Selecciona un tipo de publicación válido.'
        ]);
    }

    $idTipoPublicacion = (int) $tipoFila['id_tipo_publicacion'];
    $tipoSlug = (string) $tipoFila['slug'];

    if ($titulo === '' || mb_strlen($titulo) > 200) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo Título (máximo 200 caracteres).'
        ]);
    }
    if ($resumen === '' || mb_strlen($resumen) > 300) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo Resumen (máximo 300 caracteres).'
        ]);
    }
    if ($contenido === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPO_REQUERIDO',
            'mensaje' => 'Completa el campo Contenido.'
        ]);
    }
    if (!esRutaImagenNoticiaSegura($imagenRuta)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'IMAGEN_INVALIDA',
            'mensaje' => 'La ruta de la imagen de la publicación no es válida.'
        ]);
    }

    $fechaPublicacion = normalizarFechaHoraApi($fechaPubRaw !== '' ? $fechaPubRaw : date('Y-m-d H:i:s'), false);
    if ($fechaPublicacion === null) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'FECHA_INVALIDA',
            'mensaje' => 'La fecha de publicación no tiene un formato válido.'
        ]);
    }

    $fechaBaja = null;
    if ($fechaBajaRaw !== '') {
        $fechaBaja = normalizarFechaHoraApi($fechaBajaRaw, true);
        if ($fechaBaja === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'FECHA_BAJA_INVALIDA',
                'mensaje' => 'La fecha de baja no tiene un formato válido.'
            ]);
        }
        if ($fechaBaja <= $fechaPublicacion) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'RANGO_FECHAS_INVALIDO',
                'mensaje' => 'La fecha de baja debe ser posterior a la fecha de publicación.'
            ]);
        }
    }

    // Calcular estado según publicación activa y ventana de fechas (con tolerancia de 90s para publicación inmediata sin latencia)
    $publicada = filter_var($entrada['publicada'] ?? true, FILTER_VALIDATE_BOOLEAN);
    $ahoraRes = mysqli_query($conexion, "SELECT NOW() AS ahora");
    $ahoraFila = $ahoraRes ? mysqli_fetch_assoc($ahoraRes) : null;
    if ($ahoraRes) {
        mysqli_free_result($ahoraRes);
    }
    $ahoraBd = (string) ($ahoraFila['ahora'] ?? date('Y-m-d H:i:s'));
    $tsAhora = strtotime($ahoraBd) ?: time();
    $umbralProgramado = date('Y-m-d H:i:s', $tsAhora + 90);

    if (!$publicada) {
        $estadoBd = 'borrador';
    } elseif ($fechaBaja !== null && $fechaBaja <= $ahoraBd) {
        $estadoBd = 'archivado';
    } elseif ($fechaPublicacion > $umbralProgramado) {
        $estadoBd = 'programado';
    } else {
        $estadoBd = 'publicado';
        if ($fechaPublicacion > $ahoraBd) {
            $fechaPublicacion = $ahoraBd;
        }
    }

    $imagenDb = $imagenRuta !== '' ? $imagenRuta : null;

    if ($idContenido !== null) {
        $stmtVer = mysqli_prepare($conexion, "SELECT id_contenido, imagen_ruta FROM contenido_informativo WHERE id_contenido = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idContenido);
        mysqli_stmt_execute($stmtVer);
        $filaExistente = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$filaExistente) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PUBLICACION_NO_ENCONTRADA',
                'mensaje' => 'No se encontró la publicación que intentas editar.'
            ]);
        }

        // Si no se marcó quitar_imagen y no se envió una nueva ruta, conservar siempre la imagen previa almacenada
        if (!$quitarImagen && $imagenDb === null && !empty($filaExistente['imagen_ruta'])) {
            $imagenDb = ltrim(trim((string) $filaExistente['imagen_ruta']), '/');
        }

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE contenido_informativo
             SET tipo = ?,
                 id_tipo_publicacion = ?,
                 titulo = ?,
                 resumen = ?,
                 cuerpo = ?,
                 imagen_ruta = ?,
                 estado = ?,
                 fecha_publicacion = ?,
                 fecha_baja = ?
             WHERE id_contenido = ?"
        );
        mysqli_stmt_bind_param(
            $stmtUpd,
            'sisssssssi',
            $tipoSlug,
            $idTipoPublicacion,
            $titulo,
            $resumen,
            $contenido,
            $imagenDb,
            $estadoBd,
            $fechaPublicacion,
            $fechaBaja,
            $idContenido
        );
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'editar_publicacion', 'contenido_informativo', (string) $idContenido, 'correcto', 'Publicación actualizada: ' . $titulo);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Cambios guardados.',
            'id_contenido' => $idContenido,
            'estado_bd' => $estadoBd
        ]);
    }

    $slug = generarSlugTexto($titulo, true);
    $stmtIns = mysqli_prepare(
        $conexion,
        "INSERT INTO contenido_informativo
            (slug, tipo, id_tipo_publicacion, titulo, resumen, cuerpo, imagen_ruta, estado, id_usuario_autor, fecha_publicacion, fecha_baja)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param(
        $stmtIns,
        'ssisssssiss',
        $slug,
        $tipoSlug,
        $idTipoPublicacion,
        $titulo,
        $resumen,
        $contenido,
        $imagenDb,
        $estadoBd,
        $idUsuario,
        $fechaPublicacion,
        $fechaBaja
    );
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria($conexion, $idUsuario, 'consejos_noticias', 'crear_publicacion', 'contenido_informativo', (string) $nuevoId, 'correcto', 'Publicación creada (' . $estadoBd . '): ' . $titulo);
    cerrarBD($conexion);

    responderJson(201, [
        'exito' => true,
        'mensaje' => $estadoBd === 'programado' ? 'Publicación programada correctamente.' : 'Publicación agregada.',
        'id_contenido' => $nuevoId,
        'estado_bd' => $estadoBd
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
        'mensaje' => 'Ocurrió un error al procesar la solicitud de publicaciones.'
    ]);
}
