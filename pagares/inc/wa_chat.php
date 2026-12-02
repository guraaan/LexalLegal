<?php
/* Componente de chat estilo WhatsApp (lo usan el chat flotante y la pantalla Mensajes).
   Variables: $waModo ('mini' | 'completo'), $waInicial (id_cliente a abrir, opcional) */
require_once __DIR__ . '/whatsapp.php';
$waModo = $waModo ?? 'mini';
$waInicial = (int)($waInicial ?? 0);
$waProv = waProveedor();
?>
<div class="wa wa--<?= $waModo ?>" data-wa data-modo="<?= $waModo ?>" data-inicial="<?= $waInicial ?>" data-proveedor="<?= e($waProv) ?>">

  <!-- ===== Lista de chats ===== -->
  <section class="wa__lista" data-w="lista" aria-label="Deudores">
    <div class="wa__lista-cab">
      <h2>Chats</h2>
      <?php if ($waProv === 'wame'): ?><span class="wa__modo" title="Se abre WhatsApp con el mensaje listo; sin costo">Gratis · wa.me</span>
      <?php elseif ($waProv === 'ninguno'): ?><span class="wa__modo wa__modo--demo">Demostración</span><?php endif; ?>
    </div>
    <label class="wa__buscar">
      <?= icono('buscar', 16) ?>
      <span class="visible-lector">Buscar deudor</span>
      <input type="search" data-w="q" placeholder="Buscar deudor o expediente" autocomplete="off">
    </label>
    <div class="wa__pendientes" data-w="pendientes" hidden></div>
    <div class="wa__items" data-w="items" role="list" aria-live="polite"><p class="wa__vacio">Cargando…</p></div>
  </section>

  <!-- ===== Conversación ===== -->
  <section class="wa__chat" data-w="chat" hidden aria-label="Conversación">
    <header class="wa__chat-cab">
      <button type="button" class="wa__ico" data-w="atras" title="Volver a la lista" aria-label="Volver a la lista"><?= icono('atras', 20) ?></button>
      <span class="avatar" data-w="avatar">?</span>
      <span class="wa__quien"><strong data-w="nombre">—</strong><small data-w="sub"></small></span>
      <?php if ($waModo === 'completo'): ?>
        <a class="wa__ico" data-w="expediente" href="#" title="Ir al expediente" aria-label="Ir al expediente"><?= icono('carpeta', 20) ?></a>
      <?php endif; ?>
    </header>

    <div class="wa__tel" data-w="tel">
      <span><?= icono('telefono', 15) ?> <span data-w="tel-legible">—</span></span>
      <span class="chip" data-w="tel-chip"></span>
      <button type="button" class="wa__link" data-w="tel-cambiar" hidden>Cambiar</button>
      <form class="wa__tel-form" data-w="tel-form" hidden>
        <label>¿Es correcto el WhatsApp del deudor? (10 dígitos)</label>
        <div class="wa__tel-fila">
          <input type="tel" inputmode="tel" maxlength="20" autocomplete="off" data-w="tel-input">
          <button class="btn btn--primario btn--chico" type="submit">Sí, es correcto</button>
        </div>
      </form>
    </div>

    <div class="wa__historial" data-w="historial" role="log" aria-live="polite" aria-label="Historial de mensajes"></div>

    <div class="wa__plantillas" data-w="plantillas" role="group" aria-label="Mensajes predeterminados"></div>

    <div class="wa__aviso" data-w="aviso" hidden></div>

    <div class="wa__redactar">
      <button type="button" class="wa__mic dictado__mic" data-w="mic" aria-pressed="false" title="Dictar con la voz" aria-label="Dictar con la voz"><?= icono('mic', 20) ?></button>
      <label class="visible-lector" for="wa-txt-<?= $waModo ?>">Mensaje</label>
      <textarea id="wa-txt-<?= $waModo ?>" data-w="texto" rows="1" maxlength="4096" placeholder="Escribe o dicta un mensaje"></textarea>
      <button type="button" class="wa__enviar" data-w="enviar" title="Enviar por WhatsApp" aria-label="Enviar por WhatsApp"><?= icono('enviar', 20) ?></button>
    </div>
    <div class="wa__estado" data-w="estado" role="status" aria-live="polite"></div>

    <details class="wa__mas" data-w="mas">
      <summary><?= icono('reloj', 16) ?> Programar recordatorio <span data-w="n-recs"></span></summary>
      <div class="wa__programar">
        <label>Fecha y hora <input type="datetime-local" data-w="fecha"></label>
        <button type="button" class="btn btn--sec btn--chico" data-w="programar">Programar</button>
      </div>
      <div data-w="recs"></div>
    </details>
  </section>

  <?php if ($waModo === 'completo'): ?>
  <section class="wa__bienvenida" data-w="bienvenida">
    <img src="img/vacio-chat.svg" width="220" height="160" alt="" onerror="this.remove()">
    <h2>Tus conversaciones con deudores</h2>
    <p>Elige un deudor de la lista. Puedes usar un mensaje predeterminado, escribir el tuyo o dictarlo, y programar recordatorios.</p>
  </section>
  <?php endif; ?>
</div>
