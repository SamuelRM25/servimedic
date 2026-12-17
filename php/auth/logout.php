<?php
session_start();

// Registrar el cierre de sesión en la auditoría (si falla, se cierra la sesión igual)
if (!empty($_SESSION['user_id'])) {
    try {
        require_once '../../config/database.php';
        if (class_exists('Auditoria')) {
            $conn = (new Database())->getConnection();
            Auditoria::evento($conn, 'LOGOUT', 'Cerró sesión');
        }
    } catch (Throwable $e) {
        error_log('Logout auditoría: ' . $e->getMessage());
    }
}

session_destroy();
header("Location: ../../index.php");
exit();
?>
