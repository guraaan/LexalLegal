<?php
/* API JSON del chatbot de WhatsApp (usa la misma sesión que todo el sistema).
   GET  ?op=conversaciones                    lista de deudores con teléfono
   GET  ?op=conversacion&id_cliente=ID        mensajes, recordatorios, plantillas rellenadas, datos del número
   POST ?op=verificar_telefono                {id_cliente, telefono}
   POST ?op=enviar                            {id_cliente, contenido, id_plantilla?}
   POST ?op=programar                         {id_cliente, contenido, id_plantilla?, fecha:"YYYY-MM-DDTHH:MM"}
   POST ?op=cancelar_recordatorio             {id}
   POST ?op=procesar                          envía los recordatorios que ya tocan (pseudo-cron)
   POST ?op=transcripcion                     {contexto, texto}  solo con consentimiento */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/whatsapp.php';

$op = $_GET['op'] ?? '';
$u = apiUsuario($pdo, !in_array($op, ['conversaciones', 'conversacion', 'pendientes'], true));
asegurarEsquemaWa($pdo);
$yo = (int)$u['id'];
$in = $_SERVER['REQUEST_METHOD'] === 'POST' ? entradaJson() : [];

function plantillaPorId(PDO $pdo, $id): ?array
{
    if (!$id) return null;
    $st = $pdo->prepare('SELECT * FROM plantillas_mensaje WHERE id = ? AND activa = 1');
    $st->execute([(int)$id]);
    return $st->fetch() ?: null;
}

/** Valida contenido + deudor + número verificado. Devuelve [conv, ctx, plantilla, tipo, editado]. */
function prepararEnvio(PDO $pdo, array $in): array
{
    $idCliente = (int)($in['id_cliente'] ?? 0);
    $texto = trim(str_replace("\r\n", "\n", (string)($in['contenido'] ?? '')));
    if ($texto === '') jsonSalir(['ok' => false, 'error' => 'El mensaje está vacío.'], 422);
    if (mb_strlen($texto) > 4096) jsonSalir(['ok' => false, 'error' => 'El mensaje es demasiado largo (máximo 4096 caracteres).'], 422);
    $ctx = contextoDeudor($pdo, $idCliente);
    if (!$ctx) jsonSalir(['ok' => false, 'error' => 'Deudor no encontrado.'], 404);
    $conv = conversacionDe($pdo, $idCliente);
    if (!$conv) jsonSalir(['ok' => false, 'error' => 'Este deudor no tiene un teléfono válido. Agrégalo en su expediente.'], 422);
    if (!(int)$conv['tel_verificado']) jsonSalir(['ok' => false, 'codigo' => 'sin_verificar', 'error' => 'Primero confirma que el número es correcto.'], 409);
    $pl = plantillaPorId($pdo, $in['id_plantilla'] ?? null);
    $editado = !$pl || trim(rellenarPlantilla($pl['contenido'], $ctx)) !== $texto;
    return [$conv, $ctx, $pl, $editado ? 'personalizado' : 'predeterminado', $editado];
}

function mensajePublico(array $m): array
{
    return [
        'id' => (int)$m['id'], 'direccion' => $m['direccion'], 'contenido' => $m['contenido'], 'tipo' => $m['tipo'],
        'estado' => $m['estado'], 'estado_txt' => ESTADOS_MSG[$m['estado']] ?? $m['estado'],
        'error' => $m['error_detalle'], 'telefono' => $m['telefono'], 'proveedor' => $m['proveedor'],
        'fecha' => date('d/m/Y H:i', strtotime($m['creado'])), 'autor' => $m['autor'] ?? null,
    ];
}

