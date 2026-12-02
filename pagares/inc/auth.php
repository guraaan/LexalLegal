<?php
/* ==========================================================================
   Sesión de usuario compartida por todo el módulo (pagarés, WhatsApp, voz).
   - Cookie de sesión HttpOnly + SameSite=Lax (+ Secure con https).
   - Las peticiones POST se rechazan si vienen de otro origen (protección CSRF).
   - Las APIs JSON además exigen la cabecera X-CSRF.
   ========================================================================== */
require_once __DIR__ . '/../config_integraciones.php';

const SESION_INACTIVIDAD = 60 * 60 * 8;   // 8 horas sin actividad → cerrar sesión

function esHttps(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function iniciarSesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('lexa_sid');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => esHttps(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
    if (!empty($_SESSION['uid'])) {
        if (time() - ($_SESSION['ultimo'] ?? 0) > SESION_INACTIVIDAD) {
            cerrarSesion();
            session_start();
        } else {
            $_SESSION['ultimo'] = time();
        }
    }
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function cerrarSesion(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function csrfToken(): string { return $_SESSION['csrf'] ?? ''; }

function csrfCampo(): string
{
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES) . '">';
}

/** El navegador envía Origin en todos los POST modernos: debe coincidir con este sitio. */
function origenValido(): bool
{
    $origen = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origen === '') {
        $ref = $_SERVER['HTTP_REFERER'] ?? '';
        if ($ref === '') return true;                 // navegadores antiguos; la cookie Lax sigue protegiendo
        $p = parse_url($ref);
        $origen = ($p['scheme'] ?? '') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    return $origen === 'https://' . $host || $origen === 'http://' . $host;
}

function verificarPost(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    $tokenOk = isset($_POST['csrf']) ? hash_equals(csrfToken(), (string)$_POST['csrf']) : true;
    if (!origenValido() || !$tokenOk) {
        http_response_code(403);
        exit('Solicitud rechazada por seguridad. Recarga la página e inténtalo de nuevo.');
    }
}

/** Para endpoints JSON: sesión + método + cabecera X-CSRF. Devuelve el usuario. */
function apiUsuario(PDO $pdo, bool $soloPost = true): array
{
    iniciarSesion();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $u = usuarioActual($pdo);
    if (!$u) jsonSalir(['ok' => false, 'error' => 'Tu sesión terminó. Vuelve a entrar.'], 401);
    if ($soloPost && $_SERVER['REQUEST_METHOD'] !== 'POST') jsonSalir(['ok' => false, 'error' => 'Método no permitido.'], 405);
    if ($_SERVER['REQUEST_METHOD'] === 'POST'
        && (!origenValido() || !hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_CSRF'] ?? '')))) {
        jsonSalir(['ok' => false, 'error' => 'Solicitud rechazada por seguridad. Recarga la página.'], 403);
    }
    return $u;
}

function jsonSalir(array $datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function entradaJson(): array
{
    $d = json_decode(file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
}

function usuarioActual(PDO $pdo): ?array
{
    static $cache = null;
    if ($cache !== null) return $cache ?: null;
    if (empty($_SESSION['uid'])) { $cache = []; return null; }
    $st = $pdo->prepare('SELECT id, nombre, correo, rol, guardar_dictados FROM usuarios WHERE id = ? AND activo = 1');
    $st->execute([(int)$_SESSION['uid']]);
    $cache = $st->fetch() ?: [];
    return $cache ?: null;
}

/** Inicia sesión para un usuario ya verificado (contraseña o WebAuthn). */
function entrarComo(PDO $pdo, int $idUsuario, string $metodo): void
{
    session_regenerate_id(true);                      // evita fijación de sesión
    $_SESSION['uid'] = $idUsuario;
    $_SESSION['metodo'] = $metodo;
    $_SESSION['ultimo'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE usuarios SET ultimo_acceso = NOW() WHERE id = ?')->execute([$idUsuario]);
    registrarAcceso($pdo, $idUsuario, null, $metodo, true);
}

function registrarAcceso(PDO $pdo, ?int $id, ?string $correo, string $metodo, bool $exito): void
{
    try {
        $pdo->prepare('INSERT INTO accesos (id_usuario, correo, metodo, exito, ip) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $correo, $metodo, $exito ? 1 : 0, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (PDOException $e) { /* no crítico */ }
}

/** Límite simple contra fuerza bruta: 8 intentos fallidos por IP en 15 minutos. */
function demasiadosIntentos(PDO $pdo): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM accesos WHERE ip = ? AND exito = 0 AND fecha > (NOW() - INTERVAL 15 MINUTE)');
    $st->execute([$_SERVER['REMOTE_ADDR'] ?? '']);
    return (int)$st->fetchColumn() >= 8;
}

function hayUsuarios(PDO $pdo): bool
{
    return (int)$pdo->query('SELECT COUNT(*) FROM usuarios')->fetchColumn() > 0;
}

/** Comprueba que se importó base_de_datos.sql (tablas nuevas). */
function esquemaListo(PDO $pdo): bool
{
    try { $pdo->query('SELECT 1 FROM usuarios LIMIT 1'); return true; }
    catch (PDOException $e) { return false; }
}

function pantallaFaltaEsquema(): void
{
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Falta actualizar la base de datos</title></head><body style="font-family:system-ui,sans-serif;max-width:34rem;margin:3rem auto;padding:0 1.2rem;line-height:1.6">'
       . '<h1 style="font-size:1.4rem">Falta actualizar la base de datos</h1>'
       . '<p>Importa <b>pagares/base_de_datos.sql</b> en phpMyAdmin. No borra tus expedientes: solo agrega las tablas de usuarios, seguridad y WhatsApp.</p>'
       . '</body></html>';
    exit;
}

/** Protege una página HTML: sin sesión → login.php */
function requerirSesion(PDO $pdo): array
{
    iniciarSesion();
    if (!esquemaListo($pdo)) pantallaFaltaEsquema();
    $u = usuarioActual($pdo);
    if (!$u) {
        $volver = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        header('Location: login.php?volver=' . rawurlencode($volver . ($qs ? '?' . $qs : '')));
        exit;
    }
    verificarPost();
    header('Cache-Control: private, no-store');
    return $u;
}

function esAdmin(?array $u): bool { return $u && $u['rol'] === 'admin'; }

/** Solo permite volver a páginas locales del módulo (evita redirecciones abiertas). */
function destinoSeguro(string $volver): string
{
    return preg_match('/^[a-z_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $volver) && !str_starts_with($volver, 'login.php')
        ? $volver : 'index.php';
}
