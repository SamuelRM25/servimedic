<?php
/**
 * Guarda el saldo anterior de un proveedor: lo que se le debía por compras hechas
 * antes de usar el sistema. Se suma al saldo actual (compras) = saldo a pagar.
 * POST JSON: { proveedor, monto, nota? }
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
try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];
    $proveedor = mb_substr(trim((string) ($data['proveedor'] ?? '')), 0, 150);
    $monto = round((float) ($data['monto'] ?? -1), 2);
    $nota = mb_substr(trim((string) ($data['nota'] ?? '')), 0, 255);
    if ($proveedor === '' || mb_strtolower($proveedor, 'UTF-8') === 'sin proveedor') throw new Exception('Proveedor inválido');
    if ($monto < 0) throw new Exception('El monto no puede ser negativo');

    $conn = (new Database())->getConnection();
    asegurarColumnasVisitador($conn); // incluye las columnas de saldo anterior
    $conn->prepare("
        INSERT INTO proveedores (nombre, saldo_anterior, saldo_anterior_nota, saldo_anterior_actualizado)
        VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            saldo_anterior = VALUES(saldo_anterior),
            saldo_anterior_nota = VALUES(saldo_anterior_nota),
            saldo_anterior_actualizado = NOW()
    ")->execute([$proveedor, $monto, $monto > 0 && $nota !== '' ? $nota : null]);

    error_log(sprintf('[CLINOVA] Usuario %d fijó saldo anterior de %s en Q%.2f', $_SESSION['user_id'], $proveedor, $monto));
    echo json_encode([
        'success' => true,
        'message' => $monto > 0 ? 'Saldo anterior guardado: Q' . number_format($monto, 2) : 'Saldo anterior quitado',
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
