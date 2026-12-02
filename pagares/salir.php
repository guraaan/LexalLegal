<?php
/* Cierra la sesión y borra las páginas guardadas sin conexión (pueden contener datos de deudores).
   La cola de cambios sin conexión (IndexedDB) NO se borra, para no perder trabajo pendiente. */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
iniciarSesion();
cerrarSesion();
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sesión cerrada</title></head>
<body style="font-family:system-ui,sans-serif;max-width:30rem;margin:3rem auto;padding:0 1.2rem">
<p>Cerrando sesión…</p>
<script>
(async () => {
  try { const ks = await caches.keys(); await Promise.all(ks.map(k => caches.delete(k))); } catch (e) {}
  location.replace("login.php");
})();
</script>
<noscript><a href="login.php">Volver a entrar</a></noscript>
</body></html>
