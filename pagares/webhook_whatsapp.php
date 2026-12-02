<?php
/* Webhook de WhatsApp: recibe los estados reales de cada mensaje (enviado, entregado, leído, error)
   y los mensajes que escriben los deudores (abren la ventana de 24 h).
   - Meta:   configura en developers.facebook.com → WhatsApp → Configuración → Webhook
             URL: https://TU-DOMINIO/pagares/webhook_whatsapp.php · Token de verificación: META_WEBHOOK_VERIFY
             Suscríbete al campo «messages».
   - Twilio: se configura solo (StatusCallback en cada envío). */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/whatsapp.php';

const RANGO_ESTADO = ['vista_previa' => 0, 'pendiente' => 1, 'enviado' => 2, 'entregado' => 3, 'leido' => 4, 'error' => 5];

function actualizarEstado(PDO $pdo, string $idExterno, string $estado, ?string $error = null): void
{
    $st = $pdo->prepare('SELECT id, estado FROM mensajes WHERE id_externo = ?');
    $st->execute([$idExterno]);
    $m = $st->fetch();
    if (!$m) return;
    // los estados solo avanzan (un «entregado» tardío no debe tapar un «leído»)
    if ($estado !== 'error' && RANGO_ESTADO[$estado] <= (RANGO_ESTADO[$m['estado']] ?? 0)) return;
    $pdo->prepare('UPDATE mensajes SET estado = ?, error_detalle = COALESCE(?, error_detalle) WHERE id = ?')
        ->execute([$estado, $error ? mb_substr($error, 0, 500) : null, $m['id']]);
}

$p = $_GET['p'] ?? 'meta';

/* ---------------- Twilio ---------------- */
if ($p === 'twilio') {
    if (TWILIO_TOKEN === '') { http_response_code(404); exit; }
    $params = $_POST; ksort($params);
    $url = urlBase() . '/webhook_whatsapp.php?p=twilio';
    $firma = base64_encode(hash_hmac('sha1', $url . implode('', array_map(fn($k, $v) => $k . $v, array_keys($params), $params)), TWILIO_TOKEN, true));
    if (!hash_equals($firma, $_SERVER['HTTP_X_TWILIO_SIGNATURE'] ?? '')) { http_response_code(403); exit; }
    $mapa = ['sent' => 'enviado', 'delivered' => 'entregado', 'read' => 'leido', 'failed' => 'error', 'undelivered' => 'error'];
    $est = $mapa[$_POST['MessageStatus'] ?? ''] ?? null;
    if ($est && !empty($_POST['MessageSid'])) {
        actualizarEstado($pdo, $_POST['MessageSid'], $est, $est === 'error' ? 'Twilio: ' . ($_POST['ErrorCode'] ?? 'no entregado') : null);
    }
    http_response_code(204);
    exit;
}

/* ---------------- Meta: verificación inicial (GET) ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (META_WEBHOOK_VERIFY !== '' && ($_GET['hub_mode'] ?? '') === 'subscribe'
        && hash_equals(META_WEBHOOK_VERIFY, (string)($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain');
        echo $_GET['hub_challenge'] ?? '';
        exit;
    }
    http_response_code(403);
    exit;
}

/* ---------------- Meta: eventos (POST firmado) ---------------- */
$cuerpo = file_get_contents('php://input');
if (META_APP_SECRET === ''
    || !hash_equals('sha256=' . hash_hmac('sha256', $cuerpo, META_APP_SECRET), $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '')) {
    http_response_code(403);
    exit;
}
$datos = json_decode($cuerpo, true) ?: [];
$mapa = ['sent' => 'enviado', 'delivered' => 'entregado', 'read' => 'leido', 'failed' => 'error'];

foreach ($datos['entry'] ?? [] as $entrada) {
    foreach ($entrada['changes'] ?? [] as $cambio) {
        $v = $cambio['value'] ?? [];
        foreach ($v['statuses'] ?? [] as $s) {
            $est = $mapa[$s['status'] ?? ''] ?? null;
            if ($est && !empty($s['id'])) {
                $err = $est === 'error' ? 'Meta: ' . ($s['errors'][0]['title'] ?? $s['errors'][0]['message'] ?? 'no entregado') : null;
                actualizarEstado($pdo, $s['id'], $est, $err);
            }
        }
        foreach ($v['messages'] ?? [] as $m) {                 // mensaje que escribió un deudor
            $tel = normalizarTelefono($m['from'] ?? '');
            if (!$tel) continue;
            $st = $pdo->prepare('SELECT id FROM conversaciones WHERE telefono = ?');
            $st->execute([$tel]);
            $idConv = $st->fetchColumn();
            if (!$idConv) continue;                             // número desconocido: no se guarda
            $texto = $m['text']['body'] ?? ('[' . ($m['type'] ?? 'mensaje') . ' recibido: ábrelo en WhatsApp Business]');
            $dup = $pdo->prepare('SELECT 1 FROM mensajes WHERE id_externo = ?');
            $dup->execute([$m['id'] ?? '']);
            if ($dup->fetchColumn()) continue;
            $pdo->prepare('INSERT INTO mensajes (id_conversacion, direccion, telefono, contenido, tipo, estado, proveedor, id_externo)
                           VALUES (?, "entrante", ?, ?, "entrante", "entregado", "meta", ?)')
                ->execute([$idConv, $tel, mb_substr($texto, 0, 4096), $m['id'] ?? null]);
            $pdo->prepare('UPDATE conversaciones SET ultimo_entrante = NOW() WHERE id = ?')->execute([$idConv]);
        }
    }
}
http_response_code(200);
echo 'ok';
