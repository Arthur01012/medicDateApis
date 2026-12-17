<?php
require_once __DIR__ . "/citas_api.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Allow: POST");
    citasApiResponder(405, [
        "exito" => false,
        "codigo" => "METODO_NO_PERMITIDO",
        "mensaje" => "Para reagendar una cita, envía una solicitud POST."
    ]);
}

$datos = citasApiLeerEntrada();
$idUsuario = citasApiId($datos["id_usuario"] ?? null);
$idCitaOriginal = citasApiId($datos["id_cita_original"] ?? $datos["idCitaOriginal"] ?? null);
$idEmpleado = citasApiId($datos["id_empleado"] ?? null);
$idTipoAtencion = citasApiId($datos["id_tipo_atencion"] ?? null);
$fechaHora = citasApiInicioValido($datos["inicio"] ?? null);
$consultorioIndicado = array_key_exists("id_consultorio", $datos);
$idConsultorioSolicitado = $consultorioIndicado && $datos["id_consultorio"] !== null
    ? citasApiId($datos["id_consultorio"])
    : null;

if (
    $idUsuario === null
    || $idCitaOriginal === null
    || $idTipoAtencion === null
    || $fechaHora === null
    || ($datos["id_empleado"] ?? null) !== null && $idEmpleado === null
    || ($consultorioIndicado && $datos["id_consultorio"] !== null && $idConsultorioSolicitado === null)
) {
    citasApiResponder(422, [
        "exito" => false,
        "codigo" => "PARAMETROS_INVALIDOS",
        "mensaje" => "Incluye id_usuario, id_cita_original, id_tipo_atencion e inicio válidos dentro de la cadena datos."
    ]);
}

$inicio = $fechaHora->format("Y-m-d H:i:s");
$fecha = $fechaHora->format("Y-m-d");
$hora = $fechaHora->format("H:i:s");

require_once __DIR__ . "/config/conexion.php";

