<?php
/* Diagnóstico del servidor: revisa PHP, base de datos, archivos y configuración.
   Ábrelo después de subir la app al hosting: cada punto en rojo dice cómo arreglarlo. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';   // exige sesión
require_once __DIR__ . '/inc/whatsapp.php';
require_once __DIR__ . '/inc/notificaciones.php';
require_once __DIR__ . '/inc/llaves.php';
require_once __DIR__ . '/inc/webauthn.php';

$filas = [];
$add = function (string $grupo, string $que, bool $ok, string $detalle, string $arreglo = '') use (&$filas) {
    $filas[$grupo][] = compact('que', 'ok', 'detalle', 'arreglo');
};

/* ---------- PHP ---------- */
$add('PHP', 'Versión de PHP', version_compare(PHP_VERSION, '7.4.0', '>='), PHP_VERSION, 'En el panel del hosting elige PHP 8.1 o superior.');
foreach (['pdo_mysql' => 'Base de datos', 'openssl' => 'Llaves WebAuthn y notificaciones', 'curl' => 'Notificaciones push', 'mbstring' => 'Textos con acentos', 'json' => 'API'] as $ext => $para) {
    $add('PHP', "Extensión $ext", extension_loaded($ext), $para, 'Actívala en el panel del hosting (PHP config).');
}
$add('PHP', 'HTTPS', esHttps(), esHttps() ? 'Activo' : 'La página se abrió con http://', 'Activa el SSL gratuito del hosting y abre el sitio con https://. Sin https no funcionan la instalación, la llave ni las notificaciones.');

/* ---------- Base de datos ---------- */
asegurarEsquemaWa($pdo); asegurarEsquemaNotif($pdo); asegurarEsquemaLlaves($pdo);
$tablas = ['usuarios', 'expedientes', 'clientes_deudores', 'pagares', 'configuracion', 'credenciales_webauthn', 'accesos', 'bitacora_auditoria',
           'plantillas_mensaje', 'conversaciones', 'mensajes', 'recordatorios', 'transcripciones', 'notificaciones', 'suscripciones_push'];
