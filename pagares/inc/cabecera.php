<?php
/* Variables que puede definir cada página antes de incluir este archivo:
   $titulo (string) · $seccion ('exp' | 'mensajes' | 'ajustes' | 'seguridad') · $sinNav (bool) · $error (string) · $extraCss · $extraJs */
$titulo   = $titulo   ?? 'Pagarés';
$seccion  = $seccion  ?? 'exp';
$error    = $error    ?? '';
$extraCss = $extraCss ?? [];
$sinNav   = $sinNav   ?? false;
$aviso    = mensajeAviso($_GET['ok'] ?? null);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($titulo) ?> | Pagarés Lexa Legal</title>
<link rel="manifest" href="../manifest.json" crossorigin="use-credentials">
<meta name="theme-color" content="#0f3b2e">
<meta name="csrf" content="<?= e(csrfToken()) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Pagarés">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="icon" href="../assets/img/logo.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="../assets/icons/icon-192.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,700&family=Figtree:wght@400;500;700&display=swap">
<link rel="stylesheet" href="css/app.css?v=9">
<link rel="stylesheet" href="css/tema.css?v=9">
<?php foreach ($extraCss as $css): ?>
<link rel="stylesheet" href="<?= e($css) ?>?v=9">
<?php endforeach; ?>
</head>
<body class="<?= $sinNav ? 'sin-nav' : 'con-nav' ?>">
<?php if (!$sinNav):
  $navItems = [
    ['exp', 'index.php', 'carpeta', 'Expedientes'],
    ['mensajes', 'mensajes.php', 'chat', 'Mensajes'],
    ['ajustes', 'ajustes.php', 'ajustes', 'Ajustes'],
    ['seguridad', 'seguridad.php', 'escudo', 'Seguridad'],
  ];
?>
<aside class="lado no-imprimir" aria-label="Menú principal">
  <a class="lado__marca" href="index.php" aria-label="Pagarés, ir a expedientes">
    <img src="../assets/img/logo.svg" width="40" height="40" alt="">
    <span>Pagarés<small>Lexa Legal</small></span>
  </a>
  <nav class="lado__nav">
    <?php foreach ($navItems as [$clave, $url, $ico, $txt]): ?>
      <a href="<?= $url ?>"<?= $seccion === $clave ? ' class="activo" aria-current="page"' : '' ?>><?= icono($ico) ?><span><?= $txt ?></span></a>
    <?php endforeach; ?>
    <button type="button" class="lado__aviso" data-campana aria-haspopup="dialog" aria-expanded="false"><?= icono('campana') ?><span>Avisos</span><b class="campana__n" data-campana-n hidden>0</b></button>
    <a href="../index.html" class="lado__sitio"><?= icono('casa') ?><span>Sitio web</span></a>
  </nav>
  <div class="lado__usuario">
    <span class="avatar avatar--laton"><?= e(iniciales($usuario['nombre'] ?? '')) ?></span>
    <span class="lado__quien"><strong><?= e($usuario['nombre'] ?? '') ?></strong><small><?= ($usuario['rol'] ?? '') === 'admin' ? 'Administrador' : 'Abogado' ?></small></span>
    <a class="lado__salir" href="salir.php" title="Cerrar sesión" aria-label="Cerrar sesión"><?= icono('salir') ?></a>
  </div>
</aside>

<!-- Campana para celular (arriba a la derecha) -->
<button type="button" class="campana-movil no-imprimir" data-campana aria-haspopup="dialog" aria-expanded="false" aria-label="Avisos"><?= icono('campana', 22) ?><b class="campana__n" data-campana-n hidden>0</b></button>

<!-- Barra inferior para celular -->
<nav class="tabbar no-imprimir" aria-label="Menú">
  <?php foreach ($navItems as [$clave, $url, $ico, $txt]): ?>
    <a href="<?= $url ?>"<?= $seccion === $clave ? ' class="activo" aria-current="page"' : '' ?>><?= icono($ico, 22) ?><span><?= $txt ?></span></a>
  <?php endforeach; ?>
  <a href="salir.php"><?= icono('salir', 22) ?><span>Salir</span></a>
</nav>
<?php else: ?>
<header class="barra no-imprimir">
  <div class="ancho barra__fila">
    <a class="marca" href="index.php" aria-label="Pagarés"><img src="../assets/img/logo.svg" width="36" height="36" alt=""><span>Pagarés<small>Lexa Legal</small></span></a>
  </div>
</header>
<?php endif; ?>

<main class="contenido<?= $sinNav ? ' ancho' : '' ?>" id="contenido">
<?php if ($aviso): ?>
  <div class="aviso aviso--ok no-imprimir" role="status"><?= e($aviso) ?></div>
<?php endif; ?>
<?php if ($error): ?>
  <div class="aviso aviso--error no-imprimir" role="alert"><?= e($error) ?></div>
<?php endif; ?>
