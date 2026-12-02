/* ============ PWA · Lexa Legal + Pagarés ============
   Se carga en todas las páginas. Se encarga de:
   1. Registrar el service worker (solo con https o localhost) y avisar si hay versión nueva
   2. Botón «Instalar app» (Chrome/Edge/Android) e instrucciones para iOS/Safari
   3. Aviso de conexión (en línea / sin conexión)
   4. Cola sin conexión: los formularios POST enviados sin internet se guardan en IndexedDB
      y se envían solos al volver la conexión (así no se pierde el progreso)
   5. Borrador de formularios: lo escrito se conserva si se cierra la página sin enviar */
(function () {
  "use strict";
  const tag = document.querySelector('script[src*="pwa.js"]');
  const RAIZ = new URL("../", tag ? tag.src : location.href).href;   // carpeta raíz del sitio

  /* ---------- Avisos ---------- */
  let barra;
  function aviso(texto, tipo, ms) {
    if (!barra) {
      barra = document.createElement("div");
      barra.className = "pwa-aviso";
      barra.setAttribute("role", "status");
      barra.setAttribute("aria-live", "polite");
      document.body.appendChild(barra);
    }
    barra.className = "pwa-aviso pwa-aviso--" + (tipo || "info");
    barra.textContent = texto;
    barra.hidden = false;
    clearTimeout(aviso.t);
    if (ms) aviso.t = setTimeout(() => { barra.hidden = true; }, ms);
    return barra;
  }

  /* ---------- 1. Service worker ---------- */
  if ("serviceWorker" in navigator && /^https?:$/.test(location.protocol)) {
    navigator.serviceWorker.register(RAIZ + "sw.js").then(reg => {
      /* «Nueva versión disponible»: banner en la página + notificación del sistema si hay permiso */
      const avisarVersion = trabajador => {
        if (!trabajador || !navigator.serviceWorker.controller) return;
        if (document.querySelector(".pwa-version")) return;
        const b = document.createElement("div");
        b.className = "pwa-version";
        b.setAttribute("role", "status");
        b.innerHTML = '<span class="pwa-version__ico">✨</span><span><strong>Nueva versión disponible</strong>' +
          '<small>Actualiza para ver las mejoras.</small></span>';
        const si = document.createElement("button");
        si.type = "button"; si.className = "pwa-version__btn"; si.textContent = "Actualizar";
        si.onclick = () => { si.disabled = true; si.textContent = "Actualizando…"; trabajador.postMessage("SKIP_WAITING"); };
        const no = document.createElement("button");
        no.type = "button"; no.className = "pwa-version__x"; no.setAttribute("aria-label", "Más tarde"); no.textContent = "✕";
        no.onclick = () => b.remove();
        b.append(si, no);
        document.body.appendChild(b);
        if ("Notification" in window && Notification.permission === "granted" && !sessionStorage.getItem("lexa_notif_version")) {
          sessionStorage.setItem("lexa_notif_version", "1");
          reg.showNotification("Nueva versión disponible", {
            body: "Toca para actualizar Pagarés · Lexa Legal.", tag: "version",
            icon: RAIZ + "assets/icons/icon-192.png", data: { actualizar: true, url: location.href }
          }).catch(() => {});
        }
      };
      if (reg.waiting) avisarVersion(reg.waiting);
      reg.addEventListener("updatefound", () => {
        const nuevo = reg.installing;
        if (!nuevo) return;
        nuevo.addEventListener("statechange", () => { if (nuevo.state === "installed") avisarVersion(nuevo); });
      });
      // Busca versiones nuevas cada 30 minutos y al volver a la app
      setInterval(() => reg.update().catch(() => {}), 30 * 60000);
      document.addEventListener("visibilitychange", () => { if (!document.hidden) reg.update().catch(() => {}); });
    }).catch(() => {});
    let recargado = false;
    navigator.serviceWorker.addEventListener("controllerchange", () => {
      if (recargado || !navigator.serviceWorker.controller) return;
      recargado = true;
      if (!document.querySelector("form[data-pwa-no-recargar]")) location.reload();
    });
  }

  /* ---------- 2. Instalación ---------- */
  const esiOS = /iphone|ipad|ipod/i.test(navigator.userAgent) ||
                (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  const instalada = window.matchMedia("(display-mode: standalone)").matches || navigator.standalone === true;
  let eventoInstalar = null;
  let botonInstalar = null;

  function crearBoton() {
    if (botonInstalar || instalada) return;
    const destino = document.querySelector(".nav ul") || document.querySelector(".barra__nav") || document.querySelector(".lado__nav");
    if (!destino) return;
    botonInstalar = document.createElement("button");
    botonInstalar.type = "button";
    botonInstalar.className = "pwa-instalar";
    botonInstalar.textContent = "Instalar app";
    botonInstalar.hidden = true;
    botonInstalar.addEventListener("click", async () => {
      if (eventoInstalar) {
        eventoInstalar.prompt();
        await eventoInstalar.userChoice.catch(() => null);
        eventoInstalar = null;
        botonInstalar.hidden = true;
      } else if (esiOS) {
        aviso("En iPhone/iPad: toca Compartir y luego «Añadir a pantalla de inicio».", "info", 9000);
      }
    });
    if (destino.tagName === "UL") {
      const li = document.createElement("li");
      li.appendChild(botonInstalar);
      destino.appendChild(li);
    } else {
      destino.appendChild(botonInstalar);
    }
    if (esiOS) botonInstalar.hidden = false;   // iOS no lanza beforeinstallprompt
  }
  window.addEventListener("beforeinstallprompt", e => {
    e.preventDefault();
    eventoInstalar = e;
    crearBoton();
    if (botonInstalar) botonInstalar.hidden = false;
  });
  window.addEventListener("appinstalled", () => {
    eventoInstalar = null;
    if (botonInstalar) botonInstalar.hidden = true;
    aviso("Aplicación instalada.", "ok", 4000);
  });
  crearBoton();

  /* ---------- 3. Estado de la conexión ---------- */
  function estadoConexion() {
    if (!navigator.onLine) {
      aviso("Sin conexión. Puedes seguir consultando lo ya abierto; lo que guardes se enviará al volver internet.", "alerta");
    } else if (barra && barra.classList.contains("pwa-aviso--alerta")) {
      aviso("Conexión restablecida.", "ok", 3500);
    }
  }
  window.addEventListener("offline", estadoConexion);
  window.addEventListener("online", () => { estadoConexion(); vaciarCola(); });
  if (!navigator.onLine) estadoConexion();

  /* ---------- 4. Cola sin conexión (IndexedDB) ---------- */
  const BD = "lexa-pwa", TABLA = "cola";
  function abrirBD() {
    return new Promise((ok, mal) => {
      if (!("indexedDB" in window)) return mal(new Error("sin IndexedDB"));
      const r = indexedDB.open(BD, 1);
      r.onupgradeneeded = () => r.result.createObjectStore(TABLA, { keyPath: "id", autoIncrement: true });
      r.onsuccess = () => ok(r.result);
      r.onerror = () => mal(r.error);
    });
  }
  function operar(modo, fn) {
    return abrirBD().then(db => new Promise((ok, mal) => {
      const t = db.transaction(TABLA, modo), s = t.objectStore(TABLA), r = fn(s);
      t.oncomplete = () => ok(r && r.result);
      t.onerror = () => mal(t.error);
    }));
  }
  const guardarEnCola = item => operar("readwrite", s => s.add(item));
  const leerCola = () => operar("readonly", s => s.getAll());
  const borrarDeCola = id => operar("readwrite", s => s.delete(id));

  let enviando = false;
  async function vaciarCola() {
    if (enviando || !navigator.onLine) return;
    enviando = true;
    let enviados = 0, fallidos = 0;
    try {
      const pendientes = await leerCola();
      for (const p of pendientes) {
        try {
          const datos = new URLSearchParams();
          p.campos.forEach(([k, v]) => datos.append(k, v));
          const r = await fetch(p.url, {
            method: "POST",
            headers: { "Content-Type": "application/x-www-form-urlencoded" },
            body: datos,
            credentials: "same-origin"
          });
          if (r.ok) { await borrarDeCola(p.id); enviados++; }
          else if (r.status >= 400 && r.status < 500) { await borrarDeCola(p.id); fallidos++; }
          else break;                       // error del servidor: reintentar más tarde
        } catch (e) { break; }              // sin red otra vez
      }
    } catch (e) { /* IndexedDB no disponible */ }
    enviando = false;
    if (enviados) {
      aviso("Se enviaron " + enviados + " cambio(s) guardados sin conexión. Actualizando datos…", "ok");
      setTimeout(() => location.reload(), 1200);
    } else if (fallidos) {
      aviso("Algún cambio guardado sin conexión fue rechazado por el servidor.", "alerta", 6000);
    }
  }
  vaciarCola();

  document.addEventListener("submit", e => {
    const f = e.target;
    if (e.defaultPrevented || !f || f.tagName !== "FORM") return;
    if ((f.method || "get").toLowerCase() !== "post") return;
    borrarBorrador(f);
    if (navigator.onLine) return;
    e.preventDefault();
    let datos;
    try { datos = new FormData(f, e.submitter); } catch (x) { datos = new FormData(f); }
    const campos = [];
    datos.forEach((v, k) => { if (typeof v === "string") campos.push([k, v]); });
    guardarEnCola({ url: f.action, campos, fecha: Date.now() })
      .then(() => aviso("Guardado en este dispositivo. Se enviará automáticamente al volver la conexión.", "ok", 7000))
      .catch(() => aviso("No hay conexión y no se pudo guardar. Inténtalo de nuevo cuando vuelva internet.", "alerta", 7000));
  });

  /* ---------- 5. Borrador de formularios ---------- */
  const clave = f => "lexa_borrador:" + (f.getAttribute("action") || location.pathname) + ":" + (f.id || "");
  function borrarBorrador(f) { try { localStorage.removeItem(clave(f)); } catch (e) { /* ignorar */ } }
  function camposTexto(f) {
    return [...f.elements].filter(c => c.name && /^(text|search|email|tel|number|date|textarea|select-one)$/.test(c.type));
  }
  document.querySelectorAll("form").forEach(f => {
    const metodo = (f.method || "get").toLowerCase();
    if (metodo !== "post" || f.hasAttribute("data-sin-borrador")) return;
    const campos = camposTexto(f);
    if (!campos.length) return;
    const vacio = campos.every(c => !c.value || c.value === c.defaultValue && c.type === "select-one");
    if (vacio) {
      try {
        const g = JSON.parse(localStorage.getItem(clave(f)) || "null");
        if (g && Date.now() - g.t < 7 * 864e5) {
          campos.forEach(c => { if (g.v[c.name] != null) c.value = g.v[c.name]; });
        }
      } catch (e) { /* ignorar */ }
    }
    f.addEventListener("input", () => {
      const v = {};
      camposTexto(f).forEach(c => { v[c.name] = c.value; });
      try { localStorage.setItem(clave(f), JSON.stringify({ t: Date.now(), v })); } catch (e) { /* ignorar */ }
    });
  });
})();
