<?php
/* Seguimiento de pagarés: estado de cada pagaré y ACCIONES CRÍTICAS autorizadas con la llave
   físico-digital (WebAuthn/FIDO2): liquidar, reabrir, cancelar, condonar intereses y dación en pago. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';   // exige sesión
require_once __DIR__ . '/inc/llaves.php';
asegurarEsquemaLlaves($pdo);

$idCliente = (int)($_GET['id_cliente'] ?? 0);
$st = $pdo->prepare('SELECT c.*, e.codigo_expediente FROM clientes_deudores c JOIN expedientes e ON e.id = c.id_expediente WHERE c.id = ?');
$st->execute([$idCliente]);
$cliente = $st->fetch();
if (!$cliente) redirigir('index.php?ok=no_existe');

$st = $pdo->prepare('SELECT * FROM pagares WHERE id_cliente = ? ORDER BY numero_pagare');
$st->execute([$idCliente]);
$pagares = $st->fetchAll();

$st = $pdo->prepare("SELECT COUNT(*) FROM credenciales_webauthn WHERE id_usuario = ? AND estado = 'activa'");
$st->execute([(int)$usuario['id']]);
$tengoLlave = (int)$st->fetchColumn() > 0;

$st = $pdo->prepare('SELECT b.*, u.nombre AS quien FROM bitacora_auditoria b LEFT JOIN usuarios u ON u.id = b.id_usuario
                      WHERE b.id_cliente = ? ORDER BY b.id DESC LIMIT 15');
$st->execute([$idCliente]);
$bitacora = $st->fetchAll();

$hoy = date('Y-m-d');
$cobrado = $pendiente = 0;
foreach ($pagares as $p) {
    if ($p['estatus'] === 'vigente') $pendiente += $p['bueno_por']; else $cobrado += $p['bueno_por'];
}

function chipEstatus(array $p, string $hoy): string
{
    if ($p['estatus'] === 'vigente' && $p['fecha_vencimiento'] < $hoy) return '<span class="chip chip--error">Vencido</span>';
    $clase = ['vigente' => 'chip--pendiente', 'pagado' => 'chip--ok', 'cancelado' => 'chip--error', 'dacion' => 'chip--ok'][$p['estatus']];
    return '<span class="chip ' . $clase . '">' . e(ESTATUS_PAGARE[$p['estatus']]) . '</span>';
}

$titulo = 'Seguimiento de ' . $cliente['nombre_completo'];
$seccion = 'exp';
$extraJs = ['js/llave-accion.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<a class="volver" href="expediente.php?id=<?= (int)$cliente['id_expediente'] ?>"><?= icono('atras', 16) ?> Expediente <?= e($cliente['codigo_expediente']) ?></a>
<section class="cab-exp">
  <span class="avatar avatar--xl"><?= e(iniciales($cliente['nombre_completo'])) ?></span>
  <div class="cab-exp__txt">
    <p class="encabezado__ruta">Seguimiento de pagarés</p>
    <h1><?= e($cliente['nombre_completo']) ?></h1>
    <p class="cab-exp__sub"><?= icono('escudo', 15) ?> Las acciones críticas se autorizan con tu llave físico-digital y quedan en la bitácora.</p>
  </div>
  <dl class="cab-exp__datos">
    <div><dt>Cobrado / cerrado</dt><dd><?= dinero($cobrado) ?></dd></div>
    <div><dt>Pendiente</dt><dd><?= dinero($pendiente) ?></dd></div>
  </dl>
</section>

<?php if (!$tengoLlave): ?>
  <div class="aviso aviso--error" role="note">
    <strong>No tienes una llave activa.</strong> Para liquidar, cancelar, reabrir, condonar o registrar una dación necesitas una llave aprobada por el administrador.
    <a href="seguridad.php">Registrar mi llave</a>
  </div>
<?php endif; ?>

<?php if ($pagares): ?>
<section class="tarjeta">
  <div class="tarjeta__cab"><h2><?= icono('documento', 18) ?> Pagarés</h2></div>
  <div class="tabla-resp">
  <table class="tabla">
    <thead><tr><th>N.º</th><th>Monto</th><th>Vence</th><th>Estado</th><th>Acciones críticas (requieren llave)</th></tr></thead>
    <tbody>
    <?php foreach ($pagares as $p):
        $desc = 'Pagaré ' . $p['numero_pagare'] . '/' . $p['total_pagares'] . ' · ' . dinero($p['bueno_por']) . ' · vence ' . date('d/m/Y', strtotime($p['fecha_vencimiento'])); ?>
      <tr>
        <td data-t="N.º"><b><?= (int)$p['numero_pagare'] ?>/<?= (int)$p['total_pagares'] ?></b></td>
        <td data-t="Monto"><?= dinero($p['bueno_por']) ?></td>
        <td data-t="Vence"><?= date('d/m/Y', strtotime($p['fecha_vencimiento'])) ?></td>
        <td data-t="Estado"><?= chipEstatus($p, $hoy) ?>
          <?php if ((int)$p['interes_condonado']): ?><span class="chip">Intereses condonados</span><?php endif; ?>
          <?php if ($p['nota_estatus']): ?><small class="nota-est"><?= e($p['nota_estatus']) ?></small><?php endif; ?></td>
        <td data-t="Acciones"><div class="acciones-llave">
          <?php foreach (ACCIONES_CRITICAS as $clave => $def):
              if (validarAccion($clave, $p + ['vencido' => false]) !== null) continue; ?>
            <button type="button" class="btn-llave<?= $clave === 'liquidar' ? ' btn-llave--principal' : '' ?><?= in_array($clave, ['cancelar'], true) ? ' btn-llave--peligro' : '' ?>"
                    data-accion-critica="<?= $clave ?>" data-pagare="<?= (int)$p['id'] ?>" data-titulo="<?= e($def['titulo']) ?>"
                    data-desc="<?= e($desc) ?>" data-pide="<?= e((string)$def['pide']) ?>">
              <?= icono('escudo', 15) ?> <?= e($def['titulo']) ?>
            </button>
          <?php endforeach; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>
<?php else: ?>
  <div class="vacio-ilustrado"><img src="img/vacio-carpeta.svg" width="200" height="150" alt=""><p><strong>Este deudor aún no tiene pagarés.</strong></p></div>
<?php endif; ?>

<section class="tarjeta">
  <div class="tarjeta__cab"><h2><?= icono('reloj', 18) ?> Bitácora de auditoría de este deudor</h2></div>
  <?php if ($bitacora): ?>
  <div class="tabla-resp">
  <table class="tabla tabla--chica">
    <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Llave</th><th>IP</th><th>Resultado</th></tr></thead>
    <tbody>
    <?php foreach ($bitacora as $b): ?>
      <tr>
        <td data-t="Fecha"><?= date('d/m/Y H:i', strtotime($b['creado'])) ?></td>
        <td data-t="Usuario"><?= e($b['quien'] ?? '—') ?></td>
        <td data-t="Acción"><b><?= e(ACCIONES_CRITICAS[$b['accion']]['titulo'] ?? $b['accion']) ?></b><?= $b['numero_pagare'] ? ' · pagaré ' . (int)$b['numero_pagare'] : '' ?><br><small><?= e((string)$b['detalle']) ?></small></td>
        <td data-t="Llave"><?= e($b['credencial_nombre'] ?? '—') ?></td>
        <td data-t="IP"><?= e((string)$b['ip']) ?></td>
        <td data-t="Resultado"><span class="chip chip--<?= ['exitoso' => 'ok', 'fallido' => 'error', 'cancelado' => 'aviso', 'denegado' => 'error'][$b['resultado']] ?>"><?= ucfirst($b['resultado']) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
    <p class="vacio">Aún no hay operaciones críticas registradas para este deudor.</p>
  <?php endif; ?>
</section>

<?php require __DIR__ . '/inc/pie.php'; ?>
