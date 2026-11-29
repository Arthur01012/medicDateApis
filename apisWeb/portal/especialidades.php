<?php
declare(strict_types=1);

/**
 * API Portal: Especialidades médicas, médicos publicados y horarios (GET público / admin, POST admin)
 * Ruta: apisWeb/portal/especialidades.php
 * Métodos: GET, POST
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($metodo === 'GET') {
        $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
        $idEspecialidad = enteroPositivo($entrada['id_especialidad'] ?? ($entrada['id'] ?? null));

        if ($modo === 'admin') {
            validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
        }

        if ($idEspecialidad !== null) {
            $stmtEsp = mysqli_prepare(
                $conexion,
                "SELECT e.id_especialidad, e.nombre, e.resumen, e.descripcion,
                        (SELECT COUNT(*) FROM doctor_especialidad de WHERE de.id_especialidad = e.id_especialidad) AS medicos_count
                 FROM especialidad e
                 WHERE e.id_especialidad = ? AND e.activo = 1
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

            $medicos = [];
            $horarios = [];

            if ($modo !== 'admin') {
                $stmtMed = mysqli_prepare(
                    $conexion,
                    "SELECT d.id_empleado, p.nombres, p.apellido_paterno, p.apellido_materno, d.descripcion_publica
                     FROM doctor_especialidad de
                     JOIN doctor d   ON d.id_empleado = de.id_empleado AND d.publicado = 1
                     JOIN empleado em ON em.id_empleado = d.id_empleado AND em.estado = 'activo'
                     JOIN persona p  ON p.id_persona = em.id_persona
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
                    'resumen' => (string) $esp['resumen'],
                    'descripcion' => (string) $esp['descripcion'],
                    'medicos' => (int) $esp['medicos_count']
                ],
                'medicos' => $medicos,
                'horarios' => $horarios
            ]);
        }

        $res = mysqli_query(
            $conexion,
            "SELECT id_especialidad, nombre, resumen
             FROM especialidad
             WHERE activo = 1
             ORDER BY nombre ASC"
        );
        $especialidades = [];
        while ($fila = mysqli_fetch_assoc($res)) {
            $especialidades[] = $fila;
        }
        mysqli_free_result($res);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'especialidades' => $especialidades
        ]);
    }

    // POST: solo administrador autenticado
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    if ($accion === 'eliminar') {
        $idEspecialidad = enteroPositivo($entrada['id_especialidad'] ?? null);
        if ($idEspecialidad === null) {
            cerrarBD($conexion);
            responderJson(422, ['exito' => false, 'codigo' => 'ID_REQUERIDO', 'mensaje' => 'Indica el identificador de la especialidad.']);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_especialidad FROM especialidad WHERE id_especialidad = ? AND activo = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idEspecialidad);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'ESPECIALIDAD_NO_ENCONTRADA', 'mensaje' => 'No se encontró la especialidad a eliminar.']);
        }

        $stmtDel = mysqli_prepare($conexion, "UPDATE especialidad SET activo = 0 WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idEspecialidad);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'eliminar_especialidad', 'especialidad', (string) $idEspecialidad, 'correcto', 'Baja lógica de especialidad.');
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La especialidad se eliminó.']);
    }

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

    $stmtRep = mysqli_prepare($conexion, "SELECT id_especialidad, activo FROM especialidad WHERE nombre = ? AND id_especialidad <> ? LIMIT 1");
    mysqli_stmt_bind_param($stmtRep, 'si', $nombre, $id);
    mysqli_stmt_execute($stmtRep);
    $resRep = mysqli_stmt_get_result($stmtRep);
    $repetida = mysqli_fetch_assoc($resRep);
    mysqli_stmt_close($stmtRep);

    if ($repetida && (int) $repetida['activo'] === 1) {
        cerrarBD($conexion);
        responderJson(409, ['exito' => false, 'codigo' => 'NOMBRE_DUPLICADO', 'mensaje' => 'Ya existe una especialidad con ese nombre.']);
    }
    if ($repetida && $id > 0) {
        cerrarBD($conexion);
        responderJson(409, ['exito' => false, 'codigo' => 'NOMBRE_DUPLICADO', 'mensaje' => 'Hay una especialidad eliminada con ese nombre. Usa otro nombre.']);
    }

    if ($repetida) {
        $idRepetida = (int) $repetida['id_especialidad'];
        $stmtAct = mysqli_prepare($conexion, "UPDATE especialidad SET resumen = ?, descripcion = ?, activo = 1 WHERE id_especialidad = ?");
        mysqli_stmt_bind_param($stmtAct, 'ssi', $resumen, $descripcion, $idRepetida);
        mysqli_stmt_execute($stmtAct);
        mysqli_stmt_close($stmtAct);

        registrarAuditoria($conexion, $idUsuario, 'portal_especialidades', 'reactivar_especialidad', 'especialidad', (string) $idRepetida, 'correcto', 'Especialidad reactivada: ' . $nombre);
        cerrarBD($conexion);
        responderJson(200, ['exito' => true, 'mensaje' => 'La especialidad se guardó.', 'id_especialidad' => $idRepetida]);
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
    error_log('Error en portal/especialidades.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar las especialidades.']);
}
