<?php
/* Chat flotante de WhatsApp (esquina inferior derecha). Pequeño por defecto;
   «Ver en grande» lleva a mensajes.php con el historial completo. */
?>
<div class="waw no-imprimir" data-waw>
  <button type="button" class="waw__fab" data-waw-fab aria-expanded="false" aria-controls="waw-ventana" title="Mensajes de WhatsApp">
    <?= iconoWhatsApp(30) ?>
    <span class="visible-lector">Abrir mensajes de WhatsApp</span>
    <span class="waw__badge" data-waw-badge hidden>0</span>
  </button>

  <div class="waw__ventana" id="waw-ventana" data-waw-ventana hidden role="dialog" aria-label="Mensajes de WhatsApp">
    <div class="waw__barra">
      <span class="waw__titulo"><?= iconoWhatsApp(20) ?> WhatsApp · Lexa</span>
      <a class="waw__btn" href="mensajes.php" data-waw-grande title="Ver en grande con todo el historial"><?= icono('expandir', 16) ?><span>Ver en grande</span></a>
      <button type="button" class="waw__btn waw__btn--ico" data-waw-cerrar title="Cerrar" aria-label="Cerrar"><?= icono('cerrar', 18) ?></button>
    </div>
    <?php $waModo = 'mini'; $waInicial = 0; require __DIR__ . '/wa_chat.php'; ?>
  </div>
</div>
