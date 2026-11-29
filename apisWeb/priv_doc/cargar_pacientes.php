<?php
declare(strict_types=1);

/**
 * API: Mis pacientes del médico (lista, historial, notas médicas y alergias)
 * Ruta: apisWeb/priv_doc/cargar_pacientes.php
 * Métodos: GET, POST
 * Conexión: Procedimental (mysqli_*) con verificación estricta de rol 'medico'.
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET', 'POST']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['medico'], $entrada, 'ver_mis_pacientes');
    $idEmpleado = (int) $contexto['id_empleado'];
    $idUsuario = (int) $contexto['id_usuario'];
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // =========================================================================
    // POST: ACTUALIZAR ALERGIAS Y NOTAS MÉDICAS DE UN PACIENTE PROPIO
    // =========================================================================
    if ($metodo === 'POST') {
        $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);
        if ($idPaciente === null) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'ID_PACIENTE_REQUERIDO',
                'mensaje' => 'Debes indicar el identificador del paciente.'
            ]);
        }

        // Verificar que el paciente pertenezca a los atendidos/agendados del médico
        $stmtRel = mysqli_prepare(
            $conexion,
            "SELECT 1 FROM cita WHERE id_paciente = ? AND id_empleado = ? LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtRel, 'ii', $idPaciente, $idEmpleado);
        mysqli_stmt_execute($stmtRel);
        $resRel = mysqli_stmt_get_result($stmtRel);
        $tieneRelacion = (bool) mysqli_fetch_assoc($resRel);
        mysqli_stmt_close($stmtRel);

        if (!$tieneRelacion) {
            registrarAuditoria(
                $conexion,
                $idUsuario,
                'mis_pacientes',
                'editar_paciente_ajeno',
                'paciente',
                (string) $idPaciente,
                'rechazado',
                'Intento de editar expediente de paciente no asignado al médico.'
            );
            cerrarBD($conexion);
            responderJson(403, [
                'exito' => false,
                'codigo' => 'PACIENTE_NO_ASIGNADO',
                'mensaje' => 'Solo puedes actualizar notas y alergias de tus propios pacientes.'
            ]);
        }

        $alergias = isset($entrada['alergias']) ? trim((string) $entrada['alergias']) : '';
        $notasMedicas = isset($entrada['notas_medicas']) ? trim((string) $entrada['notas_medicas']) : '';

        $alergiasDb = $alergias !== '' ? $alergias : null;
        $notasDb = $notasMedicas !== '' ? $notasMedicas : null;

        $stmtUpd = mysqli_prepare(
            $conexion,
            "UPDATE paciente SET alergias = ?, notas_medicas = ? WHERE id_paciente = ?"
        );
        mysqli_stmt_bind_param($stmtUpd, 'ssi', $alergiasDb, $notasDb, $idPaciente);
        mysqli_stmt_execute($stmtUpd);
        mysqli_stmt_close($stmtUpd);

        registrarAuditoria(
            $conexion,
            $idUsuario,
            'mis_pacientes',
            'actualizar_expediente_basico',
            'paciente',
            (string) $idPaciente,
            'correcto',
            'El médico actualizó alergias/notas médicas del paciente.'
        );

        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Alergias y notas médicas actualizadas correctamente.',
            'paciente' => [
                'id_paciente' => $idPaciente,
                'alergias' => $alergias,
                'notas_medicas' => $notasMedicas
            ]
        ]);
    }

    // =========================================================================
    // GET DETALLE + HISTORIAL DE UN PACIENTE CON ESTE MÉDICO
    // =========================================================================
    $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);

    if ($idPaciente !== null) {
        $stmtPac = mysqli_prepare(
            $conexion,
            "SELECT
                pa.id_paciente,
                pa.alergias,
                pa.notas_medicas,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                p.fecha_nacimiento,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.telefono_principal AS telefono
             FROM paciente pa
             INNER JOIN persona p ON p.id_persona = pa.id_persona
             LEFT JOIN usuario u ON u.id_persona = p.id_persona
             WHERE pa.id_paciente = ?
               AND EXISTS (
                   SELECT 1 FROM cita c
                   WHERE c.id_paciente = pa.id_paciente AND c.id_empleado = ?
               )
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtPac, 'ii', $idPaciente, $idEmpleado);
        mysqli_stmt_execute($stmtPac);
        $resPac = mysqli_stmt_get_result($stmtPac);
        $pac = mysqli_fetch_assoc($resPac);
        mysqli_stmt_close($stmtPac);

        if (!$pac) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PACIENTE_NO_ENCONTRADO',
                'mensaje' => 'No se encontró el paciente en tu historial.'
            ]);
        }

        // Historial de citas de ese paciente con este médico (incluye notas_internas)
        $stmtCitas = mysqli_prepare(
            $conexion,
            "SELECT
                c.id_cita,
                DATE(c.inicio) AS fecha,
                TIME_FORMAT(c.inicio, '%H:%i') AS hora,
                c.estado,
                c.motivo,
                c.notas_internas,
                ta.nombre AS tipo_atencion
             FROM cita c
             INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
             WHERE c.id_paciente = ? AND c.id_empleado = ?
             ORDER BY c.inicio DESC"
        );
        mysqli_stmt_bind_param($stmtCitas, 'ii', $idPaciente, $idEmpleado);
        mysqli_stmt_execute($stmtCitas);
        $resCitas = mysqli_stmt_get_result($stmtCitas);

        $historial = [];
        while ($c = mysqli_fetch_assoc($resCitas)) {
            $historial[] = [
                'id_cita' => (int) $c['id_cita'],
                'fecha' => $c['fecha'],
                'hora' => $c['hora'],
                'estado' => $c['estado'],
                'estado_etiqueta' => etiquetaEstadoCita((string) $c['estado']),
                'motivo' => $c['motivo'] ?: $c['tipo_atencion'],
                'notas_internas' => $c['notas_internas'] ?? '',
                'tipo_atencion' => $c['tipo_atencion']
            ];
        }
        mysqli_stmt_close($stmtCitas);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'paciente' => [
                'id_paciente' => (int) $pac['id_paciente'],
                'nombre' => trim((string) $pac['nombre_completo']),
                'correo' => $pac['correo'] ?? '—',
                'telefono' => $pac['telefono'] ?? '—',
                'fecha_nacimiento' => $pac['fecha_nacimiento'],
                'edad' => calcularEdad($pac['fecha_nacimiento']),
                'alergias' => $pac['alergias'] ?? '',
                'notas_medicas' => $pac['notas_medicas'] ?? ''
            ],
            'total_citas' => count($historial),
            'historial' => $historial
        ]);
    }

    // =========================================================================
    // GET LISTADO DE PACIENTES DEL MÉDICO CON BÚSQUEDA
    // =========================================================================
    $busqueda = isset($entrada['busqueda']) ? trim((string) $entrada['busqueda']) : '';

    $condiciones = ['c.id_empleado = ?'];
    $tipos = 'i';
    $parametros = [$idEmpleado];

    if ($busqueda !== '') {
        $patron = '%' . $busqueda . '%';
        $condiciones[] = "(
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) LIKE ?
            OR COALESCE(p.correo_contacto, u.correo_acceso, '') LIKE ?
            OR COALESCE(pa.alergias, '') LIKE ?
        )";
        $tipos .= 'sss';
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
    }

    $sql = "SELECT
                pa.id_paciente,
                pa.alergias,
                pa.notas_medicas,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                p.fecha_nacimiento,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.telefono_principal AS telefono,
                SUM(CASE WHEN c.estado NOT IN ('cancelada', 'inasistencia') THEN 1 ELSE 0 END) AS total_citas,
                MAX(CASE WHEN c.estado = 'completada' THEN DATE(c.inicio) ELSE NULL END) AS ultima_consulta,
                MIN(CASE WHEN c.estado IN ('pendiente', 'confirmada', 'en_progreso') AND DATE(c.inicio) >= CURDATE()
                         THEN c.inicio ELSE NULL END) AS proxima_cita_dt
            FROM cita c
            INNER JOIN paciente pa ON pa.id_paciente = c.id_paciente
            INNER JOIN persona p ON p.id_persona = pa.id_persona
            LEFT JOIN usuario u ON u.id_persona = p.id_persona
            WHERE " . implode(' AND ', $condiciones) . "
            GROUP BY pa.id_paciente, pa.alergias, pa.notas_medicas,
                     p.nombres, p.apellido_paterno, p.apellido_materno,
                     p.fecha_nacimiento, p.correo_contacto, u.correo_acceso, p.telefono_principal
            ORDER BY p.nombres ASC, p.apellido_paterno ASC";

    $stmt = mysqli_prepare($conexion, $sql);
    mysqli_stmt_bind_param($stmt, $tipos, ...$parametros);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $pacientes = [];
    while ($fila = mysqli_fetch_assoc($res)) {
        $proxFecha = null;
        $proxHora = null;
        if (!empty($fila['proxima_cita_dt'])) {
            $proxFecha = substr((string) $fila['proxima_cita_dt'], 0, 10);
            $proxHora = substr((string) $fila['proxima_cita_dt'], 11, 5);
        }

        $pacientes[] = [
            'id_paciente' => (int) $fila['id_paciente'],
            'nombre' => trim((string) $fila['nombre_completo']),
            'correo' => $fila['correo'] ?? '—',
            'telefono' => $fila['telefono'] ?? '—',
            'fecha_nacimiento' => $fila['fecha_nacimiento'],
            'edad' => calcularEdad($fila['fecha_nacimiento']),
            'alergias' => $fila['alergias'] ?? '',
            'notas_medicas' => $fila['notas_medicas'] ?? '',
            'total_citas' => (int) $fila['total_citas'],
            'ultima_consulta' => $fila['ultima_consulta'],
            'proxima_cita_fecha' => $proxFecha,
            'proxima_cita_hora' => $proxHora
        ];
    }
    mysqli_stmt_close($stmt);
    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'medico' => [
            'id_empleado' => $idEmpleado,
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
    error_log('Error en cargar_pacientes.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar tus pacientes.'
    ]);
}
