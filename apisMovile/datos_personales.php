<?php
// datos_personales.php
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/config/conexion.php";

$idUsuario = isset($_GET['idUsuario']) ? intval($_GET['idUsuario']) : 0;

if ($idUsuario <= 0) {
    http_response_code(400);
    echo json_encode([
        "exito" => false,
        "mensaje" => "Debe enviar el id del usuario"
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT p.nombres, p.apellido_paterno, p.apellido_materno,
                                p.fecha_nacimiento,
                                p.telefono_principal AS telefono,
                                p.telefono_secundario AS telefonoSecundario,
                                u.correo_acceso AS correo, u.estado,
                                pa.alergias, pa.notas_medicas AS notasMedicas
                            FROM usuario u
                            INNER JOIN persona p ON p.id_persona = u.id_persona
                            INNER JOIN paciente pa ON pa.id_persona = u.id_persona
                            WHERE u.id_usuario = ? LIMIT 1");
    $stmt->execute([$idUsuario]);
    $datos = $stmt->fetch();

    if (!$datos) {
        echo json_encode([
            "exito" => false,
            "mensaje" => "No se encontró la cuenta de paciente"
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        "exito" => true,
        "mensaje" => "",
        "nombres" => $datos['nombres'] ?? "",
        "apellidoPaterno" => $datos['apellido_paterno'] ?? "",
        "apellidoMaterno" => $datos['apellido_materno'] ?? "",
        "curp" => $datos['curp'] ?? "",
        "fechaNacimiento" => $datos['fecha_nacimiento'] ?? "",
        "estado" => $datos['estado_rep'] ?? "Hidalgo",
        "telefono" => $datos['telefono'] ?? "",
        "telefonoSecundario" => $datos['telefonoSecundario'] ?? "",
        "correo" => $datos['correo'] ?? "",
        "calle" => $datos['calle'] ?? "",
        "numero" => $datos['numero'] ?? "",
        "colonia" => $datos['colonia'] ?? "",
        "localidad" => $datos['localidad'] ?? "",
        "municipio" => $datos['municipio'] ?? "",
        "codigoPostal" => $datos['codigo_postal'] ?? "",
        "referencia" => $datos['referencia'] ?? "",
        "alergias" => $datos['alergias'] ?? "",
        "notasMedicas" => $datos['notasMedicas'] ?? ""
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("Error al obtener los datos personales: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "exito" => false,
        "mensaje" => "Error al consultar los datos personales."
    ], JSON_UNESCAPED_UNICODE);
}
?>
