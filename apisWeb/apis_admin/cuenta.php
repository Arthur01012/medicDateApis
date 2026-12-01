<?php
require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

$conexion  = conectarBD();
$usuario   = validarUsuarioPorRol($conexion, ['administrador']);
$idUsuario = $usuario['id_usuario'];

// GET: lista de preguntas y la que tiene el usuario
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $resultado = mysqli_query($conexion, "SELECT id_pregunta_secreta, texto FROM pregunta_secreta WHERE activo = 1");
    $preguntas = mysqli_fetch_all($resultado, MYSQLI_ASSOC);

    $stmt = mysqli_prepare($conexion, "SELECT id_pregunta_secreta FROM usuario_pregunta_secreta WHERE id_usuario = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
    mysqli_stmt_execute($stmt);
    $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    cerrarBD($conexion);
    responderJson(200, [
        'exito'           => true,
        'preguntas'       => $preguntas,
        'pregunta_actual' => $fila['id_pregunta_secreta'] ?? 0
    ]);
}

// POST: las dos acciones piden la contraseña actual
$entrada     = leerEntradaApi();
$accion      = $entrada['accion'] ?? '';
$claveActual = (string) ($entrada['clave_actual'] ?? '');

$stmt = mysqli_prepare($conexion, "SELECT password_hash FROM usuario WHERE id_usuario = ?");
mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
mysqli_stmt_execute($stmt);
$fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if (!password_verify($claveActual, $fila['password_hash'])) {
    responderJson(400, ['exito' => false, 'mensaje' => 'La contraseña actual no es correcta.']);
}

// Cambiar contraseña
if ($accion === 'clave') {
    $claveNueva = (string) ($entrada['clave_nueva'] ?? '');

    if (strlen($claveNueva) < 8) {
        responderJson(400, ['exito' => false, 'mensaje' => 'La contraseña nueva debe tener mínimo 8 caracteres.']);
    }

    $hash = password_hash($claveNueva, PASSWORD_DEFAULT);
    $stmt = mysqli_prepare($conexion, "UPDATE usuario SET password_hash = ? WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmt, 'si', $hash, $idUsuario);
    mysqli_stmt_execute($stmt);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'mensaje' => 'Contraseña actualizada.']);
}

// Cambiar pregunta secreta
if ($accion === 'pregunta') {
    $idPregunta = (int) ($entrada['id_pregunta'] ?? 0);
    $respuesta  = trim((string) ($entrada['respuesta'] ?? ''));

    if ($idPregunta === 0 || $respuesta === '') {
        responderJson(400, ['exito' => false, 'mensaje' => 'Elige una pregunta y escribe tu respuesta.']);
    }

    // Minúsculas y sin acentos
    $respuesta = mb_strtolower($respuesta, 'UTF-8');
    $respuesta = strtr($respuesta, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    $hash = password_hash($respuesta, PASSWORD_DEFAULT);

    // Se borra la anterior y se guarda la nueva
    $stmt = mysqli_prepare($conexion, "DELETE FROM usuario_pregunta_secreta WHERE id_usuario = ?");
    mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
    mysqli_stmt_execute($stmt);

    $stmt = mysqli_prepare($conexion, "INSERT INTO usuario_pregunta_secreta (id_usuario, id_pregunta_secreta, respuesta_hash) VALUES (?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'iis', $idUsuario, $idPregunta, $hash);
    mysqli_stmt_execute($stmt);

    cerrarBD($conexion);
    responderJson(200, ['exito' => true, 'mensaje' => 'Pregunta secreta actualizada.']);
}

responderJson(400, ['exito' => false, 'mensaje' => 'Acción no válida.']);
