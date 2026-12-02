<?php
/* API JSON de WebAuthn (passkeys, huella/rostro del dispositivo, llaves FIDO2 como YubiKey).
   POST api_webauthn.php?op=...
     login_opciones · login_verificar            (sin sesión: para entrar)
     registro_opciones · registro_verificar      (con sesión: agregar credencial)
     eliminar · renombrar                         (con sesión: administrar credenciales) */
define('PAGINA_PUBLICA', true);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/inc/funciones.php';
require_once __DIR__ . '/inc/webauthn.php';
require_once __DIR__ . '/inc/llaves.php';
require_once __DIR__ . '/inc/whatsapp.php';
require_once __DIR__ . '/inc/notificaciones.php';

const RETO_VIGENCIA = 180;   // segundos
$op = $_GET['op'] ?? '';

if (in_array($op, ['login_opciones', 'login_verificar'], true)) {
    iniciarSesion();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !origenValido()) jsonSalir(['ok' => false, 'error' => 'Solicitud no permitida.'], 403);
    if (!esquemaListo($pdo)) jsonSalir(['ok' => false, 'error' => 'Falta importar base_de_datos.sql.'], 500);
    $in = entradaJson();
    asegurarEsquemaLlaves($pdo);

    if ($op === 'login_opciones') {
        if (demasiadosIntentos($pdo)) jsonSalir(['ok' => false, 'error' => 'Demasiados intentos fallidos. Espera 15 minutos.'], 429);
        $reto = b64u_enc(random_bytes(32));
        $_SESSION['wa_login'] = ['reto' => $reto, 'expira' => time() + RETO_VIGENCIA];
        $permitidas = [];
        $correo = trim((string)($in['correo'] ?? ''));
        if ($correo !== '') {     // si escribió su correo, se ofrecen sus llaves (útil para llaves USB sin passkey guardada)
            $st = $pdo->prepare('SELECT c.credential_id, c.transportes FROM credenciales_webauthn c
                                   JOIN usuarios u ON u.id = c.id_usuario WHERE u.correo = ? AND u.activo = 1 AND c.estado = \'activa\'');
            $st->execute([$correo]);
            foreach ($st as $c) {
                $t = array_values(array_filter(explode(',', (string)$c['transportes'])));
                $permitidas[] = ['type' => 'public-key', 'id' => $c['credential_id']] + ($t ? ['transports' => $t] : []);
            }
        }
        jsonSalir(['ok' => true, 'publicKey' => [
            'challenge' => $reto, 'rpId' => webauthnRpId(), 'timeout' => 90000,
            'userVerification' => 'preferred', 'allowCredentials' => $permitidas,
        ]]);
    }

    // login_verificar
    $r = $_SESSION['wa_login'] ?? null;
    unset($_SESSION['wa_login']);                                // un solo uso
    if (!$r || time() > $r['expira']) jsonSalir(['ok' => false, 'error' => 'El tiempo para usar la llave terminó. Inténtalo de nuevo.'], 408);
    $st = $pdo->prepare('SELECT c.*, u.webauthn_handle, u.activo FROM credenciales_webauthn c
                           JOIN usuarios u ON u.id = c.id_usuario WHERE c.credential_id = ?');
    $st->execute([(string)($in['id'] ?? '')]);
    $cred = $st->fetch();
    if (!$cred || !(int)$cred['activo']) {
        registrarAcceso($pdo, null, null, 'webauthn', false);
        jsonSalir(['ok' => false, 'error' => 'Esta llave o passkey no está registrada en el sistema.'], 403);
    }
    if ($cred['estado'] !== 'activa') {
        registrarAcceso($pdo, (int)$cred['id_usuario'], null, 'webauthn', false);
        jsonSalir(['ok' => false, 'error' => $cred['estado'] === 'pendiente'
            ? 'Tu llave está pendiente: un administrador debe activarla. Mientras tanto entra con tu contraseña.'
            : 'Esta llave fue revocada por el administrador.'], 403);
    }
    try {
        if (!empty($in['userHandle']) && !hash_equals($cred['webauthn_handle'], b64u_dec((string)$in['userHandle']))) {
            throw new WebAuthnError('La credencial no pertenece a este usuario.');
        }
        $contador = webauthnVerificarFirma($cred, (string)($in['clientDataJSON'] ?? ''), (string)($in['authenticatorData'] ?? ''),
                                           (string)($in['signature'] ?? ''), $r['reto']);
    } catch (WebAuthnError $e) {
        registrarAcceso($pdo, (int)$cred['id_usuario'], null, 'webauthn', false);
        jsonSalir(['ok' => false, 'error' => 'No se pudo verificar: ' . $e->getMessage()], 403);
    }
    $pdo->prepare('UPDATE credenciales_webauthn SET contador = ?, ultimo_uso = NOW() WHERE id = ?')->execute([$contador, $cred['id']]);
    entrarComo($pdo, (int)$cred['id_usuario'], 'webauthn');
    $volver = (string)($in['volver'] ?? '');
    jsonSalir(['ok' => true, 'ir' => destinoSeguro($volver)]);
}

