<?php
declare(strict_types=1);

/**
 * API: Alta y actualización de pacientes (Asistente / Administrador - POST)
 * Ruta: apisWeb/apis_asist/gestionar_paciente.php
 * Paridad funcional con Escritorio v1 (frmRegistrarPaciente / clsPaciente):
 *  - Datos personales + CURP (18 caracteres, único en persona)
 *  - Domicilio completo (calle, número, colonia, localidad, municipio de Hidalgo, C.P., referencia)
 *  - Alergias y notas médicas iniciales
 * Conexión: Procedimental (mysqli_*).
 */

require_once __DIR__ . '/../config/api_helper.php';

inicializarApiWeb(['POST']);

try {
    $conexion = conectarBD();
    $entrada = leerEntradaApi();

    $contexto = validarUsuarioPorRol($conexion, ['asistente', 'administrador'], $entrada, 'gestionar_pacientes_asistente');
    $idUsuario = (int) $contexto['id_usuario'];
    $accion = strtolower(trim((string) ($entrada['accion'] ?? 'guardar')));

    // =========================================================================
    // 1. CAMBIAR ESTADO DE PACIENTE (activo / inactivo)
    // =========================================================================
    if ($accion === 'cambiar_estado') {
        $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);
        $estadoNuevo = strtolower(trim((string) ($entrada['estado'] ?? '')));
        if ($idPaciente === null || !in_array($estadoNuevo, ['activo', 'inactivo'], true)) {
            cerrarBD($conexion);
            responderJson(422, [
                'exito' => false,
                'codigo' => 'DATOS_INVALIDOS',
                'mensaje' => 'Indica un paciente válido y estado activo o inactivo.'
            ]);
        }

        $stmt = mysqli_prepare($conexion, "UPDATE paciente SET estado = ? WHERE id_paciente = ?");
        mysqli_stmt_bind_param($stmt, 'si', $estadoNuevo, $idPaciente);
        mysqli_stmt_execute($stmt);
        $afectadas = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);

        if ($afectadas < 0) {
            cerrarBD($conexion);
            responderJson(500, [
                'exito' => false,
                'codigo' => 'ERROR_ACTUALIZAR',
                'mensaje' => 'No se pudo actualizar el estado del paciente.'
            ]);
        }

        registrarAuditoria($conexion, $idUsuario, 'pacientes_asistente', 'cambiar_estado_paciente', 'paciente', (string) $idPaciente, 'correcto', 'Estado cambiado a ' . $estadoNuevo);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Estado del paciente actualizado correctamente.',
            'id_paciente' => $idPaciente,
            'estado' => $estadoNuevo
        ]);
    }

    // =========================================================================
    // 2. CREAR O ACTUALIZAR PACIENTE (persona + paciente + direccion)
    // =========================================================================
    if ($accion !== 'guardar') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'ACCION_INVALIDA',
            'mensaje' => 'Acción no reconocida. Usa: guardar o cambiar_estado.'
        ]);
    }

    $idPaciente = enteroPositivo($entrada['id_paciente'] ?? null);
    $nombres = trim((string) ($entrada['nombres'] ?? ''));
    $apellidoPaterno = trim((string) ($entrada['apellido_paterno'] ?? ''));
    $apellidoMaterno = trim((string) ($entrada['apellido_materno'] ?? ''));
    $curp = strtoupper(trim((string) ($entrada['curp'] ?? '')));
    $fechaNacimiento = trim((string) ($entrada['fecha_nacimiento'] ?? ''));
    $telefonoPrincipal = trim((string) ($entrada['telefono_principal'] ?? ($entrada['telefono'] ?? '')));
    $telefonoSecundario = trim((string) ($entrada['telefono_secundario'] ?? ''));
    $correoContacto = trim((string) ($entrada['correo_contacto'] ?? ($entrada['correo'] ?? '')));
    $alergias = trim((string) ($entrada['alergias'] ?? ''));
    $notasMedicas = trim((string) ($entrada['notas_medicas'] ?? ''));
    $estado = strtolower(trim((string) ($entrada['estado'] ?? 'activo')));

    // Datos de domicilio
    $calle = trim((string) ($entrada['calle'] ?? ''));
    $numero = trim((string) ($entrada['numero'] ?? ''));
    $colonia = trim((string) ($entrada['colonia'] ?? ''));
    $localidad = trim((string) ($entrada['localidad'] ?? ''));
    $idMunicipio = enteroPositivo($entrada['id_municipio'] ?? null);
    $codigoPostal = trim((string) ($entrada['codigo_postal'] ?? ''));
    $referencia = trim((string) ($entrada['referencia'] ?? ''));

    if ($nombres === '' || $apellidoPaterno === '') {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CAMPOS_REQUERIDOS',
            'mensaje' => 'El nombre y el apellido paterno del paciente son obligatorios.'
        ]);
    }

    if ($curp !== '' && preg_match('/^[A-Z0-9]{18}$/', $curp) !== 1) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CURP_INVALIDA',
            'mensaje' => 'La CURP debe tener exactamente 18 caracteres alfanuméricos en mayúsculas.'
        ]);
    }

    if ($fechaNacimiento !== '' && !esFechaValida($fechaNacimiento)) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'FECHA_NACIMIENTO_INVALIDA',
            'mensaje' => 'La fecha de nacimiento debe tener formato YYYY-MM-DD.'
        ]);
    }

    if ($correoContacto !== '' && filter_var($correoContacto, FILTER_VALIDATE_EMAIL) === false) {
        cerrarBD($conexion);
        responderJson(422, [
            'exito' => false,
            'codigo' => 'CORREO_INVALIDO',
            'mensaje' => 'El correo de contacto no tiene un formato válido.'
        ]);
    }

    if (!in_array($estado, ['activo', 'inactivo'], true)) {
        $estado = 'activo';
    }

    $apMatDb = $apellidoMaterno !== '' ? $apellidoMaterno : null;
    $curpDb = $curp !== '' ? $curp : null;
    $fechaNacDb = $fechaNacimiento !== '' ? $fechaNacimiento : null;
    $correoDb = $correoContacto !== '' ? $correoContacto : null;
    $tel1Db = $telefonoPrincipal !== '' ? $telefonoPrincipal : null;
    $tel2Db = $telefonoSecundario !== '' ? $telefonoSecundario : null;
    $alergiasDb = $alergias !== '' ? $alergias : null;
    $notasDb = $notasMedicas !== '' ? $notasMedicas : null;

    $tieneDomicilio = ($calle !== '' || $numero !== '' || $colonia !== '' || $localidad !== '' || $idMunicipio !== null || $codigoPostal !== '' || $referencia !== '');
    $calleDb = $calle !== '' ? $calle : 'Domicilio conocido';
    $numeroDb = $numero !== '' ? $numero : null;
    $coloniaDb = $colonia !== '' ? $colonia : null;
    $localidadDb = $localidad !== '' ? $localidad : null;
    $cpDb = $codigoPostal !== '' ? $codigoPostal : null;
    $refDb = $referencia !== '' ? $referencia : null;

    mysqli_begin_transaction($conexion);

    $idPersona = null;
    if ($idPaciente !== null) {
        $stmtEx = mysqli_prepare($conexion, "SELECT id_persona FROM paciente WHERE id_paciente = ? LIMIT 1 FOR UPDATE");
        mysqli_stmt_bind_param($stmtEx, 'i', $idPaciente);
        mysqli_stmt_execute($stmtEx);
        $rowEx = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtEx));
        mysqli_stmt_close($stmtEx);

        if (!$rowEx) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(404, [
                'exito' => false,
                'codigo' => 'PACIENTE_NO_ENCONTRADO',
                'mensaje' => 'El paciente que intentas editar no existe.'
            ]);
        }
        $idPersona = (int) $rowEx['id_persona'];
    }

    // Validar unicidad de CURP en persona
    if ($curpDb !== null) {
        if ($idPersona !== null) {
            $stmtCurp = mysqli_prepare($conexion, "SELECT id_persona FROM persona WHERE curp = ? AND id_persona <> ? LIMIT 1");
            mysqli_stmt_bind_param($stmtCurp, 'si', $curpDb, $idPersona);
        } else {
            $stmtCurp = mysqli_prepare($conexion, "SELECT id_persona FROM persona WHERE curp = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtCurp, 's', $curpDb);
        }
        mysqli_stmt_execute($stmtCurp);
        $dupCurp = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCurp));
        mysqli_stmt_close($stmtCurp);

        if ($dupCurp) {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
            responderJson(409, [
                'exito' => false,
                'codigo' => 'CURP_DUPLICADA',
                'mensaje' => 'Ya existe otra persona registrada con esa CURP.'
            ]);
        }
    }

    // Validar municipio si se envió
    if ($idMunicipio !== null) {
        $stmtMun = mysqli_prepare($conexion, "SELECT id_municipio FROM municipio WHERE id_municipio = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtMun, 'i', $idMunicipio);
        mysqli_stmt_execute($stmtMun);
        $munRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtMun));
        mysqli_stmt_close($stmtMun);
        if (!$munRow) {
            $idMunicipio = null;
        }
    }

    if ($idPaciente !== null && $idPersona !== null) {
        // ACTUALIZAR persona
        $stmtPer = mysqli_prepare(
            $conexion,
            "UPDATE persona
             SET nombres = ?,
                 apellido_paterno = ?,
                 apellido_materno = ?,
                 curp = ?,
                 fecha_nacimiento = ?,
                 correo_contacto = ?,
                 telefono_principal = ?,
                 telefono_secundario = ?
             WHERE id_persona = ?"
        );
        mysqli_stmt_bind_param(
            $stmtPer,
            'ssssssssi',
            $nombres,
            $apellidoPaterno,
            $apMatDb,
            $curpDb,
            $fechaNacDb,
            $correoDb,
            $tel1Db,
            $tel2Db,
            $idPersona
        );
        mysqli_stmt_execute($stmtPer);
        mysqli_stmt_close($stmtPer);

        // ACTUALIZAR paciente
        $stmtPac = mysqli_prepare(
            $conexion,
            "UPDATE paciente
             SET alergias = ?, notas_medicas = ?, estado = ?
             WHERE id_paciente = ?"
        );
        mysqli_stmt_bind_param($stmtPac, 'sssi', $alergiasDb, $notasDb, $estado, $idPaciente);
        mysqli_stmt_execute($stmtPac);
        mysqli_stmt_close($stmtPac);

        // ACTUALIZAR O INSERTAR dirección
        if ($tieneDomicilio) {
            $stmtDirSel = mysqli_prepare($conexion, "SELECT id_direccion FROM direccion WHERE id_persona = ? ORDER BY id_direccion DESC LIMIT 1");
            mysqli_stmt_bind_param($stmtDirSel, 'i', $idPersona);
            mysqli_stmt_execute($stmtDirSel);
            $dirRow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmtDirSel));
            mysqli_stmt_close($stmtDirSel);

            if ($dirRow) {
                $idDir = (int) $dirRow['id_direccion'];
                $stmtDir = mysqli_prepare(
                    $conexion,
                    "UPDATE direccion
                     SET calle = ?, numero = ?, colonia = ?, localidad = ?, id_municipio = ?, codigo_postal = ?, referencia = ?
                     WHERE id_direccion = ?"
                );
                mysqli_stmt_bind_param($stmtDir, 'ssssissi', $calleDb, $numeroDb, $coloniaDb, $localidadDb, $idMunicipio, $cpDb, $refDb, $idDir);
                mysqli_stmt_execute($stmtDir);
                mysqli_stmt_close($stmtDir);
            } else {
                $stmtDir = mysqli_prepare(
                    $conexion,
                    "INSERT INTO direccion (id_persona, calle, numero, colonia, localidad, id_municipio, codigo_postal, referencia)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );
                mysqli_stmt_bind_param($stmtDir, 'issssiss', $idPersona, $calleDb, $numeroDb, $coloniaDb, $localidadDb, $idMunicipio, $cpDb, $refDb);
                mysqli_stmt_execute($stmtDir);
                mysqli_stmt_close($stmtDir);
            }
        }

        mysqli_commit($conexion);
        registrarAuditoria($conexion, $idUsuario, 'pacientes_asistente', 'actualizar_paciente', 'paciente', (string) $idPaciente, 'correcto', 'Paciente actualizado: ' . $nombres . ' ' . $apellidoPaterno);
        cerrarBD($conexion);

        responderJson(200, [
            'exito' => true,
            'mensaje' => 'Datos del paciente actualizados correctamente.',
            'id_paciente' => $idPaciente,
            'id_persona' => $idPersona,
            'curp' => $curp
        ]);
    } else {
        // INSERTAR nueva persona
        $stmtPer = mysqli_prepare(
            $conexion,
            "INSERT INTO persona
                (nombres, apellido_paterno, apellido_materno, curp, fecha_nacimiento, correo_contacto, telefono_principal, telefono_secundario)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        mysqli_stmt_bind_param(
            $stmtPer,
            'ssssssss',
            $nombres,
            $apellidoPaterno,
            $apMatDb,
            $curpDb,
            $fechaNacDb,
            $correoDb,
            $tel1Db,
            $tel2Db
        );
        mysqli_stmt_execute($stmtPer);
        $nuevoIdPersona = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmtPer);

        // INSERTAR nuevo paciente
        $stmtPac = mysqli_prepare(
            $conexion,
            "INSERT INTO paciente (id_persona, alergias, notas_medicas, estado)
             VALUES (?, ?, ?, ?)"
        );
        mysqli_stmt_bind_param($stmtPac, 'isss', $nuevoIdPersona, $alergiasDb, $notasDb, $estado);
        mysqli_stmt_execute($stmtPac);
        $nuevoIdPaciente = (int) mysqli_insert_id($conexion);
        mysqli_stmt_close($stmtPac);

        // INSERTAR dirección si se proporcionó
        if ($tieneDomicilio) {
            $stmtDir = mysqli_prepare(
                $conexion,
                "INSERT INTO direccion (id_persona, calle, numero, colonia, localidad, id_municipio, codigo_postal, referencia)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            mysqli_stmt_bind_param($stmtDir, 'issssiss', $nuevoIdPersona, $calleDb, $numeroDb, $coloniaDb, $localidadDb, $idMunicipio, $cpDb, $refDb);
            mysqli_stmt_execute($stmtDir);
            mysqli_stmt_close($stmtDir);
        }

        mysqli_commit($conexion);
        registrarAuditoria($conexion, $idUsuario, 'pacientes_asistente', 'registrar_paciente', 'paciente', (string) $nuevoIdPaciente, 'correcto', 'Paciente registrado: ' . $nombres . ' ' . $apellidoPaterno);
        cerrarBD($conexion);

        responderJson(201, [
            'exito' => true,
            'mensaje' => 'Paciente registrado correctamente.',
            'id_paciente' => $nuevoIdPaciente,
            'id_persona' => $nuevoIdPersona,
            'curp' => $curp
        ]);
    }
} catch (RuntimeException $e) {
    responderJson(503, [
        'exito' => false,
        'codigo' => 'ERROR_CONEXION_BD',
        'mensaje' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    if (isset($conexion) && $conexion instanceof mysqli) {
        try {
            mysqli_rollback($conexion);
            cerrarBD($conexion);
        } catch (Throwable $ignored) {
        }
    }
    error_log('Error en apis_asist/gestionar_paciente.php: ' . $e->getMessage());
    responderJson(500, [
        'exito' => false,
        'codigo' => 'ERROR_INTERNO',
        'mensaje' => 'Ocurrió un error al guardar los datos del paciente.'
    ]);
}
