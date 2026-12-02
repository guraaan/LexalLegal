/* ==========================================================================
   Dictado por voz en formularios simples: deudor, nuevo expediente, búsqueda
   - Cada campo con data-voz="nombre|domicilio|poblacion|telefono|codigo|texto" recibe su botón de micrófono.
   - Si la página tiene el panel #vozf, se puede dictar todo el formulario de una vez y guardar por voz.
   - Nada se guarda sin confirmación.
   ========================================================================== */
(function () {
  "use strict";
  const P = window.VozParser;
  const campos = [...document.querySelectorAll("input[data-voz]")];
  if (!P || !campos.length) return;

  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const synth = window.speechSynthesis || null;
  const panel = document.getElementById("vozf");
  const $ = id => document.getElementById(id);

  const NOMBRES = { nombre: "Nombre completo", domicilio: "Domicilio", poblacion: "Población", telefono: "Teléfono", codigo: "Código del expediente", texto: "Búsqueda" };
  const byTipo = {};
  campos.forEach(c => { byTipo[c.dataset.voz] = c; });

  /* ---------------- Mensajes ---------------- */
  let toast = null;
  function avisar(msg) {
    if (panel) { $("vozf-estado").textContent = msg; return; }
    if (!toast) {
      toast = document.createElement("div");
      toast.className = "voz-toast"; toast.setAttribute("role", "status"); toast.setAttribute("aria-live", "polite");
      document.body.appendChild(toast);
    }
    toast.textContent = msg; toast.hidden = !msg;
    clearTimeout(toast._t); toast._t = setTimeout(() => { toast.hidden = true; }, 6000);
  }

  /* ---------------- Voz alta ---------------- */
  const chkLeer = $("vozf-leer");
  function decir(texto, fin, forzar) {
    const permitido = forzar || (chkLeer && chkLeer.checked);
    if (!synth || !permitido) { if (fin) fin(); return; }
    synth.cancel();
    const u = new SpeechSynthesisUtterance(texto);
    u.lang = "es-MX"; u.rate = 0.95;
    const voces = synth.getVoices ? synth.getVoices() : [];
    const v = voces.find(x => /^es[-_]MX/i.test(x.lang)) || voces.find(x => /^es/i.test(x.lang));
    if (v) u.voice = v;
    let listo = false;
    const terminar = () => { if (!listo) { listo = true; if (fin) fin(); } };
    u.onend = terminar; u.onerror = terminar;
    try { synth.speak(u); } catch (e) { terminar(); }
  }

  /* ---------------- Reconocimiento (uno a la vez) ---------------- */
  let rec = null, escuchando = false, botonActivo = null;

  function mensajeError(codigo) {
    const m = {
      "not-allowed": "El navegador no tiene permiso para usar el micrófono. Permítelo en el candado de la barra de direcciones.",
      "service-not-allowed": "El navegador no permite el dictado en esta página (necesita https).",
      "audio-capture": "No se encontró un micrófono conectado.",
      "network": "El dictado necesita internet. Revisa tu conexión.",
      "no-speech": "No te escuché. Pulsa el micrófono e inténtalo otra vez."
    };
    if (codigo !== "aborted") avisar(m[codigo] || "No se pudo reconocer la voz (" + codigo + "). Puedes escribir el texto.");
  }

  function oir(boton, alTerminar, alParcial) {
    if (!SR) { avisar("Este navegador no tiene dictado por voz. Usa Chrome, Edge o Safari, o escribe con el teclado."); return; }
    if (escuchando && rec) { rec.stop(); return; }
    if (synth) synth.cancel();
    rec = new SR();
    rec.lang = "es-MX"; rec.interimResults = true; rec.continuous = false; rec.maxAlternatives = 1;
    let final = "", error = null;
    rec.onstart = () => {
      escuchando = true; botonActivo = boton;
      if (boton) { boton.classList.add("escuchando"); boton.setAttribute("aria-pressed", "true"); }
      avisar("Escuchando… habla con calma.");
    };
    rec.onresult = ev => {
      let parcial = "";
      for (let i = ev.resultIndex; i < ev.results.length; i++) {
        const r = ev.results[i];
        if (r.isFinal) final += r[0].transcript + " "; else parcial += r[0].transcript;
      }
      if (alParcial) alParcial((final + parcial).trim());
    };
    rec.onerror = ev => { error = ev.error; mensajeError(ev.error); };
    rec.onend = () => {
      escuchando = false;
      if (botonActivo) { botonActivo.classList.remove("escuchando"); botonActivo.setAttribute("aria-pressed", "false"); }
      botonActivo = null;
      const t = final.trim();
      if (t) alTerminar(t);
      else if (!error) avisar("No te escuché. Pulsa el micrófono e inténtalo otra vez.");
    };
    try { rec.start(); } catch (e) { avisar("No se pudo iniciar el micrófono. Inténtalo de nuevo."); }
  }

  /* ---------------- Poner valor en un campo ---------------- */
  const cambios = [];
  function poner(input, valor) {
    input.value = valor;
    input.dispatchEvent(new Event("input", { bubbles: true }));
    input.classList.add("voz-llenado");
    input.addEventListener("input", () => input.classList.remove("voz-llenado"), { once: true });
  }

  /* ---------------- Micrófono junto a cada campo ---------------- */
  campos.forEach(input => {
    const tipo = input.dataset.voz;
    const etiqueta = NOMBRES[tipo] || "campo";
    const envoltorio = document.createElement("div");
    envoltorio.className = "campo-voz";
    input.parentNode.insertBefore(envoltorio, input);
    envoltorio.appendChild(input);

    const boton = document.createElement("button");
    boton.type = "button";
    boton.className = "voz__mini";
    boton.setAttribute("aria-pressed", "false");
    boton.setAttribute("aria-label", "Dictar: " + etiqueta);
    boton.title = "Dictar: " + etiqueta;
    boton.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 15a4 4 0 0 0 4-4V6a4 4 0 0 0-8 0v5a4 4 0 0 0 4 4Zm6-4a1 1 0 1 1 2 0 8 8 0 0 1-7 7.94V21h3a1 1 0 1 1 0 2H8a1 1 0 1 1 0-2h3v-2.06A8 8 0 0 1 4 11a1 1 0 1 1 2 0 6 6 0 0 0 12 0Z"/></svg>';
    if (!SR) { boton.setAttribute("aria-disabled", "true"); boton.title = "Este navegador no tiene dictado por voz"; }
    envoltorio.appendChild(boton);

    boton.addEventListener("click", () => {
      oir(boton, texto => {
        const c = P.detectarComandoForm(texto);
        if (c && c.tipo === "borrar") { poner(input, ""); avisar(etiqueta + ": borrado."); return; }
        const valor = P.limpiarCampo(tipo, texto);
        if (!valor) { avisar("No entendí. Inténtalo otra vez."); decir("No entendí."); return; }
        poner(input, valor);
        const dicho = tipo === "telefono" ? valor.replace(/\D/g, "").split("").join(" ") : valor;
        avisar(etiqueta + ": " + valor);
        decir(etiqueta + ", " + dicho);
        if (tipo === "texto") { const f = input.form; if (f && f.requestSubmit) f.requestSubmit(); else if (f) f.submit(); }
      });
    });
  });

  if (!panel) return;

  /* ====================================================================
     Panel de dictado general (deudor / expediente)
     ==================================================================== */
  const modo = panel.dataset.modo;                 // "deudor" | "expediente"
  const form = panel.closest("form") || document.getElementById(panel.dataset.form);
  const el = {
    mic: $("vozf-mic"), micTexto: $("vozf-mic-texto"), texto: $("vozf-texto"), interpretar: $("vozf-interpretar"),
    resultado: $("vozf-resultado"), confirmar: $("vozf-confirmar"), si: $("vozf-si"), no: $("vozf-no"),
    leerBtn: $("vozf-leer-btn"), mas: $("vozf-mas"), menos: $("vozf-menos")
  };
  const CLAVES = modo === "deudor" ? ["nombre", "domicilio", "poblacion", "telefono"] : ["codigo"];
  let estado = null;     // null | {tipo:"confirmar"} | {tipo:"corregir", campo}

  function lista(items) {
    el.resultado.textContent = "";
    items.forEach(([clase, marca, texto]) => {
      const li = document.createElement("li"); li.className = clase;
      const b = document.createElement("span"); b.setAttribute("aria-hidden", "true"); b.textContent = marca + " ";
      li.appendChild(b); li.appendChild(document.createTextNode(texto));
      el.resultado.appendChild(li);
    });
  }

  function leerTelefono(v) { return v.replace(/\D/g, "").split("").join(" "); }
  function resumenTexto() {
    const partes = [];
    CLAVES.forEach(k => {
      const v = byTipo[k] && byTipo[k].value.trim();
      partes.push(NOMBRES[k] + ": " + (v ? (k === "telefono" ? leerTelefono(v) : v) : "sin capturar") + ".");
    });
    return partes.join(" ");
  }

  function problemas() {
    if (modo === "expediente") {
      const v = byTipo.codigo.value.trim();
      if (!v) return "Falta el código del expediente.";
      if (v.length > 60) return "El código no puede pasar de 60 caracteres.";
      return null;
    }
    const nombre = byTipo.nombre.value.replace(/\s+/g, " ").trim();
    if (!/^\p{L}[\p{L}.'’\-]*(?: \p{L}[\p{L}.'’\-]*)+$/u.test(nombre)) return "El nombre debe tener nombre y al menos un apellido, solo con letras.";
    if (!byTipo.domicilio.value.trim()) return "Falta el domicilio.";
    if (!byTipo.poblacion.value.trim()) return "Falta la población.";
    return null;
  }

  function mostrarConfirmar(v) { el.confirmar.hidden = !v; }

  function escucharPanel() {
    oir(el.mic, procesar, parcial => { el.texto.value = parcial; });
  }
  function preguntar(texto, escuchar) {
    avisar(texto);
    decir(texto, () => { if (escuchar && chkLeer.checked && synth) escucharPanel(); });
  }

  function pedirConfirmacion() {
    const p = problemas();
    if (p) { estado = null; mostrarConfirmar(false); avisar(p); decir(p); return; }
    estado = { tipo: "confirmar" };
    mostrarConfirmar(true);
    avisar("¿Guardar con estos datos? Di «sí» o «no», o usa los botones.");
    decir(resumenTexto() + " ¿Confirmas que se guarde? Di sí o no.", () => { if (chkLeer.checked && synth) escucharPanel(); });
  }

  function guardar() {
    estado = null; mostrarConfirmar(false);
    avisar("Guardando…");
    if (form.requestSubmit) form.requestSubmit(); else form.submit();
  }
  el.si.addEventListener("click", guardar);
  el.no.addEventListener("click", () => { estado = null; mostrarConfirmar(false); avisar("Cancelado. No se guardó nada."); });

  function aplicar(datos) {
    const hechos = [];
    Object.keys(datos).forEach(k => {
      if (byTipo[k]) { poner(byTipo[k], datos[k]); hechos.push([k, datos[k]]); }
    });
    return hechos;
  }

  function mostrarHechos(hechos, extra) {
    lista(hechos.map(([k, v]) => ["voz__ok", "✔", NOMBRES[k] + ": " + v]).concat((extra || []).map(t => ["voz__aviso", "⚠", t])));
  }

  function dictado(texto) {
    const datos = modo === "deudor" ? P.separarDeudor(texto) : { codigo: P.limpiarCampo("codigo", texto) };
    if (modo === "expediente" && !datos.codigo) delete datos.codigo;
    const hechos = aplicar(datos);
    if (!hechos.length) {
      avisar("No encontré datos. " + (modo === "deudor" ? "Prueba: «Juan Pérez López, domicilio calle cinco de mayo 20, población Puebla, teléfono 222 123 4567»." : "Prueba: «exp dos mil veintiséis cero catorce»."));
      lista([]); decir("No encontré datos. Intenta de nuevo."); return;
    }
    mostrarHechos(hechos);
    const faltan = CLAVES.filter(k => !byTipo[k].value.trim()).map(k => NOMBRES[k].toLowerCase());
    const sig = faltan.length ? "Falta: " + faltan.join(", ") + "." : (modo === "deudor" ? "Revisa y di guardar deudor." : "Revisa y di crear expediente.");
    avisar("Listo. Revisa lo que se llenó. " + sig);
    decir("Entendí. " + hechos.map(([k, v]) => NOMBRES[k] + ", " + (k === "telefono" ? leerTelefono(v) : v)).join(". ") + ". " + sig);
  }

  function ejecutarComando(c) {
    switch (c.tipo) {
      case "guardar": return pedirConfirmacion();
      case "borrar": {
        const claves = c.campo === "todo" ? CLAVES : [c.campo];
        const validas = claves.filter(k => byTipo[k]);
        if (!validas.length) { avisar("Ese campo no está en este formulario."); return; }
        validas.forEach(k => poner(byTipo[k], ""));
        const m = c.campo === "todo" ? "Borré todos los campos." : "Borré: " + NOMBRES[c.campo] + ".";
        lista([]); avisar(m); decir(m); return;
      }
      case "corregir":
        if (!byTipo[c.campo]) { avisar("Ese campo no está en este formulario."); return; }
        if (c.valor) return corregir(c.campo, c.valor);
        estado = { tipo: "corregir", campo: c.campo };
        return preguntar("Dime el nuevo valor de " + NOMBRES[c.campo].toLowerCase() + ".", true);
      case "leer": { const t = resumenTexto(); avisar(t); decir(t, null, true); return; }
      case "si": case "no": avisar("No hay nada pendiente de confirmar."); return;
    }
  }

  function corregir(campo, texto) {
    const v = P.limpiarCampo(campo, texto);
    if (!v) return preguntar("No entendí el valor. Repítelo, por favor.", true);
    estado = null;
    poner(byTipo[campo], v);
    mostrarHechos([[campo, v]]);
    const m = "Listo. " + NOMBRES[campo] + ", " + (campo === "telefono" ? leerTelefono(v) : v) + ".";
    avisar(m); decir(m);
  }

  function procesar(texto) {
    el.texto.value = texto;
    lista([]);
    if (estado && estado.tipo === "confirmar") {
      const c = P.detectarComandoForm(texto);
      if (c && c.tipo === "si") return guardar();
      if (c && c.tipo === "no") { estado = null; mostrarConfirmar(false); avisar("Cancelado. No se guardó nada."); decir("Cancelado."); return; }
      return preguntar("No entendí. Di sí para guardar o no para cancelar.", true);
    }
    if (estado && estado.tipo === "corregir") {
      const c = P.detectarComandoForm(texto);
      if (c && c.tipo === "no") { estado = null; avisar("Corrección cancelada."); decir("Cancelado."); return; }
      return corregir(estado.campo, texto);
    }
    const c = P.detectarComandoForm(texto);
    if (c) return ejecutarComando(c);
    dictado(texto);
  }

  /* ---------------- Botones del panel ---------------- */
  if (!SR) {
    el.mic.setAttribute("aria-disabled", "true");
    el.micTexto.textContent = "Dictado no disponible aquí";
    avisar("Este navegador no tiene dictado por voz. Usa Chrome, Edge o Safari, o escribe con el teclado.");
  }
  el.mic.addEventListener("click", escucharPanel);
  el.interpretar.addEventListener("click", () => {
    const t = el.texto.value.trim();
    if (!t) { avisar("Escribe o dicta algo primero."); return; }
    procesar(t);
  });
  el.leerBtn.addEventListener("click", () => { const t = resumenTexto(); avisar(t); decir(t, null, true); });
  const zoom = d => { if (window.lexaZoom) window.lexaZoom(d); };
  el.mas.addEventListener("click", () => zoom(1));
  el.menos.addEventListener("click", () => zoom(-1));

  try { chkLeer.checked = localStorage.getItem("lexa_voz_leer") !== "0"; } catch (e) { /* por defecto activado */ }
  if (!synth) { chkLeer.checked = false; chkLeer.disabled = true; el.leerBtn.disabled = true; }
  chkLeer.addEventListener("change", () => {
    try { localStorage.setItem("lexa_voz_leer", chkLeer.checked ? "1" : "0"); } catch (e) { /* ignorar */ }
    if (!chkLeer.checked && synth) synth.cancel();
  });
  if (synth && synth.getVoices) synth.getVoices();
  if (SR) avisar(modo === "deudor"
    ? "Pulsa el micrófono grande y di, por ejemplo: «Juan Pérez López, domicilio calle cinco de mayo 20, población Puebla, teléfono 222 123 4567». O usa el micrófono de cada campo."
    : "Pulsa el micrófono y di, por ejemplo: «exp dos mil veintiséis cero catorce». O usa el micrófono del campo.");
})();
