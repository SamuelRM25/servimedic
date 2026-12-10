<?php
/**
 * Devolución al proveedor de un medicamento ya comprado.
 *
 * POST JSON: { id_compra, cantidad, motivo, fecha?, forma_reembolso? }
 *
 * - Resta la cantidad del inventario de ese lote (no se puede devolver más de lo
 *   que queda en inventario: lo vendido ya no se puede regresar).
 * - Resta la cantidad de la compra y recalcula su total, por lo que baja el saldo a pagar.
 * - Si con la devolución lo ya pagado supera el nuevo total (por ejemplo, una compra
 *   al contado), la diferencia se registra como "Reembolso por devolución": un
 *   abono negativo que en Reportes aparece como ingreso.
 * - Queda el historial en la tabla devoluciones_compras.
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sesión no válida']);
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}

const FORMAS_REEMBOLSO = ['Efectivo', 'Transferencia', 'Cheque', 'Nota de crédito'];

function asegurarTablaDevoluciones(PDO $conn): void {
    $conn->exec("CREATE TABLE IF NOT EXISTS `devoluciones_compras` (
        `id_devolucion` INT NOT NULL AUTO_INCREMENT,
        `id_compra` INT NOT NULL,
        `codigo_referencia` VARCHAR(50) NULL,
        `nombre_medicamento` VARCHAR(200) NULL,
        `cantidad` INT NOT NULL,
        `precio_unitario` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `monto` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `reembolso` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `forma_reembolso` VARCHAR(30) NULL,
        `motivo` VARCHAR(255) NOT NULL,
        `fecha_devolucion` DATE NOT NULL,
        `id_usuario` INT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_devolucion`),
        KEY `idx_dev_compra` (`id_compra`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $idCompra = (int) ($data['id_compra'] ?? 0);
    $cantidad = (int) ($data['cantidad'] ?? 0);
    $motivo = trim((string) ($data['motivo'] ?? ''));
    $fecha = (string) ($data['fecha'] ?? '');
    $formaReembolso = in_array($data['forma_reembolso'] ?? '', FORMAS_REEMBOLSO, true) ? $data['forma_reembolso'] : 'Efectivo';
    if (!$idCompra) throw new Exception('Producto inválido');
    if ($cantidad < 1) throw new Exception('La cantidad a devolver debe ser al menos 1');
    if ($motivo === '') throw new Exception('Escribe el motivo de la devolución');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        $fecha = (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('Y-m-d');
    }

    $conn = (new Database())->getConnection();
    asegurarTablaDevoluciones($conn); // antes de la transacción
    $conn->beginTransaction();

    $stmt = $conn->prepare("SELECT * FROM compras WHERE id_compra = ? FOR UPDATE");
    $stmt->execute([$idCompra]);
    $c = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new Exception('El producto de la compra ya no existe');
    if ($cantidad > (int) $c['cantidad']) {
        throw new Exception(sprintf('Solo se compraron %d unidades de %s', (int) $c['cantidad'], $c['nombre_medicamento']));
    }

    // Inventario de ese lote (el original primero; luego los traslados)
    $stmt = $conn->prepare("SELECT id_inventario, cantidad_med FROM inventario WHERE id_compra = ? ORDER BY id_inventario ASC FOR UPDATE");
    $stmt->execute([$idCompra]);
    $lotes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($lotes) {
        $enInventario = array_sum(array_map(fn($l) => (int) $l['cantidad_med'], $lotes));
        if ($cantidad > $enInventario) {
            throw new Exception(sprintf(
                'Solo quedan %d unidades de %s en inventario; lo que ya se vendió no se puede devolver.',
                $enInventario, $c['nombre_medicamento']
            ));
        }
        $upd = $conn->prepare("UPDATE inventario SET cantidad_med = cantidad_med - ? WHERE id_inventario = ?");
        $falta = $cantidad;
        foreach ($lotes as $l) {
            if ($falta <= 0) break;
            $toma = min($falta, (int) $l['cantidad_med']);
            if ($toma > 0) $upd->execute([$toma, $l['id_inventario']]);
            $falta -= $toma;
        }
    }

    // Compra: nueva cantidad y total
    $precio = round((float) $c['precio_unitario'], 2);
    $nuevaCant = (int) $c['cantidad'] - $cantidad;
    $nuevoTotal = round($nuevaCant * $precio, 2);
    $montoDevuelto = round((float) $c['total'] - $nuevoTotal, 2);

    // Pagos: si lo pagado supera el nuevo total, el proveedor reembolsa la diferencia
    $stmt = $conn->prepare("SELECT COALESCE(SUM(monto), 0) FROM abonos_compras WHERE id_compra = ?");
    $stmt->execute([$idCompra]);
    $pagado = round((float) $stmt->fetchColumn(), 2);
    $reembolso = 0.0;
    if ($pagado > $nuevoTotal + 0.009) {
        $reembolso = round($pagado - $nuevoTotal, 2);
        $conn->prepare("
            INSERT INTO abonos_compras (id_compra, id_usuario, monto, fecha_abono, forma_pago, referencia, observaciones)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $idCompra, $_SESSION['user_id'], -$reembolso, $fecha,
            $formaReembolso === 'Nota de crédito' ? 'Transferencia' : $formaReembolso,
            $formaReembolso === 'Nota de crédito' ? 'Nota de crédito' : null,
            'Reembolso por devolución: ' . $cantidad . ' u. — ' . mb_substr($motivo, 0, 150)
        ]);
        $pagado = $nuevoTotal;
    }
    $saldo = max(0, round($nuevoTotal - $pagado, 2));
    $estado = $saldo <= 0.009 ? 'Pagado' : ($pagado > 0.009 ? 'Abonado' : 'Pendiente');

    $conn->prepare("UPDATE compras SET cantidad = ?, total = ?, abonado = ?, saldo = ?, estado = ? WHERE id_compra = ?")
         ->execute([$nuevaCant, $nuevoTotal, $pagado, $saldo, $estado, $idCompra]);

    $conn->prepare("
        INSERT INTO devoluciones_compras
            (id_compra, codigo_referencia, nombre_medicamento, cantidad, precio_unitario, monto, reembolso, forma_reembolso, motivo, fecha_devolucion, id_usuario)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $idCompra, $c['codigo_referencia'], $c['nombre_medicamento'], $cantidad, $precio, $montoDevuelto,
        $reembolso, $reembolso > 0 ? $formaReembolso : null, mb_substr($motivo, 0, 255), $fecha, $_SESSION['user_id']
    ]);

    $conn->commit();

    error_log(sprintf('[CLINOVA] Usuario %d devolvió %d u. de %s (compra %s): -Q%.2f, reembolso Q%.2f',
        $_SESSION['user_id'], $cantidad, $c['nombre_medicamento'], $c['codigo_referencia'] ?: $idCompra, $montoDevuelto, $reembolso));

    echo json_encode([
        'success' => true,
        'message' => sprintf('Devolución registrada: %d u. de %s (−Q%s)', $cantidad, $c['nombre_medicamento'], number_format($montoDevuelto, 2)),
        'monto' => $montoDevuelto,
        'reembolso' => $reembolso,
        'nuevo_total' => $nuevoTotal,
        'saldo' => $saldo,
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
