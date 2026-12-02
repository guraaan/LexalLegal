/* ==========================================================================
   Chat estilo WhatsApp — un solo componente para:
     · el chat flotante pequeño (esquina inferior derecha, en todas las páginas)
     · la pantalla completa «Mensajes» (historial grande)
   Modo gratuito (wa.me): «Enviar» abre WhatsApp con el número y el texto listos;
   el abogado solo pulsa Enviar allí. Todo queda guardado en el historial.
   ========================================================================== */
(function () {
  "use strict";
  const csrf = (document.querySelector('meta[name="csrf"]') || {}).content || "";
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;

  /* Llamada a la API con límite de tiempo y sin «quedarse cargando» si el servidor falla */
  async function api(op, cuerpo, params) {
    const url = "api_whatsapp.php?op=" + op + (params ? "&" + new URLSearchParams(params) : "");
    const ctrl = window.AbortController ? new AbortController() : null;
    const t = ctrl ? setTimeout(() => ctrl.abort(), 20000) : null;
    try {
      const r = await fetch(url, Object.assign({ credentials: "same-origin", cache: "no-store", signal: ctrl ? ctrl.signal : undefined },
        cuerpo === undefined ? {} : { method: "POST", headers: { "Content-Type": "application/json", "X-CSRF": csrf }, body: JSON.stringify(cuerpo) }));
      if (r.status === 401) { location.href = "login.php"; return { ok: false, error: "Tu sesión terminó." }; }
      const texto = await r.text();
      try { return JSON.parse(texto); }
      catch (e) {
        // El hosting respondió con HTML (error de PHP, página de verificación del hosting, etc.)
        return { ok: false, error: r.ok ? "El servidor respondió algo inesperado. Recarga la página (si sigue, abre Ajustes → Diagnóstico)." :
                                          "Error del servidor (" + r.status + "). Abre Ajustes → Diagnóstico para ver la causa." };
      }
    } catch (e) {
      return { ok: false, error: navigator.onLine ? "No se pudo conectar con el servidor. Inténtalo de nuevo." : "Sin conexión a internet: los mensajes necesitan red." };
    } finally { if (t) clearTimeout(t); }
  }
  const el = (tag, cls, txt) => { const e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; };
  const iniciales = n => (n || "?").replace(/^(lic|licda|dr|dra|ing)\.?\s+/i, "").split(/\s+/).slice(0, 2).map(p => p[0] || "").join("").toUpperCase();
  const wame = (tel, txt) => "https://wa.me/" + tel + "?text=" + encodeURIComponent(txt);
  const TICKS = { abierto: "↗", pendiente: "🕓", enviado: "✓", entregado: "✓✓", leido: "✓✓", error: "⚠", vista_previa: "👁" };

  /* ---------- Diálogo de confirmación compartido ---------- */
  function confirmar({ para, texto, nota, boton }) {
    return new Promise(res => {
      let d = document.getElementById("wa-dlg");
      if (!d) {
        d = el("dialog", "dialogo wa-dlg"); d.id = "wa-dlg";
        d.innerHTML = '<h2>¿Enviar este mensaje?</h2><p class="wa-dlg__para"></p>' +
          '<div class="wa-burbuja wa-burbuja--saliente"><span class="wa-burbuja__txt"></span></div>' +
          '<p class="ayuda wa-dlg__nota"></p><div class="acciones"><button type="button" class="btn btn--primario" data-r="1"></button>' +
          '<button type="button" class="btn btn--sec" data-r="0">No, volver</button></div>';
        document.body.appendChild(d);
      }
      d.querySelector(".wa-dlg__para").textContent = "Para: " + para;
      d.querySelector(".wa-burbuja__txt").textContent = texto;
      d.querySelector(".wa-dlg__nota").textContent = nota;
      d.querySelector('[data-r="1"]').textContent = boton;
      d.onclick = e => { const b = e.target.closest("[data-r]"); if (!b) return; d.close(); res(b.dataset.r === "1"); };
      d.oncancel = () => res(false);
      if (d.showModal) d.showModal(); else res(window.confirm("¿Enviar a " + para + "?"));
    });
  }

  class Chat {
    constructor(raiz) {
      this.r = raiz;
      this.modo = raiz.dataset.modo;
      this.prov = raiz.dataset.proveedor;
      this.w = n => raiz.querySelector('[data-w="' + n + '"]');
      this.actual = null; this.plantilla = null; this.cargada = false;
      this.enlazar();
    }

    enlazar() {
      let t = null;
      this.w("q").addEventListener("input", () => { clearTimeout(t); t = setTimeout(() => this.lista(), 250); });
      this.w("atras").addEventListener("click", () => this.verLista());
      const txt = this.w("texto");
      txt.addEventListener("input", () => { this.autoalto(); this.revisarAviso(); });
      txt.addEventListener("keydown", e => { if (e.key === "Enter" && !e.shiftKey && this.modo === "completo") { e.preventDefault(); this.enviar(); } });
      this.w("enviar").addEventListener("click", () => this.enviar());
      this.w("programar").addEventListener("click", () => this.programar());
      this.w("tel-form").addEventListener("submit", e => { e.preventDefault(); this.verificar(); });
      this.w("tel-cambiar").addEventListener("click", () => { this.w("tel-form").hidden = false; this.w("tel-input").focus(); });
      this.mic();
      const z = n => String(n).padStart(2, "0"), d = new Date(Date.now() + 5 * 60000);
      this.w("fecha").min = d.getFullYear() + "-" + z(d.getMonth() + 1) + "-" + z(d.getDate()) + "T" + z(d.getHours()) + ":" + z(d.getMinutes());
    }

    estado(t, error) { const s = this.w("estado"); s.textContent = t || ""; s.classList.toggle("wa__estado--error", !!error); }
    autoalto() { const t = this.w("texto"); t.style.height = "auto"; t.style.height = Math.min(t.scrollHeight, 140) + "px"; }

    async iniciar() {
      if (this.cargada) return;
      this.cargada = true;
      try { await this.lista(); }
      catch (e) { this.w("items").innerHTML = '<p class="wa__vacio">No se pudo mostrar la lista. Recarga la página.</p>'; this.cargada = false; return; }
      this.pendientes();
      const ini = Number(this.r.dataset.inicial);
      if (ini) this.abrir(ini);
    }

    /* ---------- Lista ---------- */
    async lista() {
      const d = await api("conversaciones", undefined, { q: this.w("q").value.trim() });
      const cont = this.w("items");
      cont.textContent = "";
      if (!d.ok) {
        const v = el("div", "wa__vacio");
        v.appendChild(el("p", "", d.error));
        const b = el("button", "btn btn--sec btn--chico", "Reintentar"); b.type = "button";
        b.addEventListener("click", () => { cont.innerHTML = '<p class="wa__vacio">Cargando…</p>'; this.lista(); });
        v.appendChild(b); cont.appendChild(v); return;
      }
      if (!d.conversaciones.length) {
        const v = el("div", "wa__vacio");
        v.innerHTML = '<img src="img/vacio-chat.svg" width="140" height="100" alt="" onerror="this.remove()">';
        v.appendChild(el("p", "", "No hay deudores con teléfono. Agrega su teléfono en el expediente."));
        cont.appendChild(v); return;
      }
      d.conversaciones.forEach(c => {
        const b = el("button", "wa__item"); b.type = "button"; b.setAttribute("role", "listitem"); b.dataset.id = c.id_cliente;
        if (this.actual && this.actual.deudor.id_cliente === c.id_cliente) b.setAttribute("aria-current", "true");
        b.appendChild(el("span", "avatar", iniciales(c.nombre)));
        const t = el("span", "wa__item-txt");
        const fila = el("span", "wa__item-fila");
        fila.appendChild(el("strong", "", c.nombre));
        if (c.ultimo_fecha) fila.appendChild(el("time", "", c.ultimo_fecha));
        t.appendChild(fila);
        const sub = el("span", "wa__item-fila");
        sub.appendChild(el("small", "", c.ultimo || ("Expediente " + c.expediente)));
        if (!c.telefono_valido) sub.appendChild(el("span", "chip chip--error", "Número inválido"));
        else if (!c.verificado) sub.appendChild(el("span", "chip chip--aviso", "Verificar"));
        if (c.programados) sub.appendChild(el("span", "chip", "⏰ " + c.programados));
        t.appendChild(sub);
        b.appendChild(t);
        b.addEventListener("click", () => this.abrir(c.id_cliente));
        cont.appendChild(b);
      });
    }

    /* ---------- Recordatorios que ya tocan (modo gratuito) ---------- */
    async pendientes() {
      const d = await api("pendientes");
      const box = this.w("pendientes");
      const lista = (d.ok && d.pendientes) || [];
      box.hidden = !lista.length;
      box.textContent = "";
      document.dispatchEvent(new CustomEvent("wa:pendientes", { detail: lista.length }));
      if (!lista.length) return;
      box.appendChild(el("strong", "", "⏰ " + lista.length + (lista.length === 1 ? " recordatorio listo para enviar" : " recordatorios listos para enviar")));
      lista.forEach(p => {
        const f = el("div", "wa__pend");
        const t = el("span", "");
        t.appendChild(el("b", "", p.nombre));
        t.appendChild(el("small", "", " · " + p.cuando + " · " + p.contenido.slice(0, 60) + (p.contenido.length > 60 ? "…" : "")));
        f.appendChild(t);
        const a = el("a", "btn btn--primario btn--chico", "Enviar");
        a.href = p.enlace; a.target = "_blank"; a.rel = "noopener";
        a.addEventListener("click", async () => {          // el enlace abre WhatsApp; aquí se registra
          await api("enviar_recordatorio", { id: p.id });
          this.pendientes(); this.lista();
          if (this.actual && this.actual.deudor.id_cliente === p.id_cliente) this.abrir(p.id_cliente, true);
        });
        f.appendChild(a);
        box.appendChild(f);
      });
    }

    verLista() {
      this.r.classList.remove("wa--en-chat");
      this.w("chat").hidden = this.modo === "mini";
      if (this.modo === "mini") this.w("lista").hidden = false;
      this.w("q").focus();
    }

    /* ---------- Conversación ---------- */
    async abrir(id, mantener) {
      const d = await api("conversacion", undefined, { id_cliente: id });
      if (!d.ok) { this.estado(d.error, true); return; }
      this.actual = d;
      this.r.classList.add("wa--en-chat");
      this.w("chat").hidden = false;
      if (this.modo === "mini") this.w("lista").hidden = true;
      const bienv = this.w("bienvenida"); if (bienv) bienv.hidden = true;
      this.w("avatar").textContent = iniciales(d.deudor.nombre);
      this.w("nombre").textContent = d.deudor.nombre;
      this.w("sub").textContent = "Exp. " + d.deudor.expediente + " · " + d.deudor.pagare;
      const ex = this.w("expediente"); if (ex) ex.href = "expediente.php?id=" + d.deudor.id_expediente;
      this.r.querySelectorAll(".wa__item").forEach(b => b.toggleAttribute("aria-current", Number(b.dataset.id) === id));
      document.dispatchEvent(new CustomEvent("wa:abierto", { detail: id }));
      if (this.modo === "completo") history.replaceState(null, "", "mensajes.php?id_cliente=" + id);
      this.pintarTel(); this.pintarHistorial(); this.pintarPlantillas(); this.pintarRecs();
      if (!mantener) { this.w("texto").value = ""; this.plantilla = null; this.estado(""); }
      this.autoalto(); this.revisarAviso();
    }

    pintarTel() {
      const t = this.actual.telefono;
      this.w("tel-legible").textContent = t.legible || "sin número";
      const chip = this.w("tel-chip");
      chip.className = "chip " + (t.verificado ? "chip--ok" : "chip--aviso");
      chip.textContent = t.verificado ? "✔ Verificado" : "Sin verificar";
      this.w("tel-form").hidden = t.verificado;
      this.w("tel-cambiar").hidden = !t.verificado;
      this.w("tel-input").value = t.e164 ? t.e164.replace(/^52/, "") : (t.legible || "");
    }

    async verificar() {
      const r = await api("verificar_telefono", { id_cliente: this.actual.deudor.id_cliente, telefono: this.w("tel-input").value });
      if (!r.ok) { this.estado(r.error, true); return; }
      this.estado("Número confirmado: " + r.legible);
      await this.abrir(this.actual.deudor.id_cliente, true); this.lista();
    }

    pintarHistorial() {
      const h = this.w("historial");
      h.textContent = "";
      if (!this.actual.mensajes.length) {
        h.appendChild(el("p", "wa__sistema", "Aún no hay mensajes. Elige un mensaje predeterminado o escribe uno abajo."));
        return;
      }
      let dia = "";
      this.actual.mensajes.forEach(m => {
        const fecha = m.fecha.slice(0, 10);
        if (fecha !== dia) { dia = fecha; h.appendChild(el("p", "wa__dia", fecha)); }
        const b = el("div", "wa-burbuja wa-burbuja--" + m.direccion);
        if (m.tipo === "recordatorio") b.appendChild(el("span", "wa-burbuja__etq", "⏰ Recordatorio programado"));
        b.appendChild(el("span", "wa-burbuja__txt", m.contenido));
        const pie = el("span", "wa-burbuja__pie");
        pie.appendChild(document.createTextNode(m.fecha.slice(11)));
        if (m.direccion === "saliente") {
          const est = el("span", "wa-tick wa-tick--" + m.estado, TICKS[m.estado] || "");
          est.title = m.estado_txt; est.setAttribute("aria-label", m.estado_txt);
          pie.appendChild(est);
        }
        b.appendChild(pie);
        if (m.estado === "abierto") {
          const c = el("button", "wa__link", "¿Ya lo enviaste en WhatsApp? Márcalo como enviado");
          c.type = "button";
          c.addEventListener("click", async () => { await api("marcar_enviado", { id: m.id }); this.abrir(this.actual.deudor.id_cliente, true); });
          b.appendChild(c);
        }
        if (m.estado === "vista_previa") b.appendChild(el("span", "wa-burbuja__nota", "Vista previa: no se envió"));
        if (m.error) b.appendChild(el("span", "wa-burbuja__error", m.error));
        h.appendChild(b);
      });
      requestAnimationFrame(() => { h.scrollTop = h.scrollHeight; });
    }

    pintarPlantillas() {
      const c = this.w("plantillas");
      c.textContent = "";
      this.actual.plantillas.forEach(p => {
        const b = el("button", "wa__chip", p.titulo);
        b.type = "button"; b.title = p.texto; b.setAttribute("aria-pressed", "false");
        b.addEventListener("click", () => {
          const t = this.w("texto");
          if (t.value.trim() && (!this.plantilla || t.value !== this.plantilla.texto) && !confirm("¿Reemplazar lo que escribiste?")) return;
          this.plantilla = p; t.value = p.texto;
          c.querySelectorAll("button").forEach(x => x.setAttribute("aria-pressed", String(x === b)));
          this.autoalto(); this.revisarAviso(); t.focus();
        });
        c.appendChild(b);
      });
    }

    pintarRecs() {
      const c = this.w("recs");
      c.textContent = "";
      const progs = this.actual.recordatorios.filter(r => r.estado === "programado").length;
      this.w("n-recs").textContent = progs ? "(" + progs + ")" : "";
      this.actual.recordatorios.forEach(r => {
        const f = el("div", "wa__rec");
        const t = el("span", "");
        t.appendChild(el("b", "", r.cuando));
        t.appendChild(el("small", "", " " + r.contenido.slice(0, 70) + (r.contenido.length > 70 ? "…" : "")));
        f.appendChild(t);
        const est = r.estado === "programado" ? "Programado" : r.estado === "cancelado" ? "Cancelado" : (r.resultado || "Enviado");
        f.appendChild(el("span", "chip" + (r.estado === "cancelado" ? " chip--error" : r.estado === "programado" ? " chip--pendiente" : " chip--ok"), est));
        if (r.estado === "programado") {
          const x = el("button", "wa__link wa__link--peligro", "Cancelar"); x.type = "button";
          x.addEventListener("click", async () => {
            if (!confirm("¿Cancelar este recordatorio?")) return;
            await api("cancelar_recordatorio", { id: r.id });
            this.abrir(this.actual.deudor.id_cliente, true); this.lista(); this.pendientes();
          });
          f.appendChild(x);
        }
        c.appendChild(f);
      });
    }

    revisarAviso() {
      const a = this.w("aviso");
      const txt = this.w("texto").value.trim();
      const editado = !this.plantilla || txt !== this.plantilla.texto.trim();
      let msg = "";
      if (this.prov === "ninguno") msg = "Modo demostración: los mensajes se guardan como vista previa y no se envían.";
      else if (this.prov === "meta" && this.actual && !this.actual.ventana_24h && (editado || !this.plantilla.aprobada_meta))
        msg = "El deudor no escribió en 24 h: WhatsApp solo acepta plantillas aprobadas por Meta.";
      a.hidden = !msg; a.textContent = msg;
    }

    listo() {
      if (!this.actual) return false;
      if (!this.actual.telefono.verificado) { this.estado("Primero confirma el número del deudor.", true); this.w("tel-input").focus(); return false; }
      if (!this.w("texto").value.trim()) { this.estado("Escribe, dicta o elige un mensaje.", true); this.w("texto").focus(); return false; }
      return true;
    }

    datos() { return { id_cliente: this.actual.deudor.id_cliente, contenido: this.w("texto").value.trim(), id_plantilla: this.plantilla ? this.plantilla.id : null }; }

    async enviar() {
      if (!this.listo()) return;
      const texto = this.w("texto").value.trim();
      const notas = {
        wame: "Se abrirá WhatsApp con este mensaje escrito. Allí solo pulsa «Enviar». Es gratis.",
        ninguno: "Modo demostración: se guardará en el historial, pero NO llegará al deudor.",
        meta: "Se enviará automáticamente por WhatsApp Business (Meta cobra por mensaje).",
        twilio: "Se enviará automáticamente por Twilio."
      };
      const si = await confirmar({ para: this.actual.deudor.nombre + " · " + this.actual.telefono.legible, texto,
        nota: notas[this.prov] || "", boton: this.prov === "wame" ? "Abrir WhatsApp" : "Sí, enviar" });
      if (!si) return;
      // Se abre la pestaña en el mismo clic del usuario para que el navegador no la bloquee
      if (this.prov === "wame") window.open(wame(this.actual.telefono.e164, texto), "_blank", "noopener");
      this.w("enviar").disabled = true; this.estado("Guardando…");
      try {
        const r = await api("enviar", this.datos());
        if (!r.mensaje) { this.estado(r.error || "No se pudo enviar.", true); return; }
        this.estado({ abierto: "Listo: confirma el envío en la ventana de WhatsApp.", vista_previa: "Guardado como vista previa (no enviado).",
          error: r.error }[r.mensaje.estado] || "Mensaje aceptado por WhatsApp.", r.mensaje.estado === "error");
        this.w("texto").value = ""; this.plantilla = null;
        await this.abrir(this.actual.deudor.id_cliente, true); this.lista();
      } finally { this.w("enviar").disabled = false; }
    }

    async programar() {
      if (!this.listo()) return;
      if (!this.w("fecha").value) { this.estado("Elige la fecha y la hora del recordatorio.", true); this.w("fecha").focus(); return; }
      const r = await api("programar", Object.assign(this.datos(), { fecha: this.w("fecha").value }));
      if (!r.ok) { this.estado(r.error, true); return; }
      this.estado(r.mensaje + (this.prov === "wame" ? " A esa hora te avisaremos con el globo rojo para enviarlo." : ""));
      this.w("texto").value = ""; this.w("fecha").value = ""; this.plantilla = null;
      await this.abrir(this.actual.deudor.id_cliente, true); this.lista();
    }

    /* ---------- Dictado compacto ---------- */
    mic() {
      const b = this.w("mic"), txt = this.w("texto");
      if (!SR) { b.hidden = true; return; }
      let rec = null, base = "", final = "", oyo = false;
      b.addEventListener("click", () => {
        if (rec) { rec.stop(); return; }
        base = txt.value; final = ""; oyo = false;
        rec = new SR(); rec.lang = "es-MX"; rec.continuous = true; rec.interimResults = true;
        rec.onstart = () => { b.classList.add("escuchando"); b.setAttribute("aria-pressed", "true"); this.estado("🎙 Te escucho… toca el micrófono otra vez para terminar."); };
        rec.onresult = ev => {
          let prov = "";
          for (let i = ev.resultIndex; i < ev.results.length; i++) {
            const r = ev.results[i];
            if (r.isFinal) final += (final ? " " : "") + r[0].transcript.trim(); else prov += r[0].transcript;
          }
          oyo = oyo || !!(final || prov.trim());
          txt.value = (base && !/\s$/.test(base) ? base + " " : base) + final + (prov ? " " + prov : "");
          this.autoalto();
        };
        rec.onerror = ev => this.estado({ "no-speech": "No escuché nada. Acércate al micrófono e inténtalo otra vez.",
          "not-allowed": "Permite el micrófono en el candado junto a la dirección.", "network": "El dictado necesita internet." }[ev.error] || "No se pudo usar el micrófono.", true);
        rec.onend = () => {
          b.classList.remove("escuchando"); b.setAttribute("aria-pressed", "false"); rec = null;
          if (oyo) { this.estado("Listo. Revisa el texto antes de enviarlo."); txt.focus(); this.revisarAviso();
            if (final) api("transcripcion", { contexto: "mensaje", texto: final }).catch(() => {}); }
        };
        try { rec.start(); } catch (e) { rec = null; }
      });
    }
  }

  /* ---------- Arranque ---------- */
  const chats = [...document.querySelectorAll("[data-wa]")].map(r => new Chat(r));

  // Pantalla completa
  chats.filter(c => c.modo === "completo").forEach(c => c.iniciar());

  // Chat flotante
  const waw = document.querySelector("[data-waw]");
  if (waw) {
    const chat = chats.find(c => c.modo === "mini");
    const fab = waw.querySelector("[data-waw-fab]"), ven = waw.querySelector("[data-waw-ventana]");
    const badge = waw.querySelector("[data-waw-badge]"), grande = waw.querySelector("[data-waw-grande]");
    const abrirVentana = async () => {
      ven.hidden = false; waw.classList.add("abierto"); fab.setAttribute("aria-expanded", "true");
      await chat.iniciar();
    };
    const cerrar = () => { ven.hidden = true; waw.classList.remove("abierto"); fab.setAttribute("aria-expanded", "false"); fab.focus(); };
    fab.addEventListener("click", () => ven.hidden ? abrirVentana() : cerrar());
    waw.querySelector("[data-waw-cerrar]").addEventListener("click", cerrar);
    document.addEventListener("keydown", e => { if (e.key === "Escape" && !ven.hidden && !document.querySelector("dialog[open]")) cerrar(); });
    document.addEventListener("wa:abierto", e => { grande.href = "mensajes.php?id_cliente=" + e.detail; });
    document.addEventListener("wa:pendientes", e => { badge.hidden = !e.detail; badge.textContent = e.detail; });
    // Botones «WhatsApp» en otras pantallas: abren el chat pequeño directamente en ese deudor
    document.addEventListener("click", async e => {
      const b = e.target.closest("[data-wa-abrir]");
      if (!b) return;
      e.preventDefault();
      await abrirVentana();
      chat.abrir(Number(b.dataset.waAbrir));
    });
    // Aviso de recordatorios aunque el chat esté cerrado
    const revisar = () => { if (!document.hidden) chat.pendientes(); };
    revisar(); setInterval(revisar, 60000);
  }
  window.LexaWA = { chats };
})();
