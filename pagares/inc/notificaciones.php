<?php
/* ==========================================================================
   Notificaciones: campana dentro de la app + notificaciones push (Web Push).
   - 100 % gratis: usa el estándar Web Push con claves VAPID generadas aquí mismo.
     No necesita Firebase ni cuentas: el servicio push del navegador (Google, Mozilla,
     Apple, Microsoft) entrega el aviso sin costo.
   - Push «sin contenido»: el servidor solo despierta al teléfono; el service worker
     pide el texto a api_notificaciones.php con un token propio de ese dispositivo.
     Así no hace falta cifrar el mensaje y los datos de los deudores no pasan por terceros.
   ========================================================================== */

/** Crea las tablas si no existen (para bases importadas con versiones anteriores). */
function asegurarEsquemaNotif(PDO $pdo): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS notificaciones (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_usuario INT NOT NULL,
            tipo ENUM('vence_pronto','vence_hoy','vencido','recordatorio','sistema') NOT NULL,
            titulo VARCHAR(150) NOT NULL,
            cuerpo VARCHAR(300) NOT NULL,
            url VARCHAR(255) NOT NULL DEFAULT 'index.php',
            clave VARCHAR(120) NOT NULL,
            leida TINYINT(1) NOT NULL DEFAULT 0,
            enviada_push TINYINT(1) NOT NULL DEFAULT 0,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_notif (id_usuario, clave),
            INDEX idx_notif_usr (id_usuario, leida, id),
            CONSTRAINT fk_notif_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS suscripciones_push (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_usuario INT NOT NULL,
            endpoint TEXT NOT NULL,
            endpoint_hash CHAR(64) NOT NULL UNIQUE,
            token CHAR(64) NOT NULL UNIQUE,
            ultimo_id INT NOT NULL DEFAULT 0,
            navegador VARCHAR(120) DEFAULT NULL,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_push_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) { /* sin permiso CREATE: usar base_de_datos_completa.sql */ }
}

/* ---------------------------- Claves VAPID ---------------------------- */

/** Devuelve ['publica' => base64url (65 bytes), 'privada' => PEM]. Se generan una sola vez. */
function vapidClaves(PDO $pdo): array
{
    $aj = ajustes($pdo);
    if (!empty($aj['vapid_publica']) && !empty($aj['vapid_privada'])) {
        return ['publica' => $aj['vapid_publica'], 'privada' => $aj['vapid_privada']];
    }
    $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($k, $pem);
    $d = openssl_pkey_get_details($k);
    $x = str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT);
    $y = str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $pub = b64u("\x04" . $x . $y);
    guardarAjuste($pdo, 'vapid_publica', $pub);
    guardarAjuste($pdo, 'vapid_privada', $pem);
    return ['publica' => $pub, 'privada' => $pem];
}

function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

/** Firma ES256 en formato JOSE (r||s de 64 bytes) a partir de la firma DER de OpenSSL. */
function derARaw(string $der): string
{
    $pos = 3;                                   // 30 len 02
    if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
    $lr = ord($der[$pos]); $r = substr($der, $pos + 1, $lr); $pos += 1 + $lr + 1;
    $ls = ord($der[$pos]); $s = substr($der, $pos + 1, $ls);
    $fix = fn($v) => str_pad(ltrim($v, "\0"), 32, "\0", STR_PAD_LEFT);
    return $fix($r) . $fix($s);
}

function vapidCabecera(string $endpoint, array $claves): string
{
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:avisos@lexalegal.mx']));
    openssl_sign("$h.$c", $der, $claves['privada'], OPENSSL_ALGO_SHA256);
    return 'vapid t=' . "$h.$c." . b64u(derARaw($der)) . ', k=' . $claves['publica'];
}

/** Envía un push vacío a cada dispositivo del usuario. Borra los que ya no existen. */
function enviarPushUsuario(PDO $pdo, int $idUsuario): int
{
    if (!function_exists('curl_init')) return 0;
    $claves = vapidClaves($pdo);
    $st = $pdo->prepare('SELECT id, endpoint FROM suscripciones_push WHERE id_usuario = ?');
    $st->execute([$idUsuario]);
    $ok = 0;
    foreach ($st->fetchAll() as $s) {
        $ch = curl_init($s['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: high', 'Content-Length: 0', 'Authorization: ' . vapidCabecera($s['endpoint'], $claves)],
        ]);
        curl_exec($ch);
        $cod = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($cod >= 200 && $cod < 300) $ok++;
        elseif ($cod === 404 || $cod === 410) $pdo->prepare('DELETE FROM suscripciones_push WHERE id = ?')->execute([$s['id']]);
    }
    return $ok;
}

