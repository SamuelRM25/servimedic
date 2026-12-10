<?php
/**
 * Pagos de un documento con su recibo/comprobante:
 *   ?tipo=cliente&id_pedido=ID      → recibos de una venta (incluye total, pagado y saldo)
 *   ?tipo=proveedor&ref=REFERENCIA  → comprobantes de pago de una compra
 *   ?tipo=caja&id_movimiento=ID     → vale o recibo de un movimiento de Caja Chica
 * Los pagos antiguos que aún no tienen recibo se numeran aquí la primera vez.
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/recibos.php';
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sesión no válida']);
    exit();
}
try {
    $conn = (new Database())->getConnection();
    asegurarTablaRecibos($conn);
    $uid = (int) $_SESSION['user_id'];
    $tipo = $_GET['tipo'] ?? '';
    $res = ['success' => true, 'recibos' => []];

    if ($tipo === 'cliente') {
        $id = (int) ($_GET['id_pedido'] ?? 0);
        $stmt = $conn->prepare("SELECT id_pedido, total, estado_pago, cliente_nombre, cliente_telefono, cotizacion_numero FROM pedidos WHERE id_pedido = ?");
        $stmt->execute([$id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new Exception('Venta no encontrada');
        asegurarReciboVentaPagada($conn, $id, $uid);
        $stmt = $conn->prepare("SELECT * FROM recibos WHERE tipo = 'Cliente' AND id_pedido = ? ORDER BY fecha_pago DESC, id_recibo DESC");
        $stmt->execute([$id]);
        $res['recibos'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $pagado = totalPagadoPedido($conn, $id);
        $res['documento'] = documentoDePedido($conn, $p);
        $res['persona'] = $p['cliente_nombre'];
        $res['total'] = round((float) $p['total'], 2);
        $res['pagado'] = $pagado;
        $res['saldo'] = max(0, round((float) $p['total'] - $pagado, 2));
    } elseif ($tipo === 'proveedor') {
        $ref = trim((string) ($_GET['ref'] ?? ''));
        if ($ref === '') throw new Exception('Compra inválida');
        $res['recibos'] = comprobantesDeCompra($conn, $ref, $uid);
        $res['documento'] = 'Compra #' . $ref;
    } elseif ($tipo === 'caja') {
        $idRecibo = reciboDeMovimientoCaja($conn, (int) ($_GET['id_movimiento'] ?? 0), $uid);
        $stmt = $conn->prepare("SELECT * FROM recibos WHERE id_recibo = ?");
        $stmt->execute([$idRecibo]);
        $res['recibos'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        throw new Exception('Tipo inválido');
    }
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
