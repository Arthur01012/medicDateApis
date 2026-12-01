<?php
require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

$conexion  = conectarBD();
$entrada   = leerEntradaApi();
$paso      = (int) ($entrada['paso'] ?? 0);
$correo    = strtolower(trim((string) ($entrada['correo'] ?? '')));
$respuesta = trim((string) ($entrada['respuesta'] ?? ''));

// Buscar al usuario del personal con su pregunta secreta
$stmt = mysqli_prepare($conexion, "SELECT u.id_usuario, ups.respuesta_hash, ps.texto AS pregunta
    FROM usuario u
    INNER JOIN usuario_rol ur ON ur.id_usuario = u.id_usuario AND ur.id_rol IN (1, 2, 3)
    INNER JOIN usuario_pregunta_secreta ups ON ups.id_usuario = u.id_usuario
    INNER JOIN pregunta_secreta ps ON ps.id_pregunta_secreta = ups.id_pregunta_secreta
    WHERE LOWER(u.correo_acceso) = ? AND u.estado = 'activa'
    LIMIT 1");
mysqli_stmt_bind_param($stmt, 's', $correo);
mysqli_stmt_execute($stmt);
$usuario = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if (!$usuario) {
    responderJson(404, ['exito' => false, 'mensaje' => 'No encontramos una cuenta con ese correo.']);
}

// Paso 1: regresar la pregunta
if ($paso === 1) {
    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'pregunta' => $usuario['pregunta']]);
}

// Pasos 2 y 3: revisar la respuesta (minúsculas y sin acentos)
$respuesta = mb_strtolower($respuesta, 'UTF-8');
$respuesta = strtr($respuesta, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
$hashGuardado = $usuario['respuesta_hash'];

// Hay respuestas guardadas con password_hash y otras con SHA-256
if (strlen($hashGuardado) === 64) {
    $correcta = hash_equals($hashGuardado, hash('sha256', $respuesta));
} else {
    $correcta = password_verify($respuesta, $hashGuardado);
}

if (!$correcta) {
    responderJson(400, ['exito' => false, 'mensaje' => 'La respuesta no es correcta.']);
}

if ($paso === 2) {
    cerrarBD($conexion);
    responderJson(200, ['exito' => true]);
}

// Paso 3: guardar la contraseña nueva
if ($paso === 3) {
    $claveNueva = (string) ($entrada['clave_nueva'] ?? '');

    if (strlen($claveNueva) < 8) {
        responderJson(400, ['exito' => false, 'mensaje' => 'La contraseña debe tener mínimo 8 caracteres.']);
    }

    $hash = password_hash($claveNueva, PASSWORD_DEFAULT);
    $stmt = mysqli_prepare($conexion, "UPDATE usuario SET password_hash = ? WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmt, 'si', $hash, $usuario['id_usuario']);
    mysqli_stmt_execute($stmt);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'mensaje' => 'Contraseña actualizada.']);
}

responderJson(400, ['exito' => false, 'mensaje' => 'Paso no válido.']);
