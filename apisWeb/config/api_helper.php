<?php
declare(strict_types=1);

date_default_timezone_set('America/Mexico_City');

require_once __DIR__ . '/conexion.php';

/**
 * Sincroniza la zona horaria de la sesión MySQL con America/Mexico_City
 * para que NOW() y CURDATE() coincidan exactamente con PHP.
 */
function sincronizarZonaHorariaBD(mysqli $conexion): void
{
    static $offsetSql = null;
    if ($offsetSql === null) {
        $tz = new DateTimeZone('America/Mexico_City');
        $seg = $tz->getOffset(new DateTimeImmutable('now', $tz));
        $signo = $seg >= 0 ? '+' : '-';
        $abs = abs($seg);
        $horas = intdiv($abs, 3600);
        $mins = intdiv($abs % 3600, 60);
        $offsetSql = sprintf('%s%02d:%02d', $signo, $horas, $mins);
    }
    @mysqli_query($conexion, "SET time_zone = '" . $offsetSql . "'");
}

/**
 * Roles autorizados para acceder a los módulos privados del sistema web.
 */
const ROLES_PERSONAL_AUTORIZADO = ['administrador', 'medico', 'asistente'];

/**
 * Orígenes CORS permitidos por defecto en producción.
 */
const ORIGENES_CORS_PERMITIDOS = [
    'https://medicdate.innego.net',
];

/**
 * Determina si la API se ejecuta en entorno local de desarrollo o CLI.
 */
function esEntornoLocalApi(): bool
{
    $allowLocal = getenv('MEDICDATE_ALLOW_LOCAL_CORS');
    if (is_string($allowLocal) && trim($allowLocal) === '1') {
        return true;
    }
    if (PHP_SAPI === 'cli') {
        return true;
    }

    $httpHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
    if ($httpHost === '') {
        return false;
    }

    if (str_starts_with($httpHost, '[')) {
        $hostSinPuerto = preg_replace('/^\[([^\]]+)\](:\d+)?$/', '$1', $httpHost) ?? $httpHost;
    } else {
        $hostSinPuerto = preg_replace('/:\d+$/', '', $httpHost) ?? $httpHost;
    }

    return in_array($hostSinPuerto, ['localhost', '127.0.0.1', '::1'], true);
}

/**
 * Determina si el encabezado Origin está autorizado para CORS.
 */
function origenCorsPermitido(string $origen): bool
{
    $origenLimpio = rtrim(trim($origen), '/');
    if ($origenLimpio === '') {
        return false;
    }

    $envOrigenes = getenv('MEDICDATE_ALLOWED_ORIGINS');
    $listaPermitidos = ORIGENES_CORS_PERMITIDOS;
    if (is_string($envOrigenes) && trim($envOrigenes) !== '') {
        $extra = array_map(
            static fn(string $item): string => rtrim(trim($item), '/'),
            explode(',', $envOrigenes)
        );
        $listaPermitidos = array_values(array_unique(array_merge($listaPermitidos, array_filter($extra))));
    }

    if (in_array($origenLimpio, $listaPermitidos, true)) {
        return true;
    }

    // Permitir localhost / 127.0.0.1 solo en entorno local de desarrollo / CLI
    if (esEntornoLocalApi() && preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d{1,5})?$#i', $origenLimpio)) {
        return true;
    }

    return false;
}

/**
 * Configura encabezados estándar JSON, CORS restringido y no-cache para las APIs web.
 */
function inicializarApiWeb(array $metodosPermitidos = ['GET']): void
{
    $metodos = array_unique(array_merge($metodosPermitidos, ['OPTIONS']));
    header('Content-Type: application/json; charset=UTF-8');

    $origen = isset($_SERVER['HTTP_ORIGIN']) ? trim((string) $_SERVER['HTTP_ORIGIN']) : '';
    if ($origen !== '' && origenCorsPermitido($origen)) {
        header('Access-Control-Allow-Origin: ' . $origen);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }

    header('Access-Control-Allow-Methods: ' . implode(', ', $metodos));
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Session-Token, Cache-Control, Pragma');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');

    $metodoActual = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($metodoActual === 'OPTIONS') {
        http_response_code(204);
        exit;
    }

    if (!in_array($metodoActual, $metodosPermitidos, true)) {
        responderJson(405, [
            'exito' => false,
            'codigo' => 'METODO_NO_PERMITIDO',
            'mensaje' => 'Método HTTP no permitido en este endpoint. Solo se permite: ' . implode(', ', $metodosPermitidos) . '.'
        ]);
    }
}

/**
 * Envía una respuesta JSON y termina la ejecución.
 */
