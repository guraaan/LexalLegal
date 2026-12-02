<?php
/* Mensajes en grande: el mismo chat del botón flotante, a pantalla completa, con todo el historial. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';   // exige sesión
require_once __DIR__ . '/inc/whatsapp.php';

asegurarEsquemaWa($pdo);
procesarRecordatorios($pdo, 10);               // solo actúa con Meta/Twilio
$proveedor = waProveedor();

$titulo  = 'Mensajes';
$seccion = 'mensajes';
require __DIR__ . '/inc/cabecera.php';
?>

<div class="encabezado">
  <div>
    <p class="encabezado__ruta"><?= icono('chat', 16) ?> Comunicación</p>
    <h1>Mensajes y recordatorios</h1>
    <p class="resumen">Historial completo de WhatsApp con tus deudores. También puedes abrir el chat pequeño desde el botón verde en cualquier pantalla.</p>
  </div>
  <?php if ($proveedor === 'wame'): ?>
    <div class="nota-modo"><?= iconoWhatsApp(22) ?><span><strong>Modo gratuito</strong>Al enviar se abre WhatsApp con el mensaje listo; solo pulsas «Enviar».</span></div>
  <?php elseif ($proveedor === 'ninguno'): ?>
    <div class="nota-modo nota-modo--demo"><?= icono('alerta', 22) ?><span><strong>Modo demostración</strong>Los mensajes no salen del sistema.</span></div>
  <?php endif; ?>
</div>

<?php $waModo = 'completo'; $waInicial = (int)($_GET['id_cliente'] ?? 0); require __DIR__ . '/inc/wa_chat.php'; ?>

<?php require __DIR__ . '/inc/pie.php'; ?>
