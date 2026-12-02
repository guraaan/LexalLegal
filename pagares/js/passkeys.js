/* ==========================================================================
   Passkeys / huella / rostro / llaves FIDO2 (WebAuthn) — cliente
   - En login.php: botón «Entrar con mi huella, rostro o llave».
   - En seguridad.php: registrar, renombrar y eliminar credenciales.
   La biometría la verifica el propio dispositivo; al servidor solo llega una firma.
   ========================================================================== */
(function () {
  "use strict";
  const $ = id => document.getElementById(id);
  const csrf = (document.querySelector('meta[name="csrf"]') || {}).content || "";

  const aBuf = s => { s = s.replace(/-/g, "+").replace(/_/g, "/"); while (s.length % 4) s += "=";
    const b = atob(s), u = new Uint8Array(b.length); for (let i = 0; i < b.length; i++) u[i] = b.charCodeAt(i); return u.buffer; };
  const aB64 = buf => { const u = new Uint8Array(buf); let s = ""; for (let i = 0; i < u.length; i++) s += String.fromCharCode(u[i]);
    return btoa(s).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, ""); };

  async function api(op, cuerpo) {
    const r = await fetch("api_webauthn.php?op=" + op, {
      method: "POST", credentials: "same-origin",
      headers: { "Content-Type": "application/json", "X-CSRF": csrf },
      body: JSON.stringify(cuerpo || {})
    });
    let d; try { d = await r.json(); } catch (e) { d = { ok: false, error: "El servidor no respondió correctamente." }; }
    if (!d.ok) throw new Error(d.error || "Error desconocido.");
    return d;
  }

  function soporte() {
    if (!window.PublicKeyCredential || !navigator.credentials) return "Este navegador no permite huella ni llaves de seguridad.";
    if (!window.isSecureContext) return "Para usar huella o llave, abre el sitio con https://";
    return "";
  }

  function errorLegible(e) {
    const n = e && e.name;
    if (n === "NotAllowedError") return "Se canceló o se agotó el tiempo. Pulsa el botón de nuevo cuando tengas lista tu huella o llave.";
    if (n === "InvalidStateError") return "Esa huella o llave ya estaba registrada en tu cuenta.";
    if (n === "NotSupportedError") return "Tu dispositivo no tiene un método compatible. Prueba con una llave USB o con tu celular.";
    if (n === "SecurityError") return "El dominio del sitio no coincide con la configuración (revisa WEBAUTHN_RP_ID).";
    if (n === "AbortError") return "Operación cancelada.";
    return (e && e.message) || "Ocurrió un error.";
  }

  /* ---------------- Entrar ---------------- */
  const btnEntrar = $("pk-entrar");
  if (btnEntrar) {
    const estado = $("pk-estado");
    const problema = soporte();
    if (problema) {
      btnEntrar.setAttribute("aria-disabled", "true");
      $("pk-no-soporte").hidden = false;
      estado.textContent = problema;
    }
    btnEntrar.addEventListener("click", async () => {
      if (soporte()) return;
      btnEntrar.setAttribute("aria-disabled", "true");
      try {
        estado.textContent = "Preparando…";
        const o = await api("login_opciones", { correo: ($("pk-correo") || {}).value || "" });
        const pk = o.publicKey;
        pk.challenge = aBuf(pk.challenge);
        pk.allowCredentials = (pk.allowCredentials || []).map(c => Object.assign({}, c, { id: aBuf(c.id) }));
        estado.textContent = "Ahora toca el sensor de huella, mira la cámara o conecta tu llave y tócala.";
        const cred = await navigator.credentials.get({ publicKey: pk });
        estado.textContent = "Verificando…";
        const r = await api("login_verificar", {
          id: cred.id,
          clientDataJSON: aB64(cred.response.clientDataJSON),
          authenticatorData: aB64(cred.response.authenticatorData),
          signature: aB64(cred.response.signature),
          userHandle: cred.response.userHandle ? aB64(cred.response.userHandle) : "",
          volver: $("pk-login").dataset.volver || ""
        });
        estado.textContent = "¡Listo! Entrando…";
        location.href = r.ir || "index.php";
      } catch (e) {
        estado.textContent = errorLegible(e);
        btnEntrar.removeAttribute("aria-disabled");
      }
    });
  }

  /* ---------------- Registrar / administrar ---------------- */
  const form = $("pk-registrar");
  if (form) {
    const estado = $("pk-reg-estado");
    const problema = soporte();
    if (problema) { estado.textContent = problema + " Puedes seguir entrando con tu contraseña."; form.querySelector("button").disabled = true; }

    // Ayuda: ¿el dispositivo tiene huella/rostro integrados?
    if (window.PublicKeyCredential && PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable) {
      PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(si => {
        const t = $("pk-plataforma");
        if (t) t.textContent = si
          ? "Este dispositivo tiene huella, rostro o PIN compatibles."
          : "Este dispositivo no tiene huella o rostro compatibles; puedes usar una llave USB/NFC o tu celular.";
      }).catch(() => {});
    }

    form.addEventListener("submit", async ev => {
      ev.preventDefault();
      const nombre = $("pk-nombre").value.trim();
      const tipo = (form.querySelector('input[name="pk-tipo"]:checked') || {}).value || "passkey";
      if (nombre.length < 2) { estado.textContent = "Escribe un nombre, por ejemplo «Mi celular»."; $("pk-nombre").focus(); return; }
      const boton = form.querySelector("button[type=submit]");
      boton.disabled = true;
      try {
        estado.textContent = "Preparando…";
        const o = await api("registro_opciones", { tipo });
        const pk = o.publicKey;
        pk.challenge = aBuf(pk.challenge);
        pk.user.id = aBuf(pk.user.id);
        pk.excludeCredentials = (pk.excludeCredentials || []).map(c => ({ type: c.type, id: aBuf(c.id) }));
        estado.textContent = tipo === "llave"
          ? "Conecta tu llave (o acércala si es NFC) y toca su botón."
          : "Confirma con tu huella, tu rostro o el PIN de tu dispositivo.";
        const cred = await navigator.credentials.create({ publicKey: pk });
        estado.textContent = "Guardando…";
        const r = await api("registro_verificar", {
          nombre,
          clientDataJSON: aB64(cred.response.clientDataJSON),
          attestationObject: aB64(cred.response.attestationObject),
          transports: cred.response.getTransports ? cred.response.getTransports() : []
        });
        estado.textContent = r.mensaje;
        setTimeout(() => location.reload(), 1200);
      } catch (e) {
        estado.textContent = errorLegible(e);
        boton.disabled = false;
      }
    });

    document.addEventListener("click", async ev => {
      const k = ev.target.closest("[data-llave-estado]");
      if (k) {
        if (k.dataset.llaveEstado === "revocada" && !confirm("¿Revocar «" + k.dataset.nombre + "»? Ya no podrá usarse para entrar ni autorizar acciones.")) return;
        try { await api("llave_estado", { id: Number(k.dataset.id), estado: k.dataset.llaveEstado }); location.reload(); }
        catch (e) { alert(e.message); }
        return;
      }
      const b = ev.target.closest("[data-pk-eliminar],[data-pk-renombrar]");
      if (!b) return;
      const id = Number(b.dataset.pkEliminar || b.dataset.pkRenombrar);
      try {
        if (b.dataset.pkEliminar) {
          if (!confirm("¿Eliminar «" + b.dataset.nombre + "»? Ya no podrás entrar con ella.")) return;
          await api("eliminar", { id });
        } else {
          const nuevo = prompt("Nuevo nombre para la credencial:", b.dataset.nombre || "");
          if (!nuevo) return;
          await api("renombrar", { id, nombre: nuevo });
        }
        location.reload();
      } catch (e) { alert(e.message); }
    });
  }
})();
