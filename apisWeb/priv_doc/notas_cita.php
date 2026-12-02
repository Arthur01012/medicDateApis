<?php
declare(strict_types=1);

/**
 * API: Atención de citas del médico (POST)
 * Ruta: apisWeb/priv_doc/notas_cita.php
 * Acciones soportadas:
 *  - accion = 'guardar_notas' (por defecto)
 *  - accion = 'marcar_atendida' (o marcar_atendida=true) -> completada
 *  - accion = 'cancelar' -> cancelada (con fecha_cancelacion=NOW() y notificación al paciente)
 *  - accion = 'inasistencia' -> inasistencia (no asistió)
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'medico'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

function notificarPacienteDesdeMedico(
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

    $contexto = validarUsuarioPorRol($conexion, ['medico'], $entrada, 'atender_cita_medico');
    $idEmpleado = (int) $contexto['id_empleado'];
    $idUsuario = (int) $contexto['id_usuario'];

    $idCita = enteroPositivo($entrada['id_cita'] ?? null);
    if ($idCita === null) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'ID_CITA_REQUERIDO',
            'mensaje' => 'Debes indicar el identificador de la cita (id_cita).'
        ]);
    }

    $tieneNotasEnPayload = array_key_exists('notas_internas', $entrada) || array_key_exists('notas', $entrada);
    $notas = array_key_exists('notas_internas', $entrada)
        ? trim((string) $entrada['notas_internas'])
        : (array_key_exists('notas', $entrada) ? trim((string) $entrada['notas']) : '');

    $observacion = trim((string) ($entrada['observacion'] ?? ($entrada['motivo_cancelacion'] ?? '')));

    $accion = strtolower(trim((string) ($entrada['accion'] ?? '')));
    $marcarAtendida = filter_var(
        $entrada['marcar_atendida'] ?? ($entrada['atender'] ?? false),
        FILTER_VALIDATE_BOOLEAN
    );
    if ($accion === 'marcar_atendida') {
        $marcarAtendida = true;
    }
    if ($accion === '') {
        $accion = $marcarAtendida ? 'marcar_atendida' : 'guardar_notas';
    }

    if (!in_array($accion, ['guardar_notas', 'marcar_atendida', 'cancelar', 'inasistencia'], true)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'ACCION_INVALIDA',
            'mensaje' => 'Acción no válida. Usa: guardar_notas, marcar_atendida, cancelar o inasistencia.'
        ]);
    }

    mysqli_begin_transaction($conexion);

    // Bloquear fila de la cita para actualización atómica
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            id_cita,
            id_paciente,
            id_empleado,
            estado,
            inicio,
            DATE(inicio) AS fecha_cita,
            (DATE(inicio) <= CURDATE()) AS es_fecha_atendible,
            notas_internas
         FROM cita
         WHERE id_cita = ?
         FOR UPDATE"
    );
    mysqli_stmt_bind_param($stmt, 'i', $idCita);
    mysqli_stmt_execute($stmt);
    $resCita = mysqli_stmt_get_result($stmt);
    $cita = mysqli_fetch_assoc($resCita);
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

    if ((int) $cita['id_empleado'] !== $idEmpleado) {
        mysqli_rollback($conexion);
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'mi_agenda',
            'modificar_cita_ajena',
            'cita',
            (string) $idCita,
            'rechazado',
            'Intento de modificar cita asignada a otro médico.'
        );
        cerrarBD($conexion);
        responderJson(403, [
            'exito' => false,
            'codigo' => 'CITA_OTRO_MEDICO',
            'mensaje' => 'No puedes modificar una cita asignada a otro médico.'
        ]);
    }

    $estadoAnterior = (string) $cita['estado'];

    // Validar reglas por acción
    if ($accion === 'guardar_notas' || $accion === 'marcar_atendida') {
        if (in_array($estadoAnterior, ['cancelada', 'inasistencia'], true)) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CITA_CANCELADA',
                'mensaje' => 'No es posible editar notas ni atender una cita cancelada o con inasistencia.'
            ]);
        }

        if ($accion === 'marcar_atendida' && !$tieneNotasEnPayload) {
            $notas = trim((string) ($cita['notas_internas'] ?? ''));
        }

        $estadoNuevo = $estadoAnterior;
        $accionHistorial = 'actualizar_notas';
        $observacionHistorial = 'El médico actualizó las notas internas de la consulta.';

        if ($accion === 'marcar_atendida') {
            if (!in_array($estadoAnterior, ['pendiente', 'confirmada', 'en_progreso'], true)) {
                mysqli_rollback($conexion);
                cerrarBD($conexion);
                responderJson(409, [
                    'exito' => false,
                    'codigo' => 'ESTADO_NO_ATENDIBLE',
                    'mensaje' => 'Esta cita ya no se encuentra pendiente o programada.'
                ]);
            }

            if ((int) $cita['es_fecha_atendible'] !== 1) {
                mysqli_rollback($conexion);
                cerrarBD($conexion);
                responderJson(422, [
                    'exito' => false,
                    'codigo' => 'FECHA_FUTURA',
                    'mensaje' => 'Podrás marcar la cita como atendida a partir de la fecha programada (' . $cita['fecha_cita'] . ').'
                ]);
            }

            $estadoNuevo = 'completada';
            $accionHistorial = 'marcar_atendida';
            $observacionHistorial = $notas !== ''
                ? 'Cita marcada como atendida por el médico con notas clínicas.'
                : 'Cita marcada como atendida por el médico.';
        }

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE cita
             SET notas_internas = ?,
                 estado = ?,
                 id_usuario_cancelacion = NULL,
                 motivo_cancelacion = NULL,
                 fecha_cancelacion = NULL
             WHERE id_cita = ? AND id_empleado = ?"
        );
        $notasDb = $notas !== '' ? $notas : null;
        mysqli_stmt_bind_param($stmtUpd, 'ssii', $notasDb, $estadoNuevo, $idCita, $idEmpleado);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        $mensajeResp = $accion === 'marcar_atendida'
            ? 'Cita marcada como atendida y registrada en el historial.'
            : 'Notas de la consulta guardadas correctamente.';
    } elseif ($accion === 'cancelar') {
        if ($estadoAnterior === 'completada') {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CITA_COMPLETADA',
                'mensaje' => 'No puedes cancelar una cita que ya fue atendida.'
            ]);
        }

        $estadoNuevo = 'cancelada';
        $accionHistorial = 'cancelar_medico';
        $motivoCanc = $observacion !== '' ? $observacion : 'Cancelada por el médico tratante.';
        $observacionHistorial = $motivoCanc;
        $notas = trim((string) ($cita['notas_internas'] ?? ''));

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE cita
             SET estado = 'cancelada',
                 id_usuario_cancelacion = ?,
                 motivo_cancelacion = ?,
                 fecha_cancelacion = NOW()
             WHERE id_cita = ? AND id_empleado = ?"
        );
        mysqli_stmt_bind_param($stmtUpd, 'isii', $idUsuario, $motivoCanc, $idCita, $idEmpleado);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        notificarPacienteDesdeMedico(
            $conexion,
            (int) $cita['id_paciente'],
            $idCita,
            'cita_cancelada',
            'Cita cancelada',
            'Tu cita del ' . substr((string) $cita['inicio'], 0, 16) . ' fue cancelada. Motivo: ' . $motivoCanc
        );

        $mensajeResp = 'Cita marcada como cancelada correctamente.';
    } else {
        // accion === 'inasistencia'
        if ($estadoAnterior === 'completada') {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CITA_COMPLETADA',
                'mensaje' => 'No puedes marcar inasistencia en una cita ya atendida.'
            ]);
        }

        $estadoNuevo = 'inasistencia';
        $accionHistorial = 'marcar_inasistencia';
        $observacionHistorial = $observacion !== ''
            ? $observacion
            : 'El paciente no asistió a la cita programada.';
        $notas = $tieneNotasEnPayload ? $notas : trim((string) ($cita['notas_internas'] ?? ''));
        $notasDb = $notas !== '' ? $notas : null;

        // Respetar CHECK chk_cita_cancelacion (fecha_cancelacion debe ser NULL cuando estado <> 'cancelada')
        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE cita
             SET estado = 'inasistencia',
                 notas_internas = ?,
                 id_usuario_cancelacion = NULL,
                 motivo_cancelacion = NULL,
                 fecha_cancelacion = NULL
             WHERE id_cita = ? AND id_empleado = ?"
        );
        mysqli_stmt_bind_param($stmtUpd, 'sii', $notasDb, $idCita, $idEmpleado);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        $mensajeResp = 'Cita marcada como inasistencia (no asistió).';
    }

    // Insertar registro en historial_cita
    $stmtHist = mysqli_prepare(
        $conexion,
        "INSERT INTO historial_cita (id_cita, id_usuario, estado_anterior, estado_nuevo, accion, observacion)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmtHist, 'iissss', $idCita, $idUsuario, $estadoAnterior, $estadoNuevo, $accionHistorial, $observacionHistorial);
    mysqli_stmt_execute($stmtHist);
    $idHistorial = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtHist);

    mysqli_commit($conexion);

    registrarAuditoria(
        $conexion,
        $idUsuario,
        'mi_agenda',
        $accionHistorial,
        'cita',
        (string) $idCita,
        'correcto',
        $observacionHistorial
    );

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'mensaje' => $mensajeResp,
        'cita' => [
            'id_cita' => $idCita,
            'estado_anterior' => $estadoAnterior,
            'estado' => $estadoNuevo,
            'estado_etiqueta' => etiquetaEstadoCita($estadoNuevo),
            'notas_internas' => $notas,
            'id_historial' => $idHistorial
        ]
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        try {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
        } catch (Throwable $ignored) {
        }
    }
    error_log('Error en notas_cita.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al guardar los cambios de la cita.'
    ]);
}
