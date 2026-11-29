<?php
declare(strict_types=1);

/**
 * API: Guardar notas internas y marcar cita como atendida (Médico)
 * Ruta: apisWeb/priv_doc/notas_cita.php
 * Método: POST
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'medico'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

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

    $marcarAtendida = filter_var(
        $entrada['marcar_atendida'] ?? ($entrada['atender'] ?? false),
        FILTER_VALIDATE_BOOLEAN
    );
    if (isset($entrada['accion']) && $entrada['accion'] === 'marcar_atendida') {
        $marcarAtendida = true;
    }

    mysqli_begin_transaction($conexion);

    // Bloquear fila de la cita para actualización atómica
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            id_cita,
            id_empleado,
            estado,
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

    if (in_array($estadoAnterior, ['cancelada', 'inasistencia'], true)) {
        mysqli_rollback($conexion);
        cerrarBD($conexion);
        responderJson(409, [
            'exito' => false,
            'codigo' => 'CITA_CANCELADA',
            'mensaje' => 'No es posible editar notas ni atender una cita cancelada o con inasistencia.'
        ]);
    }

    // Si se marca como atendida sin enviar campo de notas en el payload, conservar las notas previas
    if ($marcarAtendida && !$tieneNotasEnPayload) {
        $notas = trim((string) ($cita['notas_internas'] ?? ''));
    }

    $estadoNuevo = $estadoAnterior;
    $accionHistorial = 'actualizar_notas';
    $observacionHistorial = 'El médico actualizó las notas internas de la consulta.';

    if ($marcarAtendida) {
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

    // 1. Actualizar cita
    $stmtUpd = mysqli_prepare(
        $conexion,
        "UPDATE cita
         SET notas_internas = ?, estado = ?
         WHERE id_cita = ? AND id_empleado = ?"
    );
    $notasDb = $notas !== '' ? $notas : null;
    mysqli_stmt_bind_param($stmtUpd, 'ssii', $notasDb, $estadoNuevo, $idCita, $idEmpleado);
    mysqli_stmt_execute($stmtUpd);
    mysqli_stmt_close($stmtUpd);

    // 2. Insertar registro en historial_cita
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

    // 3. Registrar en auditoría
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
        'mensaje' => $marcarAtendida
            ? 'Cita marcada como atendida y registrada en el historial.'
            : 'Notas de la consulta guardadas correctamente.',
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
