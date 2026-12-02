<?php
declare(strict_types=1);

/**
 * API Portal: Especialidades médicas, médicos publicados y horarios (GET público / admin, POST admin)
 * Ruta: apisWeb/portal/especialidades.php
 * Métodos: GET, POST
 * Regla de borrado:
 *  - Desactivar / Activar (baja lógica reversible: activo = 0 / 1)
 *  - Eliminación física (DELETE) permitida ÚNICAMENTE cuando no existen registros asociados
 *    en doctor_especialidad, tipo_atencion ni cita.
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

function obtenerConteosAsociadosEspecialidad(mysqli $conexion, int $idEspecialidad): array
{
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            (SELECT COUNT(*) FROM doctor_especialidad de WHERE de.id_especialidad = ?) AS medicos_count,
            (SELECT COUNT(*) FROM tipo_atencion ta WHERE ta.id_especialidad = ?) AS servicios_count,
            (SELECT COUNT(*) FROM cita c
             LEFT JOIN tipo_atencion ta2 ON ta2.id_tipo_atencion = c.id_tipo_atencion
             WHERE ta2.id_especialidad = ?
                OR EXISTS (
                    SELECT 1 FROM doctor_especialidad de2
                    WHERE de2.id_empleado = c.id_empleado AND de2.id_especialidad = ?
                )
            ) AS citas_count"
    );
    mysqli_stmt_bind_param($stmt, 'iiii', $idEspecialidad, $idEspecialidad, $idEspecialidad, $idEspecialidad);
    mysqli_stmt_execute($stmt);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt)) ?: [];
    mysqli_stmt_close($stmt);

    $medicos = (int) ($fila['medicos_count'] ?? 0);
    $servicios = (int) ($fila['servicios_count'] ?? 0);
    $citas = (int) ($fila['citas_count'] ?? 0);
    $total = $medicos + $servicios + $citas;

    return [
        'medicos' => $medicos,
        'servicios' => $servicios,
        'citas' => $citas,
        'total_asociados' => $total,
        'puede_eliminar_fisico' => $total === 0,
    ];
}

try {
    $conexion = conectarBD();
    sincronizarZonaHorariaBD($conexion);
    $entrada = leerEntradaApi();
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($metodo === 'GET') {
        $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
        $idEspecialidad = enteroPositivo($entrada['id_especialidad'] ?? ($entrada['id'] ?? null));

        if ($modo === 'admin') {
            validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
        }

        if ($idEspecialidad !== null) {
            $condActivo = $modo === 'admin' ? '' : 'AND e.activo = 1';
            $stmtEsp = mysqli_prepare(
                $conexion,
                "SELECT e.id_especialidad, e.nombre, e.resumen, e.descripcion, e.activo
                 FROM especialidad e
                 WHERE e.id_especialidad = ? {$condActivo}
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmtEsp, 'i', $idEspecialidad);
            mysqli_stmt_execute($stmtEsp);
            $resEsp = mysqli_stmt_get_result($stmtEsp);
            $esp = mysqli_fetch_assoc($resEsp);
            mysqli_stmt_close($stmtEsp);

            if (!$esp) {
                cerrarBD($conexion);
                responderJson(404, [
                    'exito' => false,
                    'codigo' => 'ESPECIALIDAD_NO_ENCONTRADA',
                    'mensaje' => 'Especialidad no encontrada.'
                ]);
            }

            $conteos = obtenerConteosAsociadosEspecialidad($conexion, $idEspecialidad);
            $medicos = [];
            $horarios = [];

            if ($modo !== 'admin') {
                $stmtMed = mysqli_prepare(
                    $conexion,
                    "SELECT d.id_empleado, p.nombres, p.apellido_paterno, p.apellido_materno, d.descripcion_publica
                     FROM doctor_especialidad de
                     JOIN doctor d    ON d.id_empleado = de.id_empleado AND d.publicado = 1
                     JOIN empleado em ON em.id_empleado = d.id_empleado AND em.estado = 'activo'
                     JOIN persona p   ON p.id_persona = em.id_persona
                     WHERE de.id_especialidad = ?
                     ORDER BY p.apellido_paterno, p.nombres"
                );
                mysqli_stmt_bind_param($stmtMed, 'i', $idEspecialidad);
                mysqli_stmt_execute($stmtMed);
                $resMed = mysqli_stmt_get_result($stmtMed);
                while ($m = mysqli_fetch_assoc($resMed)) {
                    $medicos[] = $m;
                }
                mysqli_stmt_close($stmtMed);

                if (count($medicos) > 0) {
                    $ids = array_map(static fn(array $m): int => (int) $m['id_empleado'], $medicos);
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $tipos = str_repeat('i', count($ids));

                    $stmtHor = mysqli_prepare(
                        $conexion,
                        "SELECT id_empleado, dia_semana,
                                TIME_FORMAT(hora_inicio, '%H:%i') AS hora_inicio,
                                TIME_FORMAT(hora_fin, '%H:%i') AS hora_fin
                         FROM horario_atencion
                         WHERE activo = 1
                           AND vigencia_desde <= CURDATE()
                           AND (vigencia_hasta IS NULL OR vigencia_hasta >= CURDATE())
                           AND id_empleado IN ($placeholders)
                         ORDER BY id_empleado, hora_inicio, dia_semana"
                    );
                    mysqli_stmt_bind_param($stmtHor, $tipos, ...$ids);
                    mysqli_stmt_execute($stmtHor);
                    $resHor = mysqli_stmt_get_result($stmtHor);
                    while ($h = mysqli_fetch_assoc($resHor)) {
                        $clave = $h['hora_inicio'] . '|' . $h['hora_fin'];
                        $horarios[(int) $h['id_empleado']][$clave][] = (int) $h['dia_semana'];
                    }
                    mysqli_stmt_close($stmtHor);
                }
            }

            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'especialidad' => [
                    'id_especialidad' => (int) $esp['id_especialidad'],
                    'nombre' => (string) $esp['nombre'],
                    'resumen' => (string) ($esp['resumen'] ?? ''),
                    'descripcion' => (string) ($esp['descripcion'] ?? ''),
                    'activo' => (int) $esp['activo'] === 1,
                    'medicos' => $conteos['medicos'],
                    'servicios' => $conteos['servicios'],
                    'citas' => $conteos['citas'],
                    'total_asociados' => $conteos['total_asociados'],
                    'puede_eliminar_fisico' => $conteos['puede_eliminar_fisico'],
                ],
                'medicos' => $medicos,
                'horarios' => $horarios
            ]);
        }

        if ($modo === 'admin') {
            $res = mysqli_query(
                $conexion,
                "SELECT
                    e.id_especialidad,
                    e.nombre,
                    e.resumen,
                    e.activo,
                    (SELECT COUNT(*) FROM doctor_especialidad de WHERE de.id_especialidad = e.id_especialidad) AS medicos_count,
                    (SELECT COUNT(*) FROM tipo_atencion ta WHERE ta.id_especialidad = e.id_especialidad) AS servicios_count,
                    (SELECT COUNT(*) FROM cita c
                     LEFT JOIN tipo_atencion ta2 ON ta2.id_tipo_atencion = c.id_tipo_atencion
                     WHERE ta2.id_especialidad = e.id_especialidad
                        OR EXISTS (
                            SELECT 1 FROM doctor_especialidad de2
                            WHERE de2.id_empleado = c.id_empleado AND de2.id_especialidad = e.id_especialidad
                        )
                    ) AS citas_count
                 FROM especialidad e
                 ORDER BY e.activo DESC, e.nombre ASC"
            );
            $especialidades = [];
            if ($res) {
                while ($fila = mysqli_fetch_assoc($res)) {
                    $medC = (int) $fila['medicos_count'];
                    $serC = (int) $fila['servicios_count'];
                    $citC = (int) $fila['citas_count'];
                    $totAsoc = $medC + $serC + $citC;
                    $especialidades[] = [
                        'id_especialidad' => (int) $fila['id_especialidad'],
                        'nombre' => (string) $fila['nombre'],
                        'resumen' => (string) ($fila['resumen'] ?? ''),
                        'activo' => (int) $fila['activo'] === 1,
                        'medicos' => $medC,
                        'servicios' => $serC,
                        'citas' => $citC,
                        'total_asociados' => $totAsoc,
                        'puede_eliminar_fisico' => $totAsoc === 0,
                    ];
                }
                mysqli_free_result($res);
            }
            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'especialidades' => $especialidades
            ]);
        }

        // Modo público: solo activas
        $res = mysqli_query(
            $conexion,
            "SELECT id_especialidad, nombre, resumen
             FROM especialidad
             WHERE activo = 1
             ORDER BY nombre ASC"
        );
        $especialidades = [];
        if ($res) {
            while ($fila = mysqli_fetch_assoc($res)) {
                $especialidades[] = $fila;
            }
            mysqli_free_result($res);
        }
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'especialidades' => $especialidades
        ]);
    }

    // =========================================================================
    // POST: SOLO ADMINISTRADOR AUTENTICADO
    // =========================================================================
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    // 1. ACTIVAR / DESACTIVAR (BORRADO LÓGICO REVERSIBLE)
    if (in_array($accion, ['cambiar_estado', 'desactivar', 'activar'], true)) {
        $idEspecialidad = enteroPositivo($entrada['id_especialidad'] ?? null);
        if ($idEspecialidad === null) {
            cerrarBD($conexion);
            responderJson(422, ['exito' => false, 'codigo' => 'ID_REQUERIDO', 'mensaje' => 'Indica el identificador de la especialidad.']);
        }

        $nuevoActivo = $accion === 'activar'
            ? 1
            : ($accion === 'desactivar' ? 0 : (filter_var($entrada['activo'] ?? 0, FILTER_VALIDATE_BOOLEAN) ? 1 : 0));

        $stmtVer = mysqli_prepare($conexion, "SELECT id_especialidad, nombre FROM especialidad WHERE id_especialidad = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idEspecialidad);
        mysqli_stmt_execute($stmtVer);
        $espRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$espRow) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'ESPECIALIDAD_NO_ENCONTRADA', 'mensaje' => 'No se encontró la especialidad solicitada.']);
        }

        $stmtUpd = mysqli_prepare($conexion, "UPDATE especialidad SET activo = ? WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtUpd, 'ii', $nuevoActivo, $idEspecialidad);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        $accionAud = $nuevoActivo === 1 ? 'activar_especialidad' : 'desactivar_especialidad';
        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', $accionAud, 'especialidad', (string) $idEspecialidad, 'correcto', ($nuevoActivo === 1 ? 'Activada: ' : 'Desactivada: ') . $espRow['nombre']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'activo' => $nuevoActivo === 1,
            'mensaje' => $nuevoActivo === 1
                ? 'La especialidad fue activada nuevamente.'
                : 'La especialidad fue desactivada y dejó de mostrarse en el portal público.'
        ]);
    }

    // 2. ELIMINAR (SOLO FÍSICO SI CARECE DE REGISTROS ASOCIADOS; DE LO CONTRARIO DESACTIVA)
    if ($accion === 'eliminar') {
        $idEspecialidad = enteroPositivo($entrada['id_especialidad'] ?? null);
        if ($idEspecialidad === null) {
            cerrarBD($conexion);
            responderJson(422, ['exito' => false, 'codigo' => 'ID_REQUERIDO', 'mensaje' => 'Indica el identificador de la especialidad.']);
        }

        mysqli_begin_transaction($conexion);

        $stmtVer = mysqli_prepare($conexion, "SELECT id_especialidad, nombre, activo FROM especialidad WHERE id_especialidad = ? LIMIT 1 FOR UPDATE");
        mysqli_stmt_bind_param($stmtVer, 'i', $idEspecialidad);
        mysqli_stmt_execute($stmtVer);
        $espRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtVer));
        mysqli_stmt_close($stmtVer);

        if (!$espRow) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'ESPECIALIDAD_NO_ENCONTRADA', 'mensaje' => 'No se encontró la especialidad solicitada.']);
        }

        $conteos = obtenerConteosAsociadosEspecialidad($conexion, $idEspecialidad);

        if (!$conteos['puede_eliminar_fisico']) {
            // Tiene registros asociados -> prohibido borrado físico; aplicar baja lógica segura
            $stmtDes = mysqli_prepare($conexion, "UPDATE especialidad SET activo = 0 WHERE id_especialidad = ?");
            mysqli_stmt_bind_param($stmtDes, 'i', $idEspecialidad);
            mysqli_stmt_execute($stmtDes);
            mysqli_stmt_close($stmtDes);

            mysqli_commit($conexion);
            registrarAuditoria(
                $conexion,
                $idUsuario,
                'portal_especialidades',
                'desactivar_por_asociaciones',
                'especialidad',
                (string) $idEspecialidad,
                'correcto',
                'Baja lógica aplicada por contar con registros asociados: ' . $espRow['nombre']
            );
            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'eliminacion_fisica' => false,
                'desactivada' => true,
                'mensaje' => 'La especialidad tiene registros asociados (médicos, servicios o citas), por lo que fue desactivada en lugar de eliminarse permanentemente.'
            ]);
        }

        // Cero registros asociados -> eliminación física segura
        $stmtDel = mysqli_prepare($conexion, "DELETE FROM especialidad WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idEspecialidad);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        mysqli_commit($conexion);
        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'eliminar_fisico_especialidad', 'especialidad', (string) $idEspecialidad, 'correcto', 'Eliminación física sin registros asociados: ' . $espRow['nombre']);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'eliminacion_fisica' => true,
            'mensaje' => 'La especialidad se eliminó permanentemente.'
        ]);
    }

    // 3. GUARDAR (CREAR O EDITAR ESPECIALIDAD)
    $id = (int) ($entrada['id_especialidad'] ?? 0);
    $nombre = trim((string) ($entrada['nombre'] ?? ''));
    $resumen = trim((string) ($entrada['resumen'] ?? ''));
    $descripcion = trim((string) ($entrada['descripcion'] ?? ''));

    if ($nombre === '' || $resumen === '' || $descripcion === '') {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CAMPO_REQUERIDO', 'mensaje' => 'Completa el nombre, el resumen y el detalle.']);
    }
    if (mb_strlen($nombre) > 100) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El nombre puede tener máximo 100 caracteres.']);
    }
    if (mb_strlen($resumen) > 200) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El resumen puede tener máximo 200 caracteres.']);
    }

    $stmtRep = mysqli_prepare($conexion, "SELECT id_especialidad, activo FROM especialidad WHERE LOWER(nombre) = LOWER(?) AND id_especialidad <> ? LIMIT 1");
    mysqli_stmt_bind_param($stmtRep, 'si', $nombre, $id);
    mysqli_stmt_execute($stmtRep);
    $resRep = mysqli_stmt_get_result($stmtRep);
    $repetida = mysqli_fetch_assoc($resRep);
    mysqli_stmt_close($stmtRep);

    if ($repetida && (int) $repetida['activo'] === 1) {
        cerrarBD($conexion);
        responderJson(409, ['exito' => false, 'codigo' => 'NOMBRE_DUPLICADO', 'mensaje' => 'Ya existe una especialidad activa con ese nombre.']);
    }
    if ($repetida && $id > 0) {
        cerrarBD($conexion);
        responderJson(409, ['exito' => false, 'codigo' => 'NOMBRE_DUPLICADO', 'mensaje' => 'Ya existe una especialidad inactiva con ese nombre. Puedes reactivarla desde el listado.']);
    }

    if ($repetida) {
        $idRepetida = (int) $repetida['id_especialidad'];
        $stmtAct = mysqli_prepare($conexion, "UPDATE especialidad SET nombre = ?, resumen = ?, descripcion = ?, activo = 1 WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtAct, 'sssi', $nombre, $resumen, $descripcion, $idRepetida);
        mysqli_stmt_execute($stmtAct);
        mysqli_stmt_close($stmtAct);

        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'reactivar_especialidad', 'especialidad', (string) $idRepetida, 'correcto', 'Especialidad reactivada: ' . $nombre);
        cerrarBD($conexion);
        responderJson(200, ['exito' => true, 'mensaje' => 'La especialidad existente fue reactivada y actualizada.', 'id_especialidad' => $idRepetida]);
    }

    if ($id > 0) {
        $stmtVer = mysqli_prepare($conexion, "SELECT id_especialidad FROM especialidad WHERE id_especialidad = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $id);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'ESPECIALIDAD_NO_ENCONTRADA', 'mensaje' => 'No se encontró la especialidad que intentas editar.']);
        }

        $stmtUpd = mysqli_prepare($conexion, "UPDATE especialidad SET nombre = ?, resumen = ?, descripcion = ? WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtUpd, 'sssi', $nombre, $resumen, $descripcion, $id);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'editar_especialidad', 'especialidad', (string) $id, 'correcto', 'Especialidad editada: ' . $nombre);
        cerrarBD($conexion);
        responderJson(200, ['exito' => true, 'mensaje' => 'La especialidad se guardó.', 'id_especialidad' => $id]);
    }

    $stmtIns = mysqli_prepare($conexion, "INSERT INTO especialidad (nombre, resumen, descripcion, activo) VALUES (?, ?, ?, 1)");
    mysqli_stmt_bind_param($stmtIns, 'sss', $nombre, $resumen, $descripcion);
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'crear_especialidad', 'especialidad', (string) $nuevoId, 'correcto', 'Especialidad creada: ' . $nombre);
    cerrarBD($conexion);

    responderJson(201, ['exito' => true, 'mensaje' => 'La especialidad se guardó.', 'id_especialidad' => $nuevoId]);
} catch (RuntimeException $e) {
    responderJson(503, ['exito' => false, 'codigo' => 'ERROR_CONEXION_BD', 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        try {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
        } catch (Throwable $ignored) {
        }
    }
    error_log('Error en portal/especialidades.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar las especialidades.']);
}
