<?php
$host = 'localhost';     // "MySQL Hostname" (en pruebas locales: localhost)
$db   = 'pagares_lexa';        // nombre completo de la base, con el prefijo if0_...
$user = 'root';                // "MySQL Username"
$pass = '';               // contraseña de tu cuenta de hosting
$charset = 'utf8mb4';

// Pon false cuando todo funcione, para no mostrar detalles técnicos a nadie.
const MOSTRAR_ERRORES = true;

date_default_timezone_set('America/Mexico_City');

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    // Hora de México (sin horario de verano desde 2022) para las fechas guardadas
    try { $pdo->exec("SET time_zone = '-06:00'"); } catch (PDOException $e) { /* no es crítico */ }
} catch (PDOException $e) {
    http_response_code(500);
    $detalle = MOSTRAR_ERRORES ? htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') : '';
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Sin conexión a la base de datos</title></head>'
       . '<body style="font-family:system-ui,sans-serif;max-width:34rem;margin:3rem auto;padding:0 1.2rem;line-height:1.6">'
       . '<h1 style="font-size:1.4rem">No se pudo conectar a la base de datos</h1>'
       . '<p>Revisa los datos de <b>pagares/config.php</b> (servidor, nombre de la base, usuario y contraseña) '
       . 'y confirma que ya importaste <b>base_de_datos.sql</b> en phpMyAdmin.</p>'
       . ($detalle ? '<p style="color:#b3261e"><small>' . $detalle . '</small></p>' : '')
       . '</body></html>';
    exit;
}
