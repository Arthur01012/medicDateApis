<?php
declare(strict_types=1);

/**
 * API Portal: Aviso de privacidad / aviso legal (GET público, POST admin)
 * Ruta: apisWeb/portal/aviso.php
 * Métodos: GET, POST
 * Conexión: 100% Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();
    $metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($metodo === 'GET') {
        $res = mysqli_query($conexion, "SELECT texto, fecha_actualizacion FROM aviso_legal WHERE id_aviso = 1 LIMIT 1");
        $aviso = mysqli_fetch_assoc($res) ?: null;
        mysqli_free_result($res);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'aviso' => $aviso
        ]);
    }

    // POST: solo administrador autenticado
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];

    $texto = trim(str_replace("\r\n", "\n", (string) ($entrada['texto'] ?? '')));
    if ($texto === '') {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CAMPO_REQUERIDO', 'mensaje' => 'Escribe el texto del aviso de privacidad.']);
    }
    if (mb_strlen($texto) > 20000) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El aviso puede tener máximo 20,000 caracteres.']);
    }

    $stmt = mysqli_prepare(
        $conexion,
        "INSERT INTO aviso_legal (id_aviso, texto) VALUES (1, ?) ON DUPLICATE KEY UPDATE texto = VALUES(texto)"
    );
    mysqli_stmt_bind_param($stmt, 's', $texto);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    registrarAuditoria($conexion, $idUsuario, 'portal_aviso', 'actualizar_aviso', 'aviso_legal', '1', 'correcto', 'Aviso de privacidad actualizado.');
    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'mensaje' => 'El aviso de privacidad se guardó y ya está publicado.'
    ]);
} catch (RuntimeException $e) {
    responderJson(503, ['exito' => false, 'codigo' => 'ERROR_CONEXION_BD', 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Error en portal/aviso.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar el aviso de privacidad.']);
}
