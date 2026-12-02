<?php
/* ==========================================================================
   Innovación: llave físico-digital (WebAuthn / FIDO2) para ACCIONES CRÍTICAS.
   - Cada llave nueva queda «Pendiente» hasta que un administrador la activa.
   - Solo las llaves «Activas» sirven para entrar y para autorizar acciones.
   - Acciones críticas sobre un pagaré: liquidar, reabrir, cancelar, condonar
     intereses y registrar dación en pago. Cada una exige tocar la llave (o huella/
     rostro del dispositivo registrado) y queda en la bitácora de auditoría con la
     llave usada, la IP y el resultado.
   ========================================================================== */

const ACCIONES_CRITICAS = [
    'liquidar' => ['titulo' => 'Marcar como pagado',        'desde' => ['vigente'],                       'a' => 'pagado',  'pide' => null],
    'reabrir'  => ['titulo' => 'Reabrir pagaré',            'desde' => ['pagado', 'cancelado', 'dacion'], 'a' => 'vigente', 'pide' => 'Motivo de la reapertura'],
    'cancelar' => ['titulo' => 'Cancelar pagaré',           'desde' => ['vigente'],                       'a' => 'cancelado','pide' => 'Motivo de la cancelación'],
    'condonar' => ['titulo' => 'Condonar intereses',        'desde' => ['vigente'],                       'a' => null,      'pide' => 'Motivo de la condonación'],
    'dacion'   => ['titulo' => 'Registrar dación en pago',  'desde' => ['vigente'],                       'a' => 'dacion',  'pide' => 'Bien recibido en pago (descripción)'],
];

const ESTATUS_PAGARE = ['vigente' => 'Vigente', 'pagado' => 'Pagado', 'cancelado' => 'Cancelado', 'dacion' => 'Dación en pago'];

function columnaExiste(PDO $pdo, string $tabla, string $col): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$tabla, $col]);
    return (int)$st->fetchColumn() > 0;
}

/** Agrega columnas y tablas nuevas en bases creadas con versiones anteriores. */
function asegurarEsquemaLlaves(PDO $pdo): void
{
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        if (!columnaExiste($pdo, 'credenciales_webauthn', 'estado')) {
            $pdo->exec("ALTER TABLE credenciales_webauthn
                ADD COLUMN estado ENUM('pendiente','activa','revocada') NOT NULL DEFAULT 'pendiente' AFTER aaguid,
                ADD COLUMN revisada_por INT DEFAULT NULL AFTER estado,
                ADD COLUMN revisada_en DATETIME DEFAULT NULL AFTER revisada_por");
            $pdo->exec("UPDATE credenciales_webauthn SET estado = 'activa'");   // las que ya existían siguen funcionando
        }
        if (!columnaExiste($pdo, 'pagares', 'estatus')) {
            $pdo->exec("ALTER TABLE pagares
                ADD COLUMN estatus ENUM('vigente','pagado','cancelado','dacion') NOT NULL DEFAULT 'vigente',
                ADD COLUMN interes_condonado TINYINT(1) NOT NULL DEFAULT 0,
                ADD COLUMN nota_estatus VARCHAR(255) DEFAULT NULL,
                ADD COLUMN fecha_estatus DATETIME DEFAULT NULL");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS bitacora_auditoria (
            id INT AUTO_INCREMENT PRIMARY KEY,
            id_usuario INT DEFAULT NULL,
            accion VARCHAR(30) NOT NULL,
            id_cliente INT DEFAULT NULL,
            numero_pagare INT DEFAULT NULL,
            detalle VARCHAR(255) DEFAULT NULL,
            id_credencial INT DEFAULT NULL,
            credencial_nombre VARCHAR(80) DEFAULT NULL,
            ip VARCHAR(45) DEFAULT NULL,
            navegador VARCHAR(160) DEFAULT NULL,
            resultado ENUM('exitoso','fallido','cancelado','denegado') NOT NULL,
            creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_bit_fecha (creado),
            INDEX idx_bit_cliente (id_cliente),
            CONSTRAINT fk_bit_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE SET NULL,
            CONSTRAINT fk_bit_cred FOREIGN KEY (id_credencial) REFERENCES credenciales_webauthn(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (PDOException $e) { /* sin permiso ALTER: importar base_de_datos_completa.sql */ }
}

function registrarBitacora(PDO $pdo, ?int $idUsuario, string $accion, ?int $idCliente, ?int $numero, ?string $detalle,
                           ?array $cred, string $resultado): void
{
    $pdo->prepare('INSERT INTO bitacora_auditoria (id_usuario, accion, id_cliente, numero_pagare, detalle, id_credencial,
                   credencial_nombre, ip, navegador, resultado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$idUsuario, $accion, $idCliente, $numero, $detalle ? mb_substr($detalle, 0, 255) : null,
                   $cred['id'] ?? null, $cred['nombre'] ?? null, $_SERVER['REMOTE_ADDR'] ?? null,
                   mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 160), $resultado]);
}

/** Datos del pagaré con su estado calculado (vencido = vigente con fecha pasada). */
function pagareConEstado(PDO $pdo, int $idPagare): ?array
{
    $st = $pdo->prepare('SELECT p.*, c.nombre_completo, c.id_expediente FROM pagares p JOIN clientes_deudores c ON c.id = p.id_cliente WHERE p.id = ?');
    $st->execute([$idPagare]);
    $p = $st->fetch();
    if (!$p) return null;
    $p['vencido'] = $p['estatus'] === 'vigente' && $p['fecha_vencimiento'] < date('Y-m-d');
    return $p;
}

function descripcionPagare(array $p): string
{
    return 'Pagaré ' . $p['numero_pagare'] . '/' . $p['total_pagares'] . ' de ' . $p['nombre_completo'] . ' por ' . dinero($p['bueno_por']);
}

/** ¿Se puede aplicar la acción al pagaré en su estado actual? Devuelve el motivo si no. */
function validarAccion(string $accion, array $p): ?string
{
    $def = ACCIONES_CRITICAS[$accion] ?? null;
    if (!$def) return 'Acción desconocida.';
    if (!in_array($p['estatus'], $def['desde'], true)) {
        return 'No se puede «' . $def['titulo'] . '» un pagaré en estado ' . ESTATUS_PAGARE[$p['estatus']] . '.';
    }
    if ($accion === 'condonar' && (int)$p['interes_condonado']) return 'Los intereses de este pagaré ya están condonados.';
    return null;
}

/** Aplica la acción (después de verificar la llave). */
function aplicarAccion(PDO $pdo, string $accion, array $p, string $nota): void
{
    $def = ACCIONES_CRITICAS[$accion];
    if ($accion === 'condonar') {
        $pdo->prepare('UPDATE pagares SET interes_condonado = 1, nota_estatus = ?, fecha_estatus = NOW() WHERE id = ?')
            ->execute([$nota ?: null, $p['id']]);
        return;
    }
    $pdo->prepare('UPDATE pagares SET estatus = ?, nota_estatus = ?, fecha_estatus = NOW() WHERE id = ? AND estatus = ?')
        ->execute([$def['a'], $nota ?: null, $p['id'], $p['estatus']]);
}
