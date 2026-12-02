/* ==========================================================================
   Avisos: campana con panel + notificaciones push del celular/computadora.
   - La campana muestra pagarés por vencer, vencidos y recordatorios listos.
   - «Activar notificaciones» suscribe este dispositivo (Web Push, gratis).
   - Cada 10 min la página pide al servidor que revise vencimientos (por si no hay cron).
   ========================================================================== */
(function () {
  "use strict";
  const botones = [...document.querySelectorAll("[data-campana]")];
  if (!botones.length) return;
  const csrf = (document.querySelector('meta[name="csrf"]') || {}).content || "";
  const soportaPush = "serviceWorker" in navigator && "PushManager" in window && "Notification" in window && window.isSecureContext;
  const esiOS = /iphone|ipad|ipod/i.test(navigator.userAgent);
  const instalada = matchMedia("(display-mode: standalone)").matches || navigator.standalone === true;
  const ICONOS = { vence_pronto: "⏳", vence_hoy: "📅", vencido: "⚠️", recordatorio: "⏰", sistema: "🔔" };

  async function api(op, cuerpo) {
    try {
      const r = await fetch("api_notificaciones.php?op=" + op, cuerpo === undefined ? { credentials: "same-origin", cache: "no-store" }
        : { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", "X-CSRF": csrf }, body: JSON.stringify(cuerpo) });
      return JSON.parse(await r.text());
    } catch (e) { return { ok: false, avisos: [], sin_leer: 0 }; }    // sin red o respuesta no válida: la campana simplemente no cambia
  }
  const el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; };
  const b64aBytes = s => { s = s.replace(/-/g, "+").replace(/_/g, "/"); while (s.length % 4) s += "=";
    const b = atob(s), u = new Uint8Array(b.length); for (let i = 0; i < b.length; i++) u[i] = b.charCodeAt(i); return u; };

  /* ---------- Panel ---------- */
  const panel = el("div", "avisos");
  panel.id = "panel-avisos"; panel.hidden = true;
  panel.setAttribute("role", "dialog"); panel.setAttribute("aria-label", "Avisos");
  panel.innerHTML =
    '<div class="avisos__cab"><h2>Avisos</h2><button type="button" class="avisos__link" data-a="leer">Marcar todo como leído</button>' +
    '<button type="button" class="avisos__x" data-a="cerrar" aria-label="Cerrar">✕</button></div>' +
    '<div class="avisos__push" data-a="push"></div>' +
    '<div class="avisos__lista" data-a="lista"><p class="avisos__vacio">Cargando…</p></div>';
  document.body.appendChild(panel);
  const q = n => panel.querySelector('[data-a="' + n + '"]');
  botones.forEach(b => b.setAttribute("aria-controls", "panel-avisos"));

  function abrir() { panel.hidden = false; botones.forEach(b => b.setAttribute("aria-expanded", "true")); cargar(); pintarPush(); }
  function cerrar() { panel.hidden = true; botones.forEach(b => b.setAttribute("aria-expanded", "false")); }
  botones.forEach(b => b.addEventListener("click", e => { e.stopPropagation(); panel.hidden ? abrir() : cerrar(); }));
  q("cerrar").addEventListener("click", cerrar);
  document.addEventListener("click", e => { if (!panel.hidden && !panel.contains(e.target)) cerrar(); });
  document.addEventListener("keydown", e => { if (e.key === "Escape" && !panel.hidden) cerrar(); });
  q("leer").addEventListener("click", async () => { await api("leidas", {}); cargar(); });

  let ultimoMax = Number(sessionStorage.getItem("lexa_avisos_max") || 0);
  async function cargar() {
    const d = await api("lista");
    if (!d.ok) return;
    botones.forEach(b => { const n = b.querySelector("[data-campana-n]"); n.hidden = !d.sin_leer; n.textContent = d.sin_leer > 9 ? "9+" : d.sin_leer; });
    const lista = q("lista");
    lista.textContent = "";
    if (!d.avisos.length) {
      lista.appendChild(el("p", "avisos__vacio", "No tienes avisos. Aquí verás los pagarés por vencer y tus recordatorios."));
    }
    d.avisos.forEach(a => {
      const it = el("a", "avisos__item" + (Number(a.leida) ? "" : " avisos__item--nuevo"));
      it.href = a.url;
      it.appendChild(el("span", "avisos__ico avisos__ico--" + a.tipo, ICONOS[a.tipo] || "🔔"));
      const t = el("span", "avisos__txt");
      t.appendChild(el("strong", "", a.titulo));
      t.appendChild(el("small", "", a.cuerpo));
      t.appendChild(el("time", "", a.hace));
      it.appendChild(t);
      it.addEventListener("click", () => {
        fetch("api_notificaciones.php?op=leidas", { method: "POST", keepalive: true, credentials: "same-origin",
          headers: { "Content-Type": "application/json", "X-CSRF": csrf }, body: JSON.stringify({ id: a.id }) }).catch(() => {});
      });
      lista.appendChild(it);
    });
    // Aviso dentro de la app cuando llega algo nuevo mientras está abierta
    const max = d.avisos.length ? Number(d.avisos[0].id) : 0;
    if (ultimoMax && max > ultimoMax && !Number(d.avisos[0].leida)) toast(d.avisos[0]);
    ultimoMax = max; sessionStorage.setItem("lexa_avisos_max", String(max));
  }

  function toast(a) {
    const t = el("a", "avisos-toast");
    t.href = a.url;
    t.appendChild(el("span", "avisos__ico avisos__ico--" + a.tipo, ICONOS[a.tipo] || "🔔"));
    const x = el("span", "avisos__txt"); x.appendChild(el("strong", "", a.titulo)); x.appendChild(el("small", "", a.cuerpo)); t.appendChild(x);
    document.body.appendChild(t);
    setTimeout(() => t.classList.add("fuera"), 7000);
    setTimeout(() => t.remove(), 7600);
  }

  /* ---------- Push en este dispositivo ---------- */
  async function guardarToken(token) {
    try { const c = await caches.open("lexa-push"); await c.put("push-token", new Response(token)); } catch (e) { /* sin Cache API */ }
  }

  async function suscribir() {
    const permiso = await Notification.requestPermission();
    if (permiso !== "granted") { pintarPush("Bloqueaste las notificaciones. Actívalas en el candado junto a la dirección."); return; }
    const reg = await navigator.serviceWorker.ready;
    const { clave } = await api("clave");
    let sub = await reg.pushManager.getSubscription();
    if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64aBytes(clave) });
    const r = await api("suscribir", { subscription: sub.toJSON() });
    if (r.ok) { await guardarToken(r.token); localStorage.setItem("lexa_push", "1"); }
    pintarPush(r.ok ? "¡Listo! Este dispositivo recibirá los avisos." : "No se pudo activar.");
  }

  async function desuscribir() {
    const reg = await navigator.serviceWorker.ready;
    const sub = await reg.pushManager.getSubscription();
    if (sub) { await api("desuscribir", { endpoint: sub.endpoint }); await sub.unsubscribe(); }
    localStorage.removeItem("lexa_push");
    pintarPush("Notificaciones desactivadas en este dispositivo.");
  }

  async function pintarPush(mensaje) {
    const box = q("push");
    box.textContent = "";
    let estado = "no";
    if (!soportaPush) estado = esiOS && !instalada ? "ios" : "sin";
    else if (Notification.permission === "denied") estado = "bloqueado";
    else if (Notification.permission === "granted") {
      const reg = await navigator.serviceWorker.getRegistration();
      const sub = reg && await reg.pushManager.getSubscription();
      estado = sub ? "si" : "no";
    }
    const txt = {
      no: "Recibe avisos en este dispositivo aunque la app esté cerrada.",
      si: "🔔 Notificaciones activas en este dispositivo.",
      bloqueado: "Las notificaciones están bloqueadas. Permítelas en el candado junto a la dirección del sitio.",
      ios: "En iPhone: toca Compartir → «Agregar a inicio», abre la app desde ahí y activa los avisos.",
      sin: "Este navegador no permite notificaciones (se necesita https y Chrome, Edge, Firefox o Safari)."
    }[estado];
    box.appendChild(el("p", "", mensaje || txt));
    if (estado === "no") {
      const b = el("button", "btn btn--primario btn--chico", "Activar notificaciones");
      b.type = "button"; b.addEventListener("click", () => suscribir().catch(e => pintarPush("No se pudo activar: " + e.message)));
      box.appendChild(b);
    }
    if (estado === "si") {
      const p = el("button", "btn btn--sec btn--chico", "Enviar prueba"); p.type = "button";
      p.addEventListener("click", async () => { const r = await api("probar", {}); pintarPush(r.enviados ? "Prueba enviada: debe aparecer en unos segundos." : "No se pudo enviar la prueba (revisa que el hosting permita conexiones salientes)."); cargar(); });
      const d = el("button", "avisos__link", "Desactivar"); d.type = "button"; d.addEventListener("click", desuscribir);
      box.appendChild(p); box.appendChild(d);
    }
  }

  /* ---------- Ciclo ---------- */
  async function revisar() {
    const ult = Number(localStorage.getItem("lexa_revision") || 0);
    if (Date.now() - ult > 10 * 60000) {
      localStorage.setItem("lexa_revision", String(Date.now()));
      await api("revisar", {});
    }
    cargar();
  }
  revisar();
  setInterval(() => { if (!document.hidden) revisar(); }, 120000);

  // Si ya había permiso, renueva el token del service worker en silencio
  if (soportaPush && Notification.permission === "granted" && localStorage.getItem("lexa_push")) {
    navigator.serviceWorker.ready.then(reg => reg.pushManager.getSubscription()).then(async sub => {
      if (!sub) return;
      const r = await api("suscribir", { subscription: sub.toJSON() });
      if (r.ok) guardarToken(r.token);
    }).catch(() => {});
  }

  // Botones en otras pantallas (Ajustes)
  document.addEventListener("click", e => { if (e.target.closest("[data-avisos-abrir]")) { e.preventDefault(); e.stopPropagation(); abrir(); } });
})();
