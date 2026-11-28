<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/**
 * Conexión procedimental a la base de datos MySQL (innegone_bd_medicdate).
 *
 * @return mysqli
 */
function conectarBD(): mysqli
{
    $host = getenv('DB_HOST') ?: 'medicdate.innego.net';
    $usuario = getenv('DB_USER') ?: 'innegone_u_medicdate';
    $contrasena = getenv('DB_PASSWORD') ?: '*EzsnHGD8%)mdEgu';
    $baseDatos = getenv('DB_NAME') ?: 'innegone_bd_medicdate';

    try {
        $conexion = mysqli_connect($host, $usuario, $contrasena, $baseDatos);
        if (!$conexion) {
            throw new RuntimeException('Error al inicializar la conexión procedimental con MySQL.');
        }

        mysqli_set_charset($conexion, 'utf8mb4');

        return $conexion;
    } catch (mysqli_sql_exception $excepcion) {
        error_log('Error de conexión MySQL: ' . $excepcion->getMessage());

        throw new RuntimeException(
            'No fue posible conectar con la base de datos. Verifica la configuración de acceso.',
            0,
            $excepcion
        );
    }
}

/**
 * Cierra de forma procedimental una conexión MySQL activa.
 */
function cerrarBD(?mysqli $conexion): void
{
    if ($conexion instanceof mysqli) {
        mysqli_close($conexion);
    }
}

// medicdate.innego.net/web/apis/medicdate/config/conexion.php
// medicdate.innego.net/web/apis/movil/medicdate_apis/config/conexion.php
