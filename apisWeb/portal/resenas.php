<?php
declare(strict_types=1);

/**
 * API Portal: Reseñas de pacientes (GET público / admin, POST admin)
 * Ruta: apisWeb/portal/resenas.php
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
        $idResena = enteroPositivo($entrada['id_resena'] ?? null);

        if ($modo === 'admin') {
            validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');

            if ($idResena !== null) {
                $stmt = mysqli_prepare(
                    $conexion,
                    "SELECT id_resena, nombre_autor, estrellas, texto, publicada
                     FROM resena
                     WHERE id_resena = ?
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmt, 'i', $idResena);
                mysqli_stmt_execute($stmt);
                $res = mysqli_stmt_get_result($stmt);
                $fila = mysqli_fetch_assoc($res);
                mysqli_stmt_close($stmt);
                cerrarBD($conexion);

                if (!$fila) {
                    responderJson(404, ['exito' => false, 'codigo' => 'RESENA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la reseña solicitada.']);
                }

                responderJson(200, ['exito' => true, 'resena' => $fila]);
            }

            $res = mysqli_query(
                $conexion,
                "SELECT id_resena, nombre_autor, estrellas, texto, publicada
                 FROM resena
                 ORDER BY fecha_registro DESC, id_resena DESC"
            );
            $resenas = [];
            while ($fila = mysqli_fetch_assoc($res)) {
                $resenas[] = $fila;
            }
            mysqli_free_result($res);
            cerrarBD($conexion);

            responderJson(200, ['exito' => true, 'resenas' => $resenas]);
        }

        // Modo público: últimas 3 reseñas publicadas
        $limite = enteroPositivo($entrada['limite'] ?? 3) ?? 3;
        $limite = min(20, max(1, $limite));
        $stmt = mysqli_prepare(
            $conexion,
            "SELECT nombre_autor, estrellas, texto
             FROM resena
             WHERE publicada = 1
             ORDER BY fecha_registro DESC, id_resena DESC
             LIMIT ?"
        );
        mysqli_stmt_bind_param($stmt, 'i', $limite);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $resenas = [];
        while ($fila = mysqli_fetch_assoc($res)) {
            $resenas[] = $fila;
        }
        mysqli_stmt_close($stmt);
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'resenas' => $resenas]);
    }

    // POST: solo administrador autenticado
    $contexto = validarUsuarioPorRol($conexion, ['administrador'], $entrada, 'gestionar_contenido');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    if ($accion === 'eliminar') {
        $idResena = enteroPositivo($entrada['id_resena'] ?? null);
        if ($idResena === null) {
            cerrarBD($conexion);
            responderJson(422, ['exito' => false, 'codigo' => 'ID_REQUERIDO', 'mensaje' => 'Indica el identificador de la reseña.']);
        }

        $stmtVer = mysqli_prepare($conexion, "SELECT id_resena, nombre_autor FROM resena WHERE id_resena = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idResena);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existente = mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existente) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'RESENA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la reseña a eliminar.']);
        }

        $stmtDel = mysqli_prepare($conexion, "DELETE FROM resena WHERE id_resena = ?");
        mysqli_stmt_bind_param($stmtDel, 'i', $idResena);
        mysqli_stmt_execute($stmtDel);
        mysqli_stmt_close($stmtDel);

        registrarAuditoria($conexion, $idUsuario, 'portal_resenas', 'eliminar_resena', 'resena', (string) $idResena, 'correcto', 'Reseña eliminada de: ' . $existente['nombre_autor']);
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La reseña se eliminó.']);
    }

    $idResena = enteroPositivo($entrada['id_resena'] ?? null);
    $autor = trim((string) ($entrada['nombre_autor'] ?? ''));
    $estrellas = (int) ($entrada['estrellas'] ?? 0);
    $texto = trim(str_replace("\r\n", "\n", (string) ($entrada['texto'] ?? '')));
    $publicada = !empty($entrada['publicada']) ? 1 : 0;

    if ($autor === '' || $texto === '') {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CAMPO_REQUERIDO', 'mensaje' => 'Completa el nombre y el texto de la reseña.']);
    }
    if ($estrellas < 1 || $estrellas > 5) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'CALIFICACION_INVALIDA', 'mensaje' => 'Elige una calificación de 1 a 5 estrellas.']);
    }
    if (mb_strlen($autor) > 100) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El nombre puede tener máximo 100 caracteres.']);
    }
    if (mb_strlen($texto) > 500) {
        cerrarBD($conexion);
        responderJson(422, ['exito' => false, 'codigo' => 'LONGITUD_EXCEDIDA', 'mensaje' => 'El texto puede tener máximo 500 caracteres.']);
    }

    if ($idResena !== null) {
        $stmtVer = mysqli_prepare($conexion, "SELECT id_resena FROM resena WHERE id_resena = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtVer, 'i', $idResena);
        mysqli_stmt_execute($stmtVer);
        $resVer = mysqli_stmt_get_result($stmtVer);
        $existe = (bool) mysqli_fetch_assoc($resVer);
        mysqli_stmt_close($stmtVer);

        if (!$existe) {
            cerrarBD($conexion);
            responderJson(404, ['exito' => false, 'codigo' => 'RESENA_NO_ENCONTRADA', 'mensaje' => 'No se encontró la reseña que intentas editar.']);
        }

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE resena SET nombre_autor = ?, estrellas = ?, texto = ?, publicada = ? WHERE id_resena = ?"
        );
        mysqli_stmt_bind_param($stmtUpd, 'sisii', $autor, $estrellas, $texto, $publicada, $idResena);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria($conexion, $idUsuario, 'portal_resenas', 'editar_resena', 'resena', (string) $idResena, 'correcto', 'Reseña editada de: ' . $autor);
        cerrarBD($conexion);

        responderJson(200, ['exito' => true, 'mensaje' => 'La reseña se guardó.', 'id_resena' => $idResena]);
    }

    $stmtIns = mysqli_prepare(
        $conexion,
        "INSERT INTO resena (nombre_autor, estrellas, texto, publicada) VALUES (?, ?, ?, ?)"
    );
    mysqli_stmt_bind_param($stmtIns, 'sisi', $autor, $estrellas, $texto, $publicada);
    mysqli_stmt_execute($stmtIns);
    $nuevoId = (int) mysqli_insert_id($conexion);
    mysqli_stmt_close($stmtIns);

    registrarAuditoria($conexion, $idUsuario, 'portal_resenas', 'crear_resena', 'resena', (string) $nuevoId, 'correcto', 'Reseña creada de: ' . $autor);
    cerrarBD($conexion);

    responderJson(201, ['exito' => true, 'mensaje' => 'La reseña se guardó.', 'id_resena' => $nuevoId]);
} catch (RuntimeException $e) {
    responderJson(503, ['exito' => false, 'codigo' => 'ERROR_CONEXION_BD', 'mensaje' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Error en portal/resenas.php: ' . $e->getMessage());
    responderJson(500, ['exito' => false, 'codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ocurrió un error al procesar las reseñas.']);
}
