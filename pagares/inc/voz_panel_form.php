<?php
/* Panel «Llenar hablando» para formularios simples (se incluye DENTRO del <form>).
   Variable esperada: $modoVoz ('deudor' | 'expediente') */
$guardarTxt = $modoVoz === 'deudor' ? 'guardar deudor' : 'crear expediente';
?>
<section class="voz voz--compacto voz--form no-imprimir" id="vozf" aria-labelledby="vozf-titulo" data-modo="<?= e($modoVoz) ?>">

  <div class="voz__cab">
  <button type="button" class="voz__mic voz__mic--compacto" id="vozf-mic" aria-pressed="false">
    <svg class="voz__icono" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false">
      <path fill="currentColor" d="M12 15a4 4 0 0 0 4-4V6a4 4 0 0 0-8 0v5a4 4 0 0 0 4 4Zm6-4a1 1 0 1 1 2 0 8 8 0 0 1-7 7.94V21h3a1 1 0 1 1 0 2H8a1 1 0 1 1 0-2h3v-2.06A8 8 0 0 1 4 11a1 1 0 1 1 2 0 6 6 0 0 0 12 0Z"/>
    </svg>
    <span id="vozf-mic-texto">Pulsa y habla</span>
  </button>
    <div class="voz__info">
      <h2 id="vozf-titulo">Llenar hablando</h2>
      <p class="ayuda">Pulsa el micrófono y di los datos; tú revisas antes de guardar.</p>
    </div>
  </div>
  <p class="voz__estado" id="vozf-estado" role="status" aria-live="polite"></p>

  <ul class="voz__resultado" id="vozf-resultado" aria-live="polite" aria-label="Datos que se llenaron"></ul>

  <div class="voz__confirmar" id="vozf-confirmar" hidden>
    <strong>¿Guardar con estos datos?</strong>
    <div class="acciones">
      <button type="button" class="btn btn--primario" id="vozf-si">Sí, guardar</button>
      <button type="button" class="btn btn--sec" id="vozf-no">No, cancelar</button>
    </div>
  </div>

  <details class="voz__mas">
    <summary>Corregir lo dictado, leer en voz alta y comandos</summary>
  <div class="campo">
    <label for="vozf-texto">Lo que entendí (puedes corregirlo o escribirlo aquí)</label>
    <textarea id="vozf-texto" rows="2" placeholder="Aquí aparece lo que dictas"></textarea>
    <button type="button" class="btn btn--sec btn--chico" id="vozf-interpretar">Interpretar texto</button>
  </div>

  <div class="voz__opciones">
    <label class="voz__check"><input type="checkbox" id="vozf-leer" checked> Leer en voz alta lo capturado</label>
    <button type="button" class="btn btn--sec btn--chico" id="vozf-leer-btn">Leer lo capturado</button>
    <span class="voz__letra" role="group" aria-label="Tamaño de letra">
      <button type="button" class="btn btn--sec btn--chico" id="vozf-menos" aria-label="Letra más pequeña">A−</button>
      <button type="button" class="btn btn--sec btn--chico" id="vozf-mas" aria-label="Letra más grande">A+</button>
    </span>
  </div>

  <details class="voz__comandos">
    <summary>Comandos de voz</summary>
    <ul>
      <?php if ($modoVoz === 'deudor'): ?>
        <li>Dicta todo junto con palabras clave: <strong>«… domicilio …, población …, teléfono …»</strong>. Lo primero que digas es el nombre.</li>
        <li><strong>«Corrige el domicilio»</strong>, «corrige el teléfono», «cambia la población a Atlixco»</li>
        <li><strong>«Borra el teléfono»</strong> o «borra todo»</li>
      <?php else: ?>
        <li>Di el código así: <strong>«exp dos mil veintiséis cero catorce»</strong> → EXP-2026-014. Puedes decir «guion» o «diagonal».</li>
        <li><strong>«Corrige el código»</strong> o «borra el código»</li>
      <?php endif; ?>
      <li><strong>«Lee lo capturado»</strong> · <strong>«<?= e($guardarTxt) ?>»</strong> y luego <strong>«sí»</strong></li>
    </ul>
    <p class="ayuda">También puedes usar el micrófono pequeño junto a cada campo. El dictado usa el servicio de voz de tu navegador (Chrome, Edge o Safari), necesita internet y permiso para el micrófono.</p>
  </details>
  </details>
</section>
