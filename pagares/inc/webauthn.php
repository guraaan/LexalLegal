<?php
/* ==========================================================================
   Verificador WebAuthn / FIDO2 en PHP puro (sin dependencias, sin costo).
   Basado en la especificación W3C Web Authentication Level 2.
   - Algoritmos: ES256 (-7, la mayoría de passkeys y YubiKey) y RS256 (-257, Windows Hello).
   - Se solicita attestation "none": no se valida el fabricante del autenticador,
     solo la posesión de la clave privada (suficiente para inicio de sesión).
   - Nunca recibe ni guarda datos biométricos: la huella o el rostro se verifican
     dentro del dispositivo; el servidor solo ve una firma y la bandera UV.
   ========================================================================== */

final class WebAuthnError extends RuntimeException {}

function b64u_enc(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

function b64u_dec(string $txt): string
{
    $r = base64_decode(strtr($txt, '-_', '+/') . str_repeat('=', (4 - strlen($txt) % 4) % 4), true);
    if ($r === false) throw new WebAuthnError('Dato base64url inválido.');
    return $r;
}

function webauthnRpId(): string
{
    if (WEBAUTHN_RP_ID !== '') return WEBAUTHN_RP_ID;
    return strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
}

function webauthnOrigen(): string
{
    return (esHttps() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
}

/* ---------------------------- CBOR mínimo (RFC 8949) ---------------------------- */
final class Cbor
{
    private string $d; private int $p = 0;
    private function __construct(string $d) { $this->d = $d; }

    /** Decodifica el primer elemento; $usados = bytes consumidos. */
    public static function decodificar(string $datos, ?int &$usados = null)
    {
        $c = new self($datos);
        $v = $c->item();
        $usados = $c->p;
        return $v;
    }

    private function leer(int $n): string
    {
        if ($this->p + $n > strlen($this->d)) throw new WebAuthnError('CBOR truncado.');
        $s = substr($this->d, $this->p, $n); $this->p += $n; return $s;
    }

    private function longitud(int $info): int
    {
        if ($info < 24) return $info;
        if ($info === 24) return ord($this->leer(1));
        if ($info === 25) return unpack('n', $this->leer(2))[1];
        if ($info === 26) return unpack('N', $this->leer(4))[1];
        if ($info === 27) return unpack('J', $this->leer(8))[1];
        throw new WebAuthnError('CBOR de longitud indefinida no soportado.');
    }

    private function item()
    {
        $b = ord($this->leer(1));
        $tipo = $b >> 5; $info = $b & 0x1f;
        switch ($tipo) {
            case 0: return $this->longitud($info);
            case 1: return -1 - $this->longitud($info);
            case 2: return ['_bytes' => $this->leer($this->longitud($info))];
            case 3: return $this->leer($this->longitud($info));
            case 4: $n = $this->longitud($info); $a = []; for ($i = 0; $i < $n; $i++) $a[] = $this->item(); return $a;
            case 5: $n = $this->longitud($info); $m = [];
                    for ($i = 0; $i < $n; $i++) { $k = $this->item(); $k = is_array($k) ? $k['_bytes'] : $k; $m[$k] = $this->item(); }
                    return $m;
            case 6: $this->longitud($info); return $this->item();          // etiquetas: se ignoran
            case 7:
                if ($info === 20) return false;
                if ($info === 21) return true;
                if ($info === 22 || $info === 23) return null;
                if ($info === 25) { $this->leer(2); return 0.0; }
                if ($info === 26) return unpack('G', $this->leer(4))[1];
                if ($info === 27) return unpack('E', $this->leer(8))[1];
        }
        throw new WebAuthnError('Elemento CBOR no soportado.');
    }
}

function cborBytes($v): string
{
    if (!is_array($v) || !isset($v['_bytes'])) throw new WebAuthnError('Se esperaba una cadena de bytes.');
    return $v['_bytes'];
}

/* ---------------------------- DER / PEM ---------------------------- */
function derLongitud(int $n): string
{
    if ($n < 0x80) return chr($n);
    $s = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($s)) . $s;
}
function der(int $etiqueta, string $contenido): string { return chr($etiqueta) . derLongitud(strlen($contenido)) . $contenido; }
function derEntero(string $bin): string
{
    $bin = ltrim($bin, "\0");
    if ($bin === '' || (ord($bin[0]) & 0x80)) $bin = "\0" . $bin;
    return der(0x02, $bin);
}
function pem(string $der): string
{
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Convierte una clave COSE (mapa CBOR) en PEM. Devuelve [pem, alg]. */
function coseAPem(array $k): array
{
    $kty = $k[1] ?? null; $alg = $k[3] ?? null;
    if ($kty === 2 && $alg === -7) {                                  // EC2 P-256
        if (($k[-1] ?? null) !== 1) throw new WebAuthnError('Curva no soportada.');
        $x = cborBytes($k[-2]); $y = cborBytes($k[-3]);
        if (strlen($x) !== 32 || strlen($y) !== 32) throw new WebAuthnError('Clave EC inválida.');
        $algId = der(0x30, der(0x06, hex2bin('2a8648ce3d0201')) . der(0x06, hex2bin('2a8648ce3d030107')));
        return [pem(der(0x30, $algId . der(0x03, "\0\x04" . $x . $y))), -7];
    }
    if ($kty === 3 && $alg === -257) {                                // RSA
        $n = cborBytes($k[-1]); $e = cborBytes($k[-2]);
        $algId = der(0x30, der(0x06, hex2bin('2a864886f70d010101')) . der(0x05, ''));
        $rsa = der(0x30, derEntero($n) . derEntero($e));
        return [pem(der(0x30, $algId . der(0x03, "\0" . $rsa))), -257];
    }
    throw new WebAuthnError('Tipo de clave no soportado (se aceptan ES256 y RS256).');
}

/* ---------------------------- authenticatorData ---------------------------- */
function leerAuthData(string $a): array
{
    if (strlen($a) < 37) throw new WebAuthnError('authenticatorData demasiado corto.');
    $r = [
        'rpIdHash' => substr($a, 0, 32),
        'flags'    => ord($a[32]),
        'contador' => unpack('N', substr($a, 33, 4))[1],
    ];
    $r['UP'] = (bool)($r['flags'] & 0x01);
    $r['UV'] = (bool)($r['flags'] & 0x04);
    if ($r['flags'] & 0x40) {                                         // AT: datos de credencial
        if (strlen($a) < 55) throw new WebAuthnError('Datos de credencial incompletos.');
        $r['aaguid'] = substr($a, 37, 16);
        $len = unpack('n', substr($a, 53, 2))[1];
        $r['credId'] = substr($a, 55, $len);
        $r['cose'] = Cbor::decodificar(substr($a, 55 + $len));
    }
    return $r;
}

function revisarClientData(string $json, string $tipo, string $reto): void
{
    $c = json_decode($json, true);
    if (!is_array($c)) throw new WebAuthnError('clientDataJSON inválido.');
    if (($c['type'] ?? '') !== $tipo) throw new WebAuthnError('Tipo de operación incorrecto.');
    if (!hash_equals($reto, (string)($c['challenge'] ?? ''))) throw new WebAuthnError('El reto no coincide (¿expiró?).');
    if (($c['origin'] ?? '') !== webauthnOrigen()) throw new WebAuthnError('Origen no permitido: ' . ($c['origin'] ?? ''));
}

function aaguidTexto(string $b): string
{
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}

/** Verifica la respuesta de navigator.credentials.create(). */
function webauthnVerificarRegistro(string $clientDataB64, string $attObjB64, string $reto): array
{
    $clientData = b64u_dec($clientDataB64);
    revisarClientData($clientData, 'webauthn.create', $reto);
    $att = Cbor::decodificar(b64u_dec($attObjB64));
    if (!is_array($att) || !isset($att['authData'])) throw new WebAuthnError('attestationObject inválido.');
    $ad = leerAuthData(cborBytes($att['authData']));
    if (!hash_equals(hash('sha256', webauthnRpId(), true), $ad['rpIdHash'])) throw new WebAuthnError('El dominio (RP ID) no coincide.');
    if (!$ad['UP']) throw new WebAuthnError('No se confirmó la presencia del usuario.');
    if (empty($ad['credId']) || !is_array($ad['cose'] ?? null)) throw new WebAuthnError('La llave no devolvió una credencial.');
    [$pem, $alg] = coseAPem($ad['cose']);
    return [
        'credential_id' => b64u_enc($ad['credId']),
        'pem' => $pem, 'alg' => $alg, 'contador' => $ad['contador'],
        'aaguid' => aaguidTexto($ad['aaguid']), 'uv' => $ad['UV'],
    ];
}

/** Verifica la respuesta de navigator.credentials.get(). Devuelve el contador nuevo. */
function webauthnVerificarFirma(array $cred, string $clientDataB64, string $authDataB64, string $firmaB64, string $reto): int
{
    $clientData = b64u_dec($clientDataB64);
    revisarClientData($clientData, 'webauthn.get', $reto);
    $authData = b64u_dec($authDataB64);
    $ad = leerAuthData($authData);
    if (!hash_equals(hash('sha256', webauthnRpId(), true), $ad['rpIdHash'])) throw new WebAuthnError('El dominio (RP ID) no coincide.');
    if (!$ad['UP']) throw new WebAuthnError('No se confirmó la presencia del usuario.');
    $ok = openssl_verify($authData . hash('sha256', $clientData, true), b64u_dec($firmaB64), $cred['clave_publica'], OPENSSL_ALGO_SHA256);
    if ($ok !== 1) throw new WebAuthnError('La firma no es válida.');
    $viejo = (int)$cred['contador'];
    if ($ad['contador'] !== 0 || $viejo !== 0) {
        if ($ad['contador'] <= $viejo) throw new WebAuthnError('Contador de la llave inválido: posible copia de la credencial.');
    }
    return $ad['contador'];
}