switch ($op) {
    case 'conversaciones': {
        $q = trim((string)($_GET['q'] ?? ''));
        $sql = "SELECT c.id, c.nombre_completo, c.telefono, e.codigo_expediente,
                       v.tel_verificado,
                       (SELECT m.contenido FROM mensajes m WHERE m.id_conversacion = v.id ORDER BY m.id DESC LIMIT 1) AS ultimo,
                       (SELECT m.creado FROM mensajes m WHERE m.id_conversacion = v.id ORDER BY m.id DESC LIMIT 1) AS ultimo_fecha,
                       (SELECT COUNT(*) FROM recordatorios r WHERE r.id_conversacion = v.id AND r.estado = 'programado') AS programados
                  FROM clientes_deudores c
                  JOIN expedientes e ON e.id = c.id_expediente
             LEFT JOIN conversaciones v ON v.id_cliente = c.id
                 WHERE c.telefono IS NOT NULL AND c.telefono <> ''";
        $par = [];
        if ($q !== '') { $sql .= ' AND (c.nombre_completo LIKE ? OR e.codigo_expediente LIKE ?)'; $like = '%' . addcslashes($q, '%_\\') . '%'; $par = [$like, $like]; }
        $sql .= ' ORDER BY (ultimo_fecha IS NULL), ultimo_fecha DESC, c.nombre_completo LIMIT 200';
        $st = $pdo->prepare($sql); $st->execute($par);
        $lista = array_map(fn($r) => [
            'id_cliente' => (int)$r['id'], 'nombre' => $r['nombre_completo'], 'expediente' => $r['codigo_expediente'],
            'telefono_valido' => normalizarTelefono($r['telefono']) !== null, 'verificado' => (bool)$r['tel_verificado'],
            'ultimo' => $r['ultimo'] ? mb_substr($r['ultimo'], 0, 70) : null,
            'ultimo_fecha' => $r['ultimo_fecha'] ? date('d/m H:i', strtotime($r['ultimo_fecha'])) : null,
            'programados' => (int)$r['programados'],
        ], $st->fetchAll());
        jsonSalir(['ok' => true, 'proveedor' => waProveedor(), 'conversaciones' => $lista]);
    }

    case 'conversacion': {
        $idCliente = (int)($_GET['id_cliente'] ?? 0);
        $ctx = contextoDeudor($pdo, $idCliente);
        if (!$ctx) jsonSalir(['ok' => false, 'error' => 'Deudor no encontrado.'], 404);
        $conv = conversacionDe($pdo, $idCliente);
        $mensajes = $recs = [];
        if ($conv) {
            $st = $pdo->prepare('SELECT m.*, u.nombre AS autor FROM mensajes m LEFT JOIN usuarios u ON u.id = m.id_usuario
                                  WHERE m.id_conversacion = ? ORDER BY m.creado, m.id');
            $st->execute([$conv['id']]);
            $mensajes = array_map('mensajePublico', $st->fetchAll());
            $st = $pdo->prepare("SELECT r.id, r.contenido, r.programado_para, r.estado, r.tipo, m.estado AS estado_msg
                                   FROM recordatorios r LEFT JOIN mensajes m ON m.id = r.id_mensaje
                                  WHERE r.id_conversacion = ? ORDER BY r.programado_para DESC LIMIT 50");
            $st->execute([$conv['id']]);
            $recs = array_map(fn($r) => [
                'id' => (int)$r['id'], 'contenido' => $r['contenido'], 'estado' => $r['estado'], 'tipo' => $r['tipo'],
                'cuando' => date('d/m/Y H:i', strtotime($r['programado_para'])),
                'resultado' => $r['estado_msg'] ? (ESTADOS_MSG[$r['estado_msg']] ?? $r['estado_msg']) : null,
            ], $st->fetchAll());
        }
        $plantillas = array_map(fn($p) => [
            'id' => (int)$p['id'], 'titulo' => $p['titulo'], 'categoria' => $p['categoria'],
            'texto' => rellenarPlantilla($p['contenido'], $ctx), 'aprobada_meta' => !empty($p['meta_nombre']),
        ], $pdo->query('SELECT * FROM plantillas_mensaje WHERE activa = 1 ORDER BY categoria, id')->fetchAll());
        jsonSalir(['ok' => true,
            'deudor' => ['id_cliente' => $idCliente, 'nombre' => $ctx['nombre'], 'expediente' => $ctx['expediente'], 'id_expediente' => $ctx['id_expediente'],
                         'pagare' => $ctx['tiene_pagares'] ? "Pagaré {$ctx['numero_pagare']} de {$ctx['total_pagares']} por {$ctx['monto']}, vence {$ctx['fecha']}" : 'Sin pagarés registrados'],
            'telefono' => $conv ? ['e164' => $conv['telefono'], 'legible' => telefonoLegible($conv['telefono']), 'verificado' => (bool)$conv['tel_verificado']]
                                : ['e164' => null, 'legible' => (string)$ctx['telefono'], 'verificado' => false],
            'ventana_24h' => ventanaAbierta($conv),
            'proveedor' => waProveedor(),
            'mensajes' => $mensajes, 'recordatorios' => $recs, 'plantillas' => $plantillas,
        ]);
    }

    case 'verificar_telefono': {
        $idCliente = (int)($in['id_cliente'] ?? 0);
        $tel = normalizarTelefono((string)($in['telefono'] ?? ''));
        if (!$tel) jsonSalir(['ok' => false, 'error' => 'El número no es válido. Escribe 10 dígitos (o con lada internacional).'], 422);
        $ctx = contextoDeudor($pdo, $idCliente);
        if (!$ctx) jsonSalir(['ok' => false, 'error' => 'Deudor no encontrado.'], 404);
        if (normalizarTelefono($ctx['telefono']) !== $tel) {     // solo se reescribe si el abogado lo corrigió
            $pdo->prepare('UPDATE clientes_deudores SET telefono = ? WHERE id = ?')->execute(['+' . $tel, $idCliente]);
        }
        $pdo->prepare('INSERT INTO conversaciones (id_cliente, telefono, tel_verificado, verificado_por, verificado_en) VALUES (?, ?, 1, ?, NOW())
                       ON DUPLICATE KEY UPDATE telefono = VALUES(telefono), tel_verificado = 1, verificado_por = VALUES(verificado_por), verificado_en = NOW()')
            ->execute([$idCliente, $tel, $yo]);
        jsonSalir(['ok' => true, 'legible' => telefonoLegible($tel)]);
    }

    case 'enviar': {
        [$conv, $ctx, $pl, $tipo, $editado] = prepararEnvio($pdo, $in);
        $m = registrarYEnviar($pdo, $conv, $yo, trim((string)$in['contenido']), $tipo, $pl, $ctx, $editado);
        $m['autor'] = $u['nombre'];
        jsonSalir(['ok' => $m['estado'] !== 'error', 'mensaje' => mensajePublico($m),
                   'error' => $m['estado'] === 'error' ? $m['error_detalle'] : null]);
    }

    case 'programar': {
        [$conv, , $pl, $tipo] = prepararEnvio($pdo, $in);
        $f = DateTime::createFromFormat('Y-m-d\TH:i', (string)($in['fecha'] ?? ''));
        if (!$f) jsonSalir(['ok' => false, 'error' => 'Elige la fecha y la hora del recordatorio.'], 422);
        if ($f->getTimestamp() < time() + 60) jsonSalir(['ok' => false, 'error' => 'La fecha debe ser al menos un minuto en el futuro.'], 422);
        if ($f->getTimestamp() > time() + 86400 * 366) jsonSalir(['ok' => false, 'error' => 'Solo se puede programar hasta un año adelante.'], 422);
        $pdo->prepare('INSERT INTO recordatorios (id_conversacion, id_usuario, contenido, tipo, id_plantilla, programado_para) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$conv['id'], $yo, trim((string)$in['contenido']), $tipo, $pl['id'] ?? null, $f->format('Y-m-d H:i:00')]);
        jsonSalir(['ok' => true, 'mensaje' => 'Recordatorio programado para el ' . $f->format('d/m/Y \a \l\a\s H:i') . '.']);
    }

    case 'cancelar_recordatorio': {
        $st = $pdo->prepare("UPDATE recordatorios SET estado = 'cancelado' WHERE id = ? AND estado = 'programado'");
        $st->execute([(int)($in['id'] ?? 0)]);
        jsonSalir($st->rowCount() ? ['ok' => true] : ['ok' => false, 'error' => 'Ese recordatorio ya se envió o no existe.']);
    }

    case 'pendientes': {
        // Recordatorios cuya hora ya llegó y que el abogado debe enviar (modo gratuito wa.me)
        $lista = [];
        if (waProveedor() === 'wame') {
            $st = $pdo->query("SELECT r.id, r.contenido, r.programado_para, v.telefono, v.id_cliente, c.nombre_completo
                                 FROM recordatorios r JOIN conversaciones v ON v.id = r.id_conversacion
                                 JOIN clientes_deudores c ON c.id = v.id_cliente
                                WHERE r.estado = 'programado' AND r.programado_para <= NOW()
                                ORDER BY r.programado_para LIMIT 30");
            foreach ($st as $r) {
                $lista[] = ['id' => (int)$r['id'], 'id_cliente' => (int)$r['id_cliente'], 'nombre' => $r['nombre_completo'],
                            'contenido' => $r['contenido'], 'cuando' => date('d/m/Y H:i', strtotime($r['programado_para'])),
                            'enlace' => enlaceWame($r['telefono'], $r['contenido'])];
            }
        }
        jsonSalir(['ok' => true, 'pendientes' => $lista]);
    }

    case 'enviar_recordatorio': {
        // El navegador ya abrió wa.me; aquí se marca el recordatorio y se guarda en el historial
        $id = (int)($in['id'] ?? 0);
        $st = $pdo->prepare("SELECT r.*, v.id_cliente FROM recordatorios r JOIN conversaciones v ON v.id = r.id_conversacion WHERE r.id = ? AND r.estado = 'programado'");
        $st->execute([$id]);
        $rec = $st->fetch();
        if (!$rec) jsonSalir(['ok' => false, 'error' => 'Ese recordatorio ya se envió o fue cancelado.'], 409);
        $pdo->prepare("UPDATE recordatorios SET estado = 'procesado' WHERE id = ? AND estado = 'programado'")->execute([$id]);
        $conv = conversacionDe($pdo, (int)$rec['id_cliente'], false);
        $ctx = contextoDeudor($pdo, (int)$rec['id_cliente']) ?? [];
        $m = registrarYEnviar($pdo, $conv, $yo, $rec['contenido'], 'recordatorio', plantillaPorId($pdo, $rec['id_plantilla']), $ctx, $rec['tipo'] === 'personalizado');
        $pdo->prepare('UPDATE recordatorios SET id_mensaje = ? WHERE id = ?')->execute([$m['id'], $id]);
        jsonSalir(['ok' => true]);
    }

    case 'marcar_enviado': {
        // Con wa.me el sistema no puede saber si se pulsó «Enviar» en WhatsApp: lo confirma el abogado
        $st = $pdo->prepare("UPDATE mensajes SET estado = 'enviado' WHERE id = ? AND estado = 'abierto'");
        $st->execute([(int)($in['id'] ?? 0)]);
        jsonSalir($st->rowCount() ? ['ok' => true] : ['ok' => false, 'error' => 'Ese mensaje no está pendiente de confirmar.']);
    }

    case 'procesar': {
        jsonSalir(['ok' => true] + procesarRecordatorios($pdo, 10));
    }

    case 'transcripcion': {
        if (!(int)$u['guardar_dictados']) jsonSalir(['ok' => true, 'guardado' => false]);   // sin consentimiento no se guarda nada
        $texto = trim((string)($in['texto'] ?? ''));
        $contexto = preg_replace('/[^a-z_]/', '', (string)($in['contexto'] ?? 'general')) ?: 'general';
        if ($texto !== '') {
            $pdo->prepare('INSERT INTO transcripciones (id_usuario, contexto, texto) VALUES (?, ?, ?)')
                ->execute([$yo, mb_substr($contexto, 0, 40), mb_substr($texto, 0, 5000)]);
        }
        jsonSalir(['ok' => true, 'guardado' => $texto !== '']);
    }
}
jsonSalir(['ok' => false, 'error' => 'Operación desconocida.'], 400);
