<?php
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

function citasApiResponder($codigoHttp, $respuesta)
{
    header("Content-Type: application/json; charset=UTF-8");
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Cache-Control: post-check=0, pre-check=0", false);
    header("Pragma: no-cache");
    http_response_code($codigoHttp);
    echo json_encode($respuesta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function citasApiLeerEntrada()
{
    $contenido = file_get_contents("php://input");
    if ($contenido === false || trim($contenido) === "") {
        return $_POST;
    }

    $datos = json_decode($contenido, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($datos)) {
        if (isset($datos["datos"]) && is_string($datos["datos"])) {
            $parametros = json_decode($datos["datos"], true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($parametros)) {
                citasApiResponder(400, [
                    "exito" => false,
                    "codigo" => "DATOS_INVALIDOS",
                    "mensaje" => "El parámetro datos debe contener una cadena JSON válida."
                ]);
            }
            return $parametros;
        }
        return $datos;
    }

    if (!empty($_POST)) {
        return $_POST;
    }

    citasApiResponder(400, [
        "exito" => false,
        "codigo" => "JSON_INVALIDO",
        "mensaje" => "No se pudo leer la solicitud. Verifica los datos e inténtalo de nuevo."
    ]);
}

function citasApiLeerDatosQuery()
{
    $cadena = $_GET["datos"] ?? null;
    if (!is_string($cadena) || trim($cadena) === "") {
        citasApiResponder(400, [
            "exito" => false,
            "codigo" => "DATOS_REQUERIDOS",
            "mensaje" => "Envía los parámetros dentro de la cadena datos."
        ]);
    }

    $datos = json_decode($cadena, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($datos)) {
        citasApiResponder(400, [
            "exito" => false,
            "codigo" => "DATOS_INVALIDOS",
            "mensaje" => "El parámetro datos debe contener una cadena JSON válida."
        ]);
    }

    return $datos;
}

function citasApiId($valor)
{
    $id = filter_var($valor, FILTER_VALIDATE_INT, [
        "options" => ["min_range" => 1]
    ]);

    return $id === false ? null : (int) $id;
}

function citasApiFechaValida($fecha)
{
    if (!is_string($fecha) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        return false;
    }

    $partes = explode("-", $fecha);
    return checkdate((int) $partes[1], (int) $partes[2], (int) $partes[0]);
}

function citasApiInicioValido($valor)
{
    if (!is_string($valor)) {
        return null;
    }

    $valor = str_replace("T", " ", trim($valor));
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $valor)) {
        $valor .= ":00";
    }

    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/', $valor)) {
        return null;
    }

    $fechaHora = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);
    $errores = DateTimeImmutable::getLastErrors();
    if ($fechaHora === false || ($errores !== false && ($errores["warning_count"] > 0 || $errores["error_count"] > 0))) {
        return null;
    }

    return $fechaHora;
}

function citasApiBuscarConflicto(PDO $pdo, $idEmpleado, $idPaciente, $idConsultorio, $inicio, $fin, $idCitaIgnorar = null)
{
    $whereIgnorar = $idCitaIgnorar !== null ? " AND c.id_cita != " . intval($idCitaIgnorar) : "";

    $stCitas = $pdo->prepare(
        "SELECT c.id_empleado, c.id_paciente, c.id_consultorio
         FROM cita c
         WHERE c.estado IN ('pendiente', 'confirmada', 'en_progreso')
           AND c.inicio < ? AND c.fin > ?" . $whereIgnorar
    );
    $stCitas->execute([$fin, $inicio]);
    $citas = $stCitas->fetchAll(PDO::FETCH_ASSOC);

    foreach ($citas as $c) {
        if ($idEmpleado !== null && (int)$c["id_empleado"] === (int)$idEmpleado) {
            return [
                "codigo" => "MEDICO_OCUPADO",
                "mensaje" => "Ese horario ya no está disponible. El médico tiene otra cita reservada en ese horario."
            ];
        }
        if ($idPaciente !== null && (int)$c["id_paciente"] === (int)$idPaciente) {
            return [
                "codigo" => "PACIENTE_OCUPADO",
                "mensaje" => "Ya tienes otra cita registrada en ese mismo horario."
            ];
        }
        if ($idConsultorio !== null && $c["id_consultorio"] !== null && (int)$c["id_consultorio"] === (int)$idConsultorio) {
            return [
                "codigo" => "CONSULTORIO_OCUPADO",
                "mensaje" => "El consultorio asignado ya está ocupado en ese horario."
            ];
        }
    }

    $stBloq = $pdo->prepare(
        "SELECT id_empleado, id_consultorio, motivo
         FROM bloqueo_horario
         WHERE inicio < ? AND fin > ?"
    );
    $stBloq->execute([$fin, $inicio]);
    $bloqueos = $stBloq->fetchAll(PDO::FETCH_ASSOC);

    foreach ($bloqueos as $b) {
        $esMismoEmp = ($idEmpleado !== null && (int)$b["id_empleado"] === (int)$idEmpleado);
        $esMismoCons = ($idConsultorio !== null && $b["id_consultorio"] !== null && (int)$b["id_consultorio"] === (int)$idConsultorio);

        if ($esMismoEmp || $esMismoCons) {
            $motivo = !empty($b["motivo"]) ? " (" . trim((string)$b["motivo"]) . ")" : "";
            return [
                "codigo" => "AGENDA_BLOQUEADA",
                "mensaje" => "Ese horario ya no está disponible. El médico o consultorio tiene un bloqueo programado" . $motivo . "."
            ];
        }
    }

    return null;
}
