<?php
/**
 * Marca una venta como pagada por completo (paga el saldo pendiente) y genera
 * su recibo. Se conserva por compatibilidad; la pantalla usa register_payment.php.
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/recibos.php';
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'No autorizado']);
    exit;
}

$id = (int)($_POST['id_pedido'] ?? 0);
if ($id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'id_pedido requerido']);
    exit;
}

try {
    $db = new Database();
    $conn = $db->getConnection();
    asegurarTablaRecibos($conn);

    $conn->beginTransaction();
    $stmt = $conn->prepare("SELECT * FROM pedidos WHERE id_pedido = ? FOR UPDATE");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new Exception('Pedido no encontrado');

    $saldo = round((float) $row['total'] - totalPagadoPedido($conn, $id), 2);
    if ($row['estado_pago'] === 'Pagado' || $saldo <= 0.009) {
        $conn->rollBack();
        echo json_encode(['ok' => true, 'id_pedido' => $id, 'estado_pago' => 'Pagado', 'unchanged' => true]);
        exit;
    }
    $r = registrarPagoCliente($conn, $row, $saldo, $row['metodo_pago'] ?: 'Efectivo', null, null, (int) $_SESSION['user_id']);
    $conn->commit();

    echo json_encode(['ok' => true, 'id_pedido' => $id, 'estado_pago' => 'Pagado', 'id_recibo' => $r['id_recibo']]);
} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
