/* ============ JS general del módulo de pagarés ============ */

/* 1. Confirmación antes de acciones que borran datos (formularios con data-confirmar) */
document.addEventListener("submit", e => {
  const mensaje = e.target.dataset && e.target.dataset.confirmar;
  if (mensaje && !window.confirm(mensaje)) e.preventDefault();
});

/* 2. El service worker, la instalación y el modo sin conexión están en ../js/pwa.js */

/* 3. Tamaño de letra ajustable (A− / A+ en el panel de voz); se recuerda entre pantallas */
(function () {
  const K = "lexa_zoom";
  let nivel = 0;
  try { nivel = Math.max(0, Math.min(3, parseInt(localStorage.getItem(K), 10) || 0)); } catch (e) { /* sin almacenamiento */ }
  const aplicar = () => {
    const c = document.documentElement.classList;
    c.remove("zoom-1", "zoom-2", "zoom-3");
    if (nivel > 0) c.add("zoom-" + nivel);
  };
  aplicar();
  window.lexaZoom = delta => {
    nivel = Math.max(0, Math.min(3, nivel + delta));
    aplicar();
    try { localStorage.setItem(K, String(nivel)); } catch (e) { /* ignorar */ }
    return nivel;
  };
})();

/* 4. Consentimiento para el dictado por voz (innovación 3).
   El reconocimiento de voz del navegador puede enviar el audio a su proveedor (Google en Chrome,
   Microsoft en Edge, Apple en Safari) para convertirlo en texto. Antes del primer uso se informa
   y se pide permiso; la respuesta se recuerda en este dispositivo. Aplica a TODOS los micrófonos. */
(function () {
  const K = "lexa_voz_consentimiento";
  const SELECTOR = ".voz__mic:not(#pk-entrar), .voz__mini, .dictado__mic";
  const leer = () => { try { return localStorage.getItem(K); } catch (e) { return null; } };
  const guardar = v => { try { localStorage.setItem(K, v); } catch (e) { /* sin almacenamiento */ } };

  function preguntar(alAceptar) {
    let d = document.getElementById("dlg-voz");
    if (!d) {
      d = document.createElement("dialog");
      d.id = "dlg-voz"; d.className = "dialogo"; d.setAttribute("aria-labelledby", "dlg-voz-t");
      d.innerHTML =
        '<h2 id="dlg-voz-t">Antes de usar el micrófono</h2>' +
        '<p>Para convertir tu voz en texto, tu navegador puede enviar lo que digas a su servicio de reconocimiento ' +
        '(Google en Chrome, Microsoft en Edge, Apple en Safari). Este sistema <strong>no guarda tu audio</strong>.</p>' +
        '<p>Evita dictar datos muy delicados si no estás de acuerdo. Siempre puedes escribir a mano.</p>' +
        '<div class="acciones"><button type="button" class="btn btn--primario" data-r="si">Sí, usar el micrófono</button>' +
        '<button type="button" class="btn btn--sec" data-r="no">No, prefiero escribir</button></div>';
      document.body.appendChild(d);
    }
    d.onclick = e => {
      const r = e.target.closest("[data-r]"); if (!r) return;
      d.close();
      guardar(r.dataset.r);
      if (r.dataset.r === "si") alAceptar();
    };
    if (d.showModal) d.showModal();
    else if (confirm("Tu navegador puede enviar tu voz a su servicio de reconocimiento (Google, Microsoft o Apple). ¿Usar el micrófono?")) { guardar("si"); alAceptar(); }
  }

  document.addEventListener("click", e => {
    const b = e.target.closest(SELECTOR);
    if (!b || leer() === "si") return;
    e.preventDefault(); e.stopImmediatePropagation();
    preguntar(() => b.click());
  }, true);

  window.lexaOlvidarConsentimientoVoz = () => { try { localStorage.removeItem(K); } catch (e) { /* ignorar */ } };
})();

/* 5. Botones que abren un panel plegable (ej. «Nuevo expediente» del inicio) */
document.addEventListener("click", e => {
  const a = e.target.closest("[data-abrir]");
  if (!a) return;
  const d = document.getElementById(a.dataset.abrir);
  if (!d) return;
  e.preventDefault();
  d.open = true;
  d.scrollIntoView({ behavior: "smooth", block: "start" });
  const campo = d.querySelector("input:not([type=hidden])");
  if (campo) setTimeout(() => campo.focus({ preventScroll: true }), 350);
});
