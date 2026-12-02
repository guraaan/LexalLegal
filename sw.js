/* ============ SERVICE WORKER · Lexa Legal + Pagarés ============
   Estrategias:
   - Páginas (HTML y PHP): red primero; sin conexión usa la última copia guardada u offline.html
     (los datos de los deudores vienen de la base de datos, así que sin internet solo se
      pueden consultar las pantallas que ya se abrieron; no se puede guardar nada)
   - Archivos propios (CSS, JS, imágenes): caché primero y se actualizan en segundo plano
   - Fuentes de Google: caché primero y se actualizan en segundo plano
   - Video: no se guarda (los videos usan solicitudes parciales)
   - Los envíos de formularios (POST) nunca pasan por la caché
   - APIs (WhatsApp, WebAuthn), login y salir siempre van a la red
   - Al cerrar sesión (salir.php) se borran las cachés para no dejar datos en el dispositivo
   Para publicar cambios, sube el número de VERSION. */

const VERSION = "v15";
const CACHE_ESTATICO = `lexa-estatico-${VERSION}`;
const CACHE_EXTERNO = `lexa-externo-${VERSION}`;

const PRECACHE = [
  "./",
  "index.html",
  "offline.html",
  "manifest-vista.html",
  "manifest.json",
  "tecnologias.html",
  "js/pwa.js",
  "css/styles.css",
  "js/script.js",
  "pagares/css/app.css",
  "pagares/css/pagare.css",
  "pagares/js/app.js",
  "pagares/js/deuda.js",
  "pagares/js/voz-parser.js",
  "pagares/js/voz.js",
  "pagares/js/voz-formularios.js",
  "pagares/js/imprimir.js",
  "pagares/js/passkeys.js",
  "pagares/js/wa-chat.js",
  "pagares/js/avisos.js",
  "pagares/js/llave-accion.js",
  "pagares/css/tema.css",
  "pagares/img/hero-despacho.svg",
  "pagares/img/vacio-carpeta.svg",
  "pagares/img/vacio-chat.svg",
  "pagares/img/seguridad.svg",
  "pagares/js/voz-dictado.js",
  "assets/img/logo.svg",
  "assets/img/hero.svg",
  "assets/img/poster.jpg",
  "assets/img/equipo-1.svg",
  "assets/img/equipo-2.svg",
  "assets/img/equipo-3.svg",
  "assets/icons/icon-192.png",
  "assets/icons/icon-512.png",
  "assets/icons/icon-maskable-512.png"
];

/* 1. Instalación: guarda los archivos esenciales (si uno falla, se omite y no se rompe la instalación) */
self.addEventListener("install", evento => {
  evento.waitUntil(
    caches.open(CACHE_ESTATICO)
      .then(cache => Promise.all(PRECACHE.map(url =>
        fetch(url).then(r => { if (esArchivoValido(url, r)) return cache.put(url, r); }).catch(() => null)
      )))
      // Primera instalación: se activa de inmediato. Actualización: espera a que el usuario
      // pulse «Actualizar» en el aviso «Nueva versión disponible».
      .then(() => { if (!self.registration.active) return self.skipWaiting(); })
  );
});

/* 2. Activación: borra cachés de versiones anteriores */
self.addEventListener("activate", evento => {
  evento.waitUntil(
    caches.keys()
      .then(nombres => Promise.all(
        nombres.filter(n => ![CACHE_ESTATICO, CACHE_EXTERNO, "lexa-push"].includes(n)).map(n => caches.delete(n))
      ))
      .then(() => self.clients.claim())
  );
});