function responderJson(int $codigoHttp, array $payload): void
{
    http_response_code($codigoHttp);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Lee parámetros JSON del cuerpo o de $_POST / $_GET.
 */
function leerEntradaApi(): array
{
    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($metodo === 'GET') {
        return $_GET;
    }

    $crudo = file_get_contents('php://input');
    if ($crudo !== false && trim($crudo) !== '') {
        $decodificado = json_decode($crudo, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decodificado)) {
            return array_merge($_GET, $decodificado);
        }
        responderJson(400, [
            'exito' => false,
            'codigo' => 'JSON_INVALIDO',
            'mensaje' => 'El cuerpo de la solicitud no contiene un JSON válido.'
        ]);
    }

    return array_merge($_GET, $_POST);
}

/**
 * Convierte un valor a entero positivo o null.
 */
function enteroPositivo($valor): ?int
{
    if ($valor === null || $valor === '') {
        return null;
    }
    $id = filter_var($valor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : (int) $id;
}

/**
 * Valida una fecha en formato YYYY-MM-DD.
 */
function esFechaValida(?string $fecha): bool
{
    if ($fecha === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        return false;
    }
    [$anio, $mes, $dia] = array_map('intval', explode('-', $fecha));
    return checkdate($mes, $dia, $anio);
}

/**
 * Determina el rol principal del personal por jerarquía.
 */
function determinarRolPrincipal(array $rolesAutorizados): string
{
    if (in_array('administrador', $rolesAutorizados, true)) {
        return 'administrador';
    }
    if (in_array('medico', $rolesAutorizados, true)) {
        return 'medico';
    }
    if (in_array('asistente', $rolesAutorizados, true)) {
        return 'asistente';
    }
    return $rolesAutorizados[0] ?? '';
}

/**
 * Extrae el token de sesión exclusivamente desde encabezados autorizados
 * (Authorization: Bearer, X-Session-Token) o cookie HttpOnly.
 * Nunca acepta tokens por query string ni parámetros de entrada.
 */
function obtenerTokenSesion(array $entrada = []): ?string
{
    $auth = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if ($auth === '' && function_exists('getallheaders')) {
        $encabezados = getallheaders();
        if (is_array($encabezados)) {
            foreach ($encabezados as $nombre => $valor) {
                $clave = strtolower((string) $nombre);
                if ($clave === 'authorization' && is_string($valor)) {
                    $auth = $valor;
                    break;
                }
            }
        }
    }

    if ($auth !== '' && preg_match('/^\s*Bearer\s+([^\s]+)\s*$/i', $auth, $coincidencias)) {
        return trim($coincidencias[1]);
    }

    if (!empty($_SERVER['HTTP_X_SESSION_TOKEN'])) {
        return trim((string) $_SERVER['HTTP_X_SESSION_TOKEN']);
    }

    if (function_exists('getallheaders')) {
        $encabezados = getallheaders();
        if (is_array($encabezados)) {
            foreach ($encabezados as $nombre => $valor) {
                if (strtolower((string) $nombre) === 'x-session-token' && is_string($valor) && trim($valor) !== '') {
                    return trim($valor);
                }
            }
        }
    }

    if (!empty($_COOKIE['medicdate_token']) && is_string($_COOKIE['medicdate_token'])) {
        return trim($_COOKIE['medicdate_token']);
    }

    return null;
}

/**
 * Verifica de manera procedimental la identidad del usuario mediante token de sesión activo,
 * su estado vigente, que pertenezca exclusivamente al personal autorizado
 * (administrador, medico o asistente) y que cuente con el rol y permiso requerido.
 */
function validarUsuarioPorRol(
    mysqli $conexion,
    array $rolesPermitidos,
    array $entrada = [],
    ?string $codigoPermisoRequerido = null
): array {
    sincronizarZonaHorariaBD($conexion);
    $token = obtenerTokenSesion($entrada);

    if ($token === null || $token === '') {
        responderJson(401, [
            'exito' => false,
            'codigo' => 'AUTENTICACION_REQUERIDA',
            'mensaje' => 'Se requiere iniciar sesión con una cuenta autorizada para realizar esta acción.'
        ]);
    }

    // 1. Validar sesión exclusivamente por hash SHA-256 del token en sesion_usuario
    $hash = hash('sha256', $token);
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT id_sesion, id_usuario, fecha_expiracion
         FROM sesion_usuario
         WHERE token_hash = ?
           AND fecha_revocacion IS NULL
           AND fecha_expiracion > NOW()
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 's', $hash);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
    $filaSesion = mysqli_fetch_assoc($resultado);
    mysqli_stmt_close($stmt);

    if (!$filaSesion) {
        responderJson(401, [
            'exito' => false,
            'codigo' => 'SESION_INVALIDA',
            'mensaje' => 'Tu sesión expiró o no es válida. Inicia sesión nuevamente.'
        ]);
    }

    $idSesion = (int) $filaSesion['id_sesion'];
    $idUsuario = (int) $filaSesion['id_usuario'];
    $fechaExpiracion = (string) $filaSesion['fecha_expiracion'];

    // 2. Consultar datos del usuario y estado de su cuenta
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT
            u.id_usuario,
            u.id_persona,
            u.correo_acceso,
            u.estado AS estado_usuario,
            CONCAT_WS(' ', p.nombres, p.apellido_paterno, p.apellido_materno) AS nombre_completo,
            e.id_empleado,
            e.estado AS estado_empleado
         FROM usuario u
         INNER JOIN persona p ON p.id_persona = u.id_persona
         LEFT JOIN empleado e ON e.id_persona = u.id_persona
         WHERE u.id_usuario = ?
         LIMIT 1"
    );
    mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
    $usuario = mysqli_fetch_assoc($resultado);
    mysqli_stmt_close($stmt);

    if (!$usuario) {
        responderJson(401, [
            'exito' => false,
            'codigo' => 'USUARIO_NO_ENCONTRADO',
            'mensaje' => 'No se encontró la cuenta de usuario.'
        ]);
    }

    if ($usuario['estado_usuario'] !== 'activa') {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'seguridad',
            'acceso_cuenta_inactiva',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Intento de acceso con cuenta en estado: ' . $usuario['estado_usuario']
        );
        responderJson(403, [
            'exito' => false,
            'codigo' => 'CUENTA_INACTIVA',
            'mensaje' => 'Tu cuenta se encuentra inactiva o bloqueada.'
        ]);
    }

    // 3. Consultar roles asignados al usuario
    $stmt = mysqli_prepare(
        $conexion,
        "SELECT LOWER(TRIM(r.nombre)) AS nombre_rol
         FROM usuario_rol ur
         INNER JOIN rol r ON r.id_rol = ur.id_rol
         WHERE ur.id_usuario = ?"
    );
    mysqli_stmt_bind_param($stmt, 'i', $idUsuario);
    mysqli_stmt_execute($stmt);
    $resRoles = mysqli_stmt_get_result($stmt);

    $roles = [];
    while ($filaRol = mysqli_fetch_assoc($resRoles)) {
        $roles[] = (string) $filaRol['nombre_rol'];
    }
    mysqli_stmt_close($stmt);

    // 4. Bloquear cualquier usuario que NO tenga rol de administrador, medico o asistente (ej. pacientes)
    $rolesPersonal = array_intersect($roles, ROLES_PERSONAL_AUTORIZADO);
    if (count($rolesPersonal) === 0) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'seguridad',
            'acceso_no_autorizado_personal',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Usuario sin rol de personal autorizado intentó acceder a un módulo privado.'
        );
        responderJson(403, [
            'exito' => false,
            'codigo' => 'ROL_NO_AUTORIZADO',
            'mensaje' => 'Acceso restringido: solo el personal con rol de administrador, médico o asistente puede consultar o modificar información privada.'
        ]);
    }

    // 5. Verificar que posea el rol específico permitido para este endpoint
    $rolesRequeridosNormalizados = array_map('strtolower', $rolesPermitidos);
    $tieneRolEndpoint = count(array_intersect($roles, $rolesRequeridosNormalizados)) > 0;
    if (!$tieneRolEndpoint) {
        registrarAuditoria(
            $conexion,
            $idUsuario,
            'seguridad',
            'permiso_rol_denegado',
            'usuario',
            (string) $idUsuario,
            'rechazado',
            'Se requería rol [' . implode(', ', $rolesRequeridosNormalizados) . '] y el usuario posee [' . implode(', ', $roles) . '].'
        );
        responderJson(403, [
            'exito' => false,
            'codigo' => 'ACCESO_DENEGADO',
            'mensaje' => 'No tienes los permisos necesarios (' . implode(' / ', $rolesRequeridosNormalizados) . ') para realizar esta operación.'
        ]);
    }

    // 6. Consultar permisos granulares asignados en rol_permiso / permiso
    $stmtPerm = mysqli_prepare(
        $conexion,
        "SELECT DISTINCT LOWER(TRIM(p.codigo)) AS codigo
         FROM usuario_rol ur
         INNER JOIN rol_permiso rp ON rp.id_rol = ur.id_rol
         INNER JOIN permiso p ON p.id_permiso = rp.id_permiso
         WHERE ur.id_usuario = ?"
    );
    mysqli_stmt_bind_param($stmtPerm, 'i', $idUsuario);
    mysqli_stmt_execute($stmtPerm);
    $resPerm = mysqli_stmt_get_result($stmtPerm);

    $permisos = [];
    while ($filaPerm = mysqli_fetch_assoc($resPerm)) {
        $permisos[] = (string) $filaPerm['codigo'];
    }
    mysqli_stmt_close($stmtPerm);

    // Si se solicita un permiso granular, validarlo de forma estricta (fail-closed)
    if ($codigoPermisoRequerido !== null && !in_array('administrador', $roles, true)) {
        $codigoBuscado = strtolower(trim($codigoPermisoRequerido));
        if (!in_array($codigoBuscado, $permisos, true)) {
            registrarAuditoria(
                $conexion,
                $idUsuario,
                'seguridad',
                'permiso_granular_denegado',
                'permiso',
                $codigoBuscado,
                'rechazado',
                'El usuario no cuenta con el permiso requerido: ' . $codigoBuscado
            );
            responderJson(403, [
                'exito' => false,
                'codigo' => 'PERMISO_INSUFICIENTE',
                'mensaje' => 'Tu perfil no cuenta con el permiso necesario para ejecutar esta acción.'
            ]);
        }
    }

    // 7. Validar estado del empleado si está vinculado a empleado/doctor/asistente
    $idEmpleado = $usuario['id_empleado'] !== null ? (int) $usuario['id_empleado'] : null;
    if ($idEmpleado !== null && isset($usuario['estado_empleado']) && $usuario['estado_empleado'] !== 'activo') {
        responderJson(403, [
            'exito' => false,
            'codigo' => 'EMPLEADO_INACTIVO',
            'mensaje' => 'Tu perfil de empleado se encuentra inactivo.'
        ]);
    }

    $rolesCoincidentes = array_values(array_intersect($roles, $rolesRequeridosNormalizados));
    if ($rolesCoincidentes === ['medico'] && $idEmpleado === null) {
        responderJson(403, [
            'exito' => false,
            'codigo' => 'MEDICO_NO_VINCULADO',
            'mensaje' => 'La cuenta no está vinculada a un perfil médico activo.'
        ]);
    }

    $rolesPersonal = array_values(array_intersect($roles, ROLES_PERSONAL_AUTORIZADO));
    $rolPrincipal = determinarRolPrincipal($rolesPersonal);

    return [
        'id_sesion' => $idSesion,
        'fecha_expiracion' => $fechaExpiracion,
        'id_usuario' => (int) $usuario['id_usuario'],
        'id_persona' => (int) $usuario['id_persona'],
        'id_empleado' => $idEmpleado,
        'nombre_completo' => trim((string) $usuario['nombre_completo']),
        'correo' => (string) $usuario['correo_acceso'],
        'rol' => $rolPrincipal,
        'roles' => $rolesPersonal,
        'permisos' => $permisos
    ];
}

