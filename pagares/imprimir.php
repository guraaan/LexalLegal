<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';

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

$st = $pdo->prepare('SELECT * FROM pagares WHERE id_cliente = ? ORDER BY numero_pagare ASC');
$st->execute([$idCliente]);
$pagares = $st->fetchAll();
if (!$pagares) {
    redirigir('deuda.php?id_cliente=' . $idCliente);
}

$ajustes = ajustes($pdo);
$beneficiario = $ajustes['beneficiario'];
$interes = rtrim(rtrim(number_format((float)$ajustes['interes_moratorio'], 2, '.', ''), '0'), '.');

$sinWidget = true;
$titulo = 'Pagarés de ' . $cliente['nombre_completo'];
$seccion = 'exp';
$extraCss = ['css/pagare.css'];
$extraJs = ['js/imprimir.js'];
require __DIR__ . '/inc/cabecera.php';
?>

<div class="no-imprimir">
  <a class="volver" href="expediente.php?id=<?= (int)$cliente['id_expediente'] ?>">Volver al expediente <?= e($cliente['codigo_expediente']) ?></a>
  <h1>Pagarés de <?= e($cliente['nombre_completo']) ?></h1>

  <div class="barra-impresion">
    <p>
      <?= plural(count($pagares), 'pagaré', 'pagarés') ?> por <strong><?= dinero($cliente['monto_total_deuda']) ?></strong>.
      Imprime en el formato Formitec P 01 y desactiva márgenes y encabezados en el cuadro de impresión.
    </p>
    <div class="acciones">
      <button class="btn btn--primario" type="button" id="btn-imprimir">Imprimir pagarés</button>
      <a class="btn btn--sec" href="deuda.php?id_cliente=<?= $idCliente ?>">Modificar pagarés</a>
    </div>
  </div>

  <?php if ($beneficiario === ''): ?>
    <div class="aviso aviso--error">
      Falta el nombre a cuya orden se pagan los pagarés. Escríbelo en <a href="ajustes.php">Ajustes</a> y vuelve a esta pantalla.
    </div>
  <?php endif; ?>
</div>

<div class="pagares">
<?php foreach ($pagares as $pag):
    $tVenc = strtotime($pag['fecha_vencimiento']); ?>
  <div class="pagare-wrap">
    <div class="pagare-block">

      <table class="formitec-header-table">
        <tr>
          <td class="bg-dark-label" style="width:12%">PAGARE</td>
          <td style="width:40%">LUGAR DE EXPEDICION</td>
          <td style="width:8%">DIA</td>
          <td style="width:12%">MES</td>
          <td style="width:10%">AÑO</td>
          <td class="bg-dark-label" style="width:18%">BUENO POR</td>
        </tr>
        <tr class="row-datos">
          <td style="text-align:left; color:#888; position:relative; padding-left:4px;">No.
            <span class="v-text t-no"><?= (int)$pag['numero_pagare'] ?></span>
          </td>
          <td style="position:relative;"><span class="v-text t-lugar"><?= e($pag['lugar_expedicion']) ?></span></td>
          <td style="position:relative;"><span class="v-text t-dia"><?= sprintf('%02d', $pag['dia_expedicion']) ?></span></td>
          <td style="position:relative;"><span class="v-text t-mes"><?= e($pag['mes_expedicion']) ?></span></td>
          <td style="position:relative;"><span class="v-text t-ano"><?= (int)$pag['ano_expedicion'] ?></span></td>
          <td style="text-align:left; position:relative; padding-left:4px;">$
            <span class="v-text t-monto"><?= number_format($pag['bueno_por'], 2) ?></span>
          </td>
        </tr>
      </table>

      <div class="renglon-legal">
        Debo(emos) y pagaré(mos) incondicionalmente sin pretexto este pagaré en el lugar y fechas citadas donde elija el tenedor el día de su vencimiento a la orden de
        <div class="linea-decorativa" style="width:8.5cm;"><span class="v-text c-abogado"><?= e($beneficiario) ?></span></div>
        el día
        <div class="linea-decorativa" style="width:1.0cm;"><span class="v-text c-dia"><?= date('d', $tVenc) ?></span></div>
        de
        <div class="linea-decorativa" style="width:2.5cm;"><span class="v-text c-mes"><?= MESES[(int)date('n', $tVenc)] ?></span></div>
        de
        <div class="linea-decorativa" style="width:1.5cm;"><span class="v-text c-ano"><?= date('Y', $tVenc) ?></span></div>
      </div>

      <div class="renglon-legal" style="margin-top:2px;">
        <b>La cantidad de:</b>
        <div class="linea-decorativa" style="width:18.2cm;"><span class="v-text c-letras"><?= e(numeroALetras($pag['bueno_por'])) ?></span></div>
      </div>

      <div class="legal-footer">
        VALOR RECIBIDO A MI (NUESTRA) ENTERA SATISFACCION, ESTE PAGARE FORMA PARTE DE UNA SERIE NUMERADA DEL
        <span style="border-bottom: 1px solid #666; display:inline-block; width:0.8cm;"></span>
        AL
        <span style="border-bottom: 1px solid #666; display:inline-block; width:0.8cm;"></span>
        Y TODOS ESTAN SUJETOS A LA CONDICION DE QUE DE NO PAGARSE CUALQUIERA DE ELLOS A SU VENCIMIENTO, SERAN EXIGIBLES TODOS LOS QUE LE SIGUEN EN NUMERO... CAUSARAN INTERESES MORATORIOS DEL
        <span style="border-bottom: 1px solid #666; display:inline-block; width:1.0cm;"></span>% POR CADA MES O FRACCION PAGADERO JUNTAMENTE CON EL PRINCIPAL...
      </div>

      <div class="middle-numbers-container">
        <div class="v-middle-num m-del"><?= (int)$pag['numero_pagare'] ?></div>
        <div class="v-middle-num m-al"><?= (int)$pag['total_pagares'] ?></div>
        <div class="v-middle-num m-interes"><?= e($interes) ?></div>
      </div>

      <div class="bottom-grid">
        <div class="bottom-box">
          <div class="bottom-box-title">NOMBRE Y DATOS DEL DEUDOR</div>

          <div class="suscriptor-row" style="margin-top:5px;">
            NOMBRE:
            <div class="suscriptor-linea" style="width:3.8cm;">
              <span class="v-text s-data nombre-fijo"><?= e($cliente['nombre_completo']) ?></span>
            </div>
          </div>

          <div class="suscriptor-row">
            DOMICILIO:
            <div class="suscriptor-linea" style="width:3.4cm;">
              <span class="v-text s-data" style="white-space:nowrap;"><?= e($cliente['domicilio']) ?></span>
            </div>
          </div>

          <div class="suscriptor-row">
            POBLACION:
            <div class="suscriptor-linea" style="width:3.4cm;">
              <span class="v-text s-data"><?= e($cliente['poblacion']) ?></span>
            </div>
          </div>
        </div>

        <div class="bottom-box">
          <div class="bottom-box-title">AVAL</div>
          <div class="firma-line">FIRMA(S)</div>
        </div>

        <div class="bottom-box">
          <div class="bottom-box-title">DEUDOR</div>
          <div class="firma-line">FIRMA(S)</div>
        </div>
      </div>

    </div>
  </div>
<?php endforeach; ?>
</div>

<?php require __DIR__ . '/inc/pie.php'; ?>
