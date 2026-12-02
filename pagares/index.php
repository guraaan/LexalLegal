<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';

$error = '';
$codigoEscrito = '';

/* ---- Crear expediente ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'crear_expediente') {
    $codigoEscrito = trim($_POST['codigo_expediente'] ?? '');
    if ($codigoEscrito === '') {
        $error = 'Escribe un código para el expediente.';
    } elseif (mb_strlen($codigoEscrito) > 60) {
        $error = 'El código no puede pasar de 60 caracteres.';
    } else {
        try {
            $pdo->prepare('INSERT INTO expedientes (codigo_expediente) VALUES (?)')->execute([$codigoEscrito]);
            redirigir('index.php?ok=exp_creado');
        } catch (PDOException $ex) {
            $error = (($ex->errorInfo[1] ?? 0) == 1062)
                ? 'Ya existe un expediente con el código «' . $codigoEscrito . '».'
                : 'No se pudo guardar el expediente: ' . $ex->getMessage();
        }
    }
}

/* ---- Resumen general ---- */
$resumen = $pdo->query(
    "SELECT (SELECT COUNT(*) FROM expedientes) AS expedientes,
            (SELECT COUNT(*) FROM clientes_deudores) AS deudores,
            (SELECT COUNT(*) FROM pagares) AS pagares,
            (SELECT COALESCE(SUM(monto_total_deuda), 0) FROM clientes_deudores) AS total"
)->fetch();

/* ---- Búsqueda de deudores (en todos los expedientes) ---- */
$q = trim($_GET['q'] ?? '');
$resultados = [];
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $st = $pdo->prepare(
        "SELECT c.id, c.nombre_completo, c.poblacion, c.monto_total_deuda,
                e.id AS id_expediente, e.codigo_expediente
           FROM clientes_deudores c
           JOIN expedientes e ON e.id = c.id_expediente
          WHERE c.nombre_completo LIKE ? OR c.poblacion LIKE ? OR c.domicilio LIKE ? OR e.codigo_expediente LIKE ?
          ORDER BY c.nombre_completo
          LIMIT 50"
    );
    $st->execute([$like, $like, $like, $like]);
    $resultados = $st->fetchAll();
}

/* ---- Lista de expedientes ---- */
$expedientes = $pdo->query(
    "SELECT e.id, e.codigo_expediente, e.fecha_creacion,
            COUNT(c.id) AS n_deudores,
            COALESCE(SUM(c.monto_total_deuda), 0) AS total
       FROM expedientes e
       LEFT JOIN clientes_deudores c ON c.id_expediente = e.id
      GROUP BY e.id, e.codigo_expediente, e.fecha_creacion
      ORDER BY e.fecha_creacion DESC, e.id DESC"
)->fetchAll();

/* ---- Próximos vencimientos y vencidos (solo para mostrar) ---- */
$vence = $pdo->query(
    "SELECT SUM(fecha_vencimiento BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY) AS semana,
            SUM(fecha_vencimiento < CURDATE()) AS vencidos
       FROM pagares"
)->fetch();
$proximos = $pdo->query(
    "SELECT p.numero_pagare, p.total_pagares, p.bueno_por, p.fecha_vencimiento,
            c.id AS id_cliente, c.nombre_completo, c.telefono, e.id AS id_expediente
       FROM pagares p
       JOIN clientes_deudores c ON c.id = p.id_cliente
       JOIN expedientes e ON e.id = c.id_expediente
      WHERE p.fecha_vencimiento >= CURDATE() - INTERVAL 15 DAY
      ORDER BY p.fecha_vencimiento ASC
      LIMIT 6"
)->fetchAll();

