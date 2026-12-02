<?php
/* Compatibilidad con PHP 7.4 (algunos hostings gratuitos aún lo usan) */
if (!function_exists('str_starts_with')) { function str_starts_with($h, $n) { return $n === '' || strncmp($h, $n, strlen($n)) === 0; } }
if (!function_exists('str_ends_with'))   { function str_ends_with($h, $n)   { return $n === '' || substr($h, -strlen($n)) === $n; } }
if (!function_exists('str_contains'))    { function str_contains($h, $n)    { return $n === '' || strpos($h, $n) !== false; } }

/* Funciones compartidas por todas las páginas del módulo de pagarés */

const MESES = ['', 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio',
               'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

/* Respaldo por si el hosting no tiene la extensión mbstring */
if (!function_exists('mb_strlen')) {
    function mb_strlen($texto): int
    {
        return (int)preg_match_all('/./su', (string)$texto);
    }
}

/** Escapa texto para imprimirlo de forma segura en HTML. */
function e($valor): string
{
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirigir(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function dinero($n): string
{
    return '$' . number_format((float)$n, 2);
}

function plural(int $n, string $uno, string $varios): string
{
    return $n . ' ' . ($n === 1 ? $uno : $varios);
}

/** Convierte "1,500.50" o "1500.5" en float. Devuelve 0 si no es un número. */
function parseMonto($texto): float
{
    $limpio = str_replace([',', '$', ' '], '', (string)$texto);
    return is_numeric($limpio) ? round((float)$limpio, 2) : 0.0;
}

/** Fecha 'Y-m-d' válida (y real, p. ej. rechaza 2026-02-31). */
function fechaValida($texto): bool
{
    $d = DateTime::createFromFormat('Y-m-d', (string)$texto);
    return $d && $d->format('Y-m-d') === $texto;
}

/** Suma meses a una fecha sin saltarse de mes (31 ene + 1 mes = 28/29 feb). */
function sumarMeses(string $fecha, int $meses): string
{
    $d = new DateTime($fecha);
    $dia = (int)$d->format('j');
    $d->modify('first day of this month')->modify("+$meses month");
    $d->setDate((int)$d->format('Y'), (int)$d->format('n'), min($dia, (int)$d->format('t')));
    return $d->format('Y-m-d');
}

/** Mensajes cortos que se muestran tras guardar (se pasan como ?ok=codigo). */
function mensajeAviso(?string $codigo): string
{
    static $mensajes = [
        'exp_creado'        => 'Expediente creado.',
        'exp_eliminado'     => 'Expediente eliminado.',
        'cli_creado'        => 'Deudor guardado.',
        'cli_actualizado'   => 'Datos del deudor actualizados.',
        'cli_eliminado'     => 'Deudor eliminado.',
        'pagares_guardados' => 'Pagarés guardados. Ya puedes imprimirlos.',
        'ajustes'           => 'Ajustes guardados.',
        'no_existe'         => 'Ese expediente o deudor ya no existe (quizá se eliminó). Te regresamos a la lista.',
    ];
    return $mensajes[$codigo] ?? '';
}

/* ---------------------------- Ajustes (tabla configuracion) ---------------------------- */

function ajustes(PDO $pdo): array
{
    $base = ['beneficiario' => '', 'lugar_defecto' => '', 'interes_moratorio' => '3.5'];
    foreach ($pdo->query('SELECT clave, valor FROM configuracion') as $fila) {
        $base[$fila['clave']] = $fila['valor'];
    }
    return $base;
}

function guardarAjuste(PDO $pdo, string $clave, string $valor): void
{
    $pdo->prepare('INSERT INTO configuracion (clave, valor) VALUES (?, ?)
                   ON DUPLICATE KEY UPDATE valor = VALUES(valor)')->execute([$clave, $valor]);
}

/* ---------------------------- Validación de deudores ---------------------------- */

/** Devuelve [errores, datos limpios] para el formulario de deudor. */
function validarDeudor(array $in): array
{
    $d = [
        'nombre_completo' => trim(preg_replace('/\s+/', ' ', $in['nombre_completo'] ?? '')),
        'domicilio'       => trim($in['domicilio'] ?? ''),
        'poblacion'       => trim($in['poblacion'] ?? ''),
        'telefono'        => trim($in['telefono'] ?? ''),
    ];
    $err = [];
    // Nombre y al menos un apellido; acepta acentos, ñ, puntos, guiones y apóstrofos
    if (!preg_match("/^\p{L}[\p{L}.'’\-]*(?: \p{L}[\p{L}.'’\-]*)+$/u", $d['nombre_completo'])) {
        $err[] = 'Escribe el nombre completo (nombre y al menos un apellido), solo con letras.';
    } elseif (mb_strlen($d['nombre_completo']) > 150) {
        $err[] = 'El nombre es demasiado largo (máximo 150 caracteres).';
    }
    if ($d['domicilio'] === '' || mb_strlen($d['domicilio']) > 255) {
        $err[] = 'Escribe el domicilio (máximo 255 caracteres).';
    }
    if ($d['poblacion'] === '' || mb_strlen($d['poblacion']) > 120) {
        $err[] = 'Escribe la población (máximo 120 caracteres).';
    }
    if (mb_strlen($d['telefono']) > 30) {
        $err[] = 'El teléfono es demasiado largo.';
    }
    return [$err, $d];
}

/* ---------------------------- Cantidad con letra ---------------------------- */

function letrasMenorMil(int $n): string
{
    static $u = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ',
        'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISEIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE',
        'VEINTE', 'VEINTIUN', 'VEINTIDOS', 'VEINTITRES', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISEIS',
        'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE'];
    static $d = [3 => 'TREINTA', 4 => 'CUARENTA', 5 => 'CINCUENTA', 6 => 'SESENTA',
        7 => 'SETENTA', 8 => 'OCHENTA', 9 => 'NOVENTA'];
    static $c = [1 => 'CIENTO', 2 => 'DOSCIENTOS', 3 => 'TRESCIENTOS', 4 => 'CUATROCIENTOS',
        5 => 'QUINIENTOS', 6 => 'SEISCIENTOS', 7 => 'SETECIENTOS', 8 => 'OCHOCIENTOS', 9 => 'NOVECIENTOS'];

    if ($n === 100) return 'CIEN';
    $texto = '';
    if ($n >= 100) {
        $texto = $c[intdiv($n, 100)];
        $n %= 100;
    }
    if ($n > 0) {
        if ($n < 30) {
            $resto = $u[$n];
        } else {
            $resto = $d[intdiv($n, 10)] . ($n % 10 ? ' Y ' . $u[$n % 10] : '');
        }
        $texto = trim($texto . ' ' . $resto);
    }
    return $texto;
}

function letrasEntero(int $n): string
{
    if ($n === 0) return 'CERO';
    $partes = [];
    $millones = intdiv($n, 1000000);
    $miles    = intdiv($n % 1000000, 1000);
    $unidades = $n % 1000;

    if ($millones > 0) {
        $partes[] = $millones === 1 ? 'UN MILLON' : letrasEntero($millones) . ' MILLONES';
    }
    if ($miles > 0) {
        $partes[] = $miles === 1 ? 'MIL' : letrasMenorMil($miles) . ' MIL';
    }
    if ($unidades > 0) {
        $partes[] = letrasMenorMil($unidades);
    }
    return implode(' ', $partes);
}

/** 1250.5 → "MIL DOSCIENTOS CINCUENTA PESOS 50/100 M.N." */
function numeroALetras($importe): string
{
    $centavosTotales = (int)round(((float)$importe) * 100);
    $enteros  = intdiv($centavosTotales, 100);
    $centavos = $centavosTotales % 100;

    if ($enteros > 0 && $enteros % 1000000 === 0) {
        $moneda = 'DE PESOS';          // "UN MILLON DE PESOS"
    } else {
        $moneda = $enteros === 1 ? 'PESO' : 'PESOS';
    }
    return letrasEntero($enteros) . ' ' . $moneda . ' ' . sprintf('%02d', $centavos) . '/100 M.N.';
}

/* ---------------------------- Sesión (innovación de autenticación) ----------------------------
   Todas las páginas incluyen este archivo, así que aquí se exige la sesión.
   Las páginas públicas (login.php) definen PAGINA_PUBLICA antes de incluirlo. */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/iconos.php';
if (!defined('PAGINA_PUBLICA')) {
    $usuario = requerirSesion($pdo);
}
