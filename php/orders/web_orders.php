<?php
/**
 * Acciones del personal sobre los pedidos de la tienda en línea
 * (pestaña "En línea" del módulo Pedidos).
 *
 *   GET  web_orders.php?accion=contar           → { success, pendientes, ultimo_id }
 *   POST web_orders.php  {accion:'estado', id, estado}
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/tienda_web.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Sesión no válida']);
    exit();
}

try {
    $conn = (new Database())->getConnection();
    asegurarTablasPedidosWeb($conn);

    $body = json_decode(file_get_contents('php://input') ?: 'null', true);
    $accion = $_GET['accion'] ?? ($body['accion'] ?? '');

    if ($accion === 'contar') {
        $r = $conn->query("
            SELECT SUM(estado = 'Pendiente') AS pendientes, MAX(id_pedido_web) AS ultimo_id
            FROM pedidos_web
        ")->fetch(PDO::FETCH_ASSOC);
        echo json_encode([
            'success' => true,
            'pendientes' => (int) ($r['pendientes'] ?? 0),
            'ultimo_id' => (int) ($r['ultimo_id'] ?? 0),
        ]);
        exit();
    }

    if ($accion === 'estado') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new Exception('Método no permitido');
        $id = (int) ($body['id'] ?? 0);
        $estado = (string) ($body['estado'] ?? '');
        if (!in_array($estado, PEDIDO_WEB_ESTADOS, true)) throw new Exception('Estado no válido');

        $stmt = $conn->prepare("UPDATE pedidos_web SET estado = ?, id_usuario_gestion = ? WHERE id_pedido_web = ?");
        $stmt->execute([$estado, $_SESSION['user_id'], $id]);
        if (!$stmt->rowCount()) {
            $existe = $conn->prepare("SELECT 1 FROM pedidos_web WHERE id_pedido_web = ?");
            $existe->execute([$id]);
            if (!$existe->fetchColumn()) throw new Exception('Pedido en línea no encontrado');
        }
        echo json_encode(['success' => true, 'message' => 'Estado actualizado: ' . $estado]);
        exit();
    }

    throw new Exception('Acción no válida');
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
