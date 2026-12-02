<?php
/* Panel «Llenar hablando». Se incluye en deuda.php.
   Variables esperadas: $paso (1 | 2), $idCliente, $cliente (fila de clientes_deudores) */
$ejemplo = $paso === 1
    ? 'La deuda es de cincuenta mil pesos en tres pagarés'
    : 'Lugar Puebla, suscrito hoy, el primero por veinte mil vence el quince de enero';
?>
<section class="voz voz--compacto no-imprimir" id="voz" aria-labelledby="voz-titulo"
         data-paso="<?= (int)$paso ?>" data-cliente="<?= (int)$idCliente ?>" data-nombre="<?= e($cliente['nombre_completo']) ?>">

  <div class="voz__cab">
  <button type="button" class="voz__mic voz__mic--compacto" id="voz-mic" aria-pressed="false">
    <svg class="voz__icono" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false">
      <path fill="currentColor" d="M12 15a4 4 0 0 0 4-4V6a4 4 0 0 0-8 0v5a4 4 0 0 0 4 4Zm6-4a1 1 0 1 1 2 0 8 8 0 0 1-7 7.94V21h3a1 1 0 1 1 0 2H8a1 1 0 1 1 0-2h3v-2.06A8 8 0 0 1 4 11a1 1 0 1 1 2 0 6 6 0 0 0 12 0Z"/>
    </svg>
    <span id="voz-mic-texto">Pulsa y habla</span>
  </button>
    <div class="voz__info">
      <h2 id="voz-titulo">Llenar hablando</h2>
      <p class="ayuda">
    Pulsa el micrófono y dicta, por ejemplo: «<?= e($ejemplo) ?>». Lo dicho solo llena los campos de abajo;
    nada se guarda hasta que tú confirmes.
  </p>
    </div>
  </div>
  <p class="voz__estado" id="voz-estado" role="status" aria-live="polite"></p>


  <ul class="voz__resultado" id="voz-resultado" aria-live="polite" aria-label="Datos que se llenaron"></ul>

  <div class="voz__confirmar" id="voz-confirmar" hidden>
    <strong>¿Generar los pagarés con estos datos?</strong>
    <div class="acciones">
      <button type="button" class="btn btn--primario" id="voz-si">Sí, generar</button>
      <button type="button" class="btn btn--sec" id="voz-no">No, cancelar</button>
    </div>
  </div>

  <details class="voz__mas">
    <summary>Corregir lo dictado, leer en voz alta y comandos</summary>
  <div class="campo">
    <label for="voz-texto">Lo que entendí (puedes corregirlo o escribirlo aquí)</label>
    <textarea id="voz-texto" rows="2" placeholder="Aquí aparece lo que dictas"></textarea>
    <button type="button" class="btn btn--sec btn--chico" id="voz-interpretar">Interpretar texto</button>
  </div>

  <div class="voz__opciones">
    <label class="voz__check"><input type="checkbox" id="voz-leer" checked> Leer en voz alta lo capturado</label>
    <button type="button" class="btn btn--sec btn--chico" id="voz-leer-btn">Leer lo capturado</button>
    <span class="voz__letra" role="group" aria-label="Tamaño de letra">
      <button type="button" class="btn btn--sec btn--chico" id="voz-menos" aria-label="Letra más pequeña">A−</button>
      <button type="button" class="btn btn--sec btn--chico" id="voz-mas" aria-label="Letra más grande">A+</button>
    </span>
  </div>

  <details class="voz__comandos">
    <summary>Comandos de voz</summary>
    <ul>
      <li><strong>«Corrige el monto»</strong>, «corrige el lugar», «corrige el vencimiento del pagaré dos», «corrige el interés»</li>
      <li><strong>«Repartir en partes iguales»</strong> y <strong>«vencimientos mensuales»</strong> (paso 2)</li>
      <li><strong>«Lee lo capturado»</strong>: te lo dice en voz alta</li>
      <li><strong>«Continuar»</strong> (paso 1) · <strong>«Generar pagarés»</strong> y luego <strong>«sí»</strong> (paso 2)</li>
      <li>Varios pagarés: «pagaré uno por veinte mil vence el quince de enero, pagaré dos por treinta mil vence el quince de febrero»</li>
    </ul>
    <p class="ayuda">El dictado usa el servicio de voz de tu navegador (Chrome, Edge o Safari), necesita internet y que permitas el micrófono. Si no lo tienes, escribe el texto en el cuadro y pulsa «Interpretar texto».</p>
  </details>
  </details>
</section>