/* 3. Peticiones */
self.addEventListener("fetch", evento => {
  const peticion = evento.request;
  // Formularios enviados sin red (aunque el navegador crea que hay conexión): se guardan en la cola
  if (peticion.method === "POST" && peticion.mode === "navigate"
      && new URL(peticion.url).origin === self.location.origin
      && !/\/(login|salir)\.php$/.test(new URL(peticion.url).pathname)) {
    evento.respondWith(postConRespaldo(peticion));
    return;
  }
  if (peticion.method !== "GET" || peticion.headers.has("range")) return;

  const url = new URL(peticion.url);
  const esMismoOrigen = url.origin === self.location.origin;
  const esFuente = ["fonts.googleapis.com", "fonts.gstatic.com"].includes(url.hostname);

  // Nunca se guardan en caché: APIs, inicio/cierre de sesión, webhook y cron (datos vivos o privados)
  if (esMismoOrigen && /\/pagares\/(api_[a-z_]+|login|salir|webhook_whatsapp|cron_recordatorios|cron_avisos)\.php$/.test(url.pathname)) return;

  if (peticion.mode === "navigate") {
    evento.respondWith(paginaRedPrimero(peticion));
  } else if (esMismoOrigen && !url.pathname.endsWith(".mp4")) {
    evento.respondWith(cachePrimero(peticion, CACHE_ESTATICO));
  } else if (esFuente) {
    evento.respondWith(cachePrimero(peticion, CACHE_EXTERNO));
  }
});

/* InfinityFree a veces responde con una página de verificación (aes.js) en lugar de la página real:
   esa respuesta no se guarda en la caché. */
async function esPaginaReal(respuesta) {
  try {
    const texto = await respuesta.text();
    return !(texto.length < 4000 && /aes\.js|slowAES|__test=/.test(texto));
  } catch (e) { return true; }
}

/* POST con respaldo: si la red falla, el formulario se guarda en IndexedDB (misma cola que js/pwa.js)
   y se muestra una página de confirmación. Al volver la conexión, la página lo envía sola. */
function abrirCola() {
  return new Promise((ok, mal) => {
    const r = indexedDB.open("lexa-pwa", 1);
    r.onupgradeneeded = () => r.result.createObjectStore("cola", { keyPath: "id", autoIncrement: true });
    r.onsuccess = () => ok(r.result);
    r.onerror = () => mal(r.error);
  });
}
async function postConRespaldo(peticion) {
  const copia = peticion.clone();
  try {
    return await fetch(peticion);
  } catch (e) {
    const tipo = copia.headers.get("content-type") || "";
    const campos = [];
    if (tipo.includes("application/x-www-form-urlencoded")) {
      new URLSearchParams(await copia.text()).forEach((v, k) => campos.push([k, v]));
    } else {
      (await copia.formData()).forEach((v, k) => { if (typeof v === "string") campos.push([k, v]); });
    }
    const db = await abrirCola();
    await new Promise((ok, mal) => {
      const t = db.transaction("cola", "readwrite");
      t.objectStore("cola").add({ url: peticion.url, campos, fecha: Date.now() });
      t.oncomplete = ok; t.onerror = () => mal(t.error);
    });
    const volver = copia.referrer && new URL(copia.referrer).origin === self.location.origin ? copia.referrer : peticion.url;
    const html = `<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Guardado sin conexión</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:#f3f6f4;color:#1b2b27;font:400 1rem/1.6 system-ui,sans-serif}
.c{max-width:30rem;text-align:center;background:#fff;border-radius:24px;padding:2rem;box-shadow:0 18px 50px rgba(10,35,28,.12)}h1{font:700 1.6rem Georgia,serif;margin:.6rem 0}
p{color:#51645e}a{display:inline-block;margin-top:.6rem;background:#b8893b;color:#1b1407;font-weight:700;text-decoration:none;border-radius:999px;padding:.75rem 1.3rem}
.i{font-size:2.6rem}</style></head><body><main class="c"><div class="i">💾</div><h1>Guardado en este dispositivo</h1>
<p>No hay conexión a internet. Tus datos quedaron guardados y se enviarán automáticamente en cuanto vuelva la conexión. No tienes que volver a escribirlos.</p>
<a href="${volver}">Volver</a></main><script>addEventListener("online",()=>location.href=${JSON.stringify(volver)})</script></body></html>`;
    return new Response(html, { status: 200, headers: { "Content-Type": "text/html; charset=utf-8" } });
  }
}