function calcularEdad(?string $fechaNacimiento): ?int
{
    if (!$fechaNacimiento || !esFechaValida($fechaNacimiento)) {
        return null;
    }
    try {
        $nac = new DateTimeImmutable($fechaNacimiento);
        $hoy = new DateTimeImmutable('today');
        return $nac->diff($hoy)->y;
    } catch (Exception $e) {
        return null;
    }
}

function etiquetaEstadoCita(string $estado): string
{
    $e = strtolower(trim($estado));
    $mapa = [
        'pendiente' => 'Pendiente',
        'confirmada' => 'Confirmada',
        'en_progreso' => 'En progreso',
        'programada' => 'Programada',
        'completada' => 'Atendida',
        'atendida' => 'Atendida',
        'cancelada' => 'Cancelada',
        'inasistencia' => 'No asistió',
    ];
    return $mapa[$e] ?? ucfirst($estado);
}

function nombreDiaCorto(int $diaSemana): string
{
    $dias = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
    return $dias[$diaSemana] ?? '';
}

/**
 * Registra de forma procedimental un evento en la tabla auditoria.
 */
function registrarAuditoria(
    mysqli $conexion,
    ?int $idUsuario,
    string $modulo,
    string $accion,
    ?string $entidad,
    ?string $idRegistro,
    string $resultado = 'correcto',
    ?string $observacion = null
): void {
    try {
        $stmt = mysqli_prepare(
            $conexion,
            "INSERT INTO auditoria (id_usuario, modulo, accion, entidad, id_registro, resultado, observacion)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        mysqli_stmt_bind_param($stmt, 'issssss', $idUsuario, $modulo, $accion, $entidad, $idRegistro, $resultado, $observacion);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    } catch (Throwable $e) {
        error_log('Error al registrar auditoría: ' . $e->getMessage());
    }
}
