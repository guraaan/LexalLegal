<?php
/* Seguridad: credenciales WebAuthn (huella, rostro, passkeys, llaves FIDO2), contraseña y usuarios. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';   // exige sesión y deja $usuario
require_once __DIR__ . '/inc/llaves.php';
asegurarEsquemaLlaves($pdo);

$error = '';
$ok = '';
$yo = (int)$usuario['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'cambiar_contrasena') {
        $st = $pdo->prepare('SELECT contrasena_hash FROM usuarios WHERE id = ?');
        $st->execute([$yo]);
        $nueva = (string)($_POST['nueva'] ?? '');
        if (!password_verify((string)($_POST['actual'] ?? ''), $st->fetchColumn())) {
            $error = 'La contraseña actual no es correcta.';
        } elseif (mb_strlen($nueva) < 10) {
            $error = 'La nueva contraseña debe tener al menos 10 caracteres.';
        } elseif ($nueva !== ($_POST['nueva2'] ?? '')) {
            $error = 'Las dos contraseñas nuevas no coinciden.';
        } else {
            $pdo->prepare('UPDATE usuarios SET contrasena_hash = ? WHERE id = ?')->execute([password_hash($nueva, PASSWORD_DEFAULT), $yo]);
            $ok = 'Contraseña actualizada.';
        }
    }

    if (esAdmin($usuario) && $accion === 'crear_usuario') {
        $n = trim(preg_replace('/\s+/', ' ', $_POST['nombre'] ?? ''));
        $c = trim($_POST['correo'] ?? '');
        $p = (string)($_POST['contrasena'] ?? '');
        $rol = ($_POST['rol'] ?? '') === 'admin' ? 'admin' : 'abogado';
        if (mb_strlen($n) < 3 || !filter_var($c, FILTER_VALIDATE_EMAIL) || mb_strlen($p) < 10) {
            $error = 'Para crear un usuario escribe nombre, un correo válido y una contraseña de al menos 10 caracteres.';
        } else {
            try {
                $pdo->prepare('INSERT INTO usuarios (nombre, correo, contrasena_hash, rol, webauthn_handle) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$n, $c, password_hash($p, PASSWORD_DEFAULT), $rol, random_bytes(32)]);
                $ok = 'Usuario creado. Entrégale su contraseña en persona; al entrar podrá registrar su huella o llave.';
            } catch (PDOException $e) {
                $error = (($e->errorInfo[1] ?? 0) == 1062) ? 'Ya existe un usuario con ese correo.' : 'No se pudo crear el usuario.';
            }
        }
    }

    if (esAdmin($usuario) && $accion === 'activar_usuario') {
        $id = (int)($_POST['id_usuario'] ?? 0);
        if ($id !== $yo) {
            $pdo->prepare('UPDATE usuarios SET activo = 1 - activo WHERE id = ?')->execute([$id]);
            $ok = 'Estado del usuario actualizado.';
        }
    }
}
if (($_GET['ok'] ?? '') === 'bienvenida') {
    $ok = 'Cuenta creada. Te recomendamos registrar ahora tu huella, rostro o llave de seguridad.';
}

$st = $pdo->prepare('SELECT id, nombre, transportes, creado, ultimo_uso, estado FROM credenciales_webauthn WHERE id_usuario = ? ORDER BY creado DESC');
$st->execute([$yo]);
$creds = $st->fetchAll();

$st = $pdo->prepare('SELECT metodo, exito, ip, fecha FROM accesos WHERE id_usuario = ? ORDER BY fecha DESC LIMIT 8');
$st->execute([$yo]);
$accesos = $st->fetchAll();

$llavesTodas = esAdmin($usuario)
    ? $pdo->query("SELECT c.id, c.nombre, c.credential_id, c.estado, c.creado, c.ultimo_uso, c.transportes, u.nombre AS dueno, u.correo
                     FROM credenciales_webauthn c JOIN usuarios u ON u.id = c.id_usuario
                    ORDER BY FIELD(c.estado,'pendiente','activa','revocada'), c.creado DESC")->fetchAll()
    : [];
$bit = $pdo->prepare('SELECT b.*, u.nombre AS quien FROM bitacora_auditoria b LEFT JOIN usuarios u ON u.id = b.id_usuario'
                     . (esAdmin($usuario) ? '' : ' WHERE b.id_usuario = ' . (int)$yo) . ' ORDER BY b.id DESC LIMIT 25');
$bit->execute();
$bitacora = $bit->fetchAll();
const CHIP_LLAVE = ['pendiente' => ['chip--aviso', 'Pendiente'], 'activa' => ['chip--ok', 'Activa'], 'revocada' => ['chip--error', 'Revocada']];

$usuarios = esAdmin($usuario)
    ? $pdo->query('SELECT u.id, u.nombre, u.correo, u.rol, u.activo, u.ultimo_acceso,
                          (SELECT COUNT(*) FROM credenciales_webauthn c WHERE c.id_usuario = u.id) AS n_cred
                     FROM usuarios u ORDER BY u.nombre')->fetchAll()
    : [];

function tipoCredencial(?string $t): string
{
    $t = (string)$t;
    if (str_contains($t, 'internal')) return 'Huella, rostro o PIN de un dispositivo';
    if (str_contains($t, 'hybrid')) return 'Celular (passkey)';
    if (str_contains($t, 'usb') || str_contains($t, 'nfc')) return 'Llave física de seguridad';
    return 'Credencial de seguridad';
}

$titulo = 'Seguridad';
$seccion = 'seguridad';
$extraJs = ['js/passkeys.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<section class="hero hero--suave">
  <div class="hero__texto">
    <p class="encabezado__ruta"><?= icono('escudo', 16) ?> Seguridad</p>
    <h1>Entra sin contraseña</h1>
    <p>Hola, <strong><?= e($usuario['nombre']) ?></strong>. Registra tu huella, tu rostro o tu llave de seguridad. Tu huella o tu rostro <strong>nunca se envían al sistema</strong>: el dispositivo los revisa y solo nos manda una firma digital.</p>
  </div>
  <img class="hero__img hero__img--chica" src="img/seguridad.svg" width="200" height="160" alt="">
</section>
<?php if ($ok): ?><div class="aviso aviso--ok" role="status"><?= e($ok) ?></div><?php endif; ?>
<?php if ($error): ?><div class="aviso aviso--error" role="alert"><?= e($error) ?></div><?php endif; ?>

<section class="tarjeta" aria-labelledby="t-cred">
  <div class="tarjeta__cab"><h2 id="t-cred">Mis formas de entrar</h2></div>
  <?php if ($creds): foreach ($creds as $c): ?>
    <div class="fila">
      <span class="fila__texto">
        <strong><?= e($c['nombre']) ?> <span class="chip <?= CHIP_LLAVE[$c['estado']][0] ?>"><?= CHIP_LLAVE[$c['estado']][1] ?></span></strong>
        <small><?= e(tipoCredencial($c['transportes'])) ?> · registrada el <?= e(date('d/m/Y', strtotime($c['creado']))) ?>
          · <?= $c['ultimo_uso'] ? 'último uso ' . e(date('d/m/Y H:i', strtotime($c['ultimo_uso']))) : 'aún sin usar' ?></small>
      </span>
      <span class="acciones">
        <button type="button" class="btn btn--texto btn--chico" data-pk-renombrar="<?= (int)$c['id'] ?>" data-nombre="<?= e($c['nombre']) ?>">Renombrar</button>
        <button type="button" class="btn btn--texto btn--peligro btn--chico" data-pk-eliminar="<?= (int)$c['id'] ?>" data-nombre="<?= e($c['nombre']) ?>">Eliminar</button>
      </span>
    </div>
  <?php endforeach; else: ?>
    <p class="vacio">Todavía no registras ninguna. Mientras tanto entras con tu contraseña.</p>
  <?php endif; ?>
</section>

<section class="tarjeta tarjeta--form">
  <h2>Agregar huella, rostro o llave</h2>
  <p class="ayuda" id="pk-plataforma"></p>
  <form id="pk-registrar" data-sin-borrador>
    <fieldset class="campo pk-opciones">
      <legend>¿Qué quieres usar?</legend>
      <label class="voz__check"><input type="radio" name="pk-tipo" value="dispositivo" checked> La huella, el rostro o el PIN de <strong>este</strong> dispositivo</label>
      <label class="voz__check"><input type="radio" name="pk-tipo" value="passkey"> Mi celular u otra passkey (te mostrará un código QR si hace falta)</label>
      <label class="voz__check"><input type="radio" name="pk-tipo" value="llave"> Una llave física USB o NFC (por ejemplo YubiKey)</label>
    </fieldset>
    <div class="campo">
      <label for="pk-nombre">Ponle un nombre para reconocerla</label>
      <input id="pk-nombre" type="text" maxlength="80" placeholder="Ej. Mi celular, Laptop del despacho, YubiKey azul">
    </div>
    <button class="btn btn--primario" type="submit">Registrar</button>
    <p class="voz__estado" id="pk-reg-estado" role="status" aria-live="polite"></p>
  </form>
  <p class="ayuda"><?= esAdmin($usuario) ? 'Tus llaves de administrador quedan activas al registrarlas.' : 'Tu llave quedará <b>Pendiente</b> hasta que el administrador la active.' ?> Puedes registrar varias. Si pierdes un dispositivo, elimínalo aquí. La contraseña sigue funcionando como respaldo. No todos los celulares o navegadores permiten esto desde una página web; si el tuyo no, verás un aviso.</p>
</section>

<details class="plegable"<?= ($error && ($_POST['accion'] ?? '') === 'cambiar_contrasena') ? ' open' : '' ?>>
  <summary>Cambiar mi contraseña</summary>
  <form method="post" action="seguridad.php" class="plegable__cuerpo" data-sin-borrador>
    <?= csrfCampo() ?>
    <input type="hidden" name="accion" value="cambiar_contrasena">
    <div class="campo"><label for="actual">Contraseña actual</label><input id="actual" name="actual" type="password" required autocomplete="current-password"></div>
    <div class="grid-2">
      <div class="campo"><label for="nueva">Nueva (mínimo 10 caracteres)</label><input id="nueva" name="nueva" type="password" required minlength="10" autocomplete="new-password"></div>
      <div class="campo"><label for="nueva2">Repite la nueva</label><input id="nueva2" name="nueva2" type="password" required minlength="10" autocomplete="new-password"></div>
    </div>
    <button class="btn btn--primario" type="submit">Cambiar contraseña</button>
  </form>
</details>

<?php if (esAdmin($usuario)): ?>
<section class="tarjeta" id="llaves-usuarios" aria-labelledby="t-llaves">
  <div class="tarjeta__cab"><h2 id="t-llaves"><?= icono('escudo', 18) ?> Llaves de los usuarios</h2></div>
  <p class="ayuda" style="padding:0 1.2rem">Las llaves nuevas de los abogados quedan <b>Pendientes</b> hasta que las actives. Solo las <b>Activas</b> sirven para entrar y autorizar acciones críticas.</p>
  <div class="tabla-resp">
  <table class="tabla">
    <thead><tr><th>Usuario</th><th>Llave / dispositivo</th><th>Identificador</th><th>Estado</th><th>Registrada</th><th>Último uso</th><th>Acción</th></tr></thead>
    <tbody>
    <?php foreach ($llavesTodas as $k): ?>
      <tr>
        <td data-t="Usuario"><b><?= e($k['dueno']) ?></b><br><small><?= e($k['correo']) ?></small></td>
        <td data-t="Llave"><?= e($k['nombre']) ?><br><small><?= e(tipoCredencial($k['transportes'])) ?></small></td>
        <td data-t="Identificador"><code class="id-cred"><?= e(substr($k['credential_id'], 0, 14)) ?>…</code></td>
        <td data-t="Estado"><span class="chip <?= CHIP_LLAVE[$k['estado']][0] ?>"><?= CHIP_LLAVE[$k['estado']][1] ?></span></td>
        <td data-t="Registrada"><?= date('d/m/Y H:i', strtotime($k['creado'])) ?></td>
        <td data-t="Último uso"><?= $k['ultimo_uso'] ? date('d/m/Y H:i', strtotime($k['ultimo_uso'])) : '—' ?></td>
        <td data-t="Acción">
          <?php if ($k['estado'] !== 'activa'): ?><button type="button" class="btn btn--primario btn--chico" data-llave-estado="activa" data-id="<?= (int)$k['id'] ?>">✔ Activar</button><?php endif; ?>
          <?php if ($k['estado'] !== 'revocada'): ?><button type="button" class="btn btn--texto btn--peligro btn--chico" data-llave-estado="revocada" data-id="<?= (int)$k['id'] ?>" data-nombre="<?= e($k['nombre']) ?>">✕ Revocar</button><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$llavesTodas): ?><tr><td colspan="7">No hay llaves registradas.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</section>
<?php endif; ?>

<section class="tarjeta" aria-labelledby="t-bit">
  <div class="tarjeta__cab"><h2 id="t-bit"><?= icono('reloj', 18) ?> Bitácora de auditoría<?= esAdmin($usuario) ? '' : ' (mis operaciones)' ?></h2></div>
  <?php if ($bitacora): ?>
  <div class="tabla-resp">
  <table class="tabla tabla--chica">
    <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Llave usada</th><th>IP</th><th>Resultado</th></tr></thead>
    <tbody>
    <?php foreach ($bitacora as $b): ?>
      <tr>
        <td data-t="Fecha"><?= date('d/m/Y H:i', strtotime($b['creado'])) ?></td>
        <td data-t="Usuario"><?= e($b['quien'] ?? '—') ?></td>
        <td data-t="Acción"><b><?= e(ACCIONES_CRITICAS[$b['accion']]['titulo'] ?? ['activar_llave' => 'Activar llave', 'revocar_llave' => 'Revocar llave'][$b['accion']] ?? $b['accion']) ?></b><br><small><?= e((string)$b['detalle']) ?></small></td>
        <td data-t="Llave"><?= e($b['credencial_nombre'] ?? '—') ?></td>
        <td data-t="IP"><?= e((string)$b['ip']) ?></td>
        <td data-t="Resultado"><span class="chip chip--<?= ['exitoso' => 'ok', 'fallido' => 'error', 'cancelado' => 'aviso', 'denegado' => 'error'][$b['resultado']] ?>"><?= ucfirst($b['resultado']) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?><p class="vacio">Sin operaciones registradas.</p><?php endif; ?>
</section>

<section class="tarjeta" aria-labelledby="t-acc">
  <div class="tarjeta__cab"><h2 id="t-acc">Mis últimos accesos</h2></div>
  <?php foreach ($accesos as $a): ?>
    <div class="fila"><span class="fila__texto">
      <strong><?= $a['exito'] ? 'Entrada correcta' : 'Intento fallido' ?></strong>
      <small><?= $a['metodo'] === 'webauthn' ? 'Huella, rostro o llave' : 'Contraseña' ?> · <?= e(date('d/m/Y H:i', strtotime($a['fecha']))) ?> · IP <?= e($a['ip']) ?></small>
    </span></div>
  <?php endforeach; if (!$accesos): ?><p class="vacio">Sin registros.</p><?php endif; ?>
</section>

<?php if (esAdmin($usuario)): ?>
<section class="tarjeta" aria-labelledby="t-usr">
  <div class="tarjeta__cab"><h2 id="t-usr">Usuarios del despacho</h2></div>
  <?php foreach ($usuarios as $x): ?>
    <div class="fila">
      <span class="fila__texto">
        <strong><?= e($x['nombre']) ?><?= $x['activo'] ? '' : ' (desactivado)' ?></strong>
        <small><?= e($x['correo']) ?> · <?= $x['rol'] === 'admin' ? 'Administrador' : 'Abogado' ?> · <?= plural((int)$x['n_cred'], 'credencial', 'credenciales') ?></small>
      </span>
      <?php if ((int)$x['id'] !== $yo): ?>
      <form method="post" action="seguridad.php" data-confirmar="¿Cambiar el acceso de <?= e($x['nombre']) ?>?">
        <?= csrfCampo() ?>
        <input type="hidden" name="accion" value="activar_usuario"><input type="hidden" name="id_usuario" value="<?= (int)$x['id'] ?>">
        <button class="btn btn--texto btn--chico<?= $x['activo'] ? ' btn--peligro' : '' ?>" type="submit"><?= $x['activo'] ? 'Desactivar' : 'Activar' ?></button>
      </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <details class="plegable" style="margin:1rem 1.2rem 1.2rem">
    <summary>Nuevo usuario</summary>
    <form method="post" action="seguridad.php" class="plegable__cuerpo" data-sin-borrador>
      <?= csrfCampo() ?>
      <input type="hidden" name="accion" value="crear_usuario">
      <div class="grid-2">
        <div class="campo"><label for="u-nombre">Nombre</label><input id="u-nombre" name="nombre" type="text" required maxlength="150"></div>
        <div class="campo"><label for="u-correo">Correo</label><input id="u-correo" name="correo" type="email" required maxlength="150"></div>
        <div class="campo"><label for="u-pass">Contraseña temporal</label><input id="u-pass" name="contrasena" type="password" required minlength="10" autocomplete="new-password"></div>
        <div class="campo"><label for="u-rol">Rol</label><select id="u-rol" name="rol"><option value="abogado">Abogado</option><option value="admin">Administrador</option></select></div>
      </div>
      <button class="btn btn--primario" type="submit">Crear usuario</button>
    </form>
  </details>
</section>
<?php endif; ?>

<?php require __DIR__ . '/inc/pie.php'; ?>
