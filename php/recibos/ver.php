<?php
/** Datos de un recibo para generar su PDF: GET ?id=ID_RECIBO */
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
    $id = (int) ($_GET['id'] ?? 0);
    if (!$id) throw new Exception('Recibo inválido');
    $conn = (new Database())->getConnection();
    asegurarTablaRecibos($conn);
    echo json_encode(['success' => true, 'recibo' => datosRecibo($conn, $id)], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