$titulo = 'Expedientes';
$seccion = 'exp';
$extraJs = ['js/voz-parser.js', 'js/voz-formularios.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<section class="hero">
  <div class="hero__texto">
    <p class="encabezado__ruta"><?= icono('carpeta', 16) ?> Cartera de pagarés</p>
    <h1>Hola, <?= e(primerNombre($usuario['nombre'])) ?></h1>
    <?php if ((int)$resumen['expedientes'] > 0): ?>
      <p>Tienes <?= plural((int)$resumen['expedientes'], 'expediente', 'expedientes') ?> con
        <?= plural((int)$resumen['deudores'], 'deudor', 'deudores') ?> y <?= plural((int)$resumen['pagares'], 'pagaré', 'pagarés') ?>.</p>
    <?php else: ?>
      <p>Aquí se organiza tu cartera: cada expediente agrupa a sus deudores, y cada deudor sus pagarés. Empieza creando tu primer expediente.</p>
    <?php endif; ?>
    <div class="acciones">
      <a class="btn btn--primario" href="#nuevo-expediente" data-abrir="nuevo-expediente"><?= icono('mas', 18) ?> Nuevo expediente</a>
      <a class="btn btn--claro" href="mensajes.php"><?= icono('chat', 18) ?> Mensajes</a>
    </div>
  </div>
  <img class="hero__img" src="img/hero-despacho.svg" width="420" height="260" alt="">
</section>

<section class="kpis" aria-label="Resumen">
  <div class="kpi"><span class="kpi__ico"><?= icono('carpeta', 22) ?></span><span><small>Expedientes</small><strong><?= (int)$resumen['expedientes'] ?></strong></span></div>
  <div class="kpi"><span class="kpi__ico kpi__ico--azul"><?= icono('usuarios', 22) ?></span><span><small>Deudores</small><strong><?= (int)$resumen['deudores'] ?></strong></span></div>
  <div class="kpi"><span class="kpi__ico kpi__ico--laton"><?= icono('dinero', 22) ?></span><span><small>Cartera total</small><strong><?= dinero($resumen['total']) ?></strong></span></div>
  <div class="kpi"><span class="kpi__ico kpi__ico--rojo"><?= icono('reloj', 22) ?></span><span><small>Vencen en 7 días</small><strong><?= (int)$vence['semana'] ?></strong>
    <?php if ((int)$vence['vencidos']): ?><em class="kpi__extra"><?= plural((int)$vence['vencidos'], 'vencido', 'vencidos') ?></em><?php endif; ?></span></div>
</section>

<form class="buscador buscador--grande" method="get" action="index.php" role="search">
  <?= icono('buscar', 20) ?>
  <label class="visible-lector" for="q">Buscar deudor, población o expediente</label>
  <input id="q" name="q" type="search" data-voz="texto" value="<?= e($q) ?>" placeholder="Buscar deudor, población o expediente…">
  <button class="btn btn--primario" type="submit">Buscar</button>
</form>

<?php if ($q !== ''): ?>
  <section class="tarjeta" aria-labelledby="t-res">
    <div class="tarjeta__cab">
      <h2 id="t-res">Resultados para «<?= e($q) ?>»</h2>
      <a href="index.php">Quitar búsqueda</a>
    </div>
    <?php if ($resultados): foreach ($resultados as $r): ?>
      <a class="fila fila--enlace" href="expediente.php?id=<?= (int)$r['id_expediente'] ?>">
        <span class="avatar"><?= e(iniciales($r['nombre_completo'])) ?></span>
        <span class="fila__texto">
          <strong><?= e($r['nombre_completo']) ?></strong>
          <small><?= e($r['poblacion']) ?> · expediente <?= e($r['codigo_expediente']) ?></small>
        </span>
        <span class="fila__monto"><?= $r['monto_total_deuda'] > 0 ? dinero($r['monto_total_deuda']) : 'Sin pagarés' ?></span>
      </a>
    <?php endforeach; else: ?>
      <p class="vacio">No encontramos deudores con ese dato. Prueba con otra parte del nombre.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<div class="columnas">
  <div class="columnas__principal">
    <details class="plegable plegable--destacado" id="nuevo-expediente"<?= (!$expedientes || $error) ? ' open' : '' ?>>
      <summary><span class="plegable__ico"><?= icono('mas', 20) ?></span> Nuevo expediente</summary>
      <form method="post" action="index.php" class="plegable__cuerpo">
        <input type="hidden" name="accion" value="crear_expediente">
        <div class="campo">
          <label for="codigo">Código del expediente</label>
          <input id="codigo" name="codigo_expediente" type="text" data-voz="codigo" maxlength="60" required
                 value="<?= e($codigoEscrito) ?>" placeholder="Ej. EXP-2026-014">
        </div>
        <?php $modoVoz = 'expediente'; require __DIR__ . '/inc/voz_panel_form.php'; ?>
        <button class="btn btn--primario" type="submit">Crear expediente</button>
      </form>
    </details>

    <div class="seccion-cab">
      <h2>Expedientes</h2>
      <span class="seccion-cab__n"><?= count($expedientes) ?></span>
    </div>
    <?php if ($expedientes): ?>
      <div class="rejilla">
      <?php foreach ($expedientes as $x): ?>
        <a class="exp-card" href="expediente.php?id=<?= (int)$x['id'] ?>">
          <span class="exp-card__ico"><?= icono('carpeta', 24) ?></span>
          <span class="exp-card__codigo"><?= e($x['codigo_expediente']) ?></span>
          <span class="exp-card__meta"><?= icono('usuarios', 15) ?> <?= plural((int)$x['n_deudores'], 'deudor', 'deudores') ?>
            · <?= icono('calendario', 15) ?> <?= e(date('d/m/Y', strtotime($x['fecha_creacion']))) ?></span>
          <span class="exp-card__pie">
            <strong><?= $x['total'] > 0 ? dinero($x['total']) : 'Sin pagarés' ?></strong>
            <span class="exp-card__ir"><?= icono('flecha', 18) ?></span>
          </span>
        </a>
      <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="vacio-ilustrado">
        <img src="img/vacio-carpeta.svg" width="200" height="150" alt="">
        <p><strong>Todavía no hay expedientes.</strong><br>Crea el primero con el botón «Nuevo expediente».</p>
      </div>
    <?php endif; ?>
  </div>

  <aside class="columnas__lado">
    <section class="tarjeta">
      <div class="tarjeta__cab"><h2><?= icono('calendario', 18) ?> Próximos vencimientos</h2></div>
      <?php if ($proximos): foreach ($proximos as $p):
          $dias = (int)floor((strtotime($p['fecha_vencimiento']) - strtotime(date('Y-m-d'))) / 86400);
          $clase = $dias < 0 ? 'rojo' : ($dias <= 7 ? 'laton' : 'verde');
          $txtDias = $dias < 0 ? 'Venció hace ' . plural(-$dias, 'día', 'días') : ($dias === 0 ? 'Vence hoy' : 'En ' . plural($dias, 'día', 'días')); ?>
        <div class="venc">
          <span class="venc__fecha venc__fecha--<?= $clase ?>"><b><?= date('d', strtotime($p['fecha_vencimiento'])) ?></b><?= mb_substr(MESES[(int)date('n', strtotime($p['fecha_vencimiento']))], 0, 3) ?></span>
          <a class="venc__txt" href="expediente.php?id=<?= (int)$p['id_expediente'] ?>">
            <strong><?= e($p['nombre_completo']) ?></strong>
            <small><?= dinero($p['bueno_por']) ?> · pagaré <?= (int)$p['numero_pagare'] ?>/<?= (int)$p['total_pagares'] ?> · <span class="txt-<?= $clase ?>"><?= $txtDias ?></span></small>
          </a>
          <?php if ($p['telefono']): ?>
            <button type="button" class="btn-wa" data-wa-abrir="<?= (int)$p['id_cliente'] ?>" title="Enviar recordatorio por WhatsApp" aria-label="Recordatorio por WhatsApp a <?= e($p['nombre_completo']) ?>"><?= iconoWhatsApp(18) ?></button>
          <?php endif; ?>
        </div>
      <?php endforeach; else: ?>
        <p class="vacio">No hay pagarés por vencer.</p>
      <?php endif; ?>
    </section>
  </aside>
</div>

<?php require __DIR__ . '/inc/pie.php'; ?>
