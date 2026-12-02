<?php
declare(strict_types=1);

/**
 * API: Gestión de citas por Asistente / Administrador (SOLO ESCRITURA - POST)
 * Ruta: apisWeb/apis_asist/gestionar_cita.php
 * Acciones:
 *  - accion = 'cambiar_estado' (pendiente, confirmada, en_progreso, completada, cancelada, inasistencia)
 *  - accion = 'reagendar' (valida disponibilidad transaccionalmente, marca reagendada=1, guarda inicio_anterior)
 *  - accion = 'crear' (registra cita desde espacio libre en web con validación transaccional)
 * Conexión: Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

function verificarConflictoHorarioCita(
    mysqli $conexion,
    int $idEmpleado,
    ?int $idConsultorio,
    string $inicio,
    string $fin,
    ?int $excluirIdCita = null
): ?string {
    // 1. Verificar conflicto con bloqueos de horario
    $sqlBloq = "SELECT motivo FROM bloqueo_horario
                WHERE inicio < ? AND fin > ?
                  AND (id_empleado = ? OR (? IS NOT NULL AND id_consultorio = ?))
                LIMIT 1";
    $stmtB = mysqli_prepare($conexion, $sqlBloq);
    mysqli_stmt_bind_param($stmtB, 'ssiii', $fin, $inicio, $idEmpleado, $idConsultorio, $idConsultorio);
    mysqli_stmt_execute($stmtB);
    $bloq = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtB));
    mysqli_stmt_close($stmtB);
    if ($bloq) {
        return 'El horario seleccionado coincide con un bloqueo: ' . ($bloq['motivo'] ?: 'Horario bloqueado') . '.';
    }

    // 2. Verificar conflicto con otra cita activa del mismo médico o consultorio
    $sqlCita = "SELECT id_cita FROM cita
                WHERE inicio < ? AND fin > ?
                  AND estado IN ('pendiente', 'confirmada', 'en_progreso')
                  AND (id_empleado = ? OR (? IS NOT NULL AND id_consultorio = ?))"
                . ($excluirIdCita !== null ? ' AND id_cita <> ?' : '')
                . " LIMIT 1 FOR UPDATE";
    $stmtC = mysqli_prepare($conexion, $sqlCita);
    if ($excluirIdCita !== null) {
        mysqli_stmt_bind_param($stmtC, 'ssiiii', $fin, $inicio, $idEmpleado, $idConsultorio, $idConsultorio, $excluirIdCita);
    } else {
        mysqli_stmt_bind_param($stmtC, 'ssiii', $fin, $inicio, $idEmpleado, $idConsultorio, $idConsultorio);
    }
    mysqli_stmt_execute($stmtC);
    $otra = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtC));
    mysqli_stmt_close($stmtC);
    if ($otra) {
        return 'El horario seleccionado ya está ocupado por otra cita para ese médico o consultorio.';
    }

    return null;
}

function crearNotificacionCitaPaciente(
    mysqli $conexion,
    int $idPaciente,
    int $idCita,
    string $tipo,
    string $titulo,
    string $mensaje
): void {
    $stmtU = mysqli_prepare(
        $conexion,
        "SELECT u.id_usuario
         FROM paciente pa
         INNER JOIN usuario u ON u.id_persona = pa.id_persona
         WHERE pa.id_paciente = ?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtU, 'i', $idPaciente);
    mysqli_stmt_execute($stmtU);
    $u = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtU));
    mysqli_stmt_close($stmtU);

    if (!$u) {
        return;
    }

    $idUsuarioPac = (int) $u['id_usuario'];
    $stmtN = mysqli_prepare(
        $conexion,
        "INSERT INTO notificacion (id_usuario, id_cita, tipo, canal, estado_envio, titulo, mensaje)
         VALUES (?, ?, ?, 'interno', 'pendiente', ?, ?)"
    );
    mysqli_stmt_bind_param($stmtN, 'iisss', $idUsuarioPac, $idCita, $tipo, $titulo, $mensaje);
    @mysqli_stmt_execute($stmtN);
    mysqli_stmt_close($stmtN);
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador'], $entrada, 'reagendar_cita_asistente');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? '')));

    // =========================================================================
    // 1. CAMBIAR ESTADO DE CITA
    // =========================================================================
    if ($accion === 'cambiar_estado') {
        $idCita = enteroPositivo($entrada['id_cita'] ?? null);
        $estadoNuevo = strtolower(trim((string) ($entrada['estado'] ?? '')));
        $observacion = trim((string) ($entrada['observacion'] ?? ($entrada['motivo_cancelacion'] ?? '')));

        $estadosPermitidos = ['pendiente', 'confirmada', 'en_progreso', 'completada', 'cancelada', 'inasistencia'];
        if ($idCita === null || !in_array($estadoNuevo, $estadosPermitidos, true)) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'DATOS_INVALIDOS',
                'mensaje' => 'Indica una cita válida y un estado permitido.'
            ]);
        }

        mysqli_begin_transaction($conexion);

        $stmt = mysqli_prepare(
            $conexion,
            "SELECT id_cita, id_paciente, id_empleado, id_consultorio, inicio, fin, estado
             FROM cita WHERE id_cita = ? FOR UPDATE"
        );
        mysqli_stmt_bind_param($stmt, 'i', $idCita);
        mysqli_stmt_execute($stmt);
        $cita = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$cita) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'CITA_NO_ENCONTRADA',
                'mensaje' => 'La cita especificada no existe.'
            ]);
        }

        $estadoAnterior = (string) $cita['estado'];

        // Si pasa de cancelada/inasistencia a un estado activo, verificar conflicto
        if (in_array($estadoAnterior, ['cancelada', 'inasistencia'], true)
            && in_array($estadoNuevo, ['pendiente', 'confirmada', 'en_progreso'], true)) {
            $conflicto = verificarConflictoHorarioCita(
                $conexion,
                (int) $cita['id_empleado'],
                $cita['id_consultorio'] !== null ? (int) $cita['id_consultorio'] : null,
                (string) $cita['inicio'],
                (string) $cita['fin'],
                $idCita
            );
            if ($conflicto !== null) {
                mysqli_rollback($conexion);
                cerrarBD($conexion);
                responderJson(409, [
                    'exito' => false,
                    'codigo' => 'CONFLICTO_HORARIO',
                    'mensaje' => $conflicto
                ]);
            }
        }

        // Respetar CHECK chk_cita_cancelacion estrictamente
        if ($estadoNuevo === 'cancelada') {
            $motivoCanc = $observacion !== '' ? $observacion : 'Cancelada desde panel de recepción.';
            $stmtUpd = mysqli_prepare(
                $conexion,
                "UPDATE cita
                 SET estado = 'cancelada',
                     id_usuario_cancelacion = ?,
                     motivo_cancelacion = ?,
                     fecha_cancelacion = NOW()
                 WHERE id_cita = ?"
            );
            mysqli_stmt_bind_param($stmtUpd, 'isi', $idUsuario, $motivoCanc, $idCita);
        } else {
            $stmtUpd = mysqli_prepare(
                $conexion,
                "UPDATE cita
                 SET estado = ?,
                     id_usuario_cancelacion = NULL,
                     motivo_cancelacion = NULL,
                     fecha_cancelacion = NULL
                 WHERE id_cita = ?"
            );
            mysqli_stmt_bind_param($stmtUpd, 'si', $estadoNuevo, $idCita);
        }
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        $textoObs = $observacion !== ''
            ? $observacion
            : 'Estado actualizado por recepción de ' . $estadoAnterior . ' a ' . $estadoNuevo . '.';
        $stmtHist = mysqli_prepare(
            $conexion,
            "INSERT INTO historial_cita (id_cita, id_usuario, estado_anterior, estado_nuevo, accion, observacion)
             VALUES (?, ?, ?, ?, 'cambio_estado', ?)"
        );
        mysqli_stmt_bind_param($stmtHist, 'iisss', $idCita, $idUsuario, $estadoAnterior, $estadoNuevo, $textoObs);
        mysqli_stmt_execute($stmtHist);
        mysqli_stmt_close($stmtHist);

        if ($estadoNuevo === 'cancelada') {
            crearNotificacionCitaPaciente(
                $conexion,
                (int) $cita['id_paciente'],
                $idCita,
                'cita_cancelada',
                'Cita cancelada',
                'Tu cita del ' . substr((string) $cita['inicio'], 0, 16) . ' fue marcada como cancelada. ' . ($observacion !== '' ? 'Motivo: ' . $observacion : '')
            );
        } elseif ($estadoNuevo === 'confirmada' && $estadoAnterior !== 'confirmada') {
            crearNotificacionCitaPaciente(
                $conexion,
                (int) $cita['id_paciente'],
                $idCita,
                'cita_confirmada',
                'Cita confirmada',
                'Tu cita médica del ' . substr((string) $cita['inicio'], 0, 16) . ' fue confirmada por recepción.'
            );
        }

        mysqli_commit($conexion);

        registrarAuditoria($conexion, $idUsuario, 'agenda_general', 'cambiar_estado_cita', 'cita', (string) $idCita, 'correcto', $textoObs);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Estado de la cita actualizado a ' . etiquetaEstadoCita($estadoNuevo) . '.',
            'id_cita' => $idCita,
            'estado' => $estadoNuevo,
            'estado_etiqueta' => etiquetaEstadoCita($estadoNuevo)
        ]);
    }

    // =========================================================================
    // 2. REAGENDAR CITA
    // =========================================================================
    if ($accion === 'reagendar') {
        $idCita = enteroPositivo($entrada['id_cita'] ?? null);
        $nuevaFecha = trim((string) ($entrada['fecha'] ?? ''));
        $nuevaHora = trim((string) ($entrada['hora'] ?? ''));
        $nuevoIdMedico = enteroPositivo($entrada['id_medico'] ?? ($entrada['id_empleado'] ?? null));
        $nuevoIdConsultorio = enteroPositivo($entrada['id_consultorio'] ?? null);
        $motivoReag = trim((string) ($entrada['motivo_reagendamiento'] ?? ($entrada['motivo'] ?? '')));

        if ($idCita === null || !esFechaValida($nuevaFecha) || preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $nuevaHora) !== 1) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'DATOS_REAGENDAMIENTO_INVALIDOS',
                'mensaje' => 'Indica la cita, la nueva fecha (YYYY-MM-DD) y la nueva hora (HH:MM).'
            ]);
        }

        $horaLimpia = substr($nuevaHora, 0, 5) . ':00';

        mysqli_begin_transaction($conexion);

        $stmt = mysqli_prepare(
            $conexion,
            "SELECT c.id_cita, c.id_paciente, c.id_empleado, c.id_consultorio, c.id_tipo_atencion,
                    c.inicio, c.fin, c.estado, ta.duracion_minutos
             FROM cita c
             INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
             WHERE c.id_cita = ?
             FOR UPDATE"
        );
        mysqli_stmt_bind_param($stmt, 'i', $idCita);
        mysqli_stmt_execute($stmt);
        $cita = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$cita) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'CITA_NO_ENCONTRADA',
                'mensaje' => 'La cita solicitada no existe.'
            ]);
        }

        if ((string) $cita['estado'] === 'completada') {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CITA_COMPLETADA',
                'mensaje' => 'No es posible reagendar una cita que ya fue atendida.'
            ]);
        }

        $idMedicoFinal = $nuevoIdMedico ?? (int) $cita['id_empleado'];
        $duracion = max(15, (int) ($cita['duracion_minutos'] ?? 30));
        $inicioObj = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $nuevaFecha . ' ' . $horaLimpia);
        if (!$inicioObj) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'HORA_INVALIDA',
                'mensaje' => 'La hora seleccionada no es válida.'
            ]);
        }
        $finObj = $inicioObj->modify('+' . $duracion . ' minutes');
        $inicioNuevo = $inicioObj->format('Y-m-d H:i:s');
        $finNuevo = $finObj->format('Y-m-d H:i:s');

        // Resolver consultorio desde horario_atencion del médico para ese día/hora si no se envió
        $diaSemana = (int) $inicioObj->format('N');
        $stmtHor = mysqli_prepare(
            $conexion,
            "SELECT id_consultorio
             FROM horario_atencion
             WHERE id_empleado = ? AND dia_semana = ? AND activo = 1
               AND vigencia_desde <= ? AND (vigencia_hasta IS NULL OR vigencia_hasta >= ?)
               AND hora_inicio <= ? AND hora_fin >= ?
             ORDER BY id_consultorio ASC
             LIMIT 1"
        );
        $horaFinStr = $finObj->format('H:i:s');
        mysqli_stmt_bind_param($stmtHor, 'iissss', $idMedicoFinal, $diaSemana, $nuevaFecha, $nuevaFecha, $horaLimpia, $horaFinStr);
        mysqli_stmt_execute($stmtHor);
        $horRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtHor));
        mysqli_stmt_close($stmtHor);

        if (!$horRow) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'FUERA_DE_HORARIO',
                'mensaje' => 'El horario elegido está fuera de la jornada de atención configurada para ese médico.'
            ]);
        }

        $idConsFinal = $nuevoIdConsultorio
            ?? ($horRow['id_consultorio'] !== null ? (int) $horRow['id_consultorio'] : ($cita['id_consultorio'] !== null ? (int) $cita['id_consultorio'] : null));

        $conflicto = verificarConflictoHorarioCita($conexion, $idMedicoFinal, $idConsFinal, $inicioNuevo, $finNuevo, $idCita);
        if ($conflicto !== null) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CONFLICTO_HORARIO',
                'mensaje' => $conflicto
            ]);
        }

        $estadoAnterior = (string) $cita['estado'];
        $inicioAnterior = (string) $cita['inicio'];
        $motivoDb = $motivoReag !== '' ? $motivoReag : 'Reagendada desde agenda general por recepción.';

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE cita
             SET id_empleado = ?,
                 id_consultorio = ?,
                 inicio = ?,
                 fin = ?,
                 estado = 'confirmada',
                 reagendada = 1,
                 veces_reagendada = veces_reagendada + 1,
                 inicio_anterior = ?,
                 motivo_reagendamiento = ?,
                 id_usuario_reagendamiento = ?,
                 id_usuario_cancelacion = NULL,
                 motivo_cancelacion = NULL,
                 fecha_cancelacion = NULL
             WHERE id_cita = ?"
        );
        mysqli_stmt_bind_param(
            $stmtUpd,
            'iissssii',
            $idMedicoFinal,
            $idConsFinal,
            $inicioNuevo,
            $finNuevo,
            $inicioAnterior,
            $motivoDb,
            $idUsuario,
            $idCita
        );
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        $obsHist = 'Cita reagendada de ' . substr($inicioAnterior, 0, 16) . ' a ' . substr($inicioNuevo, 0, 16) . '. ' . $motivoDb;
        $stmtHist = mysqli_prepare(
            $conexion,
            "INSERT INTO historial_cita (id_cita, id_usuario, estado_anterior, estado_nuevo, accion, observacion)
             VALUES (?, ?, ?, 'confirmada', 'reagendamiento', ?)"
        );
        mysqli_stmt_bind_param($stmtHist, 'iiss', $idCita, $idUsuario, $estadoAnterior, $obsHist);
        mysqli_stmt_execute($stmtHist);
        mysqli_stmt_close($stmtHist);

        crearNotificacionCitaPaciente(
            $conexion,
            (int) $cita['id_paciente'],
            $idCita,
            'cita_reagendada',
            'Cita reagendada',
            'Tu cita fue reagendada para el ' . $nuevaFecha . ' a las ' . substr($horaLimpia, 0, 5) . '. (Horario anterior: ' . substr($inicioAnterior, 0, 16) . ').'
        );

        mysqli_commit($conexion);

        registrarAuditoria($conexion, $idUsuario, 'agenda_general', 'reagendar_cita', 'cita', (string) $idCita, 'correcto', $obsHist);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Cita reagendada correctamente.',
            'id_cita' => $idCita,
            'inicio' => $inicioNuevo,
            'inicio_anterior' => $inicioAnterior,
            'reagendada' => true
        ]);
    }

    // =========================================================================
    // 3. CREAR NUEVA CITA DESDE ESPACIO LIBRE (ASISTENTE)
    // =========================================================================
    if ($accion === 'crear') {
        $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);
        $idMedico = enteroPositivo($entrada['id_medico'] ?? ($entrada['id_empleado'] ?? null));
        $idTipoAtencion = enteroPositivo($entrada['id_tipo_atencion'] ?? null);
        $fecha = trim((string) ($entrada['fecha'] ?? ''));
        $hora = trim((string) ($entrada['hora'] ?? ''));
        $motivo = trim((string) ($entrada['motivo'] ?? ''));
        $idConsultorio = enteroPositivo($entrada['id_consultorio'] ?? null);

        if ($idPaciente === null || $idMedico === null || $idTipoAtencion === null || !esFechaValida($fecha) || preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hora) !== 1) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'CAMPOS_REQUERIDOS',
                'mensaje' => 'Completa paciente, médico, tipo de atención, fecha y hora.'
            ]);
        }

        $horaLimpia = substr($hora, 0, 5) . ':00';

        mysqli_begin_transaction($conexion);

        $stmtTa = mysqli_prepare($conexion, "SELECT duracion_minutos, costo_base, nombre FROM tipo_atencion WHERE id_tipo_atencion = ? AND activo = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmtTa, 'i', $idTipoAtencion);
        mysqli_stmt_execute($stmtTa);
        $ta = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtTa));
        mysqli_stmt_close($stmtTa);

        if (!$ta) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'TIPO_ATENCION_NO_ENCONTRADO',
                'mensaje' => 'El tipo de atención seleccionado no existe.'
            ]);
        }

        $duracion = max(15, (int) $ta['duracion_minutos']);
        $inicioObj = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fecha . ' ' . $horaLimpia);
        $finObj = $inicioObj->modify('+' . $duracion . ' minutes');
        $inicioStr = $inicioObj->format('Y-m-d H:i:s');
        $finStr = $finObj->format('Y-m-d H:i:s');
        $diaSemana = (int) $inicioObj->format('N');

        $stmtHor = mysqli_prepare(
            $conexion,
            "SELECT id_consultorio FROM horario_atencion
             WHERE id_empleado = ? AND dia_semana = ? AND activo = 1
               AND vigencia_desde <= ? AND (vigencia_hasta IS NULL OR vigencia_hasta >= ?)
               AND hora_inicio <= ? AND hora_fin >= ?
             LIMIT 1"
        );
        $horaFinStr = $finObj->format('H:i:s');
        mysqli_stmt_bind_param($stmtHor, 'iissss', $idMedico, $diaSemana, $fecha, $fecha, $horaLimpia, $horaFinStr);
        mysqli_stmt_execute($stmtHor);
        $horRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtHor));
        mysqli_stmt_close($stmtHor);

        if (!$horRow) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'FUERA_DE_HORARIO',
                'mensaje' => 'La hora seleccionada está fuera del horario de atención del médico.'
            ]);
        }

        $idConsFinal = $idConsultorio ?? ($horRow['id_consultorio'] !== null ? (int) $horRow['id_consultorio'] : null);
        $conflicto = verificarConflictoHorarioCita($conexion, $idMedico, $idConsFinal, $inicioStr, $finStr, null);
        if ($conflicto !== null) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CONFLICTO_HORARIO',
                'mensaje' => $conflicto
            ]);
        }

        $motivoDb = $motivo !== '' ? $motivo : (string) $ta['nombre'];
        $costoDb = $ta['costo_base'] !== null ? (float) $ta['costo_base'] : null;

        $stmtIns = mysqli_prepare(
            $conexion,
            "INSERT INTO cita
                (id_paciente, id_empleado, id_consultorio, id_tipo_atencion, inicio, fin, estado, canal_registro, motivo, costo, moneda, id_usuario_registro)
             VALUES (?, ?, ?, ?, ?, ?, 'confirmada', 'web', ?, ?, 'MXN', ?)"
        );
        mysqli_stmt_bind_param($stmtIns, 'iiiisssdi', $idPaciente, $idMedico, $idConsFinal, $idTipoAtencion, $inicioStr, $finStr, $motivoDb, $costoDb, $idUsuario);
        mysqli_stmt_execute($stmtIns);
        $nuevaIdCita = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmtIns);

        $stmtHist = mysqli_prepare(
            $conexion,
            "INSERT INTO historial_cita (id_cita, id_usuario, estado_anterior, estado_nuevo, accion, observacion)
             VALUES (?, ?, NULL, 'confirmada', 'creacion', 'Cita registrada desde panel web de recepción.')"
        );
        mysqli_stmt_bind_param($stmtHist, 'ii', $nuevaIdCita, $idUsuario);
        mysqli_stmt_execute($stmtHist);
        mysqli_stmt_close($stmtHist);

        crearNotificacionCitaPaciente(
            $conexion,
            $idPaciente,
            $nuevaIdCita,
            'cita_confirmada',
            'Cita médica registrada',
            'Se registró tu cita para el ' . $fecha . ' a las ' . substr($horaLimpia, 0, 5) . ' en el Centro Médico Sagrado Corazón.'
        );

        mysqli_commit($conexion);

        registrarAuditoria($conexion, $idUsuario, 'agenda_general', 'crear_cita_web', 'cita', (string) $nuevaIdCita, 'correcto', 'Cita agendada desde recepción web.');
        cerrarBD($conexion);

        responderJson(201, [
            'exito' => true,
            'mensaje' => 'Cita registrada correctamente.',
            'id_cita' => $nuevaIdCita
        ]);
    }

    cerrarBD($conexion);
    responderJson(422, [
        'exito' => false,
        'codigo' => 'ACCION_INVALIDA',
        'mensaje' => 'Acción no reconocida. Usa: cambiar_estado, reagendar o crear.'
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en apis_asist/gestionar_cita.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al gestionar la cita.'
    ]);
}