/* InfinityFree puede responder con una página HTML de verificación (código 200) en lugar del
   archivo pedido. Si se pidió algo que no es una página y llega HTML, NO se guarda en la caché. */
function esArchivoValido(url, respuesta) {
  if (!respuesta || !respuesta.ok) return false;
  const tipo = (respuesta.headers.get("content-type") || "").toLowerCase();
  const esPagina = /\.(html?|php)(\?|$)/i.test(url) || /\/$/.test(url.split("?")[0]);
  return esPagina || !tipo.includes("text/html");
}

async function paginaRedPrimero(peticion) {
  try {
    const respuesta = await fetch(peticion);
    const cache = await caches.open(CACHE_ESTATICO);
    if (respuesta.ok && await esPaginaReal(respuesta.clone())) {
      cache.put(peticion, respuesta.clone());
    } else if (respuesta.type === "opaqueredirect" || respuesta.status === 404 || respuesta.status === 410) {
      // La página ya no existe o redirige (ej. un expediente eliminado): se quita la copia vieja
      cache.delete(peticion);
    }
    return respuesta;
  } catch {
    const guardada = await caches.match(peticion);
    if (guardada) return limpiar(guardada);
    return (await caches.match("offline.html")) || Response.error();
  }
}

/* Una respuesta marcada como "redirigida" no puede entregarse a una navegación: se vuelve a envolver */
async function limpiar(r) {
  if (!r.redirected) return r;
  return new Response(await r.blob(), { status: r.status, statusText: r.statusText, headers: r.headers });
}

async function cachePrimero(peticion, nombreCache) {
  const cache = await caches.open(nombreCache);
  const guardada = await cache.match(peticion);
  const actualizar = fetch(peticion)
    .then(respuesta => {
      if (esArchivoValido(peticion.url, respuesta) || respuesta.type === "opaque") cache.put(peticion, respuesta.clone());
      return respuesta;
    })
    .catch(() => null);
  return guardada || (await actualizar) || Response.error();
}

/* 4. Permite activar una versión nueva desde la página */
self.addEventListener("message", evento => {
  if (evento.data === "SKIP_WAITING") self.skipWaiting();
});


/* 5. Notificaciones push (Web Push, gratis).
   El servidor manda un push vacío; aquí se pide el texto con el token de este dispositivo. */
const BASE = self.registration.scope;                 // https://dominio/ (raíz del sitio)
async function tokenPush() {
  try { const r = await (await caches.open("lexa-push")).match("push-token"); return r ? await r.text() : ""; }
  catch (e) { return ""; }
}
self.addEventListener("push", evento => {
  evento.waitUntil((async () => {
    let avisos = [];
    try {
      const t = await tokenPush();
      if (t) {
        const r = await fetch(BASE + "pagares/api_notificaciones.php?op=sw&token=" + encodeURIComponent(t), { cache: "no-store" });
        avisos = (await r.json()).avisos || [];
      }
    } catch (e) { /* sin red: aviso genérico */ }
    if (!avisos.length) {
      avisos = [{ titulo: "Pagarés · Lexa Legal", cuerpo: "Tienes avisos nuevos. Toca para verlos.", url: "index.php", id: "gen" }];
    }
    await Promise.all(avisos.slice(0, 3).map(a => self.registration.showNotification(a.titulo, {
      body: a.cuerpo,
      icon: BASE + "assets/icons/icon-192.png",
      badge: BASE + "assets/icons/icon-192.png",
      tag: "aviso-" + a.id,
      data: { url: BASE + "pagares/" + a.url },
      vibrate: [120, 60, 120],
      lang: "es-MX"
    })));
  })());
});

self.addEventListener("notificationclick", evento => {
  evento.notification.close();
  const datos = evento.notification.data || {};
  if (datos.actualizar) self.skipWaiting();
  const url = datos.url || BASE + "pagares/index.php";
  evento.waitUntil((async () => {
    const ventanas = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
    const misma = ventanas.find(v => v.url.startsWith(BASE));
    if (misma) { await misma.focus(); return misma.navigate ? misma.navigate(url) : null; }
    return self.clients.openWindow(url);
  })());
});
