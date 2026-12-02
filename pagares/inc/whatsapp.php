<?php
/* ==========================================================================
   Chatbot de WhatsApp: envío, plantillas, conversaciones y recordatorios.
   Proveedores:
     - 'wame'    GRATIS. Abre WhatsApp (app o WhatsApp Web) con el mensaje ya escrito; el
                 abogado solo pulsa «Enviar». Sin costo, sin cuentas de API. (Predeterminado)
     - 'meta'    WhatsApp Business Platform · Cloud API oficial (recomendado)
     - 'twilio'  Twilio WhatsApp (sandbox gratuito para pruebas)
     - 'ninguno' Sin envío real: los mensajes quedan como «vista previa».
   Nunca se marca un mensaje como enviado si el proveedor no lo confirmó.
   ========================================================================== */

const ESTADOS_MSG = [
    'vista_previa' => 'Vista previa (no enviado)',
    'abierto'      => 'Abierto en WhatsApp',
    'pendiente'    => 'En camino',
    'enviado'      => 'Enviado',
    'entregado'    => 'Entregado',
    'leido'        => 'Leído',
    'error'        => 'Error',
];

function waProveedor(): string
{
    if (WA_PROVEEDOR === 'wame') return 'wame';
    if (WA_PROVEEDOR === 'meta' && META_TOKEN !== '' && META_PHONE_NUMBER_ID !== '') return 'meta';
    if (WA_PROVEEDOR === 'twilio' && TWILIO_SID !== '' && TWILIO_TOKEN !== '') return 'twilio';
    return 'ninguno';
}

/** Devuelve el número en formato internacional sin "+" (ej. 522221234567) o null si no es válido. */
function normalizarTelefono(?string $tel): ?string
{
    $d = preg_replace('/\D+/', '', (string)$tel);
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (strlen($d) === 10) $d = WA_LADA_PAIS . $d;                   // número nacional
    if (WA_LADA_PAIS === '52' && strlen($d) === 13 && str_starts_with($d, '521')) $d = '52' . substr($d, 3); // formato antiguo de celular MX
    return (strlen($d) >= 11 && strlen($d) <= 15) ? $d : null;
}

function telefonoLegible(string $e164): string
{
    if (str_starts_with($e164, '52') && strlen($e164) === 12) {
        return '+52 ' . substr($e164, 2, 3) . ' ' . substr($e164, 5, 3) . ' ' . substr($e164, 8);
    }
    return '+' . $e164;
}

/* ---------------------------- Plantillas ---------------------------- */

/** Datos del deudor para rellenar {variables}. Usa el siguiente pagaré por vencer (o el último). */
function contextoDeudor(PDO $pdo, int $idCliente): ?array
{
    $st = $pdo->prepare('SELECT c.id, c.nombre_completo, c.telefono, c.monto_total_deuda, e.codigo_expediente, e.id AS id_expediente
                           FROM clientes_deudores c JOIN expedientes e ON e.id = c.id_expediente WHERE c.id = ?');
    $st->execute([$idCliente]);
    $c = $st->fetch();
    if (!$c) return null;
    $st = $pdo->prepare('SELECT numero_pagare, total_pagares, bueno_por, fecha_vencimiento FROM pagares
                          WHERE id_cliente = ? ORDER BY (fecha_vencimiento < CURDATE()), fecha_vencimiento ASC LIMIT 1');
    $st->execute([$idCliente]);
    $p = $st->fetch() ?: null;
    $aj = ajustes($pdo);
    $firma = trim($aj['despacho_firma'] ?? '') ?: trim($aj['beneficiario'] ?? '') ?: 'El despacho';
    return [
        'id_cliente'    => (int)$c['id'],
        'nombre'        => $c['nombre_completo'],
        'telefono'      => $c['telefono'],
        'expediente'    => $c['codigo_expediente'],
        'id_expediente' => (int)$c['id_expediente'],
        'numero_pagare' => $p ? (string)$p['numero_pagare'] : '—',
        'total_pagares' => $p ? (string)$p['total_pagares'] : '—',
        'monto'         => $p ? dinero($p['bueno_por']) : dinero($c['monto_total_deuda']),
        'fecha'         => $p ? date('d/m/Y', strtotime($p['fecha_vencimiento'])) : '—',
        'deuda_total'   => dinero($c['monto_total_deuda']),
        'despacho'      => $firma,
        'tiene_pagares' => (bool)$p,
    ];
}

function rellenarPlantilla(string $texto, array $ctx): string
{
    return preg_replace_callback('/\{(\w+)\}/', fn($m) => array_key_exists($m[1], $ctx) && is_scalar($ctx[$m[1]]) ? (string)$ctx[$m[1]] : $m[0], $texto);
}

/* ---------------------------- Conversaciones ---------------------------- */

/** Obtiene (o crea) la conversación del deudor. Devuelve null si no tiene teléfono válido. */
function conversacionDe(PDO $pdo, int $idCliente, bool $crear = true): ?array
{
    $st = $pdo->prepare('SELECT * FROM conversaciones WHERE id_cliente = ?');
    $st->execute([$idCliente]);
    $c = $st->fetch();
    if ($c || !$crear) return $c ?: null;
    $t = $pdo->prepare('SELECT telefono FROM clientes_deudores WHERE id = ?');
    $t->execute([$idCliente]);
    $tel = normalizarTelefono($t->fetchColumn() ?: '');
    if (!$tel) return null;
    $pdo->prepare('INSERT IGNORE INTO conversaciones (id_cliente, telefono) VALUES (?, ?)')->execute([$idCliente, $tel]);
    return conversacionDe($pdo, $idCliente, false);
}

/** ¿El deudor escribió en las últimas 24 h? (WhatsApp solo permite texto libre dentro de esa ventana) */
function ventanaAbierta(?array $conv): bool
{
    return $conv && $conv['ultimo_entrante'] && strtotime($conv['ultimo_entrante']) > time() - 86400;
}

/* ---------------------------- Envío ---------------------------- */

function httpPost(string $url, $cuerpo, array $cabeceras, ?string $userpwd = null): array
{
    $ch = curl_init($url);
    $op = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $cuerpo,
        CURLOPT_HTTPHEADER => $cabeceras, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8,
    ];
    if ($userpwd) $op[CURLOPT_USERPWD] = $userpwd;
    curl_setopt_array($ch, $op);
    $resp = curl_exec($ch);
    $codigo = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$codigo, $resp === false ? null : json_decode($resp, true), $err];
}

