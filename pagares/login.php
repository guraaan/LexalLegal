<?php
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';

iniciarSesion();
if (!esquemaListo($pdo)) pantallaFaltaEsquema();
$volver = destinoSeguro((string)($_GET['volver'] ?? $_POST['volver'] ?? 'index.php'));
if (usuarioActual($pdo)) redirigir($volver);

$primerUso = !hayUsuarios($pdo);
$error = '';
$correo = '';
$nombre = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!origenValido() || !hash_equals(csrfToken(), (string)($_POST['csrf'] ?? ''))) {
        $error = 'La página estuvo abierta mucho tiempo. Inténtalo de nuevo.';
    } elseif ($primerUso && ($_POST['accion'] ?? '') === 'crear_admin') {
        $nombre = trim(preg_replace('/\s+/', ' ', $_POST['nombre'] ?? ''));
        $correo = trim($_POST['correo'] ?? '');
        $clave  = (string)($_POST['contrasena'] ?? '');
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 150) {
            $error = 'Escribe tu nombre completo.';
        } elseif (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            $error = 'Escribe un correo válido.';
        } elseif (mb_strlen($clave) < 10) {
            $error = 'La contraseña debe tener al menos 10 caracteres.';
        } elseif ($clave !== ($_POST['contrasena2'] ?? '')) {
            $error = 'Las dos contraseñas no coinciden.';
        } else {
            $pdo->prepare('INSERT INTO usuarios (nombre, correo, contrasena_hash, rol, webauthn_handle) VALUES (?, ?, ?, ?, ?)')
                ->execute([$nombre, $correo, password_hash($clave, PASSWORD_DEFAULT), 'admin', random_bytes(32)]);
            entrarComo($pdo, (int)$pdo->lastInsertId(), 'contrasena');
            redirigir('seguridad.php?ok=bienvenida');
        }
    } elseif (($_POST['accion'] ?? '') === 'entrar') {
        $correo = trim($_POST['correo'] ?? '');
        if (demasiadosIntentos($pdo)) {
            $error = 'Demasiados intentos fallidos. Espera 15 minutos e inténtalo de nuevo.';
        } else {
            $st = $pdo->prepare('SELECT id, contrasena_hash FROM usuarios WHERE correo = ? AND activo = 1');
            $st->execute([$correo]);
            $u = $st->fetch();
            if ($u && password_verify((string)($_POST['contrasena'] ?? ''), $u['contrasena_hash'])) {
                if (password_needs_rehash($u['contrasena_hash'], PASSWORD_DEFAULT)) {
                    $pdo->prepare('UPDATE usuarios SET contrasena_hash = ? WHERE id = ?')
                        ->execute([password_hash($_POST['contrasena'], PASSWORD_DEFAULT), $u['id']]);
                }
                entrarComo($pdo, (int)$u['id'], 'contrasena');
                redirigir($volver);
            }
            registrarAcceso($pdo, null, $correo, 'contrasena', false);
            $error = 'El correo o la contraseña no son correctos.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $primerUso ? 'Crear cuenta' : 'Entrar' ?> | Pagarés Lexa Legal</title>
<meta name="csrf" content="<?= e(csrfToken()) ?>">
<link rel="icon" href="../assets/img/logo.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,700&family=Figtree:wght@400;500;700&display=swap">
<style>
/* ── Variables ── */
:root {
  --verde:       #0f3b2e;
  --verde-2:     #1d5a47;
  --laton:       #b8893b;
  --laton-claro: #e9d5a8;
  --fondo:       #f4f7f5;
  --menta:       #e1ece7;
  --texto:       #1b2b27;
  --suave:       #51645e;
  --blanco:      #fff;
  --linea:       rgba(15,59,46,.16);
  --error:       #b3261e;
  --serif: "Fraunces", Georgia, serif;
  --sans:  "Figtree", system-ui, sans-serif;
  --radio: 20px;
}
@media (prefers-color-scheme: dark) {
  :root {
    --fondo:  #0c1714; --menta: #14251f; --texto: #e6efeb;
    --suave:  #9db3ab; --blanco: #172a23; --verde: #0a2a21;
    --linea:  rgba(230,239,235,.18); --error: #f2b8b5;
  }
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
html { -webkit-text-size-adjust: 100%; }
body {
  font: 400 1rem/1.6 var(--sans);
  background: var(--fondo);
  color: var(--texto);
  min-height: 100dvh;
  display: flex;
  align-items: stretch;
}

/* ── Layout dos columnas ── */
.login-wrap {
  display: grid;
  grid-template-columns: 1fr 1fr;
  width: 100%;
  min-height: 100dvh;
}

/* ── Panel izquierdo (branding) ── */
.login-panel {
  color: #fff;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding: clamp(2rem, 5vw, 3.5rem);
  position: relative;
  overflow: hidden;
  background:
    url('https://images.unsplash.com/photo-1554224155-6726b3ff858f?w=900&q=80')
    center center / cover no-repeat;
}
.login-panel::before {
  content: '';
  position: absolute;
  inset: 0;
  background:
    linear-gradient(160deg, rgba(10,42,33,.82) 0%, rgba(15,59,46,.75) 50%, rgba(10,28,20,.88) 100%),
    radial-gradient(ellipse 80% 60% at 110% 110%, rgba(184,137,59,.3) 0%, transparent 60%);
  pointer-events: none;
}
.login-panel__logo {
  display: flex;
  align-items: center;
  gap: .75rem;
  text-decoration: none;
  color: #fff;
  position: relative;
  z-index: 1;
}
.login-panel__logo img { width: 44px; height: 44px; }
.login-panel__logo-txt { font: 700 1.3rem var(--serif); line-height: 1.1; }
.login-panel__logo-txt small { display: block; font: 400 .75rem var(--sans); color: var(--laton-claro); letter-spacing: .04em; }

.login-panel__centro {
  position: relative;
  z-index: 1;
}
.login-panel__titulo {
  font: 700 clamp(2rem, 4vw, 2.8rem)/1.15 var(--serif);
  margin-bottom: 1.2rem;
  color: #fff;
}
.login-panel__titulo span { color: var(--laton-claro); }
.login-panel__desc {
  font-size: 1.05rem;
  color: rgba(255,255,255,.75);
  max-width: 38ch;
  line-height: 1.65;
}

.login-panel__cifras {
  display: flex;
  gap: 2rem;
  position: relative;
  z-index: 1;
}
.login-panel__cifra strong {
  display: block;
  font: 700 1.6rem var(--serif);
  color: var(--laton-claro);
}
.login-panel__cifra span {
  font-size: .82rem;
  color: rgba(255,255,255,.6);
  text-transform: uppercase;
  letter-spacing: .05em;
}

/* Decoración geométrica */
.login-panel__deco {
  position: absolute;
  bottom: -60px;
  right: -60px;
  width: 320px;
  height: 320px;
  border: 2px solid rgba(184,137,59,.2);
  border-radius: 50%;
  pointer-events: none;
}
.login-panel__deco::after {
  content: '';
  position: absolute;
  inset: 30px;
  border: 2px solid rgba(184,137,59,.12);
  border-radius: 50%;
}

/* ── Panel derecho (formulario) ── */
.login-form-wrap {
  display: flex;
  flex-direction: column;
  justify-content: center;
  padding: clamp(2rem, 6vw, 4rem) clamp(1.5rem, 5vw, 3.5rem);
  background: var(--blanco);
  overflow-y: auto;
}
.login-form-wrap__inner { max-width: 420px; width: 100%; margin: 0 auto; }

.login-form-wrap h1 {
  font: 700 clamp(1.6rem, 3vw, 2rem)/1.2 var(--serif);
  color: var(--verde);
  margin-bottom: .4rem;
}
.login-form-wrap .subtitulo {
  color: var(--suave);
  font-size: .97rem;
  margin-bottom: 2rem;
  line-height: 1.5;
}

/* Error */
.login-error {
  background: #fbe9e7;
  border-left: 4px solid var(--error);
  color: #601410;
  border-radius: 10px;
  padding: .8rem 1rem;
  font-size: .95rem;
  margin-bottom: 1.4rem;
}
@media (prefers-color-scheme: dark) { .login-error { background: #3a1a17; color: #f6d5d2; } }

/* Campos */
.campo { margin-bottom: 1.1rem; }
.campo label {
  display: block;
  font-weight: 700;
  font-size: .9rem;
  margin-bottom: .4rem;
  color: var(--texto);
}
.campo input {
  width: 100%;
  padding: .85rem 1rem;
  border: 1.5px solid var(--linea);
  border-radius: 12px;
  font: inherit;
  font-size: 1rem;
  background: var(--fondo);
  color: var(--texto);
  transition: border-color .2s, box-shadow .2s;
}
.campo input:focus {
  outline: none;
  border-color: var(--verde-2);
  box-shadow: 0 0 0 3px rgba(29,90,71,.15);
}
.grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 0 1rem; }

/* Botón principal */
.btn-login {
  width: 100%;
  padding: .95rem;
  background: var(--verde);
  color: #fff;
  border: none;
  border-radius: 12px;
  font: 700 1.05rem var(--sans);
  cursor: pointer;
  transition: background .2s, transform .15s;
  margin-top: .4rem;
}
.btn-login:hover { background: var(--verde-2); transform: translateY(-1px); }
.btn-login:active { transform: translateY(0); }

/* Botón passkey */
.btn-passkey {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: .75rem;
  padding: .95rem 1rem;
  background: var(--fondo);
  color: var(--texto);
  border: 2px solid var(--linea);
  border-radius: 12px;
  font: 700 1rem var(--sans);
  cursor: pointer;
  transition: background .2s, border-color .2s, transform .15s;
  margin-bottom: 1rem;
}
.btn-passkey:hover { background: var(--menta); border-color: var(--verde-2); transform: translateY(-1px); }
.btn-passkey:active { transform: translateY(0); }
.btn-passkey[aria-disabled="true"] { opacity: .5; cursor: not-allowed; transform: none; }
.btn-passkey svg { flex: none; color: var(--verde); }

/* Estado passkey */
.pk-estado {
  font-size: .9rem;
  color: var(--suave);
  min-height: 1.4em;
  margin: -.3rem 0 .8rem;
  text-align: center;
}

/* Divisor */
.divisor {
  display: flex;
  align-items: center;
  gap: .8rem;
  margin: 1.4rem 0;
  color: var(--suave);
  font-size: .88rem;
}
.divisor::before, .divisor::after {
  content: '';
  flex: 1;
  height: 1px;
  background: var(--linea);
}

/* Desplegable llave USB */
.detalle-llave {
  background: var(--fondo);
  border: 1px solid var(--linea);
  border-radius: 12px;
  margin-bottom: 1.2rem;
  overflow: hidden;
}
.detalle-llave summary {
  cursor: pointer;
  padding: .75rem 1rem;
  font-size: .9rem;
  font-weight: 700;
  color: var(--suave);
  list-style: none;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.detalle-llave summary::-webkit-details-marker { display: none; }
.detalle-llave summary::after { content: '+'; color: var(--laton); font-size: 1.2rem; }
.detalle-llave[open] summary::after { content: '–'; }
.detalle-llave__cuerpo { padding: 0 1rem 1rem; }
.detalle-llave__cuerpo label { display: block; font-weight: 700; font-size: .88rem; margin-bottom: .35rem; }
.detalle-llave__cuerpo input {
  width: 100%; padding: .75rem .9rem; border: 1.5px solid var(--linea);
  border-radius: 10px; font: inherit; background: var(--blanco); color: var(--texto);
}
.detalle-llave__cuerpo input:focus { outline: none; border-color: var(--verde-2); }
.detalle-llave__cuerpo p { font-size: .85rem; color: var(--suave); margin-top: .5rem; }

/* Aviso sin soporte */
.sin-soporte {
  background: #fff8e1;
  border-radius: 10px;
  padding: .7rem .9rem;
  font-size: .88rem;
  color: #5a4300;
  margin-bottom: 1rem;
}
@media (prefers-color-scheme: dark) { .sin-soporte { background: #2a2000; color: #e9d5a8; } }

/* Pie del formulario */
.login-pie {
  margin-top: 2rem;
  padding-top: 1.2rem;
  border-top: 1px solid var(--linea);
  text-align: center;
  font-size: .88rem;
  color: var(--suave);
}
.login-pie a { color: var(--verde-2); font-weight: 700; text-decoration: none; }
.login-pie a:hover { text-decoration: underline; }

/* Badges de seguridad */
.login-badges {
  display: flex;
  flex-wrap: wrap;
  gap: .5rem;
  margin-top: 1.6rem;
  justify-content: center;
}
.login-badge {
  display: flex;
  align-items: center;
  gap: .35rem;
  font-size: .78rem;
  color: var(--suave);
  background: var(--fondo);
  border: 1px solid var(--linea);
  border-radius: 999px;
  padding: .3rem .75rem;
}
.login-badge svg { color: var(--verde-2); flex: none; }

/* ── Responsive ── */
@media (max-width: 768px) {
  .login-wrap { grid-template-columns: 1fr; }
  .login-panel { display: none; }
  .login-form-wrap { min-height: 100dvh; padding: 2rem 1.4rem; }
  .login-form-wrap__inner { max-width: 100%; }
  .grid-2 { grid-template-columns: 1fr; }
}
@media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
:focus-visible { outline: 3px solid var(--laton); outline-offset: 3px; border-radius: 4px; }
</style>
</head>
<body>

<div class="login-wrap">

  <!-- ══ Panel izquierdo: branding ══ -->
  <div class="login-panel" aria-hidden="true">
    <a class="login-panel__logo" href="../index.html" tabindex="-1">
      <img src="../assets/img/logo.svg" width="44" height="44" alt="">
      <div class="login-panel__logo-txt">
        Pagarés
        <small>Lexa Legal</small>
      </div>
    </a>

    <div class="login-panel__centro">
      <h2 class="login-panel__titulo">
        Gestión legal<br><span>inteligente</span><br>de pagarés
      </h2>
      <p class="login-panel__desc">
        Crea, administra y da seguimiento a tus pagarés con firma segura, recordatorios automáticos y autenticación biométrica.
      </p>
    </div>

    <div class="login-panel__cifras">
      <div class="login-panel__cifra">
        <strong>+320</strong>
        <span>Expedientes</span>
      </div>
      <div class="login-panel__cifra">
        <strong>FIDO2</strong>
        <span>Seguridad</span>
      </div>
      <div class="login-panel__cifra">
        <strong>PWA</strong>
        <span>Sin instalar</span>
      </div>
    </div>

    <div class="login-panel__deco"></div>
  </div>

  <!-- ══ Panel derecho: formulario ══ -->
  <div class="login-form-wrap">
    <div class="login-form-wrap__inner">

      <!-- Logo visible solo en móvil -->
      <a href="../index.html" style="display:flex;align-items:center;gap:.6rem;text-decoration:none;color:var(--verde);margin-bottom:1.8rem;font:700 1.1rem var(--serif)">
        <img src="../assets/img/logo.svg" width="36" height="36" alt="">
        Pagarés · Lexa Legal
      </a>

      <?php if ($primerUso): ?>

        <h1>Bienvenido</h1>
        <p class="subtitulo">Primera vez en el sistema. Crea la cuenta del administrador. Después podrás registrar tu huella, rostro o llave de seguridad.</p>

        <?php if ($error): ?>
          <div class="login-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="login.php" data-sin-borrador>
          <?= csrfCampo() ?>
          <input type="hidden" name="accion" value="crear_admin">
          <div class="campo">
            <label for="nombre">Nombre completo</label>
            <input id="nombre" name="nombre" type="text" required maxlength="150" autocomplete="name" value="<?= e($nombre) ?>" placeholder="Lic. Juan Pérez">
          </div>
          <div class="campo">
            <label for="correo">Correo electrónico</label>
            <input id="correo" name="correo" type="email" required maxlength="150" autocomplete="username" value="<?= e($correo) ?>" placeholder="correo@despacho.com">
          </div>
          <div class="grid-2">
            <div class="campo">
              <label for="contrasena">Contraseña <span style="font-weight:400;color:var(--suave)">(mín. 10 caracteres)</span></label>
              <input id="contrasena" name="contrasena" type="password" required minlength="10" autocomplete="new-password">
            </div>
            <div class="campo">
              <label for="contrasena2">Repite la contraseña</label>
              <input id="contrasena2" name="contrasena2" type="password" required minlength="10" autocomplete="new-password">
            </div>
          </div>
          <button class="btn-login" type="submit">Crear cuenta y entrar</button>
        </form>

      <?php else: ?>

        <h1>Bienvenido de nuevo</h1>
        <p class="subtitulo">Usa tu huella, rostro o llave de seguridad, o entra con tu contraseña.</p>

        <?php if ($error): ?>
          <div class="login-error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <!-- Passkey -->
        <div id="pk-login" data-volver="<?= e($volver) ?>">
          <button type="button" class="btn-passkey" id="pk-entrar">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
              <path d="M7 14a5 5 0 1 1 4.9-6H22v4h-2v3h-3v-3h-5.1A5 5 0 0 1 7 14Zm0-3a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z" fill="currentColor"/>
            </svg>
            Entrar con huella, rostro o llave
          </button>
          <p class="pk-estado" id="pk-estado" role="status" aria-live="polite"></p>

          <details class="detalle-llave">
            <summary>¿Usas llave USB y no te la reconoce?</summary>
            <div class="detalle-llave__cuerpo">
              <label for="pk-correo">Escribe tu correo y vuelve a pulsar el botón</label>
              <input id="pk-correo" type="email" autocomplete="username webauthn" maxlength="150" placeholder="correo@despacho.com">
              <p>Algunas llaves físicas no guardan tu cuenta; con el correo el sistema sabe qué llave pedir.</p>
            </div>
          </details>

          <p class="sin-soporte" id="pk-no-soporte" hidden>
            Este navegador no permite entrar con huella o llave (necesita https y Chrome, Edge, Safari o Firefox). Usa tu contraseña abajo.
          </p>
        </div>

        <div class="divisor">o continúa con contraseña</div>

        <!-- Contraseña -->
        <form method="post" action="login.php" data-sin-borrador>
          <?= csrfCampo() ?>
          <input type="hidden" name="accion" value="entrar">
          <input type="hidden" name="volver" value="<?= e($volver) ?>">
          <div class="campo">
            <label for="correo">Correo electrónico</label>
            <input id="correo" name="correo" type="email" required maxlength="150" autocomplete="username" value="<?= e($correo) ?>" placeholder="correo@despacho.com">
          </div>
          <div class="campo">
            <label for="contrasena">Contraseña</label>
            <input id="contrasena" name="contrasena" type="password" required autocomplete="current-password" placeholder="••••••••••">
          </div>
          <button class="btn-login" type="submit">Entrar</button>
        </form>

      <?php endif; ?>

      <!-- Badges de seguridad -->
      <div class="login-badges">
        <span class="login-badge">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 2L4 6v6c0 5.25 3.5 10.15 8 11.35C16.5 22.15 20 17.25 20 12V6l-8-4Z" fill="currentColor"/></svg>
          FIDO2 / WebAuthn
        </span>
        <span class="login-badge">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" stroke="currentColor" stroke-width="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4" stroke="currentColor" stroke-width="2"/></svg>
          Sesión cifrada
        </span>
        <span class="login-badge">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="2"/><path d="M12 6v6l4 2" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          Sesión de 8 h
        </span>
      </div>

      <div class="login-pie">
        <a href="../index.html">← Volver al sitio de Lexa Legal</a>
      </div>

    </div>
  </div>
</div>

<script src="js/app.js?v=7" defer></script>
<script src="js/passkeys.js?v=7" defer></script>
</body>
</html>
