/* ==========================================================================
   «Esperando llave físico-digital»: autoriza una ACCIÓN CRÍTICA con WebAuthn.
   Pasos visibles: 1 Preparar · 2 Esperando llave · 3 Verificando · 4 Resultado.
   La llave (USB/NFC) o la huella/rostro/QR del celular firma un reto que el
   servidor creó solo para esta acción y este pagaré; luego se ejecuta y se audita.
   ========================================================================== */
(function () {
  "use strict";
  const csrf = (document.querySelector('meta[name="csrf"]') || {}).content || "";
  const aBuf = s => { s = s.replace(/-/g, "+").replace(/_/g, "/"); while (s.length % 4) s += "=";
    const b = atob(s), u = new Uint8Array(b.length); for (let i = 0; i < b.length; i++) u[i] = b.charCodeAt(i); return u.buffer; };
  const aB64 = buf => { const u = new Uint8Array(buf); let s = ""; for (let i = 0; i < u.length; i++) s += String.fromCharCode(u[i]);
    return btoa(s).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, ""); };

  async function api(op, cuerpo) {
    const r = await fetch("api_webauthn.php?op=" + op, { method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF": csrf }, body: JSON.stringify(cuerpo || {}) });
    try { return await r.json(); } catch (e) { return { ok: false, error: "El servidor no respondió correctamente." }; }
  }

  /* ---------- Modal ---------- */
  const d = document.createElement("dialog");
  d.className = "dialogo llave-dlg";
  d.innerHTML =
    '<h2 class="llave-dlg__t"><span aria-hidden="true">🔐</span> <span data-l="titulo"></span></h2>' +
    '<p class="ayuda">Esta acción es crítica: exige tu llave físico-digital.</p>' +
    '<div class="llave-dlg__desc" data-l="desc"></div>' +
    '<ol class="llave-pasos" data-l="pasos"><li>Preparar</li><li>Esperando llave</li><li>Verificando</li><li>Resultado</li></ol>' +
    '<div class="campo" data-l="nota-caja"><label for="llave-nota" data-l="pide"></label><textarea id="llave-nota" rows="2" maxlength="250"></textarea></div>' +
    '<div class="llave-espera" data-l="espera" hidden><div class="llave-icono" aria-hidden="true">🔑</div>' +
    '<strong>Esperando llave físico-digital</strong><small>Inserta tu llave USB o acércala si es NFC y toca su botón; o confirma con la huella, el rostro o el código QR de tu celular. Tienes 60 segundos.</small></div>' +
    '<p class="llave-msg" data-l="msg" role="status" aria-live="polite"></p>' +
    '<div class="acciones"><button type="button" class="btn btn--sec" data-l="cancelar">Cancelar</button>' +
    '<button type="button" class="btn btn--primario" data-l="ok">🔑 Firmar con llave</button></div>';
  document.body.appendChild(d);
  const q = n => d.querySelector('[data-l="' + n + '"]');
  let actual = null, ocupado = false;

  function paso(n, error) {
    [...q("pasos").children].forEach((li, i) => {
      li.className = i + 1 < n ? "hecho" : i + 1 === n ? (error ? "error" : "actual") : "";
    });
  }
  function mensaje(t, tipo) { const m = q("msg"); m.textContent = t || ""; m.className = "llave-msg" + (tipo ? " llave-msg--" + tipo : ""); }

  function abrir(b) {
    actual = { accion: b.dataset.accionCritica, id_pagare: Number(b.dataset.pagare), pide: b.dataset.pide };
    q("titulo").textContent = b.dataset.titulo;
    q("desc").textContent = b.dataset.desc;
    q("nota-caja").hidden = !actual.pide;
    q("pide").textContent = actual.pide || "";
    d.querySelector("#llave-nota").value = "";
    q("espera").hidden = true;
    q("ok").hidden = false; q("ok").disabled = false; q("ok").textContent = "🔑 Firmar con llave";
    q("cancelar").textContent = "Cancelar";
    paso(1); mensaje("");
    d.showModal();
    if (actual.pide) d.querySelector("#llave-nota").focus();
  }

  async function firmar() {
    if (ocupado || !actual) return;
    if (!window.PublicKeyCredential || !window.isSecureContext) {
      mensaje("Este navegador no permite usar llaves de seguridad (se necesita https y Chrome, Edge, Safari o Firefox).", "error"); return;
    }
    const nota = d.querySelector("#llave-nota").value.trim();
    if (actual.pide && nota.length < 3) { mensaje("Escribe: " + actual.pide.toLowerCase() + ".", "error"); return; }
    ocupado = true; q("ok").disabled = true;
    try {
      const o = await api("accion_opciones", { accion: actual.accion, id_pagare: actual.id_pagare, nota });
      if (!o.ok) { paso(1, true); mensaje(o.error, "error"); return; }
      paso(2); q("espera").hidden = false; mensaje("");
      const pk = o.publicKey;
      pk.challenge = aBuf(pk.challenge);
      pk.allowCredentials = pk.allowCredentials.map(c => Object.assign({}, c, { id: aBuf(c.id) }));
      let cred;
      try {
        cred = await navigator.credentials.get({ publicKey: pk });
      } catch (e) {
        q("espera").hidden = true; paso(2, true);
        mensaje("✗ No se detectó la llave a tiempo o se canceló la operación.", "error");
        api("accion_cancelada", { motivo: e && e.name === "NotAllowedError" ? "No se detectó la llave a tiempo o se canceló" : String(e && e.message || e) });
        q("ok").textContent = "Reintentar"; return;
      }
      q("espera").hidden = true; paso(3); mensaje("Verificando la firma de la llave…");
      const r = await api("accion_verificar", {
        id: cred.id, clientDataJSON: aB64(cred.response.clientDataJSON),
        authenticatorData: aB64(cred.response.authenticatorData), signature: aB64(cred.response.signature)
      });
      if (!r.ok) { paso(3, true); mensaje("✗ " + r.error, "error"); q("ok").textContent = "Reintentar"; return; }
      paso(5); mensaje("✔ " + r.mensaje, "ok");
      q("ok").hidden = true; q("cancelar").textContent = "Cerrar";
      d.dataset.recargar = "1";
    } finally { ocupado = false; q("ok").disabled = false; }
  }

  q("ok").addEventListener("click", firmar);
  q("cancelar").addEventListener("click", () => d.close());
  d.addEventListener("close", () => { if (d.dataset.recargar) location.reload(); });
  document.addEventListener("click", e => {
    const b = e.target.closest("[data-accion-critica]");
    if (b) { e.preventDefault(); abrir(b); }
  });
})();
