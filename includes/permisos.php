<?php
/**
 * CLINOVA - Permisos especiales por usuario
 *
 * Aquí se decide, por número de usuario (columna `id` de la tabla `usuarios`):
 *  - Quién puede ver el módulo de Auditoría.
 *  - A quién se le quita la acción de Eliminar en todo el sistema
 *    (pedidos, ventas, cotizaciones, compras, inventario, citas y tienda en línea).
 *
 * Para dar o quitar permisos solo se cambian estas dos listas.
 */

if (!defined('CLINOVA_PERMISOS')) {
    define('CLINOVA_PERMISOS', true);

    /** Usuarios que pueden ver el módulo de Auditoría. */
    define('USUARIOS_AUDITORIA', [1]);      // 1 = Samuel Ramírez

    /** Usuarios que NO pueden eliminar nada en el sistema. */
    define('USUARIOS_SIN_ELIMINAR', [4]);   // 4 = Yeimi

    function usuarioActualId(): int
    {
        return (int) ($_SESSION['user_id'] ?? 0);
    }

    function puedeVerAuditoria(): bool
    {
        return in_array(usuarioActualId(), USUARIOS_AUDITORIA, true);
    }

    function puedeEliminar(): bool
    {
        $id = usuarioActualId();
        return $id > 0 && !in_array($id, USUARIOS_SIN_ELIMINAR, true);
    }

    /**
     * Detiene la solicitud si el usuario no puede eliminar.
     * $modo: 'json' (respuesta JSON con success=false), 'json_status' (formato status/message)
     *        o una URL a la que se redirige con un mensaje en sesión.
     */
    function exigirPermisoEliminar(string $modo = 'json'): void
    {
        if (puedeEliminar()) return;
        $msg = 'Tu usuario no tiene permiso para eliminar. Pide a un administrador que lo haga.';
        if ($modo === 'json' || $modo === 'json_status') {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json');
            }
            echo json_encode($modo === 'json'
                ? ['success' => false, 'message' => $msg]
                : ['status' => 'error', 'message' => $msg]);
        } else {
            $_SESSION['message'] = $msg;
            $_SESSION['message_type'] = 'error';
            header('Location: ' . $modo);
        }
        exit();
    }
}
