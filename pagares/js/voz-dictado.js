/* ==========================================================================
   Dictado libre para cuadros de texto largos (mensajes, solicitudes, notas).
   Complementa a voz.js / voz-formularios.js (que llenan campos con datos estructurados).
   Uso: <div class="dictado" data-dictado-para="ID_DEL_TEXTAREA" data-contexto="mensaje"> con
        .dictado__mic, .dictado__parar y .dictado__estado dentro.
   - Web Speech API del navegador, español de México.
   - Indicador visual mientras escucha, botón para detener, mensajes claros si no oye voz.
   - El texto se agrega al cuadro y la persona puede corregirlo antes de usarlo.
   - El consentimiento para usar el servicio de voz lo pide app.js (lexaPedirConsentimientoVoz).
   ========================================================================== */
(function () {
  "use strict";
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const csrf = (document.querySelector('meta[name="csrf"]') || {}).content || "";

  const PUNTUACION = [
    [/\s*\bnuevo (renglón|párrafo)\b\s*/gi, "\n"], [/\s*\bpunto y aparte\b\s*/gi, ".\n"],
    [/\s*\bpunto y coma\b/gi, ";"], [/\s*\bpunto\b/gi, "."], [/\s*\bcoma\b/gi, ","],
    [/\s*\bdos puntos\b/gi, ":"], [/\s*\bsigno de interrogación\b/gi, "?"], [/\s*\bsigno de exclamación\b/gi, "!"]
  ];
  function pulir(t) {
    t = t.replace(/\ben punto\b/gi, "en \u0001");          // «a las diez en punto» no es puntuación
    PUNTUACION.forEach(([re, r]) => { t = t.replace(re, r); });
    t = t.replace(/\u0001/g, "punto");
    return t.replace(/([.?!]\s+|\n)([a-záéíóúñ])/g, (m, a, b) => a + b.toUpperCase()).replace(/[ \t]{2,}/g, " ");
  }
  function errorLegible(c) {
    return ({
      "no-speech": "No escuché nada. Acércate al micrófono y vuelve a pulsar el botón.",
      "audio-capture": "No se encontró un micrófono. Revisa que esté conectado.",
      "not-allowed": "El navegador no tiene permiso para usar el micrófono. Permítelo en el candado junto a la dirección.",
      "service-not-allowed": "El dictado no está permitido en esta página (necesita https).",
      "network": "El dictado necesita internet. Revisa tu conexión y vuelve a intentarlo.",
      "language-not-supported": "Tu navegador no reconoce el español para dictar."
    })[c] || "No se pudo usar el micrófono (" + c + "). Puedes escribir el texto a mano.";
  }

  document.querySelectorAll(".dictado[data-dictado-para]").forEach(caja => {
    const destino = document.getElementById(caja.dataset.dictadoPara);
    const mic = caja.querySelector(".dictado__mic");
    const parar = caja.querySelector(".dictado__parar");
    const est = caja.querySelector(".dictado__estado");
    const txt = caja.querySelector(".dictado__txt");
    const textoMic = txt ? txt.textContent : "";
    if (!destino || !mic) return;

    if (!SR) {
      mic.setAttribute("aria-disabled", "true");
      est.textContent = "Este navegador no permite dictar. Usa Chrome, Edge o Safari, o escribe el texto a mano en el cuadro.";
      return;
    }

    let rec = null, escuchando = false, base = "", final = "", oyoAlgo = false, todo = "";

    function poner() {
      const sep = base && !/\s$/.test(base) ? " " : "";
      destino.value = base + sep + pulir(final);
      destino.dispatchEvent(new Event("input", { bubbles: true }));
    }
    function ui(on) {
      escuchando = on;
      mic.classList.toggle("escuchando", on);
      mic.setAttribute("aria-pressed", String(on));
      if (txt) txt.textContent = on ? "Escuchando… habla ahora" : textoMic;
      if (parar) parar.hidden = !on;
      destino.classList.toggle("voz-llenado", on);
    }
    function detener() { if (rec) { try { rec.stop(); } catch (e) { /* ya detenido */ } } }

    mic.addEventListener("click", () => {
      if (mic.getAttribute("aria-disabled") === "true") return;
      if (escuchando) { detener(); return; }
      base = destino.value; final = ""; oyoAlgo = false; todo = "";
      rec = new SR();
      rec.lang = "es-MX"; rec.continuous = true; rec.interimResults = true; rec.maxAlternatives = 1;
      rec.onstart = () => { ui(true); est.textContent = "Te escucho. Habla con calma; pulsa «Detener» al terminar."; };
      rec.onresult = ev => {
        let provisional = "";
        for (let i = ev.resultIndex; i < ev.results.length; i++) {
          const r = ev.results[i];
          if (r.isFinal) { final += (final ? " " : "") + r[0].transcript.trim(); todo = final; }
          else provisional += r[0].transcript;
        }
        oyoAlgo = oyoAlgo || !!(final || provisional.trim());
        poner();
        if (provisional) est.textContent = "Entendiendo: «" + provisional.trim() + "»";
      };
      rec.onerror = ev => { est.textContent = errorLegible(ev.error); };
      rec.onend = () => {
        ui(false);
        if (oyoAlgo) {
          est.textContent = "Listo. Revisa el texto en el cuadro y corrígelo si hace falta.";
          destino.focus();
          if (todo) guardarTranscripcion(caja.dataset.contexto || "general", pulir(todo));
        } else if (!est.textContent || est.textContent.startsWith("Te escucho")) {
          est.textContent = errorLegible("no-speech");
        }
      };
      try { rec.start(); } catch (e) { est.textContent = "No se pudo iniciar el micrófono. Inténtalo de nuevo."; }
    });
    if (parar) parar.addEventListener("click", detener);
  });

  /* El servidor solo lo guarda si el usuario activó «Guardar mis dictados» en Ajustes. */
  function guardarTranscripcion(contexto, texto) {
    fetch("api_whatsapp.php?op=transcripcion", {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF": csrf },
      body: JSON.stringify({ contexto, texto })
    }).catch(() => { /* no es crítico */ });
  }
})();