function urlBase(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/pagares/x.php')), '/');
    return (esHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

/**
 * Envía un mensaje. $plantillaMeta = ['nombre'=>..., 'idioma'=>..., 'parametros'=>[...]] para usar
 * una plantilla APROBADA por Meta (obligatorio fuera de la ventana de 24 h).
 * Devuelve ['estado','proveedor','id_externo','error'].
 */
function enviarWhatsApp(string $telefono, string $texto, ?array $plantillaMeta = null): array
{
    $prov = waProveedor();
    $r = ['estado' => 'vista_previa', 'proveedor' => $prov, 'id_externo' => null, 'error' => null];
    if ($prov === 'wame') {
        // El navegador del abogado abre https://wa.me/<número>?text=<mensaje>; aquí solo se registra.
        $r['estado'] = 'abierto';
        return $r;
    }
    if ($prov === 'ninguno') {
        $r['error'] = 'No hay un proveedor de WhatsApp configurado: el mensaje se guardó como vista previa y NO se envió.';
        return $r;
    }

    if ($prov === 'meta') {
        $cuerpo = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $telefono];
        if ($plantillaMeta) {
            $cuerpo['type'] = 'template';
            $cuerpo['template'] = ['name' => $plantillaMeta['nombre'], 'language' => ['code' => $plantillaMeta['idioma'] ?: 'es_MX']];
            if ($plantillaMeta['parametros']) {
                $cuerpo['template']['components'] = [['type' => 'body', 'parameters' =>
                    array_map(fn($v) => ['type' => 'text', 'text' => (string)$v], $plantillaMeta['parametros'])]];
            }
        } else {
            $cuerpo['type'] = 'text';
            $cuerpo['text'] = ['preview_url' => false, 'body' => $texto];
        }
        [$cod, $json, $err] = httpPost(
            'https://graph.facebook.com/' . META_API_VERSION . '/' . META_PHONE_NUMBER_ID . '/messages',
            json_encode($cuerpo, JSON_UNESCAPED_UNICODE),
            ['Authorization: Bearer ' . META_TOKEN, 'Content-Type: application/json']
        );
        if ($cod >= 200 && $cod < 300 && !empty($json['messages'][0]['id'])) {
            $r['estado'] = 'pendiente';                   // aceptado; el webhook confirmará enviado/entregado/leído
            $r['id_externo'] = $json['messages'][0]['id'];
            return $r;
        }
        $r['estado'] = 'error';
        $codigoMeta = (int)($json['error']['code'] ?? 0);
        $r['error'] = $codigoMeta === 131047 || $codigoMeta === 470
            ? 'WhatsApp rechazó el texto libre porque el deudor no ha escrito en las últimas 24 horas. Usa una plantilla aprobada por Meta.'
            : 'Meta: ' . ($json['error']['message'] ?? ($err ?: "HTTP $cod"));
        return $r;
    }

    // Twilio
    $datos = ['From' => TWILIO_FROM, 'To' => 'whatsapp:+' . $telefono, 'Body' => $texto,
              'StatusCallback' => urlBase() . '/webhook_whatsapp.php?p=twilio'];
    [$cod, $json, $err] = httpPost(
        'https://api.twilio.com/2010-04-01/Accounts/' . TWILIO_SID . '/Messages.json',
        http_build_query($datos), ['Content-Type: application/x-www-form-urlencoded'], TWILIO_SID . ':' . TWILIO_TOKEN
    );
    if ($cod === 201 && !empty($json['sid'])) {
        $r['estado'] = 'pendiente';
        $r['id_externo'] = $json['sid'];
        return $r;
    }
    $r['estado'] = 'error';
    $r['error'] = 'Twilio: ' . ($json['message'] ?? ($err ?: "HTTP $cod"));
    return $r;
}

/** Arma la plantilla de Meta si la plantilla local está vinculada y el texto no se editó. */
function plantillaMetaPara(?array $pl, array $ctx, bool $editado): ?array
{
    if (!$pl || $editado || empty($pl['meta_nombre']) || waProveedor() !== 'meta') return null;
    $vars = array_values(array_filter(array_map('trim', explode(',', (string)$pl['meta_parametros']))));
    return ['nombre' => $pl['meta_nombre'], 'idioma' => $pl['meta_idioma'] ?: 'es_MX',
            'parametros' => array_map(fn($v) => (string)($ctx[$v] ?? ''), $vars)];
}

/**
 * Registra y envía un mensaje saliente. Devuelve la fila guardada.
 * $tipo: predeterminado | personalizado | recordatorio
 */
function registrarYEnviar(PDO $pdo, array $conv, ?int $idUsuario, string $texto, string $tipo, ?array $plantilla, array $ctx, bool $editado): array
{
    $pdo->prepare('INSERT INTO mensajes (id_conversacion, id_usuario, direccion, telefono, contenido, tipo, id_plantilla, estado, proveedor)
                   VALUES (?, ?, "saliente", ?, ?, ?, ?, "pendiente", ?)')
        ->execute([$conv['id'], $idUsuario, $conv['telefono'], $texto, $tipo, $plantilla['id'] ?? null, waProveedor()]);
    $id = (int)$pdo->lastInsertId();

    $r = enviarWhatsApp($conv['telefono'], $texto, plantillaMetaPara($plantilla, $ctx, $editado));
    $pdo->prepare('UPDATE mensajes SET estado = ?, proveedor = ?, id_externo = ?, error_detalle = ? WHERE id = ?')
        ->execute([$r['estado'], $r['proveedor'], $r['id_externo'], $r['error'] ? mb_substr($r['error'], 0, 500) : null, $id]);
    $st = $pdo->prepare('SELECT * FROM mensajes WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
}

/* ---------------------------- Recordatorios programados ---------------------------- */

/**
 * Envía los recordatorios cuya hora ya llegó. Seguro ante ejecuciones simultáneas:
 * cada recordatorio se «reclama» con un UPDATE condicional antes de enviarse.
 */
function procesarRecordatorios(PDO $pdo, int $limite = 20): array
{
    $out = ['procesados' => 0, 'errores' => 0];
    if (waProveedor() === 'wame') return $out;   // con wa.me el abogado los envía desde el aviso «Listos para enviar»
    $st = $pdo->prepare("SELECT r.*, c.id_cliente FROM recordatorios r JOIN conversaciones c ON c.id = r.id_conversacion
                          WHERE r.estado = 'programado' AND r.programado_para <= NOW() ORDER BY r.programado_para LIMIT " . (int)$limite);
    $st->execute();
    $reclamar = $pdo->prepare("UPDATE recordatorios SET estado = 'procesado' WHERE id = ? AND estado = 'programado'");
    foreach ($st->fetchAll() as $rec) {
        $reclamar->execute([$rec['id']]);
        if ($reclamar->rowCount() !== 1) continue;            // otro proceso ya lo tomó
        $conv = conversacionDe($pdo, (int)$rec['id_cliente'], false);
        $ctx = contextoDeudor($pdo, (int)$rec['id_cliente']) ?? [];
        $pl = null;
        if ($rec['id_plantilla']) {
            $p = $pdo->prepare('SELECT * FROM plantillas_mensaje WHERE id = ?');
            $p->execute([$rec['id_plantilla']]);
            $pl = $p->fetch() ?: null;
        }
        $editado = $rec['tipo'] === 'personalizado';
        $m = registrarYEnviar($pdo, $conv, $rec['id_usuario'] ? (int)$rec['id_usuario'] : null, $rec['contenido'], 'recordatorio', $pl, $ctx, $editado);
        $pdo->prepare('UPDATE recordatorios SET id_mensaje = ? WHERE id = ?')->execute([$m['id'], $rec['id']]);
        $m['estado'] === 'error' ? $out['errores']++ : $out['procesados']++;
    }
    return $out;
}


/** Enlace gratuito de WhatsApp con el texto ya escrito. */
function enlaceWame(string $telefono, string $texto): string
{
    return 'https://wa.me/' . $telefono . '?text=' . rawurlencode($texto);
}

/** Agrega los valores nuevos de las columnas ENUM en bases creadas con la versión anterior. */
function asegurarEsquemaWa(PDO $pdo): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM mensajes LIKE 'estado'")->fetch();
        if ($col && !str_contains($col['Type'], "'abierto'")) {
            $pdo->exec("ALTER TABLE mensajes
                MODIFY estado ENUM('vista_previa','abierto','pendiente','enviado','entregado','leido','error') NOT NULL DEFAULT 'pendiente',
                MODIFY proveedor ENUM('ninguno','wame','meta','twilio') NOT NULL DEFAULT 'ninguno'");
        }
    } catch (PDOException $e) { /* sin permisos de ALTER: se informa en el LEEME */ }
}
