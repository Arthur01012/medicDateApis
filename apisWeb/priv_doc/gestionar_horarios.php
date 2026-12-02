<?php
declare(strict_types=1);

/**
 * API: Configuración de horarios regulares y bloqueos de horario del Médico
 * Ruta: apisWeb/priv_doc/gestionar_horarios.php
 * Métodos:
 *  - GET: Devuelve horario_atencion, bloqueo_horario y catálogo de consultorios activos del médico.
 *  - POST:
 *      * accion = 'guardar_horario' | 'eliminar_horario'
 *      * accion = 'guardar_bloqueo' | 'eliminar_bloqueo' (incluye alerta RN17 de citas afectadas)
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'medico'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

function normalizarFechaHoraBloqueo(string $valor): ?string
{
    $v = trim(str_replace('T', ' ', $valor));
    if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}(:\d{2})?$/', $v) !== 1) {
        return null;
    }
    if (strlen($v) === 16) {
        $v .= ':00';
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v);
    if (!$dt || $dt->format('Y-m-d H:i:s') !== $v) {
        return null;
    }
    return $v;
}

function normalizarHoraSimple(string $valor): ?string
{
    $v = trim($valor);
    if (preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $v) !== 1) {
        return null;
    }
    if (strlen($v) === 5) {
        $v .= ':00';
    }
    [$h, $m, $s] = array_map('intval', explode(':', $v));
    if ($h < 0 || $h > 23 || $m < 0 || $m > 59 || $s < 0 || $s > 59) {
        return null;
    }
    return sprintf('%02d:%02d:%02d', $h, $m, $s);
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['medico'], $entrada, 'gestionar_bloqueos');
    $idEmpleado = (int) $contexto['id_empleado'];
    $idUsuario = (int) $contexto['id_usuario'];
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // =========================================================================
    // GET: LISTAR HORARIOS REGULARES, BLOQUEOS Y CONSULTORIOS
    // =========================================================================
    if ($metodo === 'GET') {
        // 1. Horarios de atención
        $stmtHor = mysqli_prepare(
            $conexion,
            "SELECT
                h.id_horario,
                h.id_consultorio,
                h.dia_semana,
                TIME_FORMAT(h.hora_inicio, '%H:%i') AS hora_inicio,
                TIME_FORMAT(h.hora_fin, '%H:%i') AS hora_fin,
                h.intervalo_minutos,
                h.vigencia_desde,
                h.vigencia_hasta,
                h.activo,
                co.codigo AS consultorio_codigo,
                co.nombre AS consultorio_nombre
             FROM horario_atencion h
             LEFT JOIN consultorio co ON co.id_consultorio = h.id_consultorio
             WHERE h.id_empleado = ?
             ORDER BY h.dia_semana ASC, h.hora_inicio ASC"
        );
        mysqli_stmt_bind_param($stmtHor, 'i', $idEmpleado);
        mysqli_stmt_execute($stmtHor);
        $resHor = mysqli_stmt_get_result($stmtHor);

        $diasLargos = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
        $horarios = [];
        while ($h = mysqli_fetch_assoc($resHor)) {
            $dia = (int) $h['dia_semana'];
            $horarios[] = [
                'id_horario' => (int) $h['id_horario'],
                'id_consultorio' => $h['id_consultorio'] !== null ? (int) $h['id_consultorio'] : null,
                'consultorio' => $h['consultorio_nombre'] ?: ($h['consultorio_codigo'] ?: 'Por asignar'),
                'dia_semana' => $dia,
                'dia_nombre' => $diasLargos[$dia] ?? '',
                'hora_inicio' => (string) $h['hora_inicio'],
                'hora_fin' => (string) $h['hora_fin'],
                'intervalo_minutos' => (int) $h['intervalo_minutos'],
                'vigencia_desde' => (string) $h['vigencia_desde'],
                'vigencia_hasta' => $h['vigencia_hasta'],
                'activo' => ((int) $h['activo']) === 1
            ];
        }
        mysqli_stmt_close($stmtHor);

        // 2. Bloqueos de horario
        $stmtBloq = mysqli_prepare(
            $conexion,
            "SELECT
                b.id_bloqueo,
                b.id_consultorio,
                b.inicio,
                b.fin,
                b.motivo,
                b.fecha_registro,
                (b.fin >= NOW()) AS vigente,
                co.codigo AS consultorio_codigo,
                co.nombre AS consultorio_nombre
             FROM bloqueo_horario b
             LEFT JOIN consultorio co ON co.id_consultorio = b.id_consultorio
             WHERE b.id_empleado = ?
             ORDER BY b.inicio DESC"
        );
        mysqli_stmt_bind_param($stmtBloq, 'i', $idEmpleado);
        mysqli_stmt_execute($stmtBloq);
        $resBloq = mysqli_stmt_get_result($stmtBloq);

        $bloqueos = [];
        while ($b = mysqli_fetch_assoc($resBloq)) {
            $bloqueos[] = [
                'id_bloqueo' => (int) $b['id_bloqueo'],
                'id_consultorio' => $b['id_consultorio'] !== null ? (int) $b['id_consultorio'] : null,
                'consultorio' => $b['consultorio_nombre'] ?: ($b['consultorio_codigo'] ?: 'Solo médico'),
                'inicio' => (string) $b['inicio'],
                'fin' => (string) $b['fin'],
                'motivo' => (string) ($b['motivo'] ?? ''),
                'vigente' => ((int) $b['vigente']) === 1,
                'fecha_registro' => (string) $b['fecha_registro']
            ];
        }
        mysqli_stmt_close($stmtBloq);

        // 3. Catálogo de consultorios activos
        $resCons = mysqli_query(
            $conexion,
            "SELECT id_consultorio, codigo, nombre
             FROM consultorio
             WHERE activo = 1
             ORDER BY id_consultorio ASC"
        );
        $consultorios = [];
        if ($resCons) {
            while ($c = mysqli_fetch_assoc($resCons)) {
                $consultorios[] = [
                    'id_consultorio' => (int) $c['id_consultorio'],
                    'codigo' => (string) $c['codigo'],
                    'nombre' => (string) ($c['nombre'] ?: $c['codigo'])
                ];
            }
            mysqli_free_result($resCons);
        }

        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'medico' => [
                'id_empleado' => $idEmpleado,
                'nombre' => $contexto['nombre_completo']
            ],
            'horarios' => $horarios,
            'bloqueos' => $bloqueos,
            'consultorios' => $consultorios
        ]);
    }

    // =========================================================================
    // POST: CREAR / EDITAR / ELIMINAR HORARIOS Y BLOQUEOS PROPIOS
    // =========================================================================
    $accion = strtolower(trim((string) ($entrada['accion'] ?? '')));

    // --- A) GUARDAR HORARIO REGULAR ---
    if ($accion === 'guardar_horario') {
        $idHorario = enteroPositivo($entrada['id_horario'] ?? null);
        $diaSemana = enteroPositivo($entrada['dia_semana'] ?? null);
        $horaInicio = normalizarHoraSimple((string) ($entrada['hora_inicio'] ?? ''));
        $horaFin = normalizarHoraSimple((string) ($entrada['hora_fin'] ?? ''));
        $intervalo = enteroPositivo($entrada['intervalo_minutos'] ?? 30) ?? 30;
        $idConsultorio = enteroPositivo($entrada['id_consultorio'] ?? null);
        $vigenciaDesde = trim((string) ($entrada['vigencia_desde'] ?? date('Y-m-d')));
        $vigenciaHasta = trim((string) ($entrada['vigencia_hasta'] ?? ''));
        $activo = isset($entrada['activo']) ? (filter_var($entrada['activo'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : 1;

        if ($diaSemana === null || $diaSemana < 1 || $diaSemana > 7 || $horaInicio === null || $horaFin === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'DATOS_HORARIO_INVALIDOS',
                'mensaje' => 'Selecciona un día de la semana válido (1 a 7), hora de inicio y hora de fin.'
            ]);
        }

        if ($horaFin <= $horaInicio) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'RANGO_HORAS_INVALIDO',
                'mensaje' => 'La hora de fin debe ser mayor a la hora de inicio. Para turnos nocturnos divide el bloque antes y después de las 00:00.'
            ]);
        }

        if ($intervalo < 15 || $intervalo > 120) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'INTERVALO_INVALIDO',
                'mensaje' => 'El intervalo entre espacios debe estar entre 15 y 120 minutos.'
            ]);
        }

        if (!esFechaValida($vigenciaDesde)) {
            $vigenciaDesde = date('Y-m-d');
        }
        $vigHastaDb = null;
        if ($vigenciaHasta !== '') {
            if (!esFechaValida($vigenciaHasta) || $vigenciaHasta < $vigenciaDesde) {
                cerrarBD($conexion);
                responderJson(422, [
                    'exito' => false,
                    'codigo' => 'VIGENCIA_INVALIDA',
                    'mensaje' => 'La fecha de vigencia final debe ser igual o posterior a la fecha de inicio.'
                ]);
            }
            $vigHastaDb = $vigenciaHasta;
        }

        // Verificar traslape con otro horario activo del mismo médico en el mismo día
        if ($activo === 1) {
            $sqlSolape = "SELECT id_horario FROM horario_atencion
                          WHERE id_empleado = ? AND dia_semana = ? AND activo = 1
                            AND hora_inicio < ? AND hora_fin > ?"
                          . ($idHorario !== null ? ' AND id_horario <> ?' : '')
                          . " LIMIT 1";
            $stmtSol = mysqli_prepare($conexion, $sqlSolape);
            if ($idHorario !== null) {
                mysqli_stmt_bind_param($stmtSol, 'iissi', $idEmpleado, $diaSemana, $horaFin, $horaInicio, $idHorario);
            } else {
                mysqli_stmt_bind_param($stmtSol, 'iiss', $idEmpleado, $diaSemana, $horaFin, $horaInicio);
            }
            mysqli_stmt_execute($stmtSol);
            $solRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtSol));
            mysqli_stmt_close($stmtSol);

            if ($solRow) {
                cerrarBD($conexion);
                responderJson(409, [
                    'exito' => false,
                    'codigo' => 'HORARIO_TRASLAPADO',
                    'mensaje' => 'Ya tienes otro bloque de horario activo ese día que se traslapa con ese rango.'
                ]);
            }

            // Verificar conflicto de consultorio con otro médico el mismo día
            if ($idConsultorio !== null) {
                $stmtConsConf = mysqli_prepare(
                    $conexion,
                    "SELECT id_horario FROM horario_atencion
                     WHERE id_consultorio = ? AND id_empleado <> ? AND dia_semana = ? AND activo = 1
                       AND hora_inicio < ? AND hora_fin > ?
                       AND (vigencia_hasta IS NULL OR vigencia_hasta >= ?)
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtConsConf, 'iiisss', $idConsultorio, $idEmpleado, $diaSemana, $horaFin, $horaInicio, $vigenciaDesde);
                mysqli_stmt_execute($stmtConsConf);
                $consConf = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtConsConf));
                mysqli_stmt_close($stmtConsConf);

                if ($consConf) {
                    cerrarBD($conexion);
                    responderJson(409, [
                        'exito' => false,
                        'codigo' => 'CONSULTORIO_OCUPADO',
                        'mensaje' => 'El consultorio seleccionado ya está asignado a otro médico en ese día y horario.'
                    ]);
                }
            }
        }

        if ($idHorario !== null) {
            $stmtUpd = mysqli_prepare(
                $conexion,
                "UPDATE horario_atencion
                 SET id_consultorio = ?, dia_semana = ?, hora_inicio = ?, hora_fin = ?,
                     intervalo_minutos = ?, vigencia_desde = ?, vigencia_hasta = ?, activo = ?
                 WHERE id_horario = ? AND id_empleado = ?"
            );
            mysqli_stmt_bind_param($stmtUpd, 'iississiii', $idConsultorio, $diaSemana, $horaInicio, $horaFin, $intervalo, $vigenciaDesde, $vigHastaDb, $activo, $idHorario, $idEmpleado);
            mysqli_stmt_execute($stmtUpd);
            mysqli_stmt_close($stmtUpd);

            registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'actualizar_horario', 'horario_atencion', (string) $idHorario, 'correcto', 'Horario actualizado.');
            cerrarBD($conexion);

            responderJson(200, [
                'exito' => true,
                'mensaje' => 'Horario de atención actualizado correctamente.',
                'id_horario' => $idHorario
            ]);
        } else {
            $stmtIns = mysqli_prepare(
                $conexion,
                "INSERT INTO horario_atencion
                    (id_empleado, id_consultorio, dia_semana, hora_inicio, hora_fin, intervalo_minutos, vigencia_desde, vigencia_hasta, activo)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            mysqli_stmt_bind_param($stmtIns, 'iiississi', $idEmpleado, $idConsultorio, $diaSemana, $horaInicio, $horaFin, $intervalo, $vigenciaDesde, $vigHastaDb, $activo);
            mysqli_stmt_execute($stmtIns);
            $nuevoId = (int) mysqli_insert_id($conexion);
            mysqli_stmt_close($stmtIns);

            registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'crear_horario', 'horario_atencion', (string) $nuevoId, 'correcto', 'Horario regular registrado.');
            cerrarBD($conexion);

            responderJson(201, [
                'exito' => true,
                'mensaje' => 'Horario de atención registrado correctamente.',
                'id_horario' => $nuevoId
            ]);
        }
    }

    // --- B) ELIMINAR HORARIO REGULAR ---
    if ($accion === 'eliminar_horario') {
        $idHorario = enteroPositivo($entrada['id_horario'] ?? null);
        if ($idHorario === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_HORARIO_REQUERIDO',
                'mensaje' => 'Indica el horario a eliminar.'
            ]);
        }

        $stmtDel = mysqli_prepare($conexion, "DELETE FROM horario_atencion WHERE id_horario = ? AND id_empleado = ?");
        mysqli_stmt_bind_param($stmtDel, 'ii', $idHorario, $idEmpleado);
        mysqli_stmt_execute($stmtDel);
        $borradas = mysqli_stmt_affected_rows($stmtDel);
        mysqli_stmt_close($stmtDel);

        if ($borradas < 1) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'HORARIO_NO_ENCONTRADO',
                'mensaje' => 'No se encontró ese bloque de horario en tu configuración.'
            ]);
        }

        registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'eliminar_horario', 'horario_atencion', (string) $idHorario, 'correcto', 'Horario eliminado por el médico.');
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Bloque de horario eliminado correctamente.'
        ]);
    }

    // --- C) GUARDAR BLOQUEO DE HORARIO (EXCLUSIVAMENTE AGENDA PERSONAL DEL MÉDICO AUTENTICADO) ---
    if ($accion === 'guardar_bloqueo') {
        $idBloqueo = enteroPositivo($entrada['id_bloqueo'] ?? null);
        $inicio = normalizarFechaHoraBloqueo((string) ($entrada['inicio'] ?? ''));
        $fin = normalizarFechaHoraBloqueo((string) ($entrada['fin'] ?? ''));
        $motivo = trim((string) ($entrada['motivo'] ?? ''));
        // Restricción de negocio: el médico bloquea únicamente su agenda personal (nunca consultorios compartidos)
        $idConsultorio = null;

        if ($inicio === null || $fin === null || $motivo === '') {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'DATOS_BLOQUEO_INVALIDOS',
                'mensaje' => 'Indica fecha/hora de inicio, fecha/hora de fin y el motivo del bloqueo.'
            ]);
        }

        if ($fin <= $inicio) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'INTERVALO_BLOQUEO_INVALIDO',
                'mensaje' => 'La fecha y hora de fin del bloqueo debe ser posterior al inicio.'
            ]);
        }

        // Regla RN17: detectar citas activas existentes dentro del rango bloqueado
        $stmtAfect = mysqli_prepare(
            $conexion,
            "SELECT COUNT(*) AS total
             FROM cita
             WHERE id_empleado = ?
               AND estado IN ('pendiente', 'confirmada', 'en_progreso')
               AND inicio < ? AND fin > ?"
        );
        mysqli_stmt_bind_param($stmtAfect, 'iss', $idEmpleado, $fin, $inicio);
        mysqli_stmt_execute($stmtAfect);
        $afectRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtAfect));
        mysqli_stmt_close($stmtAfect);
        $citasAfectadas = (int) ($afectRow['total'] ?? 0);

        if ($idBloqueo !== null) {
            $stmtUpd = mysqli_prepare(
                $conexion,
                "UPDATE bloqueo_horario
                 SET id_consultorio = ?, inicio = ?, fin = ?, motivo = ?
                 WHERE id_bloqueo = ? AND id_empleado = ?"
            );
            mysqli_stmt_bind_param($stmtUpd, 'isssii', $idConsultorio, $inicio, $fin, $motivo, $idBloqueo, $idEmpleado);
            mysqli_stmt_execute($stmtUpd);
            mysqli_stmt_close($stmtUpd);

            registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'actualizar_bloqueo', 'bloqueo_horario', (string) $idBloqueo, 'correcto', 'Bloqueo actualizado: ' . $motivo);
            cerrarBD($conexion);

            $aviso = $citasAfectadas > 0
                ? " Atención: hay {$citasAfectadas} cita(s) activa(s) en ese rango que recepción deberá reagendar."
                : '';

            responderJson(200, [
                'exito' => true,
                'mensaje' => 'Bloqueo actualizado correctamente.' . $aviso,
                'id_bloqueo' => $idBloqueo,
                'citas_afectadas' => $citasAfectadas
            ]);
        } else {
            $stmtIns = mysqli_prepare(
                $conexion,
                "INSERT INTO bloqueo_horario (id_empleado, id_consultorio, inicio, fin, motivo, id_usuario_registro)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            mysqli_stmt_bind_param($stmtIns, 'iisssi', $idEmpleado, $idConsultorio, $inicio, $fin, $motivo, $idUsuario);
            mysqli_stmt_execute($stmtIns);
            $nuevoId = (int) mysqli_insert_id($conexion);
            mysqli_stmt_close($stmtIns);

            registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'crear_bloqueo', 'bloqueo_horario', (string) $nuevoId, 'correcto', 'Bloqueo creado: ' . $motivo);
            cerrarBD($conexion);

            $aviso = $citasAfectadas > 0
                ? " Atención: existen {$citasAfectadas} cita(s) programada(s) en ese rango que deberán reagendarse."
                : '';

            responderJson(201, [
                'exito' => true,
                'mensaje' => 'Bloqueo de horario registrado correctamente.' . $aviso,
                'id_bloqueo' => $nuevoId,
                'citas_afectadas' => $citasAfectadas
            ]);
        }
    }

    // --- D) ELIMINAR BLOQUEO DE HORARIO ---
    if ($accion === 'eliminar_bloqueo') {
        $idBloqueo = enteroPositivo($entrada['id_bloqueo'] ?? null);
        if ($idBloqueo === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_BLOQUEO_REQUERIDO',
                'mensaje' => 'Indica el bloqueo a eliminar.'
            ]);
        }

        $stmtDel = mysqli_prepare($conexion, "DELETE FROM bloqueo_horario WHERE id_bloqueo = ? AND id_empleado = ?");
        mysqli_stmt_bind_param($stmtDel, 'ii', $idBloqueo, $idEmpleado);
        mysqli_stmt_execute($stmtDel);
        $borradas = mysqli_stmt_affected_rows($stmtDel);
        mysqli_stmt_close($stmtDel);

        if ($borradas < 1) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'BLOQUEO_NO_ENCONTRADO',
                'mensaje' => 'No se encontró el bloqueo especificado.'
            ]);
        }

        registrarAuditoria($conexion, $idUsuario, 'horarios_medico', 'eliminar_bloqueo', 'bloqueo_horario', (string) $idBloqueo, 'correcto', 'Bloqueo eliminado por el médico.');
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Bloqueo de horario eliminado correctamente.'
        ]);
    }

    cerrarBD($conexion);
    responderJson(422, [
        'exito' => false,
        'codigo' => 'ACCION_INVALIDA',
        'mensaje' => 'Acción no reconocida. Usa: guardar_horario, eliminar_horario, guardar_bloqueo o eliminar_bloqueo.'
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en priv_doc/gestionar_horarios.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al gestionar los horarios y bloqueos.'
    ]);
}
