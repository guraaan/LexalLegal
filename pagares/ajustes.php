<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';

$error = '';
$ajustes = ajustes($pdo);

/* Preferencias personales del asistente de voz (innovación 3) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'voz') {
    $pdo->prepare('UPDATE usuarios SET guardar_dictados = ? WHERE id = ?')
        ->execute([isset($_POST['guardar_dictados']) ? 1 : 0, (int)$usuario['id']]);
    if (!isset($_POST['guardar_dictados']) || isset($_POST['borrar_dictados'])) {
        $pdo->prepare('DELETE FROM transcripciones WHERE id_usuario = ?')->execute([(int)$usuario['id']]);
    }
    redirigir('ajustes.php?ok=ajustes');
}
$stD = $pdo->prepare('SELECT COUNT(*) FROM transcripciones WHERE id_usuario = ?');
$stD->execute([(int)$usuario['id']]);
$nDictados = (int)$stD->fetchColumn();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $benef = trim(preg_replace('/\s+/', ' ', $_POST['beneficiario'] ?? ''));
    $lugar = trim($_POST['lugar_defecto'] ?? '');
    $firma = trim(preg_replace('/\s+/', ' ', $_POST['despacho_firma'] ?? ''));
    $ajustes['despacho_firma'] = $firma;
    $interes = parseMonto($_POST['interes_moratorio'] ?? '');

    $ajustes['beneficiario'] = $benef;
    $ajustes['lugar_defecto'] = $lugar;
    $ajustes['interes_moratorio'] = (string)($_POST['interes_moratorio'] ?? '');

    if ($benef === '' || mb_strlen($benef) > 150) {
        $error = 'Escribe el nombre de la persona o despacho a cuya orden se pagarán los pagarés (máximo 150 caracteres).';
    } elseif (mb_strlen($lugar) > 120) {
        $error = 'El lugar por defecto es demasiado largo (máximo 120 caracteres).';
    } elseif (mb_strlen($firma) > 120) {
        $error = 'La firma de los mensajes es demasiado larga (máximo 120 caracteres).';
    } elseif ($interes < 0 || $interes > 100) {
        $error = 'El interés moratorio debe estar entre 0 y 100.';
    } else {
        try {
            $pdo->beginTransaction();
            guardarAjuste($pdo, 'beneficiario', $benef);
            guardarAjuste($pdo, 'lugar_defecto', $lugar);
            guardarAjuste($pdo, 'despacho_firma', $firma);
            guardarAjuste($pdo, 'interes_moratorio', rtrim(rtrim(number_format($interes, 2, '.', ''), '0'), '.') ?: '0');
            $pdo->commit();
            redirigir('ajustes.php?ok=ajustes');
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'No se pudieron guardar los ajustes: ' . $ex->getMessage();
        }
    }
}

$titulo = 'Ajustes';
$seccion = 'ajustes';
require __DIR__ . '/inc/cabecera.php';
?>

<div class="encabezado">
  <div>
    <p class="encabezado__ruta"><?= icono('ajustes', 16) ?> Configuración</p>
    <h1>Ajustes</h1>
  </div>
</div>
<p class="resumen">Estos datos se usan en todos los pagarés que imprimas.</p>

<section class="tarjeta tarjeta--form">
  <form method="post" action="ajustes.php">
    <div class="campo">
      <label for="beneficiario">A la orden de (acreedor)</label>
      <input id="beneficiario" name="beneficiario" type="text" required maxlength="150"
             value="<?= e($ajustes['beneficiario']) ?>" placeholder="Nombre del abogado o despacho">
      <p class="ayuda">Aparece en el renglón «a la orden de» de cada pagaré.</p>
    </div>
    <div class="grid-2">
      <div class="campo">
        <label for="lugar_defecto">Lugar de expedición habitual</label>
        <input id="lugar_defecto" name="lugar_defecto" type="text" maxlength="120"
               value="<?= e($ajustes['lugar_defecto']) ?>" placeholder="Ej. Puebla, Pue.">
        <p class="ayuda">Si lo dejas vacío se usa la población de cada deudor.</p>
      </div>
      <div class="campo">
        <label for="interes">Interés moratorio mensual (%)</label>
        <input id="interes" name="interes_moratorio" type="text" inputmode="decimal"
               value="<?= e($ajustes['interes_moratorio']) ?>" placeholder="Ej. 3.5">
      </div>
    </div>
    <div class="campo">
      <label for="despacho_firma">Firma de los mensajes de WhatsApp</label>
      <input id="despacho_firma" name="despacho_firma" type="text" maxlength="120"
             value="<?= e($ajustes['despacho_firma'] ?? '') ?>" placeholder="Ej. Lexa Legal · Puebla · 222 000 0000">
      <p class="ayuda">Reemplaza a {despacho} en los mensajes predeterminados. Si la dejas vacía se usa el acreedor.</p>
    </div>
    <button class="btn btn--primario" type="submit">Guardar ajustes</button>
  </form>
</section>

<section class="tarjeta tarjeta--form">
  <h2>Diagnóstico del servidor</h2>
  <p class="ayuda">Si algo no carga después de subir la app al hosting, abre el diagnóstico: revisa PHP, la base de datos, los archivos y la configuración, y dice cómo arreglar cada punto.</p>
  <a class="btn btn--sec btn--chico" href="diagnostico.php"><?= icono('ajustes', 18) ?> Abrir diagnóstico</a>
</section>

<section class="tarjeta tarjeta--form">
  <h2>Notificaciones</h2>
  <p class="ayuda">Recibe en el celular o la computadora los pagarés que vencen en 3 días, hoy o ayer, y los recordatorios listos para enviar, aunque la app esté cerrada. También te avisa cuando hay una nueva versión.</p>
  <button type="button" class="btn btn--primario btn--chico" data-avisos-abrir><?= icono('campana', 18) ?> Configurar notificaciones</button>
</section>

<section class="tarjeta tarjeta--form">
  <h2>Asistente de voz</h2>
  <p class="ayuda">El dictado usa el reconocimiento de voz de tu navegador. Este sistema no guarda el audio. Por defecto tampoco guarda el texto dictado.</p>
  <form method="post" action="ajustes.php" data-sin-borrador>
    <input type="hidden" name="accion" value="voz">
    <label class="voz__check"><input type="checkbox" name="guardar_dictados" value="1"<?= (int)$usuario['guardar_dictados'] ? ' checked' : '' ?>>
      Guardar el historial de mis dictados (solo el texto, visible solo para mí)</label>
    <p class="ayuda">Tienes <?= plural($nDictados, 'dictado guardado', 'dictados guardados') ?>. Si desactivas la opción, se borran.</p>
    <div class="acciones">
      <button class="btn btn--primario btn--chico" type="submit">Guardar preferencia</button>
      <?php if ($nDictados): ?><button class="btn btn--texto btn--peligro btn--chico" type="submit" name="borrar_dictados" value="1">Borrar mis dictados</button><?php endif; ?>
      <button class="btn btn--texto btn--chico" type="button" onclick="window.lexaOlvidarConsentimientoVoz&&lexaOlvidarConsentimientoVoz();this.textContent='Listo: se volverá a preguntar'">Volver a preguntar el permiso del micrófono</button>
    </div>
  </form>
</section>

<section class="tarjeta tarjeta--form">
  <h2>Usar en el celular</h2>
  <p class="ayuda">Abre esta página con Chrome (Android) o Safari (iPhone) y elige «Agregar a la pantalla de inicio» o «Instalar aplicación». Para que el navegador lo permita, el sitio debe abrirse con https.</p>
</section>

<?php require __DIR__ . '/inc/pie.php'; ?>
