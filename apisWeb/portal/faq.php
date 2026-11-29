<?php
declare(strict_types=1);

/**
 * API Portal: Preguntas frecuentes (GET público / admin, POST admin)
 * Ruta: apisWeb/portal/faq.php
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
        $modo = strtolower(trim((string) ($entrada['modo'] ?? 'publico')));
        $idPregunta = enteroPositivo($entrada['id_pregunta'] ?? null);

        if ($modo === 'admin') {
            validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');

            if ($idPregunta !== null) {
                $stmt = mysqli_prepare(
                    $conexion,
                    "SELECT id_pregunta_frecuente AS id_pregunta, pregunta, respuesta, orden
                     FROM pregunta_frecuente
                     WHERE id_pregunta_frecuente = ? AND activo = 1
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmt, 'i', $idPregunta);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                $fila = mysqli_fetch_assoc($res);
                mysqli_stmt_close($stmt);
                cerrarBD($conexion);

                if (!$fila) {
                    responderJson(404, ['exito' => false, 'codigo' => 'PREGUNTA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la pregunta solicitada.']);
                }

                responderJson(200, ['exito' => true, 'pregunta' => $fila]);
            }
        }

        $res = mysqli_query(
            $conexion,
            "SELECT id_pregunta_frecuente, pregunta, respuesta, orden
             FROM pregunta_frecuente
             WHERE activo = 1
             ORDER BY orden ASC, id_pregunta_frecuente ASC"
        );
        $preguntas = [];
        while ($fila = mysqli_fetch_assoc($res)) {
            $preguntas[] = $fila;
        }
        mysqli_free_result($res);
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'preguntas' => $preguntas]);
    }

    // POST: solo administrador autenticado
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    if ($accion === 'eliminar') {
        $idPregunta = enteroPositivo($entrada['id_pregunta'] ?? null);
        if ($idPregunta === null) {
            cerrarBD($conexion);
            responderJson(422, ['exito' => false, 'codigo' => 'ID_REQUERIDO', 'mensaje' => 'Indica el identificador de la pregunta.']);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_pregunta_frecuente FROM pregunta_frecuente WHERE id_pregunta_frecuente = ? AND activo = 1 LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idPregunta);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'PREGUNTA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la pregunta a eliminar.']);
        }

        $stmtDel = mysqli_prepare($conexion, "UPDATE pregunta_frecuente SET activo = 0 WHERE id_pregunta_frecuente = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idPregunta);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria($conexion, $idUsuario, 'portal_faq', 'eliminar_faq', 'pregunta_frecuente', (string) $idPregunta, 'correcto', 'Baja lógica de pregunta frecuente.');
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La pregunta se eliminó.']);
    }

    $id = (int) ($entrada['id_pregunta'] ?? 0);
    $pregunta = trim((string) ($entrada['pregunta'] ?? ''));
    $respuesta = trim(str_replace("\r\n", "\n", (string) ($entrada['respuesta'] ?? '')));
    $ordenTxt = trim((string) ($entrada['orden'] ?? ''));

    if ($pregunta === '' || $respuesta === '') {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CAMPO_REQUERIDO', 'mensaje' => 'Completa la pregunta y la respuesta.']);
    }
    if (mb_strlen($pregunta) > 200) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'La pregunta puede tener máximo 200 caracteres.']);
    }
    if ($ordenTxt !== '' && (!ctype_digit($ordenTxt) || (int) $ordenTxt > 65535)) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'ORDEN_INVALIDO', 'mensaje' => 'El orden debe ser un número entre 0 y 65535.']);
    }

    if ($ordenTxt === '') {
        if ($id > 0) {
            $stmtOrd = mysqli_prepare($conexion, "SELECT orden FROM pregunta_frecuente WHERE id_pregunta_frecuente = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtOrd, 'i', $id);
            mysqli_stmt_execute($stmtOrd);
            $resOrd = mysqli_stmt_get_result($stmtOrd);
            $actual = mysqli_fetch_assoc($resOrd);
            mysqli_stmt_close($stmtOrd);
            $orden = (int) ($actual['orden'] ?? 0);
        } else {
            $resMax = mysqli_query($conexion, "SELECT COALESCE(MAX(orden), 0) AS maximo FROM pregunta_frecuente WHERE activo = 1");
            $maximo = mysqli_fetch_assoc($resMax);
            mysqli_free_result($resMax);
            $orden = min(65535, (int) ($maximo['maximo'] ?? 0) + 1);
        }
    } else {
        $orden = (int) $ordenTxt;
    }

    if ($id > 0) {
        $stmtVer = mysqli_prepare($conexion, "SELECT id_pregunta_frecuente FROM pregunta_frecuente WHERE id_pregunta_frecuente = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $id);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'PREGUNTA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la pregunta que intentas editar.']);
        }

        $stmtUpd = mysqli_prepare($conexion, "UPDATE pregunta_frecuente SET pregunta = ?, respuesta = ?, orden = ? WHERE id_pregunta_frecuente = ?");
        mysqli_stmt_bind_param($stmtUpd, 'ssii', $pregunta, $respuesta, $orden, $id);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'portal_faq', 'editar_faq', 'pregunta_frecuente', (string) $id, 'correcto', 'Pregunta frecuente actualizada.');
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La pregunta se guardó.', 'id_pregunta' => $id]);
    }

    $stmtIns = mysqli_prepare($conexion, "INSERT INTO pregunta_frecuente (pregunta, respuesta, orden, activo) VALUES (?, ?, ?, 1)");
    mysqli_stmt_bind_param($stmtIns, 'ssi', $pregunta, $respuesta, $orden);
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria($conexion, $idUsuario, 'portal_faq', 'crear_faq', 'pregunta_frecuente', (string) $nuevoId, 'correcto', 'Pregunta frecuente creada.');
    cerrarBD($conexion);

    responderJson(201, ['exito' => true, 'mensaje' => 'La pregunta se guardó.', 'id_pregunta' => $nuevoId]);
} catch (RuntimeException $e) {
    responderJson(503, ['exito' => false, 'codigo' => 'ERROR_CONEXION_BD', 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Error en portal/faq.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar las preguntas frecuentes.']);
}
