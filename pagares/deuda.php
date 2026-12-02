<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/llaves.php';
asegurarEsquemaLlaves($pdo);

$idCliente = (int)($_GET['id_cliente'] ?? 0);
$st = $pdo->prepare('SELECT c.*, e.codigo_expediente
                       FROM clientes_deudores c
                       JOIN expedientes e ON e.id = c.id_expediente
                      WHERE c.id = ?');
$st->execute([$idCliente]);
$cliente = $st->fetch();
if (!$cliente) {
    redirigir('index.php?ok=no_existe');
}

$ajustes = ajustes($pdo);

/* Pagarés ya liquidados, cancelados o en dación: no se regeneran (protege la bitácora y la innovación de la llave) */
$stB = $pdo->prepare("SELECT COUNT(*) FROM pagares WHERE id_cliente = ? AND estatus <> 'vigente'");
$stB->execute([$idCliente]);
$bloqueados = (int)$stB->fetchColumn();

$st = $pdo->prepare('SELECT * FROM pagares WHERE id_cliente = ? ORDER BY numero_pagare');
$st->execute([$idCliente]);
$existentes = $st->fetchAll();

$error = '';
$paso = 1;
$monto = 0.0;
$n = 0;
$lugar = $ajustes['lugar_defecto'] !== '' ? $ajustes['lugar_defecto'] : $cliente['poblacion'];
$fechaExp = date('Y-m-d');
$interesTxt = $ajustes['interes_moratorio'];   // se puede cambiar en el paso 2 (también por voz)
$filas = [];          // cada fila: ['monto' => float|'' , 'venc' => 'Y-m-d'|'']

/* Si ya tiene pagarés, se precargan para poder modificarlos */
if ($existentes && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $monto = (float)$cliente['monto_total_deuda'];
    $n = count($existentes);
    $primero = $existentes[0];
    $lugar = $primero['lugar_expedicion'];
    $mesNum = (int)array_search($primero['mes_expedicion'], MESES, true);
    if ($mesNum > 0) {
        $fechaExp = sprintf('%04d-%02d-%02d', $primero['ano_expedicion'], $mesNum, $primero['dia_expedicion']);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* ---- Paso 1: total y cantidad de pagarés ---- */
    if (isset($_POST['procesar_paso_1'])) {
        $monto = parseMonto($_POST['monto_total_deuda'] ?? '');
        $n = (int)($_POST['cantidad_pagares'] ?? 0);
        if ($monto <= 0 || $monto > 99999999.99) {
            $error = 'Escribe un monto total mayor a cero.';
        } elseif ($n < 1 || $n > 60) {
            $error = 'La cantidad de pagarés debe estar entre 1 y 60.';
        } else {
            $paso = 2;
            // Si coincide con lo ya guardado, se reutilizan sus montos y fechas
            if (count($existentes) === $n && abs((float)$cliente['monto_total_deuda'] - $monto) < 0.005) {
                $primero = $existentes[0];
                $lugar = $primero['lugar_expedicion'];
                $mesNum = (int)array_search($primero['mes_expedicion'], MESES, true);
                if ($mesNum > 0) {
                    $fechaExp = sprintf('%04d-%02d-%02d', $primero['ano_expedicion'], $mesNum, $primero['dia_expedicion']);
                }
                foreach ($existentes as $p) {
                    $filas[] = ['monto' => (float)$p['bueno_por'], 'venc' => $p['fecha_vencimiento']];
                }
            }
        }
    }

    /* ---- Paso 2: validar y guardar ---- */
    if (isset($_POST['guardar_pagares'])) {
        $monto = parseMonto($_POST['monto_total_fijo'] ?? '');
        $n = (int)($_POST['num_pagares_fijo'] ?? 0);
        $lugar = trim($_POST['lugar_expedicion'] ?? '');
        $fechaExp = trim($_POST['fecha_expedicion'] ?? '');
        $montos = array_values((array)($_POST['monto_pagare'] ?? []));
        $vencs = array_values((array)($_POST['vencimiento_pagare'] ?? []));
        $interesTxt = trim($_POST['interes_moratorio'] ?? $ajustes['interes_moratorio']);
        $interesTxt = preg_replace('/^(\d+),(\d{1,2})$/', '$1.$2', str_replace('%', '', $interesTxt)); // "3,5" → "3.5"
        $interesNum = parseMonto(str_replace('%', '', $interesTxt));
        $interesOk = $interesTxt !== '' && is_numeric(str_replace([',', '%', ' '], '', $interesTxt))
                     && $interesNum >= 0 && $interesNum <= 100;

        for ($i = 0; $i < $n; $i++) {
            $filas[] = ['monto' => $montos[$i] ?? '', 'venc' => $vencs[$i] ?? ''];
        }
        $paso = 2;

        $centavosTotal = (int)round($monto * 100);
        $centavosSuma = 0;
        $cronologiaOk = true;
        $datosOk = $monto > 0 && $n >= 1 && $n <= 60 && count($montos) === $n && count($vencs) === $n
                   && $lugar !== '' && mb_strlen($lugar) <= 120 && fechaValida($fechaExp);

        if ($datosOk) {
            foreach ($filas as $i => $f) {
                $m = parseMonto($f['monto']);
                $filas[$i]['monto'] = $m;
                $centavosSuma += (int)round($m * 100);
                if ($m <= 0 || !fechaValida($f['venc'])) {
                    $datosOk = false;
                } elseif ($f['venc'] < $fechaExp) {
                    $cronologiaOk = false;
                }
            }
        }

        if (!$datosOk) {
            $error = 'Revisa el lugar, la fecha de suscripción y que cada pagaré tenga monto y vencimiento válidos.';
        } elseif (!$interesOk) {
            $error = 'El interés moratorio debe ser un número entre 0 y 100.';
        } elseif ($centavosSuma !== $centavosTotal) {
            $error = 'La suma de los pagarés (' . dinero($centavosSuma / 100) . ') no coincide con la deuda total ('
                   . dinero($monto) . '). Ajusta los montos.';
        } elseif (!$cronologiaOk) {
            $error = 'Ningún pagaré puede vencer antes de su fecha de suscripción (' . date('d/m/Y', strtotime($fechaExp)) . ').';
        } elseif ($bloqueados) {
            $error = 'Este deudor tiene ' . plural($bloqueados, 'pagaré liquidado, cancelado o en dación', 'pagarés liquidados, cancelados o en dación')
                   . '. Para no borrar ese historial, primero reábrelos con tu llave en «Seguimiento».';
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE clientes_deudores SET monto_total_deuda = ? WHERE id = ?')
                    ->execute([$monto, $idCliente]);
                $pdo->prepare('DELETE FROM pagares WHERE id_cliente = ?')->execute([$idCliente]);

                $t = strtotime($fechaExp);
                $dia = (int)date('j', $t);
                $mes = MESES[(int)date('n', $t)];
                $ano = (int)date('Y', $t);

                $ins = $pdo->prepare('INSERT INTO pagares
                    (id_cliente, numero_pagare, total_pagares, bueno_por, lugar_expedicion,
                     dia_expedicion, mes_expedicion, ano_expedicion, fecha_vencimiento)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                foreach ($filas as $i => $f) {
                    $ins->execute([$idCliente, $i + 1, $n, $f['monto'], $lugar, $dia, $mes, $ano, $f['venc']]);
                }
                // El interés moratorio es un ajuste general: si se cambió aquí, se guarda para todos los pagarés
                if (abs($interesNum - (float)$ajustes['interes_moratorio']) > 0.0001) {
                    guardarAjuste($pdo, 'interes_moratorio',
                        rtrim(rtrim(number_format($interesNum, 2, '.', ''), '0'), '.') ?: '0');
                }
                $pdo->commit();
                redirigir('imprimir.php?id_cliente=' . $idCliente . '&ok=pagares_guardados');
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'No se pudieron guardar los pagarés: ' . $ex->getMessage();
            }
        }
    }
}

/* Valores por defecto del paso 2: reparto en partes iguales y vencimientos mensuales */
if ($paso === 2 && !$filas) {
    $totalCent = (int)round($monto * 100);
    $base = intdiv($totalCent, $n);
    for ($i = 0; $i < $n; $i++) {
        $cent = ($i === $n - 1) ? $totalCent - $base * ($n - 1) : $base;
        $filas[] = ['monto' => $cent / 100, 'venc' => sumarMeses($fechaExp, $i + 1)];
    }
}

$titulo = 'Pagarés de ' . $cliente['nombre_completo'];
$seccion = 'exp';
$extraJs = ['js/voz-parser.js', 'js/deuda.js', 'js/voz.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<a class="volver" href="expediente.php?id=<?= (int)$cliente['id_expediente'] ?>"><?= icono('atras', 16) ?> Expediente <?= e($cliente['codigo_expediente']) ?></a>
<section class="cab-exp">
  <span class="avatar avatar--xl"><?= e(iniciales($cliente['nombre_completo'])) ?></span>
  <div class="cab-exp__txt">
    <p class="encabezado__ruta">Pagarés del deudor</p>
    <h1><?= e($cliente['nombre_completo']) ?></h1>
    <p class="cab-exp__sub"><?= icono('ubicacion', 15) ?> <?= e($cliente['domicilio']) ?>, <?= e($cliente['poblacion']) ?></p>
  </div>
</section>

<ol class="pasos" aria-label="Pasos">
  <li class="<?= $paso === 1 ? 'actual' : 'hecho' ?>"><span>1</span> Monto y número</li>
  <li class="<?= $paso === 2 ? 'actual' : '' ?>"><span>2</span> Detalle de cada pagaré</li>
  <li><span>3</span> Imprimir</li>
</ol>

<?php require __DIR__ . '/inc/voz_panel.php'; ?>

<?php if ($paso === 1): ?>
  <section class="tarjeta tarjeta--form">
    <h2>¿Cuánto debe y en cuántos pagarés?</h2>
    <form method="post" action="deuda.php?id_cliente=<?= $idCliente ?>">
      <div class="grid-2">
        <div class="campo">
          <label for="monto_total">Deuda total (pesos)</label>
          <input id="monto_total" type="text" inputmode="decimal" name="monto_total_deuda" required
                 placeholder="Ej. 10000.00" value="<?= $monto > 0 ? e(number_format($monto, 2, '.', '')) : '' ?>">
        </div>
        <div class="campo">
          <label for="cantidad">Número de pagarés</label>
          <input id="cantidad" type="number" inputmode="numeric" name="cantidad_pagares" required min="1" max="60"
                 placeholder="Ej. 3" value="<?= $n > 0 ? $n : '' ?>">
        </div>
      </div>
      <p class="ayuda">En el siguiente paso el total se reparte en partes iguales con vencimientos mensuales; podrás ajustar cada monto y fecha.</p>
      <button class="btn btn--primario" type="submit" name="procesar_paso_1" value="1">Continuar</button>
    </form>
  </section>

<?php else: ?>
  <section class="tarjeta tarjeta--form">
    <h2>Datos de cada pagaré</h2>
    <p class="resumen">
      Total a cubrir: <strong><?= dinero($monto) ?></strong> en <?= plural($n, 'pagaré', 'pagarés') ?>.
      <a href="deuda.php?id_cliente=<?= $idCliente ?>">Cambiar total</a>
    </p>

    <form method="post" action="deuda.php?id_cliente=<?= $idCliente ?>" id="form-pagares"
          data-total="<?= e(number_format($monto, 2, '.', '')) ?>">
      <input type="hidden" name="monto_total_fijo" value="<?= e(number_format($monto, 2, '.', '')) ?>">
      <input type="hidden" name="num_pagares_fijo" value="<?= $n ?>">

      <div class="grid-2">
        <div class="campo">
          <label for="lugar">Lugar de expedición</label>
          <input id="lugar" type="text" name="lugar_expedicion" required maxlength="120"
                 value="<?= e($lugar) ?>" placeholder="Ej. Puebla, Pue.">
        </div>
        <div class="campo">
          <label for="fecha_expedicion">Fecha de suscripción</label>
          <input id="fecha_expedicion" type="date" name="fecha_expedicion" required value="<?= e($fechaExp) ?>">
        </div>
      </div>

      <div class="campo">
        <label for="interes">Interés moratorio mensual (%)</label>
        <input id="interes" type="text" inputmode="decimal" name="interes_moratorio" required
               value="<?= e($interesTxt) ?>" placeholder="Ej. 3.5">
        <p class="ayuda">Aparece en todos los pagarés. Si lo cambias aquí, se actualiza también en Ajustes.</p>
      </div>

      <div class="herramientas">
        <button class="btn btn--sec btn--chico" type="button" id="btn-iguales">Repartir en partes iguales</button>
        <button class="btn btn--sec btn--chico" type="button" id="btn-fechas">Vencimientos mensuales</button>
      </div>

      <?php foreach ($filas as $i => $f): ?>
        <fieldset class="pagare-fila">
          <legend>Pagaré <?= $i + 1 ?> de <?= $n ?></legend>
          <div class="grid-2">
            <div class="campo">
              <label for="monto-<?= $i ?>">Monto (pesos)</label>
              <input id="monto-<?= $i ?>" class="monto-pagare" type="text" inputmode="decimal" name="monto_pagare[]" required
                     value="<?= $f['monto'] === '' ? '' : e(number_format((float)$f['monto'], 2, '.', '')) ?>">
              <div class="restante" id="restante-<?= $i ?>" aria-live="polite"></div>
            </div>
            <div class="campo">
              <label for="venc-<?= $i ?>">Fecha de vencimiento</label>
              <input id="venc-<?= $i ?>" class="fecha-vencimiento" type="date" name="vencimiento_pagare[]" required
                     min="<?= e($fechaExp) ?>" value="<?= e($f['venc']) ?>">
            </div>
          </div>
        </fieldset>
      <?php endforeach; ?>

      <button class="btn btn--primario" type="submit" name="guardar_pagares" value="1">
        <?= $existentes ? 'Guardar cambios y ver pagarés' : 'Generar pagarés' ?>
      </button>
    </form>
  </section>
<?php endif; ?>

<?php require __DIR__ . '/inc/pie.php'; ?>
