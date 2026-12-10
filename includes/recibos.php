<?php
/**
 * Recibos y comprobantes de pago de CLINOVA.
 *
 *  - Cliente   (REC-AAAAMMDD-0001): recibo que CLINOVA entrega al cliente cuando paga
 *                                   una venta (total o abono).
 *  - Proveedor (CPP-AAAAMMDD-0001): comprobante de un pago (abono) a un proveedor.
 *                                   Un pago repartido entre varios productos de la
 *                                   compra es UN solo comprobante.
 *  - Caja      (VCC- / ICC-):       vale de gasto o recibo de ingreso de Caja Chica.
 *
 * La tabla `recibos` guarda una copia de los datos del pago (persona, monto,
 * saldos...) para que el recibo se pueda reimprimir igual aunque cambie la venta.
 * Las tablas y columnas se crean solas la primera vez (como el resto del sistema).
 */

require_once __DIR__ . '/functions.php';

const RECIBO_PREFIJOS = [
    'Cliente'     => 'REC',
    'Proveedor'   => 'CPP',
    'CajaEgreso'  => 'VCC',
    'CajaIngreso' => 'ICC',
];

const FORMAS_PAGO_RECIBO = ['Efectivo', 'Transferencia', 'Depósito', 'Tarjeta', 'Cheque'];

