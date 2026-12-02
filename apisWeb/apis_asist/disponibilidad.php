<?php
declare(strict_types=1);

/**
 * API: Disponibilidad detallada de horarios por médico y fecha (GET)
 * Ruta: apisWeb/apis_asist/disponibilidad.php
 * Roles permitidos: asistente, administrador y medico (el médico solo consulta su propio id_empleado).
 * Devuelve todos los espacios de la jornada del médico en una fecha:
 *  - disponible (espacio libre para agendar o reagendar)
 *  - ocupado (incluye información de la cita y del paciente, + indicador reagendada)
 *  - bloqueado (incluye motivo del bloqueo de horario)
 * Conexión: Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador', 'medico'], $entrada);
    $esSoloMedico = in_array('medico', $contexto['roles'], true)
        && !in_array('administrador', $contexto['roles'], true)
        && !in_array('asistente', $contexto['roles'], true);

    $idEmpleado = $esSoloMedico
        ? (int) $contexto['id_empleado']
        : enteroPositivo($entrada['id_medico'] ?? ($entrada['id_empleado'] ?? null));

    $fecha = isset($entrada['fecha']) && trim((string) $entrada['fecha']) !== ''
        ? trim((string) $entrada['fecha'])
        : date('Y-m-d');
    $excluirIdCita = enteroPositivo($entrada['excluir_cita'] ?? null);

    if ($idEmpleado === null || $idEmpleado <= 0) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'MEDICO_REQUERIDO',
            'mensaje' => 'Selecciona un médico para consultar su disponibilidad.'
        ]);
    }

    if (!esFechaValida($fecha)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'FECHA_INVALIDA',
            'mensaje' => 'La fecha debe tener formato YYYY-MM-DD.'
        ]);
    }

    // 1. Datos del médico
    $stmtMed = mysqli_prepare(
        $conexion,
        "SELECT
            d.id_empleado,
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre,
            GROUP_CONCAT(DISTINCT e.nombre ORDER BY e.nombre SEPARATOR ', ') AS especialidades
         FROM doctor d
         INNER JOIN empleado em ON em.id_empleado = d.id_empleado
         INNER JOIN persona p ON p.id_persona = em.id_persona
         LEFT JOIN doctor_especialidad de ON de.id_empleado = d.id_empleado
         LEFT JOIN especialidad e ON e.id_especialidad = de.id_especialidad
         WHERE d.id_empleado = ? AND em.estado = 'activo'
         GROUP BY d.id_empleado, p.nombres, p.apellido_paterno, p.apellido_materno
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmtMed, 'i', $idEmpleado);
    mysqli_stmt_execute($stmtMed);
    $medico = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtMed));
    mysqli_stmt_close($stmtMed);

    if (!$medico) {
        cerrarBD($conexion);
        responderJson(404, [
            'exito' => false,
            'codigo' => 'MEDICO_NO_ENCONTRADO',
            'mensaje' => 'No se encontró el médico activo solicitado.'
        ]);
    }

    $fechaObj = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
    $diaSemana = (int) $fechaObj->format('N'); // 1=Lun .. 7=Dom
    $inicioDia = $fecha . ' 00:00:00';
    $finDia = $fechaObj->modify('+1 day')->format('Y-m-d') . ' 00:00:00';

    // 2. Horarios regulares del médico ese día
    $stmtHor = mysqli_prepare(
        $conexion,
        "SELECT
            h.id_horario,
            h.id_consultorio,
            h.hora_inicio,
            h.hora_fin,
            h.intervalo_minutos,
            co.codigo AS consultorio_codigo,
            co.nombre AS consultorio_nombre
         FROM horario_atencion h
         LEFT JOIN consultorio co ON co.id_consultorio = h.id_consultorio
         WHERE h.id_empleado = ?
           AND h.dia_semana = ?
           AND h.activo = 1
           AND h.vigencia_desde <= ?
           AND (h.vigencia_hasta IS NULL OR h.vigencia_hasta >= ?)
           AND (h.id_consultorio IS NULL OR co.activo = 1)
         ORDER BY h.hora_inicio ASC, h.id_consultorio ASC"
    );
    mysqli_stmt_bind_param($stmtHor, 'iiss', $idEmpleado, $diaSemana, $fecha, $fecha);
    mysqli_stmt_execute($stmtHor);
    $resHor = mysqli_stmt_get_result($stmtHor);
    $horarios = [];
    $consultoriosIds = [];
    while ($h = mysqli_fetch_assoc($resHor)) {
        $horarios[] = $h;
        if ($h['id_consultorio'] !== null) {
            $consultoriosIds[(int) $h['id_consultorio']] = true;
        }
    }
    mysqli_stmt_close($stmtHor);

    // Días de atención activos del médico (ISO-8601: 1=Lun .. 7=Dom)
    $stmtDias = mysqli_prepare(
        $conexion,
        "SELECT DISTINCT h.dia_semana
         FROM horario_atencion h
         LEFT JOIN consultorio co ON co.id_consultorio = h.id_consultorio
         WHERE h.id_empleado = ?
           AND h.activo = 1
           AND (h.vigencia_hasta IS NULL OR h.vigencia_hasta >= CURDATE())
           AND (h.id_consultorio IS NULL OR co.activo = 1)
         ORDER BY h.dia_semana ASC"
    );
    mysqli_stmt_bind_param($stmtDias, 'i', $idEmpleado);
    mysqli_stmt_execute($stmtDias);
    $resDias = mysqli_stmt_get_result($stmtDias);
    $diasAtencion = [];
    while ($dRow = mysqli_fetch_assoc($resDias)) {
        $diasAtencion[] = (int) $dRow['dia_semana'];
    }
    mysqli_stmt_close($stmtDias);

    // 3. Citas del día (del médico o en alguno de sus consultorios asignados)
    // Solo estados que efectivamente ocupan el bloque (cancelada e inasistencia dejan libre el horario)
    $stmtCitas = mysqli_prepare(
        $conexion,
        "SELECT
            c.id_cita,
            c.id_empleado,
            c.id_consultorio,
            c.inicio,
            c.fin,
            TIME_FORMAT(c.inicio, '%H:%i') AS hora_inicio,
            TIME_FORMAT(c.fin, '%H:%i') AS hora_fin,
            c.estado,
            c.reagendada,
            c.veces_reagendada,
            c.inicio_anterior,
            c.motivo,
            c.notas_internas,
            pa.id_paciente,
            CONCAT_WS(' ', pp.nombres, pp.apellido_paterno, pp.apellido_materno) AS paciente_nombre,
            pp.curp AS paciente_curp,
            pp.telefono_principal AS paciente_telefono,
            pp.fecha_nacimiento AS paciente_fecha_nacimiento,
            ta.nombre AS tipo_atencion,
            co.nombre AS consultorio_nombre
         FROM cita c
         INNER JOIN paciente pa ON pa.id_paciente = c.id_paciente
         INNER JOIN persona pp ON pp.id_persona = pa.id_persona
         INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
         LEFT JOIN consultorio co ON co.id_consultorio = c.id_consultorio
         WHERE c.inicio < ? AND c.fin > ?
           AND c.estado IN ('pendiente', 'confirmada', 'en_progreso', 'completada')
         ORDER BY c.inicio ASC"
    );
    mysqli_stmt_bind_param($stmtCitas, 'ss', $finDia, $inicioDia);
    mysqli_stmt_execute($stmtCitas);
    $resCitas = mysqli_stmt_get_result($stmtCitas);
    $citasDia = [];
    while ($c = mysqli_fetch_assoc($resCitas)) {
        $esDelMedico = (int) $c['id_empleado'] === $idEmpleado;
        $esMismoCons = $c['id_consultorio'] !== null && isset($consultoriosIds[(int) $c['id_consultorio']]);
        if ($esDelMedico || $esMismoCons) {
            $citasDia[] = $c;
        }
    }
    mysqli_stmt_close($stmtCitas);

    // 4. Bloqueos de horario que intersectan esta fecha
    $stmtBloq = mysqli_prepare(
        $conexion,
        "SELECT
            id_bloqueo,
            id_empleado,
            id_consultorio,
            inicio,
            fin,
            motivo
         FROM bloqueo_horario
         WHERE inicio < ? AND fin > ?
         ORDER BY inicio ASC"
    );
    mysqli_stmt_bind_param($stmtBloq, 'ss', $finDia, $inicioDia);
    mysqli_stmt_execute($stmtBloq);
    $resBloq = mysqli_stmt_get_result($stmtBloq);
    $bloqueosDia = [];
    while ($b = mysqli_fetch_assoc($resBloq)) {
        $bloqueosDia[] = $b;
    }
    mysqli_stmt_close($stmtBloq);
    cerrarBD($conexion);

    // 5. Construir cuadrícula ordenada de espacios (disponible / ocupado / bloqueado)
    $espacios = [];
    $vistos = [];
    $contDisponibles = 0;
    $contOcupados = 0;
    $contBloqueados = 0;

    foreach ($horarios as $h) {
        $intervalo = max(15, (int) ($h['intervalo_minutos'] ?? 30));
        $idCons = $h['id_consultorio'] !== null ? (int) $h['id_consultorio'] : null;
        $consNombre = (string) ($h['consultorio_nombre'] ?? 'Consultorio asignado');
        $consCodigo = (string) ($h['consultorio_codigo'] ?? '');

        $cursor = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fecha . ' ' . $h['hora_inicio']);
        $limite = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $fecha . ' ' . $h['hora_fin']);
        if (!$cursor || !$limite) {
            continue;
        }

        while ($cursor < $limite) {
            $finSlot = $cursor->modify('+' . $intervalo . ' minutes');
            if ($finSlot > $limite) {
                break;
            }

            $inicioStr = $cursor->format('Y-m-d H:i:s');
            $finStr = $finSlot->format('Y-m-d H:i:s');
            $clave = $inicioStr . '|' . ($idCons ?? 0);

            if (!isset($vistos[$clave])) {
                $vistos[$clave] = true;

                // Revisar si alguna cita ocupa este espacio (priorizando las del propio médico)
                $citaEncontrada = null;
                $ocupadoOtroMedicoCons = false;
                foreach ($citasDia as $c) {
                    if ($c['inicio'] < $finStr && $c['fin'] > $inicioStr) {
                        if ((int) $c['id_empleado'] === $idEmpleado) {
                            $citaEncontrada = $c;
                            break;
                        }
                        if ($idCons !== null && (int) ($c['id_consultorio'] ?? 0) === $idCons) {
                            $ocupadoOtroMedicoCons = true;
                        }
                    }
                }

                // Revisar si algún bloqueo afecta este espacio
                $bloqueoEncontrado = null;
                foreach ($bloqueosDia as $b) {
                    if ($b['inicio'] < $finStr && $b['fin'] > $inicioStr) {
                        if ((int) $b['id_empleado'] === $idEmpleado
                            || ($idCons !== null && (int) ($b['id_consultorio'] ?? 0) === $idCons)) {
                            $bloqueoEncontrado = $b;
                            break;
                        }
                    }
                }

                 $item = [
                     'hora' => $cursor->format('H:i'),
                     'hora_fin' => $finSlot->format('H:i'),
                     'inicio' => $inicioStr,
                     'fin' => $finStr,
                     'id_consultorio' => $idCons,
                     'consultorio' => $consNombre,
                     'consultorio_codigo' => $consCodigo,
                     'estado_espacio' => 'disponible',
                     'es_cita_actual' => false,
                     'cita' => null,
                     'bloqueo' => null
                 ];

                 if ($citaEncontrada !== null) {
                     $esCitaActual = ($excluirIdCita !== null && (int) $citaEncontrada['id_cita'] === $excluirIdCita);
                     $item['es_cita_actual'] = $esCitaActual;
                     $item['estado_espacio'] = $esCitaActual ? 'actual' : 'ocupado';
                     $item['cita'] = [
                         'id_cita' => (int) $citaEncontrada['id_cita'],
                         'id_paciente' => (int) $citaEncontrada['id_paciente'],
                         'paciente' => trim((string) $citaEncontrada['paciente_nombre']),
                         'curp' => $citaEncontrada['paciente_curp'] ?? '',
                         'telefono' => $citaEncontrada['paciente_telefono'] ?? '—',
                         'edad' => calcularEdad($citaEncontrada['paciente_fecha_nacimiento']),
                         'tipo_atencion' => (string) $citaEncontrada['tipo_atencion'],
                         'motivo' => (string) ($citaEncontrada['motivo'] ?: $citaEncontrada['tipo_atencion']),
                         'estado' => (string) $citaEncontrada['estado'],
                         'estado_etiqueta' => etiquetaEstadoCita((string) $citaEncontrada['estado']),
                         'reagendada' => (int) ($citaEncontrada['reagendada'] ?? 0) === 1,
                         'veces_reagendada' => (int) ($citaEncontrada['veces_reagendada'] ?? 0),
                         'inicio_anterior' => $citaEncontrada['inicio_anterior'],
                         'notas_internas' => $esSoloMedico ? (string) ($citaEncontrada['notas_internas'] ?? '') : null
                     ];
                     if ($esCitaActual) {
                         $contDisponibles++;
                     } else {
                         $contOcupados++;
                     }
                 } elseif ($bloqueoEncontrado !== null) {
                    $item['estado_espacio'] = 'bloqueado';
                    $item['bloqueo'] = [
                        'id_bloqueo' => (int) $bloqueoEncontrado['id_bloqueo'],
                        'inicio' => (string) $bloqueoEncontrado['inicio'],
                        'fin' => (string) $bloqueoEncontrado['fin'],
                        'motivo' => (string) ($bloqueoEncontrado['motivo'] ?: 'Horario bloqueado')
                    ];
                    $contBloqueados++;
                } elseif ($ocupadoOtroMedicoCons) {
                    $item['estado_espacio'] = 'bloqueado';
                    $item['bloqueo'] = [
                        'id_bloqueo' => 0,
                        'inicio' => $inicioStr,
                        'fin' => $finStr,
                        'motivo' => 'Consultorio ocupado por otro médico'
                    ];
                    $contBloqueados++;
                } else {
                    $contDisponibles++;
                }

                $espacios[] = $item;
            }

            $cursor = $cursor->modify('+' . $intervalo . ' minutes');
        }
    }

    usort($espacios, static function (array $a, array $b): int {
        return strcmp($a['inicio'], $b['inicio']);
    });

    responderJson(200, [
        'exito' => true,
        'fecha' => $fecha,
        'dia_semana' => $diaSemana,
        'dias_atencion' => $diasAtencion,
        'medico' => [
            'id_empleado' => (int) $medico['id_empleado'],
            'nombre' => trim((string) $medico['nombre']),
            'especialidades' => $medico['especialidades'] ?? 'Medicina General'
        ],
        'resumen_espacios' => [
            'total' => count($espacios),
            'disponibles' => $contDisponibles,
            'ocupados' => $contOcupados,
            'bloqueados' => $contBloqueados
        ],
        'espacios' => $espacios
    ]);
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    error_log('Error en apis_asist/disponibilidad.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al consultar la disponibilidad del médico.'
    ]);
}
