<?php
/**
 * Registra un pago de cliente (total o abono) para una venta y genera su recibo.
 * POST JSON: { id_pedido, monto, forma_pago, referencia?, fecha?, observaciones? }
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
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit();
}
try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $id = (int) ($data['id_pedido'] ?? 0);
    if (!$id) throw new Exception('Venta inválida');

    $conn = (new Database())->getConnection();
    asegurarTablaRecibos($conn);
    $conn->beginTransaction();
    $stmt = $conn->prepare("SELECT * FROM pedidos WHERE id_pedido = ? FOR UPDATE");
    $stmt->execute([$id]);
    $p = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new Exception('Venta no encontrada');
    if ($p['estado_pedido'] === 'Cancelado') throw new Exception('La venta está cancelada');
    if ($p['es_cotizacion'] && $p['estado_pedido'] !== 'Completado') {
        throw new Exception('Primero procesa la cotización como venta');
    }

    $r = registrarPagoCliente($conn, $p, (float) ($data['monto'] ?? 0), (string) ($data['forma_pago'] ?? 'Efectivo'),
        $data['referencia'] ?? null, $data['fecha'] ?? null, (int) $_SESSION['user_id'], $data['observaciones'] ?? null);
    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => $r['pagado_total'] ? 'Pago registrado: venta pagada por completo' : 'Abono registrado · saldo Q' . number_format($r['saldo'], 2),
        'id_recibo' => $r['id_recibo'],
        'saldo' => $r['saldo'],
        'pagado_total' => $r['pagado_total'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