/** Crea la tabla de recibos y las columnas que la enlazan (antes de cualquier transacción). */
function asegurarTablaRecibos(PDO $conn): void {
    static $hecho = false;
    if ($hecho) return;
    $conn->exec("CREATE TABLE IF NOT EXISTS `recibos` (
        `id_recibo` INT NOT NULL AUTO_INCREMENT,
        `numero_recibo` VARCHAR(30) NOT NULL,
        `tipo` ENUM('Cliente','Proveedor','Caja') NOT NULL,
        `id_pedido` INT NULL,
        `referencia_compra` VARCHAR(50) NULL,
        `id_movimiento` INT NULL,
        `id_sucursal` INT NULL,
        `persona` VARCHAR(200) NOT NULL DEFAULT '',
        `persona_telefono` VARCHAR(30) NULL,
        `concepto` VARCHAR(255) NOT NULL DEFAULT '',
        `documento` VARCHAR(150) NULL,
        `monto` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `forma_pago` VARCHAR(30) NOT NULL DEFAULT 'Efectivo',
        `referencia_pago` VARCHAR(100) NULL,
        `fecha_pago` DATE NOT NULL,
        `total_documento` DECIMAL(10,2) NULL,
        `saldo_anterior` DECIMAL(10,2) NULL,
        `saldo_posterior` DECIMAL(10,2) NULL,
        `observaciones` VARCHAR(255) NULL,
        `id_usuario` INT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_recibo`),
        UNIQUE KEY `uq_numero_recibo` (`numero_recibo`),
        KEY `idx_recibo_pedido` (`id_pedido`),
        KEY `idx_recibo_compra` (`referencia_compra`),
        KEY `idx_recibo_mov` (`id_movimiento`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    asegurarColumnas($conn, 'abonos_compras', ['id_recibo' => "INT NULL DEFAULT NULL"]);
    asegurarColumnas($conn, 'caja_chica', ['persona' => "VARCHAR(150) NULL DEFAULT NULL"]);
    $hecho = true;
}

/** Siguiente número para el día: PREFIJO-AAAAMMDD-0001 (dentro de la transacción). */
function generarNumeroRecibo(PDO $conn, string $clave): string {
    $prefijo = RECIBO_PREFIJOS[$clave] ?? 'REC';
    $hoy = (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('Ymd');
    $base = $prefijo . '-' . $hoy . '-';
    $stmt = $conn->prepare("SELECT numero_recibo FROM recibos WHERE numero_recibo LIKE ? ORDER BY numero_recibo DESC LIMIT 1 FOR UPDATE");
    $stmt->execute([$base . '%']);
    $ultimo = $stmt->fetchColumn();
    $n = $ultimo ? ((int) substr($ultimo, -4)) + 1 : 1;
    return $base . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
}

function insertarRecibo(PDO $conn, string $claveNumero, array $r): int {
    $r['numero_recibo'] = generarNumeroRecibo($conn, $claveNumero);
    $cols = ['numero_recibo', 'tipo', 'id_pedido', 'referencia_compra', 'id_movimiento', 'id_sucursal', 'persona',
             'persona_telefono', 'concepto', 'documento', 'monto', 'forma_pago', 'referencia_pago', 'fecha_pago',
             'total_documento', 'saldo_anterior', 'saldo_posterior', 'observaciones', 'id_usuario'];
    $vals = array_map(fn($c) => $r[$c] ?? null, $cols);
    $conn->prepare("INSERT INTO recibos (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")")
         ->execute($vals);
    return (int) $conn->lastInsertId();
}

function fechaHoyGT(): string {
    return (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('Y-m-d');
}

/** Normaliza la forma de pago a la lista de los recibos. */
function normalizarFormaPago(?string $f): string {
    $f = trim((string) $f);
    if ($f === 'COD') return 'Efectivo';
    if (stripos($f, 'tarjeta') === 0) return 'Tarjeta';
    if (stripos($f, 'dep') === 0) return 'Depósito';
    return in_array($f, FORMAS_PAGO_RECIBO, true) ? $f : 'Efectivo';
}

/* =====================================================================
 * VENTAS A CLIENTES
 * ===================================================================== */

/** Documento que identifica a la venta: "VEN-… / COT-…". */
function documentoDePedido(PDO $conn, array $p): string {
    $stmt = $conn->prepare("SELECT numero_venta FROM ventas WHERE id_pedido = ? ORDER BY id_venta DESC LIMIT 1");
    $stmt->execute([$p['id_pedido']]);
    $nv = $stmt->fetchColumn();
    $partes = array_filter([$nv ?: null, $p['cotizacion_numero'] ?? null]);
    return $partes ? implode(' / ', $partes) : ('Pedido #' . $p['id_pedido']);
}

/** Total pagado (con recibo) de un pedido. */
function totalPagadoPedido(PDO $conn, int $idPedido): float {
    $stmt = $conn->prepare("SELECT COALESCE(SUM(monto), 0) FROM recibos WHERE tipo = 'Cliente' AND id_pedido = ?");
    $stmt->execute([$idPedido]);
    return round((float) $stmt->fetchColumn(), 2);
}

/**
 * Registra un pago de cliente (total o abono) y su recibo. Debe llamarse dentro
 * de una transacción y con el pedido bloqueado (SELECT ... FOR UPDATE).
 * Actualiza estado_pago a 'Pagado' cuando el saldo llega a 0, y registra el
 * cobro en formas_pago para los reportes por método de pago.
 *
 * @return array{id_recibo:int, saldo:float, pagado_total:bool}
 */
function registrarPagoCliente(PDO $conn, array $pedido, float $monto, string $formaPago, ?string $referencia,
                              ?string $fecha, int $idUsuario, ?string $observaciones = null): array {
    $total = round((float) $pedido['total'], 2);
    $pagado = totalPagadoPedido($conn, (int) $pedido['id_pedido']);
    $saldoAnterior = round($total - $pagado, 2);
    $monto = round($monto, 2);
    if ($monto <= 0) throw new Exception('El monto debe ser mayor a cero');
    if ($saldoAnterior <= 0.009) throw new Exception('Esta venta ya está pagada por completo');
    if ($monto > $saldoAnterior + 0.009) {
        throw new Exception('El monto (Q' . number_format($monto, 2) . ') es mayor que el saldo pendiente (Q' . number_format($saldoAnterior, 2) . ')');
    }
    $monto = min($monto, $saldoAnterior);
    $saldo = round($saldoAnterior - $monto, 2);
    $forma = normalizarFormaPago($formaPago);
    if (!$fecha || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) $fecha = fechaHoyGT();

    $esAbono = $saldo > 0.009 || $pagado > 0.009;
    $idRecibo = insertarRecibo($conn, 'Cliente', [
        'tipo' => 'Cliente',
        'id_pedido' => (int) $pedido['id_pedido'],
        'id_sucursal' => $pedido['id_sucursal'] ?? null,
        'persona' => $pedido['cliente_nombre'] ?? 'Cliente',
        'persona_telefono' => $pedido['cliente_telefono'] ?? null,
        'concepto' => ($esAbono ? 'Abono a venta' : 'Pago de venta') . ($saldo <= 0.009 && $pagado > 0.009 ? ' (cancela el saldo)' : ''),
        'documento' => documentoDePedido($conn, $pedido),
        'monto' => $monto,
        'forma_pago' => $forma,
        'referencia_pago' => $referencia !== null && trim($referencia) !== '' ? mb_substr(trim($referencia), 0, 100) : null,
        'fecha_pago' => $fecha,
        'total_documento' => $total,
        'saldo_anterior' => $saldoAnterior,
        'saldo_posterior' => $saldo,
        'observaciones' => $observaciones !== null && trim($observaciones) !== '' ? mb_substr(trim($observaciones), 0, 255) : null,
        'id_usuario' => $idUsuario,
    ]);

    // Cobro en formas_pago (reportes por método)
    $stmtV = $conn->prepare("SELECT id_venta FROM ventas WHERE id_pedido = ? ORDER BY id_venta DESC LIMIT 1");
    $stmtV->execute([$pedido['id_pedido']]);
    if ($idVenta = $stmtV->fetchColumn()) {
        $mapa = ['Efectivo' => 'Efectivo', 'Transferencia' => 'Transferencia', 'Depósito' => 'Transferencia',
                 'Tarjeta' => 'Tarjeta Crédito', 'Cheque' => 'Cheque'];
        $stmtN = $conn->prepare("SELECT numero_recibo FROM recibos WHERE id_recibo = ?");
        $stmtN->execute([$idRecibo]);
        $conn->prepare("INSERT INTO formas_pago (id_venta, tipo_pago, monto, referencia) VALUES (?, ?, ?, ?)")
             ->execute([$idVenta, $mapa[$forma], $monto, $stmtN->fetchColumn()]);
    }

    if ($saldo <= 0.009) {
        $conn->prepare("UPDATE pedidos SET estado_pago = 'Pagado' WHERE id_pedido = ?")->execute([$pedido['id_pedido']]);
    }
    return ['id_recibo' => $idRecibo, 'saldo' => $saldo, 'pagado_total' => $saldo <= 0.009];
}

/**
 * Ventas que ya estaban marcadas como pagadas antes de existir los recibos:
 * se les crea su recibo (por el total) la primera vez que se consultan.
 */
function asegurarReciboVentaPagada(PDO $conn, int $idPedido, int $idUsuario): void {
    $stmt = $conn->prepare("SELECT * FROM pedidos WHERE id_pedido = ?");
    $stmt->execute([$idPedido]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$p || $p['estado_pago'] !== 'Pagado' || ($p['es_cotizacion'] && $p['estado_pedido'] !== 'Completado')) return;
    $pagado = totalPagadoPedido($conn, $idPedido);
    $falta = round((float) $p['total'] - $pagado, 2);
    if ($falta <= 0.009) return;
    $conn->beginTransaction();
    try {
        $fecha = fechaGT($p['fecha_pedido'], 'Y-m-d') ?: fechaHoyGT();
        insertarRecibo($conn, 'Cliente', [
            'tipo' => 'Cliente', 'id_pedido' => $idPedido, 'id_sucursal' => $p['id_sucursal'],
            'persona' => $p['cliente_nombre'], 'persona_telefono' => $p['cliente_telefono'],
            'concepto' => $pagado > 0.009 ? 'Pago del saldo de la venta' : 'Pago de venta',
            'documento' => documentoDePedido($conn, $p), 'monto' => $falta,
            'forma_pago' => normalizarFormaPago($p['metodo_pago']), 'fecha_pago' => $fecha,
            'total_documento' => (float) $p['total'], 'saldo_anterior' => $falta, 'saldo_posterior' => 0,
            'observaciones' => 'Pago registrado antes del sistema de recibos', 'id_usuario' => $idUsuario,
        ]);
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollBack();
        throw $e;
    }
}

/* =====================================================================
 * PAGOS A PROVEEDORES
 * ===================================================================== */

/**
 * Crea el comprobante de un pago a proveedor a partir de las filas de
 * abonos_compras que lo forman (un pago repartido entre productos) y las enlaza.
 * Debe llamarse dentro de una transacción.
 */
function crearComprobanteProveedor(PDO $conn, array $idsAbono, int $idUsuario): int {
    $idsAbono = array_values(array_unique(array_map('intval', $idsAbono)));
    if (!$idsAbono) throw new Exception('Pago no encontrado');
    $in = implode(',', array_fill(0, count($idsAbono), '?'));
    $stmt = $conn->prepare("
        SELECT a.*, c.codigo_referencia, c.proveedor, c.numero_factura, c.tipo_factura
        FROM abonos_compras a JOIN compras c ON c.id_compra = a.id_compra
        WHERE a.id_abono IN ($in) ORDER BY a.id_abono
    ");
    $stmt->execute($idsAbono);
    $abonos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$abonos) throw new Exception('Pago no encontrado');

    $a0 = $abonos[0];
    $ref = (string) ($a0['codigo_referencia'] ?? '');
    $monto = round(array_sum(array_map(fn($a) => (float) $a['monto'], $abonos)), 2);

    // Totales de la compra para mostrar saldo antes y después de este pago
    if ($ref !== '') {
        $stmt = $conn->prepare("SELECT id_compra, total FROM compras WHERE codigo_referencia = ?");
        $stmt->execute([$ref]);
    } else {
        $stmt = $conn->prepare("SELECT id_compra, total FROM compras WHERE id_compra = ?");
        $stmt->execute([$a0['id_compra']]);
    }
    $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $idsCompra = array_map(fn($f) => (int) $f['id_compra'], $filas);
    $totalCompra = round(array_sum(array_map(fn($f) => (float) $f['total'], $filas)), 2);
    $inC = implode(',', array_fill(0, count($idsCompra), '?'));
    $maxId = max($idsAbono);
    $stmt = $conn->prepare("SELECT COALESCE(SUM(monto), 0) FROM abonos_compras WHERE id_compra IN ($inC) AND id_abono < ? AND id_abono NOT IN ($in)");
    $stmt->execute(array_merge($idsCompra, [$maxId], $idsAbono));
    $pagadoAntes = round((float) $stmt->fetchColumn(), 2);
    $saldoAnterior = round($totalCompra - $pagadoAntes, 2);

    // Visitador del proveedor (para la firma de "recibido por")
    $tel = null;
    try {
        $stmt = $conn->prepare("SELECT visitador_nombre, visitador_telefono FROM proveedores WHERE nombre = ?");
        $stmt->execute([$a0['proveedor']]);
        if ($pv = $stmt->fetch(PDO::FETCH_ASSOC)) $tel = $pv['visitador_telefono'] ?? null;
    } catch (Exception $e) { /* sin columnas de visitador */ }

    $stmtSuc = $conn->prepare("SELECT id_sucursal FROM usuarios WHERE id = ?");
    $stmtSuc->execute([$idUsuario]);

    $esContado = stripos((string) $a0['observaciones'], 'Pago al contado') === 0;
    $doc = 'Compra #' . ($ref !== '' ? $ref : $a0['id_compra'])
         . (!empty($a0['numero_factura']) ? ' · ' . $a0['tipo_factura'] . ' ' . $a0['numero_factura'] : '');
    $idRecibo = insertarRecibo($conn, 'Proveedor', [
        'tipo' => 'Proveedor',
        'referencia_compra' => $ref !== '' ? $ref : (string) $a0['id_compra'],
        'id_sucursal' => $stmtSuc->fetchColumn() ?: null,
        'persona' => $a0['proveedor'] ?: 'Proveedor',
        'persona_telefono' => $tel,
        'concepto' => $esContado ? 'Pago al contado de compra' : (round($saldoAnterior - $monto, 2) <= 0.009 ? 'Pago del saldo de compra' : 'Abono a compra'),
        'documento' => $doc,
        'monto' => $monto,
        'forma_pago' => normalizarFormaPago($a0['forma_pago']),
        'referencia_pago' => $a0['referencia'] ?: null,
        'fecha_pago' => $a0['fecha_abono'],
        'total_documento' => $totalCompra,
        'saldo_anterior' => $saldoAnterior,
        'saldo_posterior' => max(0, round($saldoAnterior - $monto, 2)),
        'observaciones' => $esContado ? null : (trim((string) $a0['observaciones']) !== '' ? mb_substr(trim((string) $a0['observaciones']), 0, 255) : null),
        'id_usuario' => $idUsuario,
    ]);
    $conn->prepare("UPDATE abonos_compras SET id_recibo = ? WHERE id_abono IN ($in)")->execute(array_merge([$idRecibo], $idsAbono));
    return $idRecibo;
}

/**
 * Pagos de una compra, agrupados en comprobantes. Los pagos que aún no tienen
 * comprobante (anteriores a este sistema o pagos al contado automáticos) se
 * agrupan por fecha, forma de pago, referencia y momento de registro, y se les
 * crea su comprobante.
 */
function comprobantesDeCompra(PDO $conn, string $ref, int $idUsuario): array {
    // $ref: codigo_referencia de la compra, o "SIN-REF-<id_compra>" para compras antiguas sin referencia
    if (preg_match('/^SIN-REF-(\d+)$/', $ref, $mm)) {
        $filtro = "c.id_compra = ?";
        $param = (int) $mm[1];
    } else {
        $filtro = "c.codigo_referencia = ?";
        $param = $ref;
    }
    $stmt = $conn->prepare("
        SELECT a.* FROM abonos_compras a JOIN compras c ON c.id_compra = a.id_compra
        WHERE $filtro ORDER BY a.id_abono
    ");
    $stmt->execute([$param]);
    $abonos = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sinRecibo = [];
    foreach ($abonos as $a) {
        if (empty($a['id_recibo']) && (float) $a['monto'] > 0) {
            $k = implode('|', [$a['fecha_abono'], $a['forma_pago'], $a['referencia'], $a['observaciones'],
                               substr((string) $a['created_at'], 0, 16), $a['id_usuario']]);
            $sinRecibo[$k][] = (int) $a['id_abono'];
        }
    }
    if ($sinRecibo) {
        $conn->beginTransaction();
        try {
            foreach ($sinRecibo as $ids) crearComprobanteProveedor($conn, $ids, $idUsuario);
            $conn->commit();
        } catch (Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }
    $stmt = $conn->prepare("
        SELECT DISTINCT r.* FROM recibos r
        JOIN abonos_compras a ON a.id_recibo = r.id_recibo
        JOIN compras c ON c.id_compra = a.id_compra
        WHERE r.tipo = 'Proveedor' AND $filtro
        ORDER BY r.fecha_pago DESC, r.id_recibo DESC
    ");
    $stmt->execute([$param]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =====================================================================
 * CAJA CHICA
 * ===================================================================== */

/** Vale (gasto) o recibo (ingreso) de un movimiento de Caja Chica; se crea la primera vez. */
function reciboDeMovimientoCaja(PDO $conn, int $idMovimiento, int $idUsuario): int {
    $stmt = $conn->prepare("SELECT id_recibo FROM recibos WHERE tipo = 'Caja' AND id_movimiento = ? LIMIT 1");
    $stmt->execute([$idMovimiento]);
    if ($id = $stmt->fetchColumn()) return (int) $id;

    $stmt = $conn->prepare("SELECT * FROM caja_chica WHERE id_movimiento = ?");
    $stmt->execute([$idMovimiento]);
    $m = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$m) throw new Exception('Movimiento de caja no encontrado');
    $esIngreso = $m['tipo_movimiento'] === 'Ingreso';

    $conn->beginTransaction();
    try {
        $id = insertarRecibo($conn, $esIngreso ? 'CajaIngreso' : 'CajaEgreso', [
            'tipo' => 'Caja',
            'id_movimiento' => $idMovimiento,
            'id_sucursal' => $m['id_sucursal'],
            'persona' => trim((string) ($m['persona'] ?? '')),
            'concepto' => $m['concepto'],
            'documento' => $m['categoria'],
            'monto' => (float) $m['monto'],
            'forma_pago' => normalizarFormaPago($m['forma_pago']),
            'referencia_pago' => $m['referencia'] ?: null,
            'fecha_pago' => $m['fecha_movimiento'],
            'observaciones' => $esIngreso ? 'Ingreso' : 'Egreso',
            'id_usuario' => $idUsuario,
        ]);
        $conn->commit();
    } catch (Exception $e) {
        $conn->rollBack();
        throw $e;
    }
    return $id;
}

/* =====================================================================
 * LECTURA PARA EL PDF
 * ===================================================================== */

function datosRecibo(PDO $conn, int $idRecibo): array {
    $stmt = $conn->prepare("
        SELECT r.*, s.nombre AS sucursal_nombre, s.direccion_pdf, s.telefono AS suc_telefono, s.telefono2 AS suc_telefono2,
               s.banco, s.cuenta_tipo, s.cuenta_numero,
               CONCAT(COALESCE(u.nombre, ''), ' ', COALESCE(u.apellido, '')) AS usuario_nombre
        FROM recibos r
        LEFT JOIN sucursales s ON s.id_sucursal = r.id_sucursal
        LEFT JOIN usuarios u ON u.id = r.id_usuario
        WHERE r.id_recibo = ?
    ");
    $stmt->execute([$idRecibo]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new Exception('Recibo no encontrado');

    // ¿Sigue existiendo lo que respalda el recibo?
    $vigente = true;
    if ($r['tipo'] === 'Cliente') {
        $s = $conn->prepare("SELECT COUNT(*) FROM pedidos WHERE id_pedido = ?");
        $s->execute([$r['id_pedido']]);
        $vigente = (int) $s->fetchColumn() > 0;
    } elseif ($r['tipo'] === 'Proveedor') {
        $s = $conn->prepare("SELECT COUNT(*) FROM abonos_compras WHERE id_recibo = ?");
        $s->execute([$idRecibo]);
        $vigente = (int) $s->fetchColumn() > 0;
    } else {
        $s = $conn->prepare("SELECT COUNT(*) FROM caja_chica WHERE id_movimiento = ?");
        $s->execute([$r['id_movimiento']]);
        $vigente = (int) $s->fetchColumn() > 0;
        $r['es_ingreso'] = $r['observaciones'] === 'Ingreso';
    }
    $r['anulado'] = !$vigente;
    $r['monto_letras'] = numeroALetras((float) $r['monto']);
    $r['usuario_nombre'] = trim((string) $r['usuario_nombre']);
    return $r;
}
