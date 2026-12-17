<?php
// actualizar_datos_personales.php
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/config/conexion.php";

$contenido = file_get_contents("php://input");
$input = json_decode($contenido, true) ?: $_POST;

$idUsuario = intval($input['idUsuario'] ?? 0);
$nombres = trim($input['nombres'] ?? '');
$apellidoPaterno = trim($input['apellidoPaterno'] ?? '');
$apellidoMaterno = trim($input['apellidoMaterno'] ?? '');
$curp = trim($input['curp'] ?? '');
$fechaNacimiento = trim($input['fechaNacimiento'] ?? '');
$estado = trim($input['estado'] ?? '');
$telefono = trim($input['telefono'] ?? '');
$telefonoSecundario = trim($input['telefonoSecundario'] ?? '');
$calle = trim($input['calle'] ?? '');
$numero = trim($input['numero'] ?? '');
$colonia = trim($input['colonia'] ?? '');
$localidad = trim($input['localidad'] ?? '');
$municipio = trim($input['municipio'] ?? '');
$codigoPostal = trim($input['codigoPostal'] ?? '');
$referencia = trim($input['referencia'] ?? '');
$alergias = trim($input['alergias'] ?? '');
$notasMedicas = trim($input['notasMedicas'] ?? '');

if ($idUsuario <= 0 || empty($nombres) || empty($apellidoPaterno) || empty($telefono)) {
    http_response_code(400);
    echo json_encode([
        "exito" => false,
        "mensaje" => "Nombres, apellido paterno y teléfono principal son obligatorios."
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo->beginTransaction();

    // Obtener id_persona
    $stUsr = $pdo->prepare("SELECT id_persona FROM usuario WHERE id_usuario = ? LIMIT 1");
    $stUsr->execute([$idUsuario]);
    $idPersona = $stUsr->fetchColumn();

    if (!$idPersona) {
        $pdo->rollBack();
        echo json_encode(["exito" => false, "mensaje" => "Usuario no encontrado."]);
        exit;
    }

    // Actualizar persona
    $stPer = $pdo->prepare(
        "UPDATE persona SET
            nombres = ?,
            apellido_paterno = ?,
            apellido_materno = ?,
            fecha_nacimiento = NULLIF(?, ''),
            telefono_principal = ?,
            telefono_secundario = ?
         WHERE id_persona = ?"
    );
    $stPer->execute([
        $nombres,
        $apellidoPaterno,
        $apellidoMaterno,
        $fechaNacimiento,
        $telefono,
        $telefonoSecundario,
        $idPersona
    ]);

    // Actualizar paciente
    $stPac = $pdo->prepare(
        "UPDATE paciente SET
            alergias = ?,
            notas_medicas = ?
         WHERE id_persona = ?"
    );
    $stPac->execute([
        $alergias,
        $notasMedicas,
        $idPersona
    ]);

    $pdo->commit();

    echo json_encode([
        "exito" => true,
        "mensaje" => "Datos personales actualizados correctamente."
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error al actualizar datos personales: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "exito" => false,
        "mensaje" => "No se pudieron actualizar los datos personales."
    ], JSON_UNESCAPED_UNICODE);
}
?>
