<?php
/* API de avisos.
   GET  ?op=lista                     avisos recientes y cuántos sin leer (con sesión)
   GET  ?op=clave                     clave pública VAPID para suscribirse
   POST ?op=suscribir  {subscription} guarda este dispositivo (con sesión)
   POST ?op=desuscribir {endpoint}
   POST ?op=leidas     {id?}          marca uno o todos como leídos
   POST ?op=revisar                   genera avisos nuevos (pseudo-cron, cada 10 min desde la página)
   POST ?op=probar                    manda un aviso de prueba a mis dispositivos
   GET  ?op=sw&token=…                lo usa el service worker al recibir un push (sin sesión) */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/whatsapp.php';
require_once __DIR__ . '/inc/notificaciones.php';

$op = $_GET['op'] ?? '';

/* ---- Service worker: sin cookie de sesión, con el token del dispositivo ---- */
if ($op === 'sw') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    asegurarEsquemaNotif($pdo);
    $st = $pdo->prepare('SELECT id, id_usuario, ultimo_id FROM suscripciones_push WHERE token = ?');
    $st->execute([(string)($_GET['token'] ?? '')]);
    $s = $st->fetch();
    if (!$s) jsonSalir(['ok' => false, 'avisos' => []], 404);
    $n = $pdo->prepare('SELECT id, titulo, cuerpo, url, tipo FROM notificaciones WHERE id_usuario = ? AND id > ? AND leida = 0 ORDER BY id DESC LIMIT 4');
    $n->execute([$s['id_usuario'], $s['ultimo_id']]);
    $avisos = $n->fetchAll();
    if ($avisos) $pdo->prepare('UPDATE suscripciones_push SET ultimo_id = ? WHERE id = ?')->execute([$avisos[0]['id'], $s['id']]);
    jsonSalir(['ok' => true, 'avisos' => $avisos]);
}

$u = apiUsuario($pdo, !in_array($op, ['lista', 'clave'], true));
$yo = (int)$u['id'];
asegurarEsquemaNotif($pdo);
$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? entradaJson() : [];

switch ($op) {
    case 'lista': {
        $st = $pdo->prepare('SELECT id, tipo, titulo, cuerpo, url, leida, creado FROM notificaciones WHERE id_usuario = ? ORDER BY id DESC LIMIT 30');
        $st->execute([$yo]);
        $lista = array_map(fn($r) => $r + ['hace' => haceCuanto($r['creado'])], $st->fetchAll());
        $nl = $pdo->prepare('SELECT COUNT(*) FROM notificaciones WHERE id_usuario = ? AND leida = 0');
        $nl->execute([$yo]);
        $ns = $pdo->prepare('SELECT COUNT(*) FROM suscripciones_push WHERE id_usuario = ?');
        $ns->execute([$yo]);
        jsonSalir(['ok' => true, 'sin_leer' => (int)$nl->fetchColumn(), 'avisos' => $lista, 'dispositivos' => (int)$ns->fetchColumn()]);
    }
    case 'clave':
        jsonSalir(['ok' => true, 'clave' => vapidClaves($pdo)['publica']]);

    case 'suscribir': {
        $sub = $in['subscription'] ?? [];
        $ep = (string)($sub['endpoint'] ?? '');
        if (!preg_match('#^https://#', $ep) || strlen($ep) > 2000) jsonSalir(['ok' => false, 'error' => 'Suscripción no válida.'], 422);
        $token = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO suscripciones_push (id_usuario, endpoint, endpoint_hash, token, ultimo_id, navegador)
                       VALUES (?, ?, ?, ?, (SELECT COALESCE(MAX(id),0) FROM notificaciones n WHERE n.id_usuario = ?), ?)
                       ON DUPLICATE KEY UPDATE id_usuario = VALUES(id_usuario), token = VALUES(token)')
            ->execute([$yo, $ep, hash('sha256', $ep), $token, $yo, mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 120)]);
        jsonSalir(['ok' => true, 'token' => $token]);
    }
    case 'desuscribir': {
        $pdo->prepare('DELETE FROM suscripciones_push WHERE endpoint_hash = ? AND id_usuario = ?')
            ->execute([hash('sha256', (string)($in['endpoint'] ?? '')), $yo]);
        jsonSalir(['ok' => true]);
    }
    case 'leidas': {
        if (!empty($in['id'])) $pdo->prepare('UPDATE notificaciones SET leida = 1 WHERE id = ? AND id_usuario = ?')->execute([(int)$in['id'], $yo]);
        else $pdo->prepare('UPDATE notificaciones SET leida = 1 WHERE id_usuario = ?')->execute([$yo]);
        jsonSalir(['ok' => true]);
    }
    case 'revisar':
        jsonSalir(['ok' => true] + generarNotificaciones($pdo));

    case 'probar': {
        crearAviso($pdo, $yo, 'sistema', '¡Las notificaciones funcionan! 🎉', 'Así te avisaremos de pagarés por vencer y recordatorios.', 'index.php', 'prueba-' . time());
        $pdo->prepare('UPDATE notificaciones SET enviada_push = 1 WHERE id_usuario = ?')->execute([$yo]);
        $n = enviarPushUsuario($pdo, $yo);
        jsonSalir(['ok' => true, 'enviados' => $n]);
    }
}
jsonSalir(['ok' => false, 'error' => 'Operación desconocida.'], 400);

function haceCuanto(string $f): string
{
    $s = time() - strtotime($f);
    if ($s < 60) return 'Ahora';
    if ($s < 3600) return 'Hace ' . intdiv($s, 60) . ' min';
    if ($s < 86400) return 'Hace ' . intdiv($s, 3600) . ' h';
    return date('d/m/Y', strtotime($f));
}
