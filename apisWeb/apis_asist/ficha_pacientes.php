<?php
declare(strict_types=1);

/**
 * API: Pacientes y ficha del asistente (SOLO LECTURA)
 * Ruta: apisWeb/apis_asist/ficha_pacientes.php
 * Método: GET
 * Conexión: Procedimental (mysqli_*) con verificación de permisos (asistente / administrador).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador'], $entrada, 'ver_pacientes_asistente');

    $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);

    // =========================================================================
    // MODO FICHA INDIVIDUAL DEL PACIENTE (SOLO LECTURA, SIN NOTAS DEL MÉDICO)
    // =========================================================================
    if ($idPaciente !== null) {
        $stmt = mysqli_prepare(
            $conexion,
            "SELECT
                pa.id_paciente,
                pa.estado,
                pa.fecha_registro,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                p.fecha_nacimiento,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.telefono_principal AS telefono,
                p.telefono_secundario
             FROM paciente pa
             INNER JOIN persona p ON p.id_persona = pa.id_persona
             LEFT JOIN usuario u ON u.id_persona = p.id_persona
             WHERE pa.id_paciente = ?
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'i', $idPaciente);
        mysqli_stmt_execute($stmt);
        $resPac = mysqli_stmt_get_result($stmt);
        $paciente = mysqli_fetch_assoc($resPac);
        mysqli_stmt_close($stmt);

        if (!$paciente) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PACIENTE_NO_ENCONTRADO',
                'mensaje' => 'No se encontró el paciente solicitado.'
            ]);
        }

        // Citas del paciente SIN notas_internas
        $stmtCitas = mysqli_prepare(
            $conexion,
            "SELECT
                c.id_cita,
                DATE(c.inicio) AS fecha,
                TIME_FORMAT(c.inicio, '%H:%i') AS hora,
                c.estado,
                c.motivo,
                CONCAT_WS(' ', pd.nombres, pd.apellido_paterno, pd.apellido_materno) AS medico,
                ta.nombre AS tipo_atencion
             FROM cita c
             INNER JOIN doctor d ON d.id_empleado = c.id_empleado
             INNER JOIN empleado em ON em.id_empleado = d.id_empleado
             INNER JOIN persona pd ON pd.id_persona = em.id_persona
             INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
             WHERE c.id_paciente = ?
             ORDER BY c.inicio DESC"
        );
        mysqli_stmt_bind_param($stmtCitas, 'i', $idPaciente);
        mysqli_stmt_execute($stmtCitas);
        $resCitas = mysqli_stmt_get_result($stmtCitas);

        $citas = [];
        while ($c = mysqli_fetch_assoc($resCitas)) {
            $citas[] = [
                'id_cita' => (int) $c['id_cita'],
                'fecha' => $c['fecha'],
                'hora' => $c['hora'],
                'estado' => $c['estado'],
                'estado_etiqueta' => etiquetaEstadoCita((string) $c['estado']),
                'motivo' => $c['motivo'] ?? '',
                'medico' => trim((string) $c['medico']),
                'tipo_atencion' => $c['tipo_atencion']
            ];
        }
        mysqli_stmt_close($stmtCitas);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'solo_lectura' => true,
            'paciente' => [
                'id_paciente' => (int) $paciente['id_paciente'],
                'nombre' => trim((string) $paciente['nombre_completo']),
                'correo' => $paciente['correo'] ?? '—',
                'telefono' => $paciente['telefono'] ?? '—',
                'telefono_secundario' => $paciente['telefono_secundario'],
                'fecha_nacimiento' => $paciente['fecha_nacimiento'],
                'edad' => calcularEdad($paciente['fecha_nacimiento']),
                'estado' => $paciente['estado']
            ],
            'total_citas' => count($citas),
            'citas' => $citas
        ]);
    }

    // =========================================================================
    // MODO LISTADO DE PACIENTES CON BÚSQUEDA
    // =========================================================================
    $busqueda = isset($entrada['busqueda']) ? trim((string) $entrada['busqueda']) : '';

    $condiciones = ["pa.estado = 'activo'"];
    $tipos = '';
    $parametros = [];

    if ($busqueda !== '') {
        $patron = '%' . $busqueda . '%';
        $condiciones[] = "(
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) LIKE ?
            OR COALESCE(p.correo_contacto, u.correo_acceso, '') LIKE ?
            OR COALESCE(p.telefono_principal, '') LIKE ?
        )";
        $tipos .= 'sss';
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
    }

    $sql = "SELECT
                pa.id_paciente,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.telefono_principal AS telefono,
                p.fecha_nacimiento,
                (SELECT COUNT(*) FROM cita c WHERE c.id_paciente = pa.id_paciente) AS total_citas
            FROM paciente pa
            INNER JOIN persona p ON p.id_persona = pa.id_persona
            LEFT JOIN usuario u ON u.id_persona = p.id_persona
            WHERE " . implode(' AND ', $condiciones) . "
            ORDER BY p.nombres ASC, p.apellido_paterno ASC";

    $stmt = mysqli_prepare($conexion, $sql);
    if ($tipos !== '') {
        mysqli_stmt_bind_param($stmt, $tipos, ...$parametros);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $pacientes = [];
    while ($fila = mysqli_fetch_assoc($res)) {
        $pacientes[] = [
            'id_paciente' => (int) $fila['id_paciente'],
            'nombre' => trim((string) $fila['nombre_completo']),
            'correo' => $fila['correo'] ?? '—',
            'telefono' => $fila['telefono'] ?? '—',
            'fecha_nacimiento' => $fila['fecha_nacimiento'],
            'edad' => calcularEdad($fila['fecha_nacimiento']),
            'total_citas' => (int) $fila['total_citas']
        ];
    }
    mysqli_stmt_close($stmt);
    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'solo_lectura' => true,
        'usuario' => [
            'id_usuario' => $contexto['id_usuario'],
            'nombre' => $contexto['nombre_completo']
        ],
        'busqueda' => $busqueda,
        'total_pacientes' => count($pacientes),
        'pacientes' => $pacientes
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en ficha_pacientes.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar los pacientes.'
    ]);
}