/* ---------------------------- Generar avisos ---------------------------- */

function crearAviso(PDO $pdo, int $idUsuario, string $tipo, string $titulo, string $cuerpo, string $url, string $clave): void
{
    $pdo->prepare('INSERT IGNORE INTO notificaciones (id_usuario, tipo, titulo, cuerpo, url, clave) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$idUsuario, $tipo, mb_substr($titulo, 0, 150), mb_substr($cuerpo, 0, 300), $url, mb_substr($clave, 0, 120)]);
}

/**
 * Revisa vencimientos y recordatorios y crea los avisos que falten (sin duplicar).
 * Después manda push a quien tenga avisos nuevos. Es seguro llamarla seguido.
 */
function generarNotificaciones(PDO $pdo): array
{
    asegurarEsquemaNotif($pdo);
    $usuarios = $pdo->query('SELECT id FROM usuarios WHERE activo = 1')->fetchAll(PDO::FETCH_COLUMN);
    if (!$usuarios) return ['nuevas' => 0, 'push' => 0];

    $pag = $pdo->query(
        "SELECT p.numero_pagare, p.total_pagares, p.bueno_por, p.fecha_vencimiento, c.id AS id_cliente, c.nombre_completo,
                DATEDIFF(p.fecha_vencimiento, CURDATE()) AS dias
           FROM pagares p JOIN clientes_deudores c ON c.id = p.id_cliente
          WHERE p.fecha_vencimiento BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 3 DAY"
    )->fetchAll();

    $recs = [];
    if (function_exists('waProveedor') && waProveedor() === 'wame') {
        $recs = $pdo->query("SELECT r.id, r.contenido, v.id_cliente, c.nombre_completo FROM recordatorios r
                               JOIN conversaciones v ON v.id = r.id_conversacion JOIN clientes_deudores c ON c.id = v.id_cliente
                              WHERE r.estado = 'programado' AND r.programado_para <= NOW()")->fetchAll();
    }

    $antes = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM notificaciones')->fetchColumn();
    foreach ($usuarios as $u) {
        $u = (int)$u;
        foreach ($pag as $p) {
            $d = (int)$p['dias'];
            $quien = $p['nombre_completo'];
            $det = 'Pagaré ' . $p['numero_pagare'] . ' de ' . $p['total_pagares'] . ' por ' . dinero($p['bueno_por']);
            $url = 'mensajes.php?id_cliente=' . (int)$p['id_cliente'];
            $base = $p['id_cliente'] . '-' . $p['numero_pagare'] . '-' . $p['fecha_vencimiento'];
            if ($d >= 1 && $d <= 3) crearAviso($pdo, $u, 'vence_pronto', "Vence en $d " . ($d === 1 ? 'día' : 'días') . ": $quien", "$det · " . date('d/m/Y', strtotime($p['fecha_vencimiento'])) . '. Puedes enviarle un recordatorio.', $url, "v3-$base");
            if ($d === 0) crearAviso($pdo, $u, 'vence_hoy', "Hoy vence: $quien", "$det. Toca para enviarle un recordatorio por WhatsApp.", $url, "v0-$base");
            if ($d === -1) crearAviso($pdo, $u, 'vencido', "Pagaré vencido: $quien", "$det venció ayer. Revisa si ya pagó.", $url, "vx-$base");
        }
        foreach ($recs as $r) {
            crearAviso($pdo, $u, 'recordatorio', 'Recordatorio listo para enviar', $r['nombre_completo'] . ': ' . mb_substr($r['contenido'], 0, 120),
                       'mensajes.php?id_cliente=' . (int)$r['id_cliente'], 'rec-' . $r['id']);
        }
    }
    $nuevas = (int)$pdo->query("SELECT COUNT(*) FROM notificaciones WHERE id > $antes")->fetchColumn();

    // Push a cada usuario con avisos todavía no notificados
    $push = 0;
    $pend = $pdo->query('SELECT DISTINCT id_usuario FROM notificaciones WHERE enviada_push = 0')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($pend as $u) {
        $pdo->prepare('UPDATE notificaciones SET enviada_push = 1 WHERE id_usuario = ? AND enviada_push = 0')->execute([$u]);
        $push += enviarPushUsuario($pdo, (int)$u);
    }
    return ['nuevas' => $nuevas, 'push' => $push];
}
