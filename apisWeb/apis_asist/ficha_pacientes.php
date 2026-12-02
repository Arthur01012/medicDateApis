<?php
declare(strict_types=1);

/**
 * API: Pacientes y ficha completa para Asistente / Administrador (GET)
 * Ruta: apisWeb/apis_asist/ficha_pacientes.php
 * Soporta visualización/búsqueda por CURP, datos generales tipo Escritorio v1,
 * domicilio (municipio de Hidalgo), alergias, notas médicas e historial de citas.
 * Conexión: Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['GET']);

function obtenerCatalogoMunicipios(mysqli $conexion): array
{
    $res = mysqli_query(
        $conexion,
        "SELECT id_municipio, nombre, estado, codigo_postal
         FROM municipio
         ORDER BY nombre ASC"
    );
    $lista = [];
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $lista[] = [
                'id_municipio' => (int) $row['id_municipio'],
                'nombre' => (string) $row['nombre'],
                'estado' => (string) $row['estado'],
                'codigo_postal' => $row['codigo_postal'] ?? ''
            ];
        }
        mysqli_free_result($res);
    }
    return $lista;
}

function construirResumenDomicilio(array $fila): string
{
    $partes = [];
    $calleNum = trim((string) ($fila['calle'] ?? '') . ' ' . (string) ($fila['numero'] ?? ''));
    if ($calleNum !== '') {
        $partes[] = $calleNum;
    }
    if (!empty($fila['colonia'])) {
        $partes[] = 'Col. ' . trim((string) $fila['colonia']);
    }
    if (!empty($fila['localidad'])) {
        $partes[] = trim((string) $fila['localidad']);
    }
    if (!empty($fila['municipio_nombre'])) {
        $partes[] = trim((string) $fila['municipio_nombre']);
    }
    if (!empty($fila['codigo_postal'])) {
        $partes[] = 'C.P. ' . trim((string) $fila['codigo_postal']);
    }
    return implode(', ', $partes);
}

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador'], $entrada, 'ver_pacientes_asistente');

    $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);

    // =========================================================================
    // MODO FICHA INDIVIDUAL DEL PACIENTE (DATOS COMPLETOS + HISTORIAL DE CITAS)
    // =========================================================================
    if ($idPaciente !== null) {
        $stmt = mysqli_prepare(
            $conexion,
            "SELECT
                pa.id_paciente,
                pa.id_persona,
                pa.alergias,
                pa.notas_medicas,
                pa.estado,
                pa.fecha_registro,
                p.nombres,
                p.apellido_paterno,
                p.apellido_materno,
                p.curp,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                p.fecha_nacimiento,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.correo_contacto,
                p.telefono_principal AS telefono,
                p.telefono_secundario,
                d.id_direccion,
                d.calle,
                d.numero,
                d.colonia,
                d.localidad,
                d.id_municipio,
                d.codigo_postal,
                d.referencia,
                m.nombre AS municipio_nombre
             FROM paciente pa
             INNER JOIN persona p ON p.id_persona = pa.id_persona
             LEFT JOIN usuario u ON u.id_persona = p.id_persona
             LEFT JOIN direccion d ON d.id_direccion = (
                 SELECT MAX(d2.id_direccion) FROM direccion d2 WHERE d2.id_persona = p.id_persona
             )
             LEFT JOIN municipio m ON m.id_municipio = d.id_municipio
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

        // Citas del paciente SIN notas_internas (privacidad clínica)
        $stmtCitas = mysqli_prepare(
            $conexion,
            "SELECT
                c.id_cita,
                c.id_empleado,
                DATE(c.inicio) AS fecha,
                TIME_FORMAT(c.inicio, '%H:%i') AS hora,
                TIME_FORMAT(c.fin, '%H:%i') AS hora_fin,
                c.estado,
                c.reagendada,
                c.veces_reagendada,
                c.inicio_anterior,
                c.motivo_reagendamiento,
                c.motivo,
                c.motivo_cancelacion,
                CONCAT_WS(' ', pd.nombres, pd.apellido_paterno, pd.apellido_materno) AS medico,
                ta.nombre AS tipo_atencion,
                co.nombre AS consultorio
             FROM cita c
             INNER JOIN doctor d ON d.id_empleado = c.id_empleado
             INNER JOIN empleado em ON em.id_empleado = d.id_empleado
             INNER JOIN persona pd ON pd.id_persona = em.id_persona
             INNER JOIN tipo_atencion ta ON ta.id_tipo_atencion = c.id_tipo_atencion
             LEFT JOIN consultorio co ON co.id_consultorio = c.id_consultorio
             WHERE c.id_paciente = ?
             ORDER BY c.inicio DESC"
        );
        mysqli_stmt_bind_param($stmtCitas, 'i', $idPaciente);
        mysqli_stmt_execute($stmtCitas);
        $resCitas = mysqli_stmt_get_result($stmtCitas);

        $citas = [];
        $totalCanceladas = 0;
        $totalInasistencias = 0;
        $totalCompletadas = 0;
        while ($c = mysqli_fetch_assoc($resCitas)) {
            if ($c['estado'] === 'cancelada') {
                $totalCanceladas++;
            } elseif ($c['estado'] === 'inasistencia') {
                $totalInasistencias++;
            } elseif ($c['estado'] === 'completada') {
                $totalCompletadas++;
            }
            $citas[] = [
                'id_cita' => (int) $c['id_cita'],
                'id_empleado' => (int) $c['id_empleado'],
                'fecha' => $c['fecha'],
                'hora' => $c['hora'],
                'hora_fin' => $c['hora_fin'],
                'estado' => $c['estado'],
                'estado_etiqueta' => etiquetaEstadoCita((string) $c['estado']),
                'reagendada' => ((int) ($c['reagendada'] ?? 0)) === 1,
                'veces_reagendada' => (int) ($c['veces_reagendada'] ?? 0),
                'inicio_anterior' => $c['inicio_anterior'],
                'motivo_reagendamiento' => $c['motivo_reagendamiento'] ?? '',
                'motivo' => $c['motivo'] ?? '',
                'motivo_cancelacion' => $c['motivo_cancelacion'] ?? '',
                'medico' => trim((string) $c['medico']),
                'tipo_atencion' => $c['tipo_atencion'],
                'consultorio' => $c['consultorio'] ?? 'Por asignar'
            ];
        }
        mysqli_stmt_close($stmtCitas);

        $municipios = obtenerCatalogoMunicipios($conexion);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'solo_lectura' => false,
            'paciente' => [
                'id_paciente' => (int) $paciente['id_paciente'],
                'id_persona' => (int) $paciente['id_persona'],
                'nombres' => (string) $paciente['nombres'],
                'apellido_paterno' => (string) $paciente['apellido_paterno'],
                'apellido_materno' => (string) ($paciente['apellido_materno'] ?? ''),
                'nombre' => trim((string) $paciente['nombre_completo']),
                'curp' => (string) ($paciente['curp'] ?? ''),
                'correo' => $paciente['correo'] ?? '',
                'correo_contacto' => $paciente['correo_contacto'] ?? '',
                'telefono' => $paciente['telefono'] ?? '',
                'telefono_secundario' => $paciente['telefono_secundario'] ?? '',
                'fecha_nacimiento' => $paciente['fecha_nacimiento'],
                'edad' => calcularEdad($paciente['fecha_nacimiento']),
                'alergias' => (string) ($paciente['alergias'] ?? ''),
                'notas_medicas' => (string) ($paciente['notas_medicas'] ?? ''),
                'estado' => (string) $paciente['estado'],
                'fecha_registro' => $paciente['fecha_registro'],
                'direccion' => [
                    'id_direccion' => $paciente['id_direccion'] !== null ? (int) $paciente['id_direccion'] : null,
                    'calle' => (string) ($paciente['calle'] ?? ''),
                    'numero' => (string) ($paciente['numero'] ?? ''),
                    'colonia' => (string) ($paciente['colonia'] ?? ''),
                    'localidad' => (string) ($paciente['localidad'] ?? ''),
                    'id_municipio' => $paciente['id_municipio'] !== null ? (int) $paciente['id_municipio'] : null,
                    'municipio' => (string) ($paciente['municipio_nombre'] ?? ''),
                    'codigo_postal' => (string) ($paciente['codigo_postal'] ?? ''),
                    'referencia' => (string) ($paciente['referencia'] ?? ''),
                    'resumen' => construirResumenDomicilio($paciente)
                ]
            ],
            'resumen_citas' => [
                'total' => count($citas),
                'completadas' => $totalCompletadas,
                'canceladas' => $totalCanceladas,
                'inasistencias' => $totalInasistencias
            ],
            'total_citas' => count($citas),
            'citas' => $citas,
            'municipios' => $municipios
        ]);
    }

    // =========================================================================
    // MODO LISTADO DE PACIENTES CON BÚSQUEDA POR CURP, NOMBRE, MUNICIPIO O TEL.
    // =========================================================================
    $busqueda = isset($entrada['busqueda']) ? trim((string) $entrada['busqueda']) : '';
    $estadoFiltro = isset($entrada['estado']) ? strtolower(trim((string) $entrada['estado'])) : 'activo';

    $condiciones = [];
    $tipos = '';
    $parametros = [];

    if ($estadoFiltro === 'activo' || $estadoFiltro === 'inactivo') {
        $condiciones[] = 'pa.estado = ?';
        $tipos .= 's';
        $parametros[] = $estadoFiltro;
    }

    if ($busqueda !== '') {
        $patron = '%' . $busqueda . '%';
        $condiciones[] = "(
            COALESCE(p.curp, '') LIKE ?
            OR CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) LIKE ?
            OR COALESCE(p.correo_contacto, u.correo_acceso, '') LIKE ?
            OR COALESCE(p.telefono_principal, '') LIKE ?
            OR COALESCE(m.nombre, '') LIKE ?
            OR COALESCE(d.localidad, '') LIKE ?
        )";
        $tipos .= 'ssssss';
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
        $parametros[] = $patron;
    }

    $whereSql = count($condiciones) > 0 ? ('WHERE ' . implode(' AND ', $condiciones)) : '';

    $sql = "SELECT
                pa.id_paciente,
                pa.id_persona,
                pa.estado,
                pa.alergias,
                pa.notas_medicas,
                p.nombres,
                p.apellido_paterno,
                p.apellido_materno,
                p.curp,
                CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
                COALESCE(p.correo_contacto, u.correo_acceso) AS correo,
                p.telefono_principal AS telefono,
                p.telefono_secundario,
                p.fecha_nacimiento,
                d.calle,
                d.numero,
                d.colonia,
                d.localidad,
                d.id_municipio,
                d.codigo_postal,
                d.referencia,
                m.nombre AS municipio_nombre,
                (SELECT COUNT(*) FROM cita c WHERE c.id_paciente = pa.id_paciente) AS total_citas,
                (SELECT COUNT(*) FROM cita c WHERE c.id_paciente = pa.id_paciente AND c.estado = 'cancelada') AS citas_canceladas,
                (SELECT COUNT(*) FROM cita c WHERE c.id_paciente = pa.id_paciente AND c.estado = 'inasistencia') AS citas_inasistencia
            FROM paciente pa
            INNER JOIN persona p ON p.id_persona = pa.id_persona
            LEFT JOIN usuario u ON u.id_persona = p.id_persona
            LEFT JOIN direccion d ON d.id_direccion = (
                SELECT MAX(d2.id_direccion) FROM direccion d2 WHERE d2.id_persona = p.id_persona
            )
            LEFT JOIN municipio m ON m.id_municipio = d.id_municipio
            {$whereSql}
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
            'id_persona' => (int) $fila['id_persona'],
            'nombres' => (string) $fila['nombres'],
            'apellido_paterno' => (string) $fila['apellido_paterno'],
            'apellido_materno' => (string) ($fila['apellido_materno'] ?? ''),
            'nombre' => trim((string) $fila['nombre_completo']),
            'curp' => (string) ($fila['curp'] ?? ''),
            'correo' => $fila['correo'] ?? '—',
            'telefono' => $fila['telefono'] ?? '—',
            'telefono_secundario' => $fila['telefono_secundario'] ?? '',
            'fecha_nacimiento' => $fila['fecha_nacimiento'],
            'edad' => calcularEdad($fila['fecha_nacimiento']),
            'alergias' => (string) ($fila['alergias'] ?? ''),
            'notas_medicas' => (string) ($fila['notas_medicas'] ?? ''),
            'estado' => (string) $fila['estado'],
            'calle' => (string) ($fila['calle'] ?? ''),
            'numero' => (string) ($fila['numero'] ?? ''),
            'colonia' => (string) ($fila['colonia'] ?? ''),
            'localidad' => (string) ($fila['localidad'] ?? ''),
            'id_municipio' => $fila['id_municipio'] !== null ? (int) $fila['id_municipio'] : null,
            'municipio' => (string) ($fila['municipio_nombre'] ?? ''),
            'codigo_postal' => (string) ($fila['codigo_postal'] ?? ''),
            'referencia' => (string) ($fila['referencia'] ?? ''),
            'domicilio' => construirResumenDomicilio($fila),
            'total_citas' => (int) $fila['total_citas'],
            'citas_canceladas' => (int) $fila['citas_canceladas'],
            'citas_inasistencia' => (int) $fila['citas_inasistencia']
        ];
    }
    mysqli_stmt_close($stmt);

    $municipios = obtenerCatalogoMunicipios($conexion);
    cerrarBD($conexion);

    responderJson(200, [
        'exito' => true,
        'solo_lectura' => false,
        'usuario' => [
            'id_usuario' => $contexto['id_usuario'],
            'nombre' => $contexto['nombre_completo']
        ],
        'busqueda' => $busqueda,
        'estado_filtro' => $estadoFiltro,
        'total_pacientes' => count($pacientes),
        'pacientes' => $pacientes,
        'municipios' => $municipios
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