try {
    $pdo->beginTransaction();

    // 1. Validar perfil de paciente activo
    $consultaPaciente = $pdo->prepare(
        "SELECT pa.id_paciente
         FROM usuario u
         INNER JOIN usuario_rol ur ON ur.id_usuario = u.id_usuario
         INNER JOIN rol r ON r.id_rol = ur.id_rol AND r.nombre = 'paciente'
         INNER JOIN paciente pa ON pa.id_persona = u.id_persona
         WHERE u.id_usuario = ? AND u.estado = 'activa' AND pa.estado = 'activo'
         LIMIT 1
         FOR UPDATE"
    );
    $consultaPaciente->execute([$idUsuario]);
    $paciente = $consultaPaciente->fetch();
    if (!$paciente) {
        $pdo->rollBack();
        citasApiResponder(403, [
            "exito" => false,
            "codigo" => "PACIENTE_NO_AUTORIZADO",
            "mensaje" => "No se encontró un perfil de paciente activo para esta cuenta."
        ]);
    }
    $idPaciente = (int) $paciente["id_paciente"];

    // 2. Validar que la cita original exista y pertenezca al paciente
    $stOriginal = $pdo->prepare(
        "SELECT id_cita, estado
         FROM cita
         WHERE id_cita = ? AND id_paciente = ?
         LIMIT 1
         FOR UPDATE"
    );
    $stOriginal->execute([$idCitaOriginal, $idPaciente]);
    $citaPrev = $stOriginal->fetch();
    if (!$citaPrev) {
        $pdo->rollBack();
        citasApiResponder(404, [
            "exito" => false,
            "codigo" => "CITA_NO_ENCONTRADA",
            "mensaje" => "La cita original a reagendar no fue encontrada."
        ]);
    }

    // 3. Validar doctor activo
    $consultaDoctor = $pdo->prepare(
        "SELECT d.id_empleado
         FROM doctor d
         INNER JOIN empleado em ON em.id_empleado = d.id_empleado
         WHERE d.id_empleado = ? AND em.estado = 'activo'
         LIMIT 1
         FOR UPDATE"
    );
    $consultaDoctor->execute([$idEmpleado]);
    if ($idEmpleado !== null && !$consultaDoctor->fetch()) {
        $pdo->rollBack();
        citasApiResponder(404, [
            "exito" => false,
            "codigo" => "MEDICO_NO_DISPONIBLE",
            "mensaje" => "El médico seleccionado ya no está disponible."
        ]);
    }

    // 4. Validar servicio
    $consultaServicio = $pdo->prepare(
        "SELECT ta.id_tipo_atencion, ta.nombre AS tipo_atencion,
                ta.duracion_minutos, ta.costo_base, ta.moneda,
                ta.id_especialidad,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS medico,
                e.nombre AS especialidad
         FROM tipo_atencion ta
         LEFT JOIN doctor d ON d.id_empleado = ?
         LEFT JOIN empleado em ON em.id_empleado = d.id_empleado
         LEFT JOIN persona p ON p.id_persona = em.id_persona
         LEFT JOIN especialidad e ON e.id_especialidad = ta.id_especialidad
         WHERE ta.id_tipo_atencion = ? AND ta.activo = 1
           AND (? IS NULL OR em.estado = 'activo')
         LIMIT 1"
    );
    $consultaServicio->execute([$idEmpleado, $idTipoAtencion, $idEmpleado]);
    $servicio = $consultaServicio->fetch();
    if (!$servicio) {
        $pdo->rollBack();
        citasApiResponder(404, [
            "exito" => false,
            "codigo" => "SERVICIO_NO_DISPONIBLE",
            "mensaje" => "El servicio de atención seleccionado no está disponible."
        ]);
    }

    // 5. Validar anticipación
    $hoy = $pdo->query("SELECT CURDATE()")->fetchColumn();
    if ($fecha <= $hoy) {
        $pdo->rollBack();
        citasApiResponder(422, [
            "exito" => false,
            "codigo" => "ANTICIPACION_MINIMA",
            "mensaje" => "Las citas deben reagendarse para una fecha posterior a hoy."
        ]);
    }

    // 6. Asignar horario y consultorio
    $diaSemana = (int) $fechaHora->format("N");
    $consultaHorarios = $pdo->prepare(
        "SELECT h.id_horario, h.id_consultorio, h.hora_inicio, h.hora_fin,
                h.intervalo_minutos, co.nombre AS consultorio
         FROM horario_atencion h
         LEFT JOIN consultorio co ON co.id_consultorio = h.id_consultorio
         WHERE h.id_empleado = ? AND h.dia_semana = ? AND h.activo = 1
           AND h.vigencia_desde <= ?
           AND (h.vigencia_hasta IS NULL OR h.vigencia_hasta >= ?)
           AND (h.id_consultorio IS NULL OR co.activo = 1)
         ORDER BY h.id_horario
         FOR UPDATE"
    );
    $consultaHorarios->execute([$idEmpleado, $diaSemana, $fecha, $fecha]);
    $horarios = $consultaHorarios->fetchAll();

    $minutoInicio = ((int) substr($hora, 0, 2) * 60) + (int) substr($hora, 3, 2);
    $duracion = 30;
    $horarioElegido = null;
    foreach ($horarios as $horario) {
        if ($consultorioIndicado) {
            $coincideConsultorio = $idConsultorioSolicitado === null
                ? $horario["id_consultorio"] === null
                : (int) $horario["id_consultorio"] === $idConsultorioSolicitado;
            if (!$coincideConsultorio) {
                continue;
            }
        }

        $horaInicioHorario = substr((string) $horario["hora_inicio"], 0, 5);
        $horaFinHorario = substr((string) $horario["hora_fin"], 0, 5);
        $minutoInicioHorario = ((int) substr($horaInicioHorario, 0, 2) * 60)
            + (int) substr($horaInicioHorario, 3, 2);
        $minutoFinHorario = ((int) substr($horaFinHorario, 0, 2) * 60)
            + (int) substr($horaFinHorario, 3, 2);

        if (
            $minutoInicio >= $minutoInicioHorario
            && $minutoInicio + $duracion <= $minutoFinHorario
            && ($minutoInicio - $minutoInicioHorario) % 30 === 0
        ) {
            $horarioElegido = $horario;
            break;
        }
    }

    if (!$horarioElegido && $idEmpleado !== null) {
        $pdo->rollBack();
        citasApiResponder(409, [
            "exito" => false,
            "codigo" => "HORARIO_NO_DISPONIBLE",
            "mensaje" => "La fecha o hora ya no coinciden con un horario de atención vigente."
        ]);
    }

    $idConsultorio = $horarioElegido === null || $horarioElegido["id_consultorio"] === null
        ? $idConsultorioSolicitado
        : (int) $horarioElegido["id_consultorio"];

    $fin = $fechaHora->modify("+" . $duracion . " minutes")->format("Y-m-d H:i:s");

    // 7. Comprobar traslapes (omitiendo la cita original que será cancelada)
    $conflicto = citasApiBuscarConflicto(
        $pdo,
        $idEmpleado,
        $idPaciente,
        $idConsultorio,
        $inicio,
        $fin,
        $idCitaOriginal
    );
    if ($conflicto !== null) {
        $pdo->rollBack();
        citasApiResponder(409, [
            "exito" => false,
            "codigo" => $conflicto["codigo"],
            "mensaje" => $conflicto["mensaje"]
        ]);
    }

    // 8. Cancelar la cita original
    $stCanc = $pdo->prepare(
        "UPDATE cita
        SET estado = 'cancelada', fecha_cancelacion = NOW()
        WHERE id_cita = ? AND id_paciente = ?"
    );
    $stCanc->execute([$idCitaOriginal, $idPaciente]);
    
    // 9. Registrar la nueva cita
    $insertarCita = $pdo->prepare(
        "INSERT INTO cita (
            id_paciente, id_empleado, id_consultorio, id_tipo_atencion,
            inicio, fin, estado, costo, moneda, id_usuario_registro
         ) VALUES (?, ?, ?, ?, ?, ?, 'confirmada', ?, ?, ?)"
    );
    $insertarCita->execute([
        $idPaciente,
        $idEmpleado,
        $idConsultorio,
        $idTipoAtencion,
        $inicio,
        $fin,
        $servicio["costo_base"],
        $servicio["moneda"],
        $idUsuario
    ]);
    $idCitaNueva = (int) $pdo->lastInsertId();

    // 10. Historial, Notificación y Auditoría
    $historial = $pdo->prepare(
        "INSERT INTO historial_cita (id_cita, id_usuario, estado_nuevo, accion, observacion)
         VALUES (?, ?, 'confirmada', 'reagendacion', 'Cita reagendada exitosamente desde la aplicación.')"
    );
    $historial->execute([$idCitaNueva, $idUsuario]);

    $consultorioNombre = $horarioElegido["consultorio"] ?? null;
    $lugar = $consultorioNombre === null ? "" : " en " . $consultorioNombre;
    $mensajeNotif = "Tu cita de " . $servicio["tipo_atencion"]
        . ($servicio["medico"] ? " con " . $servicio["medico"] : "")
        . " fue reagendada exitosamente para " . $fecha . " a las " . substr($hora, 0, 5) . $lugar . ".";

    $notificacion = $pdo->prepare(
        "INSERT INTO notificacion (
            id_usuario, id_cita, tipo, canal, estado_envio, titulo, mensaje
         ) VALUES (?, ?, 'cita_reagendada', 'interno', 'pendiente', 'Cita reagendada', ?)"
    );
    $notificacion->execute([$idUsuario, $idCitaNueva, $mensajeNotif]);

    $auditoria = $pdo->prepare(
        "INSERT INTO auditoria (
            id_usuario, modulo, accion, entidad, id_registro, resultado, observacion
         ) VALUES (?, 'citas', 'reagendar', 'cita', ?, 'correcto', 'Cita reagendada exitosamente desde la aplicación.')"
    );
    $auditoria->execute([$idUsuario, (string) $idCitaNueva]);

    $pdo->commit();

    citasApiResponder(200, [
        "exito" => true,
        "codigo" => "CITA_REAGENDADA",
        "mensaje" => "Tu cita fue reagendada exitosamente para la nueva fecha y hora.",
        "cita" => [
            "id_cita" => $idCitaNueva,
            "estado" => "confirmada",
            "fecha" => $fecha,
            "hora" => substr($hora, 0, 5),
            "duracion_minutos" => $duracion,
            "medico" => $servicio["medico"],
            "tipo_atencion" => $servicio["tipo_atencion"],
            "especialidad" => $servicio["especialidad"],
            "id_consultorio" => $idConsultorio,
            "consultorio" => $consultorioNombre
        ]
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error al reagendar cita (PDO): " . $e->getMessage());
    citasApiResponder(500, [
        "exito" => false,
        "codigo" => "ERROR_REAGENDAMIENTO",
        "mensaje" => "No se pudo reagendar la cita por un problema del servidor. Inténtalo de nuevo."
    ]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error al reagendar cita: " . $e->getMessage());
    citasApiResponder(500, [
        "exito" => false,
        "codigo" => "ERROR_REAGENDAMIENTO",
        "mensaje" => "No se pudo reagendar la cita por un problema del servidor. Inténtalo de nuevo."
    ]);
}
