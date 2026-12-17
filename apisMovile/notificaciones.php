<?php
// notificaciones.php
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

require_once __DIR__ . "/config/conexion.php";

$idUsuario = isset($_GET['id_usuario']) ? intval($_GET['id_usuario']) : (isset($_GET['idUsuario']) ? intval($_GET['idUsuario']) : 0);

if ($idUsuario <= 0) {
    http_response_code(400);
    echo json_encode([
        "exito" => false,
        "mensaje" => "Se requiere un id_usuario válido."
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $stmt = $pdo->prepare(
        "SELECT id_notificacion, titulo, mensaje, tipo,
                TIME_FORMAT(fecha_creacion, '%H:%i') AS hora,
                DATE_FORMAT(fecha_creacion, '%Y-%m-%d') AS fecha,
                estado_envio
         FROM notificacion
         WHERE id_usuario = ?
         ORDER BY id_notificacion DESC
         LIMIT 50"
    );
    $stmt->execute([$idUsuario]);
    $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $notificaciones = [];
    foreach ($filas as $f) {
        $notificaciones[] = [
            "id_notificacion" => (int) $f["id_notificacion"],
            "titulo" => $f["titulo"] ?? "Notificación",
            "mensaje" => $f["mensaje"] ?? "",
            "tipo" => $f["tipo"] ?? "info",
            "fecha" => $f["fecha"] ?? "",
            "hora" => $f["hora"] ?? "",
            "leida" => ($f["estado_envio"] === "enviado" || $f["estado_envio"] === "leido")
        ];
    }

    echo json_encode([
        "exito" => true,
        "notificaciones" => $notificaciones
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("Error al consultar notificaciones: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        "exito" => false,
        "mensaje" => "Error al obtener notificaciones."
    ], JSON_UNESCAPED_UNICODE);
}
?>