$existen = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
foreach ($tablas as $t) {
    $ok = in_array($t, $existen, true);
    $n = $ok ? (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() : 0;
    $add('Base de datos', "Tabla $t", $ok, $ok ? "$n registros" : 'No existe', 'Importa base_de_datos_completa.sql en phpMyAdmin.');
}
foreach ([['pagares', 'estatus'], ['credenciales_webauthn', 'estado']] as [$t, $c]) {
    $add('Base de datos', "Columna $t.$c", columnaExiste($pdo, $t, $c), 'Necesaria para la llave físico-digital', 'Importa de nuevo base_de_datos_completa.sql.');
}
$col = $pdo->query("SHOW COLUMNS FROM mensajes LIKE 'estado'")->fetch();
$add('Base de datos', 'Estados de WhatsApp gratuito', $col && str_contains($col['Type'], "'abierto'"), $col ? 'mensajes.estado' : 'Sin columna', 'Importa de nuevo base_de_datos_completa.sql.');
try { $pdo->query('SELECT 1 FROM plantillas_mensaje LIMIT 1'); $plOk = (int)$pdo->query('SELECT COUNT(*) FROM plantillas_mensaje WHERE activa = 1')->fetchColumn() > 0; }
catch (PDOException $e) { $plOk = false; }
$add('Base de datos', 'Plantillas de WhatsApp', $plOk, $plOk ? 'Hay mensajes predeterminados' : 'Sin plantillas', 'Importa base_de_datos_completa.sql (trae 9 plantillas).');

/* ---------- Archivos ---------- */
$raiz = dirname(__DIR__);
$archivos = ['manifest.json', 'sw.js', 'offline.html', '.htaccess', 'js/pwa.js', 'assets/icons/icon-192.png', 'assets/icons/icon-512.png',
    'pagares/css/app.css', 'pagares/css/tema.css', 'pagares/js/app.js', 'pagares/js/wa-chat.js', 'pagares/js/avisos.js', 'pagares/js/passkeys.js',
    'pagares/js/llave-accion.js', 'pagares/js/voz.js', 'pagares/js/voz-dictado.js', 'pagares/js/voz-formularios.js', 'pagares/js/voz-parser.js',
    'pagares/js/deuda.js', 'pagares/js/imprimir.js', 'pagares/img/hero-despacho.svg', 'pagares/img/vacio-chat.svg', 'pagares/img/vacio-carpeta.svg',
    'pagares/img/seguridad.svg', 'pagares/inc/wa_chat.php', 'pagares/inc/wa_widget.php', 'pagares/inc/iconos.php', 'pagares/inc/llaves.php',
    'pagares/api_whatsapp.php', 'pagares/api_notificaciones.php', 'pagares/api_webauthn.php', 'pagares/seguimiento.php', 'pagares/mensajes.php'];
$faltan = array_values(array_filter($archivos, fn($a) => !is_file("$raiz/$a")));
$add('Archivos', 'Archivos de la app', !$faltan, $faltan ? 'Faltan: ' . implode(', ', $faltan) : count($archivos) . ' archivos revisados, todos presentes',
     'Vuelve a subir la carpeta completa del zip (con las subcarpetas img, js, css e inc).');
$add('Archivos', 'Base de datos fuera de la carpeta pública', !is_file("$raiz/base_de_datos_completa.sql") && !is_file(__DIR__ . '/base_de_datos.sql'),
     'Un .sql dentro de htdocs se puede descargar desde internet', 'Borra los archivos .sql de htdocs después de importarlos.');

/* ---------- Prueba de la API de mensajes ---------- */
try {
    $n = (int)$pdo->query("SELECT COUNT(*) FROM clientes_deudores WHERE telefono IS NOT NULL AND telefono <> ''")->fetchColumn();
    $add('Mensajes', 'Consulta de deudores con teléfono', true, "$n deudores con teléfono", '');
} catch (PDOException $e) {
    $add('Mensajes', 'Consulta de deudores con teléfono', false, $e->getMessage(), 'Importa base_de_datos_completa.sql.');
}
$add('Mensajes', 'Proveedor de WhatsApp', true, waProveedor() === 'wame' ? 'wa.me (gratis)' : waProveedor(), '');

/* ---------- Configuración ---------- */
$add('Configuración', 'CRON_TOKEN cambiado', !str_starts_with(CRON_TOKEN, 'cambia-'), 'Protege cron_recordatorios.php',
     'Cambia CRON_TOKEN en pagares/config_integraciones.php por una cadena larga.');
$add('Configuración', 'Dominio para la llave (RP ID)', true, webauthnRpId(), '');

/* ---------- Conexión saliente (notificaciones push) ---------- */
$salida = false; $detalle = 'Sin curl';
if (function_exists('curl_init')) {
    $ch = curl_init('https://fcm.googleapis.com/');
    curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 5]);
    curl_exec($ch);
    $cod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $salida = $cod > 0;
    $detalle = $salida ? "El servidor puede enviar push (HTTP $cod)" : 'Bloqueada: ' . $err;
}
$add('Notificaciones', 'Conexión saliente a servicios push', $salida, $detalle,
     'Tu hosting bloquea conexiones hacia afuera: la campana de avisos funciona, pero las notificaciones con la app cerrada no se enviarán.');

$total = $malos = 0;
foreach ($filas as $g) foreach ($g as $f) { $total++; if (!$f['ok']) $malos++; }

$titulo = 'Diagnóstico';
$seccion = 'ajustes';
require __DIR__ . '/inc/cabecera.php';
?>
<div class="encabezado">
  <div>
    <p class="encabezado__ruta"><?= icono('ajustes', 16) ?> Ajustes</p>
    <h1>Diagnóstico del servidor</h1>
    <p class="resumen"><?= $malos ? "Hay <strong>$malos</strong> punto(s) por revisar de $total." : "Todo está correcto: $total revisiones aprobadas." ?> Si algo falla en tu hosting, toma captura de esta página.</p>
  </div>
</div>

<?php foreach ($filas as $grupo => $lista): ?>
<section class="tarjeta">
  <div class="tarjeta__cab"><h2><?= e($grupo) ?></h2></div>
  <div class="tabla-resp"><table class="tabla">
    <tbody>
    <?php foreach ($lista as $f): ?>
      <tr>
        <td style="width:2.5rem"><span class="chip <?= $f['ok'] ? 'chip--ok' : 'chip--error' ?>"><?= $f['ok'] ? '✔' : '✖' ?></span></td>
        <td><b><?= e($f['que']) ?></b><br><small><?= e($f['detalle']) ?></small>
          <?php if (!$f['ok'] && $f['arreglo']): ?><br><small class="txt-rojo">Cómo arreglarlo: <?= e($f['arreglo']) ?></small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endforeach; ?>

<?php require __DIR__ . '/inc/pie.php'; ?>
