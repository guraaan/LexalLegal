</main>
<?php
/* Chat de WhatsApp flotante: en todas las páginas con sesión, excepto la pantalla completa de Mensajes y la de impresión */
if (empty($sinNav) && !in_array($seccion ?? '', ['mensajes'], true) && empty($sinWidget)) {
    require __DIR__ . '/wa_widget.php';
}
?>

<script src="js/app.js?v=9" defer></script>
<script src="../js/pwa.js?v=1" defer></script>
<?php if (empty($sinNav)): ?>
<script src="js/voz-dictado.js?v=9" defer></script>
<script src="js/wa-chat.js?v=9" defer></script>
<script src="js/avisos.js?v=9" defer></script>
<?php endif; ?>
<?php foreach (($extraJs ?? []) as $js): ?>
<script src="<?= e($js) ?>?v=9" defer></script>
<?php endforeach; ?>
</body>
</html>
