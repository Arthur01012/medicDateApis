<?php
declare(strict_types=1);

/**
 * API: Agenda general del asistente (GET)
 * Ruta: apisWeb/apis_asist/agenda_general.php
 * Soporta:
 *  - ?id_cita=X (detalle completo de cita + historial_cita + trazabilidad de reagendamiento)
 *  - Listado con filtros: fecha, fecha_desde, fecha_hasta, lapso, id_especialidad, id_medico, estado (incl. reagendada)
 *  - Catálogos: especialidades, medicos, tipos_atencion + resumen KPI
 * Conexión: Procedimental (mysqli_*) con verificación de permisos (asistente / administrador).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador'], $entrada, 'ver_agenda_general');

    $idCita = enteroPositivo($entrada['id_cita'] ?? null);

    // =========================================================================
    // MODO DETALLE DE UNA CITA (+ HISTORIAL DE CAMBIOS Y REAGENDAMIENTOS)
    // =========================================================================
    if ($idCita !== null) {
        $stmt = mysqli_prepare(
            $conexion,
            "SELECT
                c.id_cita,
                DATE(c.inicio) AS fecha,
                TIME_FORMAT(c.inicio, '%H:%i') AS hora,
                TIME_FORMAT(c.fin, '%H:%i') AS hora_fin,
                c.inicio,
                c.fin,
                c.estado,
                c.reagendada,
                c.veces_reagendada,
                c.inicio_anterior,
                c.motivo_reagendamiento,
                c.canal_registro,
                c.motivo,
                c.costo,
                c.moneda,
                c.motivo_cancelacion,
                c.fecha_cancelacion,
                pa.id_paciente,
                CONCAT_WS(' ', pp.nombres, pp.apellido_paterno, pp.apellido_materno) AS paciente_nombre,
                pp.curp AS paciente_curp,
                pp.telefono_principal AS paciente_telefono,
                COALESCE(pp.correo_contacto, up.correo_acceso) AS paciente_correo,
                pp.fecha_nacimiento AS paciente_fecha_nacimiento,
                d.id_empleado AS id_medico,
                CONCAT_WS(' ', pd.nombres, pd.apellido_paterno, pd.apellido_materno) AS medico_nombre,
                ta.id_tipo_atencion,
                ta.nombre AS tipo_atencion,
                ta.duracion_minutos,
                COALESCE(
                    e.nombre,
                    (SELECT GROUP_CONCAT(es.nombre ORDER BY es.nombre SEPARATOR ', ')
                     FROM doctor_especialidad de
                     INNER JOIN especialidad es ON es.id_especialidad = de.id_especialidad
                     WHERE de.id_empleado = d.id_empleado)
                ) AS especialidad,
                co.id_consultorio,
                co.codigo AS consultorio_codigo,
                co.nombre AS consultorio
             FROM cita c
             INNER JOIN paciente pa ON pa.id_paciente = c.id_paciente
             INNER JOIN persona pp ON pp.id_persona = pa.id_persona
             LEFT JOIN usuario up ON up.id_persona = pp.id_persona
             INNER JOIN doctor d ON d.id_empleado = c.id_empleado
             INNER JOIN empleado em ON em.id_empleado = d.id_empleado
             INNER JOIN persona pd ON pd.id_persona = em.id_persona
             INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
             LEFT JOIN especialidad e ON e.id_especialidad = ta.id_especialidad
             LEFT JOIN consultorio co ON co.id_consultorio = c.id_consultorio
             WHERE c.id_cita = ?
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmt, 'i', $idCita);
        mysqli_stmt_execute($stmt);
        $fila = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        if (!$fila) {
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'CITA_NO_ENCONTRADA',
                'mensaje' => 'La cita solicitada no existe.'
            ]);
        }

        // Consultar historial_cita
        $stmtHist = mysqli_prepare(
            $conexion,
            "SELECT
                hc.id_historial,
                hc.estado_anterior,
                hc.estado_nuevo,
                hc.accion,
                hc.observacion,
                hc.fecha_evento,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno) AS usuario_nombre
             FROM historial_cita hc
             LEFT JOIN usuario u ON u.id_usuario = hc.id_usuario
             LEFT JOIN persona p ON p.id_persona = u.id_persona
             WHERE hc.id_cita = ?
             ORDER BY hc.fecha_evento DESC, hc.id_historial DESC"
        );
        mysqli_stmt_bind_param($stmtHist, 'i', $idCita);
        mysqli_stmt_execute($stmtHist);
        $resHist = mysqli_stmt_get_result($stmtHist);
        $historial = [];
        while ($h = mysqli_fetch_assoc($resHist)) {
            $historial[] = [
                'id_historial' => (int) $h['id_historial'],
                'estado_anterior' => $h['estado_anterior'],
                'estado_nuevo' => $h['estado_nuevo'],
                'accion' => (string) $h['accion'],
                'observacion' => (string) ($h['observacion'] ?? ''),
                'fecha_evento' => (string) $h['fecha_evento'],
                'usuario' => trim((string) ($h['usuario_nombre'] ?? 'Sistema'))
            ];
        }
        mysqli_stmt_close($stmtHist);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'cita' => [
                'id_cita' => (int) $fila['id_cita'],
                'fecha' => $fila['fecha'],
                'hora' => $fila['hora'],
                'hora_fin' => $fila['hora_fin'],
                'estado' => $fila['estado'],
                'estado_etiqueta' => etiquetaEstadoCita((string) $fila['estado']),
                'reagendada' => (int) ($fila['reagendada'] ?? 0) === 1,
                'veces_reagendada' => (int) ($fila['veces_reagendada'] ?? 0),
                'inicio_anterior' => $fila['inicio_anterior'],
                'motivo_reagendamiento' => $fila['motivo_reagendamiento'] ?? '',
                'canal_registro' => $fila['canal_registro'],
                'motivo' => $fila['motivo'] ?: $fila['tipo_atencion'],
                'id_tipo_atencion' => (int) $fila['id_tipo_atencion'],
                'tipo_atencion' => $fila['tipo_atencion'],
                'duracion_minutos' => (int) $fila['duracion_minutos'],
                'especialidad' => $fila['especialidad'] ?? 'Medicina General',
                'id_consultorio' => $fila['id_consultorio'] !== null ? (int) $fila['id_consultorio'] : null,
                'consultorio' => $fila['consultorio'] ?? 'Por asignar',
                'consultorio_codigo' => $fila['consultorio_codigo'] ?? '',
                'costo' => $fila['costo'] !== null ? (float) $fila['costo'] : null,
                'moneda' => $fila['moneda'],
                'motivo_cancelacion' => $fila['motivo_cancelacion'],
                'fecha_cancelacion' => $fila['fecha_cancelacion'],
                'paciente' => [
                    'id_paciente' => (int) $fila['id_paciente'],
                    'nombre' => trim((string) $fila['paciente_nombre']),
                    'curp' => $fila['paciente_curp'] ?? '',
                    'telefono' => $fila['paciente_telefono'] ?? '—',
                    'correo' => $fila['paciente_correo'] ?? '—',
                    'edad' => calcularEdad($fila['paciente_fecha_nacimiento'])
                ],
                'medico' => [
                    'id_empleado' => (int) $fila['id_medico'],
                    'nombre' => trim((string) $fila['medico_nombre'])
                ],
                'historial' => $historial
            ]
        ]);
    }

    // =========================================================================
    // MODO AGENDA GENERAL (RESUMEN + CATÁLOGOS + CITAS FILTRADAS)
    // =========================================================================
    $fechaFiltro = isset($entrada['fecha']) && trim((string) $entrada['fecha']) !== ''
        ? trim((string) $entrada['fecha'])
        : null;
    $fechaDesde = isset($entrada['fecha_desde']) && trim((string) $entrada['fecha_desde']) !== ''
        ? trim((string) $entrada['fecha_desde'])
        : null;
    $fechaHasta = isset($entrada['fecha_hasta']) && trim((string) $entrada['fecha_hasta']) !== ''
        ? trim((string) $entrada['fecha_hasta'])
        : null;
    $lapsoFiltro = isset($entrada['lapso']) && trim((string) $entrada['lapso']) !== ''
        ? strtolower(trim((string) $entrada['lapso']))
        : (($fechaFiltro === null && $fechaDesde === null && $fechaHasta === null) ? 'hoy' : 'todas');
    $idEspecialidadFiltro = enteroPositivo($entrada['id_especialidad'] ?? null);
    $idMedicoFiltro = enteroPositivo($entrada['id_medico'] ?? null);
    $estadoFiltro = isset($entrada['estado']) && trim((string) $entrada['estado']) !== ''
        ? strtolower(trim((string) $entrada['estado']))
        : null;

    foreach (['fecha' => $fechaFiltro, 'fecha_desde' => $fechaDesde, 'fecha_hasta' => $fechaHasta] as $nombreCampo => $valorFecha) {
        if ($valorFecha !== null && !esFechaValida($valorFecha)) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'FECHA_INVALIDA',
                'mensaje' => "El parámetro $nombreCampo debe tener formato YYYY-MM-DD."
            ]);
        }
    }

    if ($fechaDesde !== null && $fechaHasta !== null && $fechaDesde > $fechaHasta) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'RANGO_FECHAS_INVALIDO',
            'mensaje' => 'La fecha inicial no puede ser mayor que la fecha final.'
        ]);
    }

    $estadosValidos = [
        'pendiente', 'confirmada', 'en_progreso', 'completada',
        'cancelada', 'inasistencia', 'programada', 'atendida', 'reagendada'
    ];
    if ($estadoFiltro !== null && !in_array($estadoFiltro, $estadosValidos, true)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'ESTADO_INVALIDO',
            'mensaje' => 'El estado seleccionado no es válido.'
        ]);
    }

    $condiciones = ['1 = 1'];
    $tipos = '';
    $parametros = [];

    if ($fechaFiltro !== null) {
        $condiciones[] = 'DATE(c.inicio) = ?';
        $tipos .= 's';
        $parametros[] = $fechaFiltro;
    } elseif ($fechaDesde !== null || $fechaHasta !== null) {
        if ($fechaDesde !== null) {
            $condiciones[] = 'DATE(c.inicio) >= ?';
            $tipos .= 's';
            $parametros[] = $fechaDesde;
        }
        if ($fechaHasta !== null) {
            $condiciones[] = 'DATE(c.inicio) <= ?';
            $tipos .= 's';
            $parametros[] = $fechaHasta;
        }
    } elseif ($lapsoFiltro === 'hoy') {
        $condiciones[] = 'DATE(c.inicio) = CURDATE()';
    } elseif ($lapsoFiltro === 'semana') {
        $condiciones[] = 'DATE(c.inicio) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 6 DAY)';
    } elseif ($lapsoFiltro === 'mes') {
        $condiciones[] = 'YEAR(c.inicio) = YEAR(CURDATE()) AND MONTH(c.inicio) = MONTH(CURDATE())';
    }

    if ($idEspecialidadFiltro !== null) {
        $condiciones[] = '(ta.id_especialidad = ? OR EXISTS (SELECT 1 FROM doctor_especialidad de2 WHERE de2.id_empleado = c.id_empleado AND de2.id_especialidad = ?))';
        $tipos .= 'ii';
        $parametros[] = $idEspecialidadFiltro;
        $parametros[] = $idEspecialidadFiltro;
    }

    if ($idMedicoFiltro !== null) {
        $condiciones[] = 'c.id_empleado = ?';
        $tipos .= 'i';
        $parametros[] = $idMedicoFiltro;
    }

    if ($estadoFiltro !== null) {
        if ($estadoFiltro === 'programada') {
            $condiciones[] = "c.estado IN ('pendiente', 'confirmada', 'en_progreso')";
        } elseif ($estadoFiltro === 'atendida') {
            $condiciones[] = "c.estado = 'completada'";
        } elseif ($estadoFiltro === 'reagendada') {
            $condiciones[] = 'c.reagendada = 1';
        } else {
            $condiciones[] = 'c.estado = ?';
            $tipos .= 's';
            $parametros[] = $estadoFiltro;
        }
    }

    $sqlCitas = "SELECT
                    c.id_cita,
                    DATE(c.inicio) AS fecha,
                    TIME_FORMAT(c.inicio, '%H:%i') AS hora,
                    TIME_FORMAT(c.fin, '%H:%i') AS hora_fin,
                    c.estado,
                    c.reagendada,
                    c.veces_reagendada,
                    c.inicio_anterior,
                    c.motivo,
                    pa.id_paciente,
                    CONCAT_WS(' ', pp.nombres, pp.apellido_paterno, pp.apellido_materno) AS paciente_nombre,
                    pp.curp AS paciente_curp,
                    pp.telefono_principal AS paciente_telefono,
                    pp.fecha_nacimiento AS paciente_fecha_nacimiento,
                    d.id_empleado AS id_medico,
                    CONCAT_WS(' ', pd.nombres, pd.apellido_paterno, pd.apellido_materno) AS medico_nombre,
                    ta.id_tipo_atencion,
                    ta.nombre AS tipo_atencion,
                    COALESCE(
                        e.nombre,
                        (SELECT GROUP_CONCAT(es.nombre ORDER BY es.nombre SEPARATOR ', ')
                         FROM doctor_especialidad de
                         INNER JOIN especialidad es ON es.id_especialidad = de.id_especialidad
                         WHERE de.id_empleado = d.id_empleado)
                    ) AS especialidad,
                    co.codigo AS consultorio_codigo,
                    co.nombre AS consultorio
                 FROM cita c
                 INNER JOIN paciente pa ON pa.id_paciente = c.id_paciente
                 INNER JOIN persona pp ON pp.id_persona = pa.id_persona
                 INNER JOIN doctor d ON d.id_empleado = c.id_empleado
                 INNER JOIN empleado em ON em.id_empleado = d.id_empleado
                 INNER JOIN persona pd ON pd.id_persona = em.id_persona
                 INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
                 LEFT JOIN especialidad e ON e.id_especialidad = ta.id_especialidad
                 LEFT JOIN consultorio co ON co.id_consultorio = c.id_consultorio
                 WHERE " . implode(' AND ', $condiciones) . "
                 ORDER BY c.inicio DESC";

    $stmtCitas = mysqli_prepare($conexion, $sqlCitas);
    if ($tipos !== '') {
        mysqli_stmt_bind_param($stmtCitas, $tipos, ...$parametros);
    }
    mysqli_stmt_execute($stmtCitas);
    $resCitas = mysqli_stmt_get_result($stmtCitas);

    $citas = [];
    while ($fila = mysqli_fetch_assoc($resCitas)) {
        $citas[] = [
            'id_cita' => (int) $fila['id_cita'],
            'fecha' => $fila['fecha'],
            'hora' => $fila['hora'],
            'hora_fin' => $fila['hora_fin'],
            'estado' => $fila['estado'],
            'estado_etiqueta' => etiquetaEstadoCita((string) $fila['estado']),
            'reagendada' => (int) ($fila['reagendada'] ?? 0) === 1,
            'veces_reagendada' => (int) ($fila['veces_reagendada'] ?? 0),
            'inicio_anterior' => $fila['inicio_anterior'],
            'motivo' => $fila['motivo'] ?: $fila['tipo_atencion'],
            'id_paciente' => (int) $fila['id_paciente'],
            'paciente' => trim((string) $fila['paciente_nombre']),
            'paciente_curp' => $fila['paciente_curp'] ?? '',
            'paciente_telefono' => $fila['paciente_telefono'] ?? '',
            'paciente_edad' => calcularEdad($fila['paciente_fecha_nacimiento']),
            'id_medico' => (int) $fila['id_medico'],
            'medico' => trim((string) $fila['medico_nombre']),
            'id_tipo_atencion' => (int) $fila['id_tipo_atencion'],
            'tipo_atencion' => $fila['tipo_atencion'],
            'especialidad' => $fila['especialidad'] ?? 'Medicina General',
            'consultorio' => $fila['consultorio'] ?? 'Por asignar',
            'consultorio_codigo' => $fila['consultorio_codigo'] ?? ''
        ];
    }
    mysqli_stmt_close($stmtCitas);

    // KPIs de resumen
    $resKpi = mysqli_query(
        $conexion,
        "SELECT
            (SELECT COUNT(*) FROM cita WHERE DATE(inicio) = CURDATE() AND estado NOT IN ('cancelada', 'inasistencia')) AS citas_hoy,
            (SELECT COUNT(*) FROM cita WHERE estado IN ('pendiente', 'confirmada', 'en_progreso')) AS programadas,
            (SELECT COUNT(*) FROM paciente WHERE estado = 'activo') AS pacientes,
            (SELECT COUNT(*) FROM doctor d INNER JOIN empleado em ON em.id_empleado = d.id_empleado WHERE em.estado = 'activo') AS medicos"
    );
    $kpi = mysqli_fetch_assoc($resKpi) ?: [];
    if ($resKpi) {
        mysqli_free_result($resKpi);
    }

    // Catálogo de especialidades activas
    $resEsp = mysqli_query(
        $conexion,
        "SELECT id_especialidad, nombre FROM especialidad WHERE activo = 1 ORDER BY nombre ASC"
    );
    $especialidades = [];
    if ($resEsp) {
        while ($e = mysqli_fetch_assoc($resEsp)) {
            $especialidades[] = [
                'id_especialidad' => (int) $e['id_especialidad'],
                'nombre' => (string) $e['nombre']
            ];
        }
        mysqli_free_result($resEsp);
    }

    // Catálogo de médicos activos con sus especialidades
    $resMed = mysqli_query(
        $conexion,
        "SELECT
            d.id_empleado,
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre,
            GROUP_CONCAT(DISTINCT e.nombre ORDER BY e.nombre SEPARATOR ', ') AS especialidad,
            GROUP_CONCAT(DISTINCT e.id_especialidad ORDER BY e.id_especialidad SEPARATOR ',') AS especialidad_ids
         FROM doctor d
         INNER JOIN empleado em ON em.id_empleado = d.id_empleado
         INNER JOIN persona p ON p.id_persona = em.id_persona
         LEFT JOIN doctor_especialidad de ON de.id_empleado = d.id_empleado
         LEFT JOIN especialidad e ON e.id_especialidad = de.id_especialidad
         WHERE em.estado = 'activo'
         GROUP BY d.id_empleado, p.nombres, p.apellido_paterno, p.apellido_materno
         ORDER BY p.nombres ASC, p.apellido_paterno ASC"
    );
    $medicos = [];
    if ($resMed) {
        while ($m = mysqli_fetch_assoc($resMed)) {
            $medicos[] = [
                'id_empleado' => (int) $m['id_empleado'],
                'nombre' => trim((string) $m['nombre']),
                'especialidad' => $m['especialidad'] ?? 'Medicina General',
                'especialidad_ids' => $m['especialidad_ids'] !== null && $m['especialidad_ids'] !== ''
                    ? array_map('intval', explode(',', (string) $m['especialidad_ids']))
                    : []
            ];
        }
        mysqli_free_result($resMed);
    }

    // Catálogo de tipos de atención activos
    $resTa = mysqli_query(
        $conexion,
        "SELECT id_tipo_atencion, id_especialidad, nombre, duracion_minutos, costo_base
         FROM tipo_atencion
         WHERE activo = 1
         ORDER BY orden ASC, nombre ASC"
    );
    $tiposAtencion = [];
    if ($resTa) {
        while ($t = mysqli_fetch_assoc($resTa)) {
            $tiposAtencion[] = [
                'id_tipo_atencion' => (int) $t['id_tipo_atencion'],
                'id_especialidad' => $t['id_especialidad'] !== null ? (int) $t['id_especialidad'] : null,
                'nombre' => (string) $t['nombre'],
                'duracion_minutos' => (int) $t['duracion_minutos'],
                'costo_base' => $t['costo_base'] !== null ? (float) $t['costo_base'] : null
            ];
        }
        mysqli_free_result($resTa);
    }

    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'usuario' => [
            'id_usuario' => $contexto['id_usuario'],
            'nombre' => $contexto['nombre_completo'],
            'roles' => $contexto['roles']
        ],
        'resumen' => [
            'citas_hoy' => (int) ($kpi['citas_hoy'] ?? 0),
            'programadas' => (int) ($kpi['programadas'] ?? 0),
            'pacientes' => (int) ($kpi['pacientes'] ?? 0),
            'medicos' => (int) ($kpi['medicos'] ?? 0)
        ],
        'filtros' => [
            'fecha' => $fechaFiltro,
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'lapso' => $lapsoFiltro,
            'id_especialidad' => $idEspecialidadFiltro,
            'id_medico' => $idMedicoFiltro,
            'estado' => $estadoFiltro
        ],
        'especialidades' => $especialidades,
        'medicos' => $medicos,
        'tipos_atencion' => $tiposAtencion,
        'total_citas' => count($citas),
        'citas' => $citas
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en agenda_general.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar la agenda general.'
    ]);
}
