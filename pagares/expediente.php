<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';

$idExp = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT * FROM expedientes WHERE id = ?');
$st->execute([$idExp]);
$expediente = $st->fetch();
if (!$expediente) {
    redirigir('index.php?ok=no_existe');
}

$error = '';
$form = ['nombre_completo' => '', 'domicilio' => '', 'poblacion' => '', 'telefono' => ''];
$editandoId = (int)($_GET['editar'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'guardar_cliente') {
        $editandoId = (int)($_POST['id_cliente'] ?? 0);
        [$errores, $form] = validarDeudor($_POST);
        if ($errores) {
            $error = implode(' ', $errores);
        } else {
            try {
                if ($editandoId > 0) {
                    $pdo->prepare('UPDATE clientes_deudores
                                      SET nombre_completo = ?, domicilio = ?, poblacion = ?, telefono = ?
                                    WHERE id = ? AND id_expediente = ?')
                        ->execute([$form['nombre_completo'], $form['domicilio'], $form['poblacion'],
                                   $form['telefono'] ?: null, $editandoId, $idExp]);
                    redirigir("expediente.php?id=$idExp&ok=cli_actualizado");
                }
                $pdo->prepare('INSERT INTO clientes_deudores
                                   (id_expediente, nombre_completo, domicilio, poblacion, telefono, monto_total_deuda)
                               VALUES (?, ?, ?, ?, ?, 0.00)')
                    ->execute([$idExp, $form['nombre_completo'], $form['domicilio'], $form['poblacion'],
                               $form['telefono'] ?: null]);
                redirigir("expediente.php?id=$idExp&ok=cli_creado");
            } catch (PDOException $ex) {
                $error = 'No se pudo guardar al deudor: ' . $ex->getMessage();
            }
        }
    }

    if ($accion === 'eliminar_cliente') {
        $pdo->prepare('DELETE FROM clientes_deudores WHERE id = ? AND id_expediente = ?')
            ->execute([(int)($_POST['id_cliente'] ?? 0), $idExp]);
        redirigir("expediente.php?id=$idExp&ok=cli_eliminado");
    }

    if ($accion === 'eliminar_expediente') {
        $pdo->prepare('DELETE FROM expedientes WHERE id = ?')->execute([$idExp]);
        redirigir('index.php?ok=exp_eliminado');
    }
}

/* Si se pidió editar (GET), cargar los datos del deudor en el formulario */
if ($editandoId > 0 && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $st = $pdo->prepare('SELECT nombre_completo, domicilio, poblacion, telefono
                           FROM clientes_deudores WHERE id = ? AND id_expediente = ?');
    $st->execute([$editandoId, $idExp]);
    $datos = $st->fetch();
    if ($datos) {
        $form = array_map(fn($v) => (string)$v, $datos);
    } else {
        $editandoId = 0;
    }
}

$ajustes = ajustes($pdo);
if ($editandoId === 0 && $form['poblacion'] === '') {
    $form['poblacion'] = $ajustes['lugar_defecto'];
}

$st = $pdo->prepare('SELECT c.*, (SELECT COUNT(*) FROM pagares p WHERE p.id_cliente = c.id) AS n_pagares
                       FROM clientes_deudores c
                      WHERE c.id_expediente = ?
                      ORDER BY c.fecha_registro DESC, c.id DESC');
$st->execute([$idExp]);
$clientes = $st->fetchAll();

$titulo = 'Expediente ' . $expediente['codigo_expediente'];
$seccion = 'exp';
$extraJs = ['js/voz-parser.js', 'js/voz-formularios.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<?php $totalExp = array_sum(array_map(fn($c) => (float)$c['monto_total_deuda'], $clientes));
      $totalPag = array_sum(array_map(fn($c) => (int)$c['n_pagares'], $clientes)); ?>
<a class="volver" href="index.php"><?= icono('atras', 16) ?> Expedientes</a>
<section class="cab-exp">
  <span class="cab-exp__ico"><?= icono('carpeta', 30) ?></span>
  <div class="cab-exp__txt">
    <p class="encabezado__ruta">Expediente</p>
    <h1 class="codigo"><?= e($expediente['codigo_expediente']) ?></h1>
  </div>
  <dl class="cab-exp__datos">
    <div><dt>Deudores</dt><dd><?= count($clientes) ?></dd></div>
    <div><dt>Pagarés</dt><dd><?= $totalPag ?></dd></div>
    <div><dt>Total</dt><dd><?= dinero($totalExp) ?></dd></div>
  </dl>
</section>

<details class="plegable plegable--destacado"<?= ($editandoId || $error || !$clientes) ? ' open' : '' ?> id="form-deudor">
  <summary><span class="plegable__ico"><?= icono($editandoId ? 'lapiz' : 'mas', 20) ?></span> <?= $editandoId ? 'Editar deudor' : 'Agregar deudor' ?></summary>
  <form method="post" action="expediente.php?id=<?= $idExp ?>" class="plegable__cuerpo">
    <input type="hidden" name="accion" value="guardar_cliente">
    <input type="hidden" name="id_cliente" value="<?= $editandoId ?>">
    <?php $modoVoz = 'deudor'; require __DIR__ . '/inc/voz_panel_form.php'; ?>
    <div class="campo">
      <label for="nombre">Nombre completo</label>
      <input id="nombre" name="nombre_completo" type="text" data-voz="nombre" required maxlength="150" autocomplete="off"
             value="<?= e($form['nombre_completo']) ?>" placeholder="Ej. Juan Carlos López Vega">
    </div>
    <div class="campo">
      <label for="domicilio">Domicilio</label>
      <input id="domicilio" name="domicilio" type="text" data-voz="domicilio" required maxlength="255"
             value="<?= e($form['domicilio']) ?>" placeholder="Ej. Av. Reforma 1234, Col. Centro">
    </div>
    <div class="grid-2">
      <div class="campo">
        <label for="poblacion">Población</label>
        <input id="poblacion" name="poblacion" type="text" data-voz="poblacion" required maxlength="120"
               value="<?= e($form['poblacion']) ?>" placeholder="Ej. Puebla, Pue.">
      </div>
      <div class="campo">
        <label for="telefono">Teléfono (opcional)</label>
        <input id="telefono" name="telefono" type="tel" data-voz="telefono" maxlength="30" inputmode="tel"
               value="<?= e($form['telefono']) ?>" placeholder="Ej. 222 123 4567">
      </div>
    </div>
    <div class="acciones">
      <button class="btn btn--primario" type="submit"><?= $editandoId ? 'Guardar cambios' : 'Guardar deudor' ?></button>
      <?php if ($editandoId): ?><a class="btn btn--sec" href="expediente.php?id=<?= $idExp ?>">Cancelar</a><?php endif; ?>
    </div>
  </form>
</details>

<div class="seccion-cab">
  <h2 id="t-deudores">Deudores de este expediente</h2>
  <span class="seccion-cab__n"><?= count($clientes) ?></span>
</div>
<?php if ($clientes): ?>
<div class="rejilla rejilla--deudores" aria-labelledby="t-deudores">
  <?php foreach ($clientes as $c): ?>
    <article class="deudor-card">
      <header class="deudor-card__cab">
        <span class="avatar avatar--grande"><?= e(iniciales($c['nombre_completo'])) ?></span>
        <div>
          <h3><?= e($c['nombre_completo']) ?></h3>
          <?php if ($c['n_pagares'] > 0): ?>
            <span class="chip chip--ok"><?= plural((int)$c['n_pagares'], 'pagaré', 'pagarés') ?></span>
          <?php else: ?>
            <span class="chip chip--aviso">Sin pagarés</span>
          <?php endif; ?>
        </div>
      </header>
      <ul class="deudor-card__datos">
        <li><?= icono('ubicacion', 16) ?> <?= e($c['domicilio']) ?>, <?= e($c['poblacion']) ?></li>
        <li><?= icono('telefono', 16) ?> <?= $c['telefono'] ? e($c['telefono']) : '<span class="pendiente">Sin teléfono</span>' ?></li>
      </ul>
      <div class="deudor-card__monto">
        <small>Deuda total</small>
        <strong><?= dinero($c['monto_total_deuda']) ?></strong>
      </div>
      <div class="deudor-card__acciones">
        <a class="btn btn--primario btn--chico" href="deuda.php?id_cliente=<?= (int)$c['id'] ?>"><?= icono('documento', 16) ?>
          <?= $c['n_pagares'] > 0 ? 'Modificar pagarés' : 'Crear pagarés' ?></a>
        <?php if ($c['n_pagares'] > 0): ?>
          <a class="btn-ico btn-ico--llave" href="seguimiento.php?id_cliente=<?= (int)$c['id'] ?>" title="Seguimiento: liquidar, cancelar o condonar con llave" aria-label="Seguimiento de pagarés con llave"><?= icono('escudo', 18) ?></a>
          <a class="btn-ico" href="imprimir.php?id_cliente=<?= (int)$c['id'] ?>" title="Ver e imprimir" aria-label="Ver e imprimir pagarés"><?= icono('imprimir', 18) ?></a>
        <?php endif; ?>
        <?php if (!empty($c['telefono'])): ?>
          <a class="btn-ico btn-ico--wa" href="mensajes.php?id_cliente=<?= (int)$c['id'] ?>" data-wa-abrir="<?= (int)$c['id'] ?>" title="WhatsApp / recordatorio" aria-label="WhatsApp o recordatorio"><?= iconoWhatsApp(18) ?></a>
        <?php endif; ?>
        <a class="btn-ico" href="expediente.php?id=<?= $idExp ?>&amp;editar=<?= (int)$c['id'] ?>#form-deudor" title="Editar" aria-label="Editar deudor"><?= icono('lapiz', 18) ?></a>
        <form method="post" action="expediente.php?id=<?= $idExp ?>"
              data-confirmar="¿Eliminar a <?= e($c['nombre_completo']) ?> y sus pagarés? Esta acción no se puede deshacer.">
          <input type="hidden" name="accion" value="eliminar_cliente">
          <input type="hidden" name="id_cliente" value="<?= (int)$c['id'] ?>">
          <button class="btn-ico btn-ico--peligro" type="submit" title="Eliminar" aria-label="Eliminar deudor"><?= icono('basura', 18) ?></button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php else: ?>
  <div class="vacio-ilustrado">
    <img src="img/vacio-carpeta.svg" width="200" height="150" alt="">
    <p><strong>Este expediente aún no tiene deudores.</strong><br>Agrégalo con el botón «Agregar deudor».</p>
  </div>
<?php endif; ?>

<form method="post" action="expediente.php?id=<?= $idExp ?>" class="zona-baja"
      data-confirmar="¿Eliminar el expediente <?= e($expediente['codigo_expediente']) ?> con todos sus deudores y pagarés? Esta acción no se puede deshacer.">
  <input type="hidden" name="accion" value="eliminar_expediente">
  <button class="btn btn--texto btn--peligro btn--chico" type="submit">Eliminar este expediente</button>
</form>

<?php require __DIR__ . '/inc/pie.php'; ?>
