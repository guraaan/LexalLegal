/* ==========================================================================
   Dictado por voz en deuda.php (paso 1 y paso 2)
   - Reconocimiento: Web Speech API del navegador (Chrome, Edge, Safari)
   - Interpretación: voz-parser.js
   - Nada se guarda por voz sin confirmación: solo se llenan campos del formulario.
   ========================================================================== */
(function () {
  "use strict";
  const panel = document.getElementById("voz");
  const P = window.VozParser;
  if (!panel || !P) return;

  const paso = Number(panel.dataset.paso);
  const idCliente = panel.dataset.cliente;
  const nombreDeudor = panel.dataset.nombre || "";
  const $ = id => document.getElementById(id);
  const z = n => String(n).padStart(2, "0");
  const hoyIso = (() => { const d = new Date(); return d.getFullYear() + "-" + z(d.getMonth() + 1) + "-" + z(d.getDate()); })();
  const pesos = n => "$" + Number(n).toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const aCentavos = txt => { const v = parseFloat(String(txt).replace(/[,$\s]/g, "")); return isNaN(v) ? 0 : Math.round(v * 100); };

  const el = {
    mic: $("voz-mic"), micTexto: $("voz-mic-texto"), estado: $("voz-estado"), texto: $("voz-texto"),
    interpretar: $("voz-interpretar"), resultado: $("voz-resultado"), leer: $("voz-leer"), leerBtn: $("voz-leer-btn"),
    mas: $("voz-mas"), menos: $("voz-menos"), confirmar: $("voz-confirmar"), si: $("voz-si"), no: $("voz-no")
  };

  /* Campos del formulario según el paso */
  const form = paso === 1 ? document.querySelector('form[action^="deuda.php"]') : $("form-pagares");
  const F = {
    total: $("monto_total"), cantidad: $("cantidad"),
    lugar: $("lugar"), susc: $("fecha_expedicion"), interes: $("interes"),
    montos: [...document.querySelectorAll(".monto-pagare")],
    vencs: [...document.querySelectorAll(".fecha-vencimiento")],
    btnContinuar: document.querySelector('[name="procesar_paso_1"]'),
    btnGuardar: document.querySelector('[name="guardar_pagares"]')
  };
  const totalFijoCent = () => (form && form.dataset.total) ? Math.round(parseFloat(form.dataset.total) * 100) : 0;

  let estado = null;          // null | {tipo:"corregir", campo, indice} | {tipo:"confirmar"}
  const cambios = [], avisos = [], pendientes = [];

  /* ---------------- Mensajes en pantalla ---------------- */
  function setEstado(msg) { el.estado.textContent = msg; }

  function mostrarResultado() {
    el.resultado.textContent = "";
    const agregar = (clase, marca, texto) => {
      const li = document.createElement("li");
      li.className = clase;
      const b = document.createElement("span");
      b.setAttribute("aria-hidden", "true");
      b.textContent = marca + " ";
      li.appendChild(b);
      li.appendChild(document.createTextNode(texto));
      el.resultado.appendChild(li);
    };
    cambios.forEach(c => agregar("voz__ok", "✔", c.etiqueta + ": " + c.legible));
    pendientes.forEach(t => agregar("voz__pend", "→", t));
    avisos.forEach(t => agregar("voz__aviso", "⚠", t));
  }

  /* ---------------- Poner valores en el formulario ---------------- */
  function poner(campo, valor, etiqueta, legible) {
    if (!campo) return false;
    campo.value = valor;
    campo.dispatchEvent(new Event("input", { bubbles: true }));
    campo.dispatchEvent(new Event("change", { bubbles: true }));
    campo.classList.add("voz-llenado");
    campo.addEventListener("input", () => campo.classList.remove("voz-llenado"), { once: true });
    cambios.push({ etiqueta, legible: legible || valor });
    return true;
  }

  /* Cantidad con letra debajo de cada monto (para confirmar sin leer cifras) */
  const camposMonto = [F.total].concat(F.montos).filter(Boolean);
  camposMonto.forEach(campo => {
    const div = document.createElement("div");
    div.className = "monto-letra";
    campo.insertAdjacentElement("afterend", div);
    const act = () => {
      const c = aCentavos(campo.value);
      div.textContent = c > 0 ? "(" + P.letraLegible(c / 100) + ")" : "";
    };
    campo.addEventListener("input", act);
    act();
  });

  /* ---------------- Voz: lectura en voz alta ---------------- */
  const synth = window.speechSynthesis || null;
  function decir(texto, fin, forzar) {
    if (!synth || (!forzar && !el.leer.checked)) { if (fin) fin(); return; }
    synth.cancel();
    const u = new SpeechSynthesisUtterance(texto);
    u.lang = "es-MX"; u.rate = 0.95;
    const voces = synth.getVoices ? synth.getVoices() : [];
    const v = voces.find(x => /^es[-_]MX/i.test(x.lang)) || voces.find(x => /^es/i.test(x.lang));
    if (v) u.voice = v;
    let terminado = false;
    const listo = () => { if (!terminado) { terminado = true; if (fin) fin(); } };
    u.onend = listo; u.onerror = listo;
    try { synth.speak(u); } catch (e) { listo(); }   // si la voz falla, el flujo sigue sin ella
  }

  /* ---------------- Voz: reconocimiento ---------------- */
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  let rec = null, escuchando = false;

  function actualizarMic() {
    el.mic.setAttribute("aria-pressed", escuchando ? "true" : "false");
    el.mic.classList.toggle("escuchando", escuchando);
    el.micTexto.textContent = escuchando ? "Escuchando… pulsa para terminar" : "Pulsa y habla";
  }

  function mensajeError(codigo) {
    const m = {
      "not-allowed": "El navegador no tiene permiso para usar el micrófono. Permítelo en el candado de la barra de direcciones.",
      "service-not-allowed": "El navegador no permite el dictado en esta página (necesita https).",
      "audio-capture": "No se encontró un micrófono conectado.",
      "network": "El dictado necesita internet. Revisa tu conexión.",
      "no-speech": "No te escuché. Pulsa el micrófono e inténtalo otra vez.",
      "language-not-supported": "Este navegador no reconoce español de México."
    };
    if (codigo !== "aborted") setEstado(m[codigo] || "No se pudo reconocer la voz (" + codigo + "). Puedes escribir el texto en el cuadro.");
  }

  function escuchar() {
    if (!SR) { setEstado("Este navegador no tiene dictado por voz. Usa Chrome, Edge o Safari, o escribe el texto en el cuadro y pulsa «Interpretar texto»."); return; }
    if (escuchando) return;
    if (synth) synth.cancel();
    rec = new SR();
    rec.lang = "es-MX"; rec.interimResults = true; rec.continuous = false; rec.maxAlternatives = 1;
    let final = "", error = null;
    rec.onstart = () => { escuchando = true; actualizarMic(); setEstado("Escuchando… habla con calma."); };
    rec.onresult = ev => {
      let parcial = "";
      for (let i = ev.resultIndex; i < ev.results.length; i++) {
        const r = ev.results[i];
        if (r.isFinal) final += r[0].transcript + " "; else parcial += r[0].transcript;
      }
      el.texto.value = (final + parcial).trim();
    };
    rec.onerror = ev => { error = ev.error; mensajeError(ev.error); };
    rec.onend = () => {
      escuchando = false; actualizarMic();
      const t = final.trim();
      if (t) procesar(t);
      else if (!error) setEstado("No te escuché. Pulsa el micrófono e inténtalo otra vez.");
    };
    try { rec.start(); } catch (e) { setEstado("No se pudo iniciar el micrófono. Inténtalo de nuevo."); }
  }

  if (!SR) {
    el.mic.setAttribute("aria-disabled", "true");
    el.micTexto.textContent = "Dictado no disponible aquí";
    setEstado("Este navegador no tiene dictado por voz. Usa Chrome, Edge o Safari, o escribe el texto en el cuadro de abajo.");
  }
  el.mic.addEventListener("click", () => {
    if (escuchando && rec) { rec.stop(); return; }
    escuchar();
  });

  /* ---------------- Datos pendientes entre el paso 1 y el 2 ---------------- */
  const CLAVE = "lexa_voz_" + idCliente;
  const leerPendiente = () => { try { return JSON.parse(sessionStorage.getItem(CLAVE) || "null"); } catch (e) { return null; } };
  const guardarPendiente = obj => { try { sessionStorage.setItem(CLAVE, JSON.stringify(obj)); } catch (e) { /* sin almacenamiento: no pasa nada */ } };
  const borrarPendiente = () => { try { sessionStorage.removeItem(CLAVE); } catch (e) { /* idem */ } };

  /* ---------------- De lo dictado a datos listos para el formulario ---------------- */
  function normalizar(r) {
    const susc = r.suscHoy ? hoyIso : P.resolverFecha(r.susc, "susc", hoyIso);
    if (!susc && (r.susc)) avisos.push("La fecha de suscripción dictada no existe en el calendario.");
    const suscRef = susc || (F.susc && F.susc.value) || hoyIso;
    const refVenc = suscRef > hoyIso ? suscRef : hoyIso;
    const pagares = r.pagares.map(p => {
      const venc = P.resolverFecha(p.venc, "venc", refVenc);
      if (p.venc && !venc) avisos.push("Una fecha de vencimiento dictada no existe en el calendario (" + p.venc.dia + "/" + p.venc.mes + ").");
      return { indice: p.indice, monto: p.monto, venc };
    });
    let total = r.monto, cantidad = r.cantidad;
    const conMonto = pagares.filter(p => p.monto != null);
    if (total == null && pagares.length >= 2 && conMonto.length === pagares.length) {
      total = Math.round(conMonto.reduce((s, p) => s + Math.round(p.monto * 100), 0)) / 100;
    }
    if (total != null && r.montoCadaUno && cantidad) total = Math.round(total * 100 * cantidad) / 100;
    if (cantidad == null && pagares.length >= 2) cantidad = Math.max(pagares.length, ...pagares.map(p => p.indice || 0));
    return { total, cantidad, lugar: r.lugar, interes: r.interes, nombre: r.nombre, susc, pagares };
  }

  function avisarNombre(nombre) {
    if (!nombre) return;
    const dictado = P.norm(nombre).split(/\s+/).filter(t => t.length > 2);
    const deudor = P.norm(nombreDeudor);
    if (dictado.length && !dictado.every(t => deudor.includes(t))) {
      avisos.push("Dijiste «" + nombre + "», pero estos pagarés son de «" + nombreDeudor + "». Si es otra persona, vuelve al expediente.");
    }
  }

  /* ---------------- Paso 1: total y cantidad ---------------- */
  function aplicarPaso1(N) {
    if (N.total != null) poner(F.total, N.total.toFixed(2), "Deuda total", pesos(N.total) + " (" + P.letraLegible(N.total) + ")");
    if (N.cantidad != null) poner(F.cantidad, String(N.cantidad), "Número de pagarés", String(N.cantidad));
    else if (N.total != null && !F.cantidad.value) {
      poner(F.cantidad, "1", "Número de pagarés", "1");
      avisos.push("No dijiste cuántos pagarés son; puse 1. Corrígelo si son más.");
    }
    // Lo que se llena en el paso 2 se guarda para aplicarlo al continuar
    const previo = leerPendiente() || {};
    const nuevo = Object.assign({}, previo);
    if (N.lugar) { nuevo.lugar = N.lugar; pendientes.push("Lugar de expedición: " + N.lugar + " (se llena en el siguiente paso)"); }
    if (N.susc) { nuevo.susc = N.susc; pendientes.push("Fecha de suscripción: " + P.fechaLarga(N.susc) + " (siguiente paso)"); }
    if (N.interes != null) { nuevo.interes = N.interes; pendientes.push("Interés moratorio: " + N.interes + " % (siguiente paso)"); }
    if (N.pagares.length) {
      const mapa = new Map((previo.pagares || []).map(p => [p.indice || 1, p]));
      N.pagares.forEach(p => {
        mapa.set(p.indice || 1, p);
        const i = p.indice || 1;
        pendientes.push("Pagaré " + i + (p.monto != null ? ": " + pesos(p.monto) : "") + (p.venc ? ", vence el " + P.fechaLarga(p.venc) : "") + " (siguiente paso)");
      });
      nuevo.pagares = [...mapa.values()];
    }
    if (nuevo.lugar || nuevo.susc || nuevo.interes != null || (nuevo.pagares && nuevo.pagares.length)) guardarPendiente(nuevo);
  }

  /* ---------------- Paso 2: lugar, fechas, montos ---------------- */
  function vencimientosAntesDeSuscripcion() {
    return F.vencs.some(v => v.value && F.susc.value && v.value < F.susc.value);
  }

  function aplicarPaso2(N) {
    if (N.lugar) poner(F.lugar, N.lugar, "Lugar de expedición", N.lugar);
    if (N.susc) poner(F.susc, N.susc, "Fecha de suscripción", P.fechaLarga(N.susc));
    if (N.interes != null) poner(F.interes, String(N.interes), "Interés moratorio mensual", N.interes + " %");
    if (N.total != null && Math.round(N.total * 100) !== totalFijoCent()) {
      avisos.push("Dijiste un total de " + pesos(N.total) + ", pero estos pagarés suman " + pesos(totalFijoCent() / 100) + ". Para cambiar el total di «corrige el total» o usa «Cambiar total».");
    }
    if (N.cantidad != null && N.cantidad !== F.montos.length) {
      avisos.push("Dijiste " + N.cantidad + " pagarés, pero aquí hay " + F.montos.length + ". Para cambiar la cantidad usa «Cambiar total».");
    }
    N.pagares.forEach(p => {
      const i = p.indice != null ? p.indice : (F.montos.length === 1 ? 1 : null);
      if (i == null) { avisos.push("No supe a qué pagaré pertenece el dato" + (p.venc ? " del " + P.fechaLarga(p.venc) : "") + ". Di, por ejemplo, «pagaré dos vence el quince de enero»."); return; }
      if (i < 1 || i > F.montos.length) { avisos.push("No existe el pagaré " + i + " (hay " + F.montos.length + ")."); return; }
      if (p.monto != null) poner(F.montos[i - 1], p.monto.toFixed(2), "Pagaré " + i + " · monto", pesos(p.monto) + " (" + P.letraLegible(p.monto) + ")");
      if (p.venc) {
        if (F.susc.value && p.venc < F.susc.value) avisos.push("El pagaré " + i + " vencería el " + P.fechaLarga(p.venc) + ", antes de la suscripción (" + P.fechaLarga(F.susc.value) + "). No lo apliqué.");
        else poner(F.vencs[i - 1], p.venc, "Pagaré " + i + " · vencimiento", P.fechaLarga(p.venc));
      }
    });
    if (N.susc && vencimientosAntesDeSuscripcion()) {
      avisos.push("Algunos vencimientos quedaron antes de la nueva fecha de suscripción. Di «vencimientos mensuales» para recalcularlos.");
    }
  }

  /* ---------------- Dictado libre ---------------- */
  function dictado(texto) {
    const r = P.interpretar(texto);
    const N = normalizar(r);
    avisarNombre(N.nombre);
    if (paso === 1) aplicarPaso1(N); else aplicarPaso2(N);
    mostrarResultado();

    if (!cambios.length && !pendientes.length) {
      setEstado("No encontré datos en lo que dijiste. " + (avisos.length ? "" : "Prueba con algo como: «pagaré por cincuenta mil pesos, vence el quince de diciembre».") );
      decir("No encontré datos. Intenta de nuevo.");
      return;
    }
    const sig = paso === 1
      ? "Revisa los datos y di continuar."
      : "Revisa los datos. Cuando estén bien, di generar pagarés.";
    setEstado("Listo. Revisa lo que se llenó. " + sig);
    const dicho = cambios.map(c => c.etiqueta + ", " + c.legible).join(". ");
    decir("Entendí. " + dicho + ". " + (avisos.length ? "Ojo: " + avisos.join(" ") + " " : "") + sig);
  }

  /* ---------------- Resumen para leer ---------------- */
  function resumenTexto() {
    if (paso === 1) {
      const c = aCentavos(F.total.value), n = F.cantidad.value;
      if (!c) return "Todavía no hay monto capturado.";
      return "Deuda total " + P.letraLegible(c / 100) + (n ? ", en " + n + (Number(n) === 1 ? " pagaré." : " pagarés.") : ".");
    }
    const partes = ["Deuda total " + P.letraLegible(totalFijoCent() / 100) + " en " + F.montos.length + (F.montos.length === 1 ? " pagaré." : " pagarés.")];
    if (F.lugar.value) partes.push("Lugar de expedición " + F.lugar.value + ".");
    if (F.susc.value) partes.push("Suscripción el " + P.fechaLarga(F.susc.value) + ".");
    F.montos.forEach((m, i) => {
      const c = aCentavos(m.value);
      partes.push("Pagaré " + (i + 1) + ": " + (c ? P.letraLegible(c / 100) : "sin monto") +
        (F.vencs[i].value ? ", vence el " + P.fechaLarga(F.vencs[i].value) : ", sin fecha de vencimiento") + ".");
    });
    if (F.interes && F.interes.value) partes.push("Interés moratorio " + F.interes.value + " por ciento mensual.");
    return partes.join(" ");
  }

  /* ---------------- Revisión antes de generar ---------------- */
  function problemasPaso2() {
    if (!F.lugar.value.trim()) return "Falta el lugar de expedición.";
    if (!F.susc.value) return "Falta la fecha de suscripción.";
    const interes = parseFloat(String(F.interes.value).replace(",", "."));
    if (isNaN(interes) || interes < 0 || interes > 100) return "El interés moratorio debe ser un número entre 0 y 100.";
    let suma = 0;
    for (let i = 0; i < F.montos.length; i++) {
      const c = aCentavos(F.montos[i].value);
      if (c <= 0) return "Falta el monto del pagaré " + (i + 1) + ".";
      if (!F.vencs[i].value) return "Falta la fecha de vencimiento del pagaré " + (i + 1) + ".";
      if (F.vencs[i].value < F.susc.value) return "El pagaré " + (i + 1) + " vence antes de la fecha de suscripción.";
      suma += c;
    }
    if (suma !== totalFijoCent()) return "Los pagarés suman " + pesos(suma / 100) + " y la deuda total es " + pesos(totalFijoCent() / 100) + ". Ajusta los montos.";
    return null;
  }

  function mostrarConfirmacion(visible) { el.confirmar.hidden = !visible; }

  function preguntar(texto, escucharDespues) {
    setEstado(texto);
    decir(texto, () => { if (escucharDespues && el.leer.checked && synth) escuchar(); });
  }

  function pedirConfirmacion() {
    const problema = problemasPaso2();
    if (problema) { estado = null; mostrarConfirmacion(false); setEstado(problema); decir(problema); return; }
    estado = { tipo: "confirmar" };
    mostrarConfirmacion(true);
    const t = resumenTexto() + " ¿Confirmas que se generen los pagarés? Di sí o no.";
    setEstado("¿Generar los pagarés con estos datos? Di «sí» o «no», o usa los botones.");
    decir(t, () => { if (el.leer.checked && synth) escuchar(); });
  }

  function generar() {
    estado = null; mostrarConfirmacion(false);
    setEstado("Generando pagarés…");
    if (form.requestSubmit && F.btnGuardar) form.requestSubmit(F.btnGuardar); else if (F.btnGuardar) F.btnGuardar.click();
  }
  el.si.addEventListener("click", generar);
  el.no.addEventListener("click", () => { estado = null; mostrarConfirmacion(false); setEstado("Cancelado. No se generó nada."); });

  /* ---------------- Corrección por voz ---------------- */
  const NOMBRE_CAMPO = { total: "la deuda total", monto: "el monto", cantidad: "el número de pagarés", lugar: "el lugar", susc: "la fecha de suscripción", venc: "el vencimiento", interes: "el interés" };

  function campoValido(campo) {
    if (paso === 1) {
      if (campo === "total" || campo === "monto") return "total";
      if (campo === "cantidad") return "cantidad";
      return null;
    }
    if (campo === "total" || campo === "cantidad") return null;
    return campo;
  }

  function iniciarCorreccion(c) {
    if (!c.campo) {
      estado = { tipo: "corregir", campo: null, indice: null };
      return preguntar("¿Qué quieres corregir? Por ejemplo: monto, lugar, fecha, vencimiento o interés.", true);
    }
    const campo = campoValido(c.campo);
    if (!campo) {
      estado = null;
      const m = paso === 1 ? "Ese dato se captura en el siguiente paso." : "Para cambiar el total o el número de pagarés usa «Cambiar total», arriba de los pagarés.";
      setEstado(m); decir(m); return;
    }
    estado = { tipo: "corregir", campo, indice: c.indice };
    if (paso === 2 && (campo === "monto" || campo === "venc") && estado.indice == null) {
      if (F.montos.length === 1) estado.indice = 1;
      else return preguntar("¿De cuál pagaré? Di un número del 1 al " + F.montos.length + ".", true);
    }
    if (c.valor) return aplicarCorreccion(c.valor);
    preguntar("Dime el nuevo valor de " + NOMBRE_CAMPO[campo] + (estado.indice ? " del pagaré " + estado.indice : "") + ".", true);
  }

  function seguirCorreccion(texto) {
    const c = P.detectarComando(texto);
    if (c && c.tipo === "no") { estado = null; setEstado("Corrección cancelada."); decir("Cancelado."); return; }
    if (!estado.campo) {
      const cc = P.detectarComando("corrige " + texto);
      if (!cc || !cc.campo) return preguntar("No entendí qué campo. Di monto, lugar, fecha, vencimiento o interés.", true);
      return iniciarCorreccion(Object.assign({}, cc, { valor: "" }));
    }
    if ((estado.campo === "monto" || estado.campo === "venc") && estado.indice == null) {
      const n = P.numeroSuelto(texto);
      if (!n || n < 1 || n > F.montos.length) return preguntar("No entendí. Di un número del 1 al " + F.montos.length + ".", true);
      estado.indice = n;
      return preguntar("Dime el nuevo valor de " + NOMBRE_CAMPO[estado.campo] + " del pagaré " + n + ".", true);
    }
    aplicarCorreccion(texto);
  }

  function aplicarCorreccion(texto) {
    const { campo, indice } = estado;
    const v = P.valorParaCampo(campo, texto);
    if (v == null) return preguntar("No entendí el valor. Repítelo, por favor.", true);
    cambios.length = 0; avisos.length = 0; pendientes.length = 0;
    const i = indice;
    if (campo === "total") {
      if (v < 1) return preguntar("Ese monto no es válido. Repítelo.", true);
      poner(F.total, Number(v).toFixed(2), "Deuda total", pesos(v) + " (" + P.letraLegible(v) + ")");
    } else if (campo === "cantidad") {
      if (!Number.isInteger(v) || v < 1 || v > 60) return preguntar("El número de pagarés debe estar entre 1 y 60. Repítelo.", true);
      poner(F.cantidad, String(v), "Número de pagarés", String(v));
    } else if (campo === "monto") {
      if (v < 1) return preguntar("Ese monto no es válido. Repítelo.", true);
      poner(F.montos[i - 1], Number(v).toFixed(2), "Pagaré " + i + " · monto", pesos(v) + " (" + P.letraLegible(v) + ")");
    } else if (campo === "lugar") {
      poner(F.lugar, v, "Lugar de expedición", v);
    } else if (campo === "interes") {
      if (v < 0 || v > 100) return preguntar("El interés debe estar entre 0 y 100. Repítelo.", true);
      poner(F.interes, String(v), "Interés moratorio mensual", v + " %");
    } else if (campo === "susc" || campo === "venc") {
      const ref = campo === "venc" ? (F.susc.value > hoyIso ? F.susc.value : hoyIso) : hoyIso;
      const iso = v.hoy ? hoyIso : P.resolverFecha(v, campo, ref);
      if (!iso) return preguntar("Esa fecha no existe. Repítela, por ejemplo «quince de enero de 2027».", true);
      if (campo === "susc") {
        poner(F.susc, iso, "Fecha de suscripción", P.fechaLarga(iso));
        if (vencimientosAntesDeSuscripcion()) avisos.push("Algunos vencimientos quedaron antes de la nueva suscripción. Di «vencimientos mensuales» para recalcularlos.");
      } else if (F.susc.value && iso < F.susc.value) {
        avisos.push("Ese vencimiento es anterior a la suscripción (" + P.fechaLarga(F.susc.value) + "). No lo apliqué.");
        estado = null; mostrarResultado(); setEstado(avisos[0]); decir(avisos[0]); return;
      } else {
        poner(F.vencs[i - 1], iso, "Pagaré " + i + " · vencimiento", P.fechaLarga(iso));
      }
    }
    estado = null;
    mostrarResultado();
    const hecho = "Listo. " + cambios.map(c => c.etiqueta + ", " + c.legible).join(". ") + ".";
    setEstado(hecho);
    decir(hecho + (avisos.length ? " Ojo: " + avisos.join(" ") : ""));
  }

  /* ---------------- Comandos ---------------- */
  function ejecutarComando(c) {
    switch (c.tipo) {
      case "corregir": return iniciarCorreccion(c);
      case "iguales":
        if (paso !== 2) { setEstado("El reparto en partes iguales se hace en el siguiente paso."); return; }
        $("btn-iguales").click();
        cambios.push({ etiqueta: "Montos", legible: "repartidos en partes iguales" });
        mostrarResultado(); setEstado("Repartí el total en partes iguales."); decir("Listo. Repartí el total en partes iguales.");
        return;
      case "mensuales":
        if (paso !== 2) { setEstado("Los vencimientos mensuales se calculan en el siguiente paso."); return; }
        $("btn-fechas").click();
        cambios.push({ etiqueta: "Vencimientos", legible: "uno cada mes a partir de la suscripción" });
        mostrarResultado(); setEstado("Calculé vencimientos mensuales."); decir("Listo. Calculé un vencimiento por mes.");
        return;
      case "leer": {
        const t = resumenTexto();
        setEstado(t); decir(t, null, true);
        return;
      }
      case "continuar":
        if (paso !== 1) { setEstado("Ya estás en el último paso. Di «generar pagarés» cuando todo esté bien."); return; }
        if (!aCentavos(F.total.value) || !F.cantidad.value) { const m = "Falta el monto total o el número de pagarés."; setEstado(m); decir(m); return; }
        setEstado("Continuando…"); F.btnContinuar.click();
        return;
      case "generar":
        if (paso !== 2) { setEstado("Primero captura el total y el número de pagarés y di «continuar»."); decir("Primero di continuar."); return; }
        return pedirConfirmacion();
      case "si": case "no":
        setEstado("No hay nada pendiente de confirmar.");
        return;
    }
  }

  function procesar(texto) {
    el.texto.value = texto;
    cambios.length = 0; avisos.length = 0; pendientes.length = 0;
    mostrarResultado();
    if (estado && estado.tipo === "confirmar") {
      const c = P.detectarComando(texto);
      if (c && c.tipo === "si") return generar();
      if (c && c.tipo === "no") { estado = null; mostrarConfirmacion(false); setEstado("Cancelado. No se generó nada."); decir("Cancelado."); return; }
      return preguntar("No entendí. Di sí para generar los pagarés o no para cancelar.", true);
    }
    if (estado && estado.tipo === "corregir") return seguirCorreccion(texto);
    const c = P.detectarComando(texto);
    if (c) return ejecutarComando(c);
    dictado(texto);
  }

  /* ---------------- Botones del panel ---------------- */
  el.interpretar.addEventListener("click", () => {
    const t = el.texto.value.trim();
    if (!t) { setEstado("Escribe o dicta algo primero."); return; }
    procesar(t);
  });
  el.leerBtn.addEventListener("click", () => {
    const t = resumenTexto();
    setEstado(t); decir(t, null, true);
  });
  const zoom = d => { if (window.lexaZoom) window.lexaZoom(d); };
  el.mas.addEventListener("click", () => zoom(1));
  el.menos.addEventListener("click", () => zoom(-1));

  try { el.leer.checked = localStorage.getItem("lexa_voz_leer") !== "0"; } catch (e) { /* por defecto activado */ }
  if (!synth) { el.leer.checked = false; el.leer.disabled = true; el.leerBtn.disabled = true; }
  el.leer.addEventListener("change", () => {
    try { localStorage.setItem("lexa_voz_leer", el.leer.checked ? "1" : "0"); } catch (e) { /* ignorar */ }
    if (!el.leer.checked && synth) synth.cancel();
  });
  if (synth && synth.getVoices) synth.getVoices();   // algunos navegadores cargan las voces al pedirlas

  /* ---------------- Al abrir el paso 2: aplicar lo dictado en el paso 1 ---------------- */
  if (paso === 2) {
    const pend = leerPendiente();
    if (pend) {
      borrarPendiente();
      aplicarPaso2({ total: null, cantidad: null, lugar: pend.lugar, interes: pend.interes, susc: pend.susc,
                     pagares: pend.pagares || [] });
      mostrarResultado();
      if (cambios.length) setEstado("Apliqué lo que dictaste en el paso anterior. Revisa los datos.");
    }
  }
  if (!SR) { /* el mensaje de no disponible ya está puesto */ }
  else if (!el.estado.textContent) setEstado("Pulsa el micrófono y habla. Por ejemplo: «pagaré por cincuenta mil pesos, vence el quince de diciembre».");
})();