/* ---------------- Operaciones con sesión ---------------- */
$u = apiUsuario($pdo);
$in = entradaJson();
$yo = (int)$u['id'];
asegurarEsquemaLlaves($pdo);

switch ($op) {
    case 'registro_opciones': {
        $st = $pdo->prepare('SELECT credential_id FROM credenciales_webauthn WHERE id_usuario = ?');
        $st->execute([$yo]);
        $existentes = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($existentes) >= 10) jsonSalir(['ok' => false, 'error' => 'Ya tienes 10 credenciales. Elimina alguna para agregar otra.'], 409);
        $h = $pdo->prepare('SELECT webauthn_handle FROM usuarios WHERE id = ?');
        $h->execute([$yo]);
        $reto = b64u_enc(random_bytes(32));
        $_SESSION['wa_registro'] = ['reto' => $reto, 'expira' => time() + RETO_VIGENCIA];
        $tipo = (string)($in['tipo'] ?? 'passkey');   // passkey (este dispositivo) | llave (USB/NFC externa)
        $sel = ['residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'preferred'];
        if ($tipo === 'dispositivo') $sel['authenticatorAttachment'] = 'platform';
        if ($tipo === 'llave') $sel['authenticatorAttachment'] = 'cross-platform';
        jsonSalir(['ok' => true, 'publicKey' => [
            'challenge' => $reto,
            'rp' => ['name' => WEBAUTHN_RP_NAME, 'id' => webauthnRpId()],
            'user' => ['id' => b64u_enc($h->fetchColumn()), 'name' => $u['correo'], 'displayName' => $u['nombre']],
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
            'timeout' => 90000, 'attestation' => 'none',
            'authenticatorSelection' => $sel,
            'excludeCredentials' => array_map(fn($c) => ['type' => 'public-key', 'id' => $c], $existentes),
        ]]);
    }

    case 'registro_verificar': {
        $r = $_SESSION['wa_registro'] ?? null;
        unset($_SESSION['wa_registro']);
        if (!$r || time() > $r['expira']) jsonSalir(['ok' => false, 'error' => 'El registro expiró. Inténtalo de nuevo.'], 408);
        $nombre = trim(preg_replace('/\s+/', ' ', (string)($in['nombre'] ?? '')));
        if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 80) jsonSalir(['ok' => false, 'error' => 'Escribe un nombre de 2 a 80 letras, por ejemplo «Mi celular».'], 422);
        try {
            $d = webauthnVerificarRegistro((string)($in['clientDataJSON'] ?? ''), (string)($in['attestationObject'] ?? ''), $r['reto']);
        } catch (WebAuthnError $e) {
            jsonSalir(['ok' => false, 'error' => 'No se pudo registrar: ' . $e->getMessage()], 422);
        }
        $transportes = implode(',', array_filter((array)($in['transports'] ?? []), fn($t) => in_array($t, ['usb', 'nfc', 'ble', 'hybrid', 'internal'], true)));
        try {
            // Las llaves del administrador se activan solas; las de los abogados esperan su aprobación
            $estado = esAdmin($u) ? 'activa' : 'pendiente';
            $pdo->prepare('INSERT INTO credenciales_webauthn (id_usuario, nombre, credential_id, clave_publica, alg, contador, transportes, aaguid, estado, revisada_por, revisada_en)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$yo, $nombre, $d['credential_id'], $d['pem'], $d['alg'], $d['contador'], $transportes ?: null, $d['aaguid'],
                           $estado, $estado === 'activa' ? $yo : null, $estado === 'activa' ? date('Y-m-d H:i:s') : null]);
        } catch (PDOException $e) {
            jsonSalir(['ok' => false, 'error' => (($e->errorInfo[1] ?? 0) == 1062) ? 'Esa credencial ya está registrada.' : 'No se pudo guardar la credencial.'], 409);
        }
        if ($estado === 'pendiente') {
            asegurarEsquemaNotif($pdo);
            foreach ($pdo->query("SELECT id FROM usuarios WHERE rol = 'admin' AND activo = 1")->fetchAll(PDO::FETCH_COLUMN) as $adm) {
                crearAviso($pdo, (int)$adm, 'sistema', 'Llave pendiente de aprobar', $u['nombre'] . ' registró «' . $nombre . '». Actívala en Seguridad.',
                           'seguridad.php#llaves-usuarios', 'llave-' . $d['credential_id']);
            }
            jsonSalir(['ok' => true, 'mensaje' => 'Registrada. «' . $nombre . '» quedó PENDIENTE: un administrador debe activarla antes de usarla.']);
        }
        jsonSalir(['ok' => true, 'mensaje' => 'Listo. «' . $nombre . '» está activa y ya sirve para entrar y autorizar acciones.']);
    }

    case 'eliminar': {
        $st = $pdo->prepare('DELETE FROM credenciales_webauthn WHERE id = ? AND id_usuario = ?');
        $st->execute([(int)($in['id'] ?? 0), $yo]);
        if (!$st->rowCount()) jsonSalir(['ok' => false, 'error' => 'Credencial no encontrada.'], 404);
        jsonSalir(['ok' => true, 'mensaje' => 'Credencial eliminada. Ya no podrá usarse para entrar.']);
    }

    case 'renombrar': {
        $nombre = trim(preg_replace('/\s+/', ' ', (string)($in['nombre'] ?? '')));
        if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 80) jsonSalir(['ok' => false, 'error' => 'Nombre no válido.'], 422);
        $pdo->prepare('UPDATE credenciales_webauthn SET nombre = ? WHERE id = ? AND id_usuario = ?')->execute([$nombre, (int)($in['id'] ?? 0), $yo]);
        jsonSalir(['ok' => true]);
    }
    /* ---------- Acciones críticas: la llave autoriza cada operación ---------- */
    case 'accion_opciones': {
        $accion = (string)($in['accion'] ?? '');
        $p = pagareConEstado($pdo, (int)($in['id_pagare'] ?? 0));
        if (!$p) jsonSalir(['ok' => false, 'error' => 'Pagaré no encontrado.'], 404);
        $nota = trim(preg_replace('/\s+/', ' ', (string)($in['nota'] ?? '')));
        $def = ACCIONES_CRITICAS[$accion] ?? null;
        $motivo = validarAccion($accion, $p) ?? (($def && $def['pide'] && mb_strlen($nota) < 3) ? 'Escribe: ' . mb_strtolower($def['pide']) . '.' : null);
        if ($motivo) {
            registrarBitacora($pdo, $yo, $accion ?: 'desconocida', (int)$p['id_cliente'], (int)$p['numero_pagare'], $motivo, null, 'denegado');
            jsonSalir(['ok' => false, 'error' => $motivo], 409);
        }
        $st = $pdo->prepare("SELECT credential_id, transportes FROM credenciales_webauthn WHERE id_usuario = ? AND estado = 'activa'");
        $st->execute([$yo]);
        $mias = $st->fetchAll();
        if (!$mias) {
            registrarBitacora($pdo, $yo, $accion, (int)$p['id_cliente'], (int)$p['numero_pagare'], 'Sin llave activa', null, 'denegado');
            jsonSalir(['ok' => false, 'codigo' => 'sin_llave',
                'error' => 'Esta acción exige tu llave físico-digital y no tienes ninguna ACTIVA. Regístrala en Seguridad y pide al administrador que la active.'], 403);
        }
        $reto = b64u_enc(random_bytes(32));
        // El reto queda atado a ESTA acción, ESTE pagaré y ESTA nota: no sirve para otra operación
        $_SESSION['wa_accion'] = ['reto' => $reto, 'expira' => time() + 120, 'accion' => $accion, 'id_pagare' => (int)$p['id'], 'nota' => $nota];
        jsonSalir(['ok' => true, 'resumen' => ACCIONES_CRITICAS[$accion]['titulo'] . ' · ' . descripcionPagare($p), 'publicKey' => [
            'challenge' => $reto, 'rpId' => webauthnRpId(), 'timeout' => 60000, 'userVerification' => 'required',
            'allowCredentials' => array_map(function ($c) {
                $t = array_values(array_filter(explode(',', (string)$c['transportes'])));
                return ['type' => 'public-key', 'id' => $c['credential_id']] + ($t ? ['transports' => $t] : []);
            }, $mias),
        ]]);
    }

    case 'accion_verificar': {
        $r = $_SESSION['wa_accion'] ?? null;
        unset($_SESSION['wa_accion']);                                   // un solo uso
        if (!$r || time() > $r['expira']) jsonSalir(['ok' => false, 'error' => 'El tiempo para tocar la llave terminó. Vuelve a intentarlo.'], 408);
        $p = pagareConEstado($pdo, $r['id_pagare']);
        $st = $pdo->prepare("SELECT * FROM credenciales_webauthn WHERE credential_id = ? AND id_usuario = ?");
        $st->execute([(string)($in['id'] ?? ''), $yo]);
        $cred = $st->fetch();
        if (!$p || !$cred || $cred['estado'] !== 'activa') {
            registrarBitacora($pdo, $yo, $r['accion'], $p['id_cliente'] ?? null, $p['numero_pagare'] ?? null,
                              'Llave no registrada, pendiente o revocada', $cred ?: null, 'fallido');
            jsonSalir(['ok' => false, 'error' => 'La llave usada no está activa para tu cuenta.'], 403);
        }
        try {
            $contador = webauthnVerificarFirma($cred, (string)($in['clientDataJSON'] ?? ''), (string)($in['authenticatorData'] ?? ''),
                                               (string)($in['signature'] ?? ''), $r['reto']);
        } catch (WebAuthnError $e) {
            registrarBitacora($pdo, $yo, $r['accion'], (int)$p['id_cliente'], (int)$p['numero_pagare'], $e->getMessage(), $cred, 'fallido');
            jsonSalir(['ok' => false, 'error' => 'La llave no pudo verificarse: ' . $e->getMessage()], 403);
        }
        $motivo = validarAccion($r['accion'], $p);                       // el estado pudo cambiar mientras tanto
        if ($motivo) {
            registrarBitacora($pdo, $yo, $r['accion'], (int)$p['id_cliente'], (int)$p['numero_pagare'], $motivo, $cred, 'denegado');
            jsonSalir(['ok' => false, 'error' => $motivo], 409);
        }
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE credenciales_webauthn SET contador = ?, ultimo_uso = NOW() WHERE id = ?')->execute([$contador, $cred['id']]);
        aplicarAccion($pdo, $r['accion'], $p, $r['nota']);
        registrarBitacora($pdo, $yo, $r['accion'], (int)$p['id_cliente'], (int)$p['numero_pagare'],
                          descripcionPagare($p) . ($r['nota'] ? ' · ' . $r['nota'] : ''), $cred, 'exitoso');
        $pdo->commit();
        jsonSalir(['ok' => true, 'mensaje' => ACCIONES_CRITICAS[$r['accion']]['titulo'] . ': operación autorizada con «' . $cred['nombre'] . '» y registrada en la bitácora.']);
    }

    case 'accion_cancelada': {
        // El usuario cerró el diálogo o la llave no respondió: también se audita
        $r = $_SESSION['wa_accion'] ?? null;
        unset($_SESSION['wa_accion']);
        if ($r) {
            $p = pagareConEstado($pdo, $r['id_pagare']);
            registrarBitacora($pdo, $yo, $r['accion'], $p['id_cliente'] ?? null, $p['numero_pagare'] ?? null,
                              mb_substr((string)($in['motivo'] ?? 'No se detectó la llave o se canceló'), 0, 200), null, 'cancelado');
        }
        jsonSalir(['ok' => true]);
    }

    /* ---------- Administrador: activar o revocar llaves ---------- */
    case 'llave_estado': {
        if (!esAdmin($u)) jsonSalir(['ok' => false, 'error' => 'Solo el administrador puede cambiar el estado de las llaves.'], 403);
        $nuevo = (string)($in['estado'] ?? '');
        if (!in_array($nuevo, ['activa', 'revocada'], true)) jsonSalir(['ok' => false, 'error' => 'Estado no válido.'], 422);
        $st = $pdo->prepare('SELECT c.id, c.nombre, c.id_usuario, u.nombre AS dueno FROM credenciales_webauthn c JOIN usuarios u ON u.id = c.id_usuario WHERE c.id = ?');
        $st->execute([(int)($in['id'] ?? 0)]);
        $c = $st->fetch();
        if (!$c) jsonSalir(['ok' => false, 'error' => 'Llave no encontrada.'], 404);
        $pdo->prepare('UPDATE credenciales_webauthn SET estado = ?, revisada_por = ?, revisada_en = NOW() WHERE id = ?')->execute([$nuevo, $yo, $c['id']]);
        registrarBitacora($pdo, $yo, $nuevo === 'activa' ? 'activar_llave' : 'revocar_llave', null, null,
                          '«' . $c['nombre'] . '» de ' . $c['dueno'], null, 'exitoso');
        asegurarEsquemaNotif($pdo);
        crearAviso($pdo, (int)$c['id_usuario'], 'sistema', $nuevo === 'activa' ? 'Tu llave fue activada' : 'Tu llave fue revocada',
                   '«' . $c['nombre'] . '» ' . ($nuevo === 'activa' ? 'ya sirve para entrar y autorizar acciones críticas.' : 'ya no puede usarse.'),
                   'seguridad.php', 'llave-estado-' . $c['id'] . '-' . time());
        jsonSalir(['ok' => true]);
    }
}
jsonSalir(['ok' => false, 'error' => 'Operación desconocida.'], 400);
