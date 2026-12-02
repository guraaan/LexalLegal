<?php
/* Revisa vencimientos (crea avisos y manda notificaciones push) y envía los recordatorios programados.
   - Terminal:  php cron_recordatorios.php
   - Hosting:   https://TU-DOMINIO/pagares/cron_recordatorios.php?token=TU_CRON_TOKEN
                Prográmalo cada 5 minutos en un cron externo gratuito (ej. cron-job.org).
   Sin cron, los recordatorios también se envían mientras alguien tenga abierta la pantalla «Mensajes». */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/whatsapp.php';
require_once __DIR__ . '/inc/notificaciones.php';

if (PHP_SAPI !== 'cli') {
    if (CRON_TOKEN === '' || str_starts_with(CRON_TOKEN, 'cambia-') || !hash_equals(CRON_TOKEN, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit('Acceso denegado.');
    }
    header('Content-Type: text/plain; charset=utf-8');
}
set_time_limit(120);
$n = generarNotificaciones($pdo);   // avisos de vencimientos + notificaciones push
echo date('Y-m-d H:i:s') . " · avisos nuevos: {$n['nuevas']} · push enviados: {$n['push']}\n";
if (waProveedor() === 'wame') { echo "Modo gratuito (wa.me): los recordatorios se envían desde el aviso del chat.\n"; exit; }
$r = procesarRecordatorios($pdo, 50);
echo date('Y-m-d H:i:s') . " · procesados: {$r['procesados']} · con error: {$r['errores']}\n";
