<?php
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
    $data = json_decode(file_get_contents('php://input'), true);

    if (!$data || empty($data['productos'])) {
        throw new Exception('Debe agregar al menos un producto');
    }

    $database = new Database();
    $conn = $database->getConnection();

    // Obtener sucursal del usuario
    $stmt = $conn->prepare("SELECT id_sucursal FROM usuarios WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $userSucursal = $stmt->fetchColumn() ?: 1;

    $esCotizacion = !empty($data['es_cotizacion']);
    $idPedidoEditar = !empty($data['id_pedido']) ? (int) $data['id_pedido'] : null;

    // Recalcular montos en servidor (no confiar en los del cliente)
    $subtotal = 0.0;
    foreach ($data['productos'] as $idx => $producto) {
        $cant   = max(1, (int) ($producto['cantidad'] ?? 1));
        $precio = round((float) ($producto['precio'] ?? 0), 2);
        $data['productos'][$idx]['cantidad'] = $cant;
        $data['productos'][$idx]['precio']   = $precio;
        $data['productos'][$idx]['subtotal'] = round($cant * $precio, 2);
        $subtotal += $data['productos'][$idx]['subtotal'];
    }
    $subtotal = round($subtotal, 2);

    $metodoPago = $data['metodo_pago'] ?? 'Efectivo';

    // Descuento especial (precio especial para el cliente): SÍ se rebaja del total.
    // (la migración va antes de la transacción: un ALTER TABLE la cerraría)
    asegurarColumnasDescuentoEspecial($conn);

    // Pedido de la tienda en línea que se está convirtiendo (pestaña "En línea")
    $idPedidoWeb = !empty($data['id_pedido_web']) ? (int) $data['id_pedido_web'] : null;
    if ($idPedidoWeb) {
        asegurarTablasPedidosWeb($conn);
        $stmt = $conn->prepare("SELECT id_pedido, estado FROM pedidos_web WHERE id_pedido_web = ?");
        $stmt->execute([$idPedidoWeb]);
        $pw = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pw) throw new Exception('Pedido en línea no encontrado');
        if ($pw['id_pedido']) throw new Exception('Este pedido en línea ya fue convertido');
        if ($pw['estado'] === 'Cancelado') throw new Exception('Este pedido en línea está cancelado');
    }

    $esp = calcularDescuentoEspecial(
        $subtotal,
        (string) ($data['descuento_especial_tipo'] ?? 'porcentaje'),
        $data['descuento_especial_valor'] ?? 0
    );
    $espMotivo = trim((string) ($data['descuento_especial_motivo'] ?? ''));
    $espMotivo = $esp['monto'] > 0 && $espMotivo !== '' ? mb_substr($espMotivo, 0, 150) : null;
    $neto = round($subtotal - $esp['monto'], 2);   // lo que paga el cliente

    // Descuento por método de pago: solo informativo para Reportes
    // (se calcula sobre lo que paga el cliente).
    $desc = calcularDescuento($neto, $metodoPago);

    $conn->beginTransaction();

    if ($idPedidoEditar) {
        // ---------- EDITAR COTIZACIÓN EXISTENTE ----------
        $stmt = $conn->prepare("
            SELECT id_pedido, es_cotizacion, estado_pedido, id_usuario, id_sucursal
            FROM pedidos WHERE id_pedido = ?
        ");
        $stmt->execute([$idPedidoEditar]);
        $pedidoActual = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pedidoActual) throw new Exception('Pedido no encontrado');
        if (!$pedidoActual['es_cotizacion']) throw new Exception('Solo se pueden editar cotizaciones');
        if ($pedidoActual['estado_pedido'] !== 'Pendiente') {
            throw new Exception('Solo se pueden editar cotizaciones pendientes');
        }

        // Las cotizaciones se guardan sin descuento (el descuento por método
        // de pago se calcula únicamente al ver los Reportes)
        $descuento = 0.0;
        $total = $neto;
        $cargoCod = 0.0;

        $stmt = $conn->prepare("
            UPDATE pedidos SET
                descuento_especial = ?, descuento_especial_tipo = ?,
                descuento_especial_valor = ?, descuento_especial_motivo = ?,
                cliente_nombre = ?, cliente_telefono = ?, cliente_direccion = ?,
                id_cliente = ?,
                condiciones_pago = ?, tipo_documento = ?, tipo_pago_estado = ?,
                metodo_pago = ?, subtotal = ?, cargo_cod = 0.00,
                subtotal_original = ?, descuento = 0.00, total = ?
            WHERE id_pedido = ?
        ");
        $stmt->execute([
            $esp['monto'], $esp['tipo'], $esp['valor'], $espMotivo,
            $data['cliente_nombre'],
            $data['cliente_telefono'] ?? null,
            $data['cliente_direccion'] ?? null,
            !empty($data['id_cliente']) ? (int) $data['id_cliente'] : null,
            $data['condiciones_pago'] ?? null,
            $data['tipo_documento'],
            $data['tipo_pago_estado'],
            $metodoPago,
            $subtotal,
            $subtotal,
            $total,
            $idPedidoEditar
        ]);

        // Reemplazar items
        $stmt = $conn->prepare("DELETE FROM detalle_pedidos WHERE id_pedido = ?");
        $stmt->execute([$idPedidoEditar]);

        $stmtDetalle = $conn->prepare("
            INSERT INTO detalle_pedidos (id_pedido, id_inventario, codigo_item, descripcion, cantidad, precio_unitario, subtotal)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($data['productos'] as $producto) {
            $stmtDetalle->execute([
                $idPedidoEditar,
                !empty($producto['id_inventario']) ? (int) $producto['id_inventario'] : null,
                $producto['codigo'] ?? null,
                $producto['nombre'] ?? null,
                $producto['cantidad'],
                $producto['precio'],
                $producto['subtotal']
            ]);
        }

        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Cotización actualizada exitosamente',
            'id_pedido' => $idPedidoEditar
        ]);
        exit();
    }

    // ---------- CREAR NUEVO PEDIDO / COTIZACIÓN ----------
    if ($esCotizacion) {
        $cotizacionNumero = generarNumeroCotizacion($conn);
        $estadoPedido = 'Pendiente';
        $estadoPago = 'Pendiente';
        $descuento = 0.0;        // el descuento por método se calcula al procesar la venta
        $total = $neto;
        $cargoCod = 0.0;
    } else {
        $cotizacionNumero = null;
        $estadoPedido = 'Pendiente';
        $estadoPago = ($data['tipo_pago_estado'] === 'Crédito') ? 'Pendiente Crédito' : 'Pendiente';
        // El cliente siempre paga el total completo; el descuento por método
        // de pago se guarda solo para mostrarlo en Reportes.
        $descuento = $desc['descuento'];
        $total = $neto;
        $cargoCod = 0.0;
    }

    $stmt = $conn->prepare("
        INSERT INTO pedidos (
            id_usuario, id_sucursal, es_cotizacion, cotizacion_numero,
            id_cliente, cliente_nombre, cliente_telefono, cliente_direccion, condiciones_pago,
            tipo_documento, tipo_pago_estado, metodo_pago,
            subtotal, cargo_cod, subtotal_original, descuento, total,
            estado_pedido, estado_pago,
            descuento_especial, descuento_especial_tipo, descuento_especial_valor, descuento_especial_motivo
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $_SESSION['user_id'],
        $userSucursal,
        $esCotizacion ? 1 : 0,
        $cotizacionNumero,
        !empty($data['id_cliente']) ? (int) $data['id_cliente'] : null,
        $data['cliente_nombre'],
        $data['cliente_telefono'] ?? null,
        $data['cliente_direccion'] ?? null,
        $data['condiciones_pago'] ?? null,
        $data['tipo_documento'],
        $data['tipo_pago_estado'],
        $metodoPago,
        $subtotal,
        $cargoCod,
        $subtotal,
        $descuento,
        $total,
        $estadoPedido,
        $estadoPago,
        $esp['monto'], $esp['tipo'], $esp['valor'], $espMotivo
    ]);

    $idPedido = $conn->lastInsertId();

    $stmtDetalle = $conn->prepare("
        INSERT INTO detalle_pedidos (id_pedido, id_inventario, codigo_item, descripcion, cantidad, precio_unitario, subtotal)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    // Actualizar inventario (solo ventas directas): se descuenta por medicamento,
    // empezando por el lote que vence primero. Si se usan varios lotes, el
    // detalle queda en una línea por lote (el PDF las vuelve a juntar).
    $lineasVenta = [];
    foreach ($data['productos'] as $producto) {
        $idInv = !empty($producto['id_inventario']) ? (int) $producto['id_inventario'] : null;
        $cant = (int) $producto['cantidad'];
        $precio = (float) $producto['precio'];

        if (!$esCotizacion && $idInv) {
            $usados = descontarInventarioFEFO($conn, $idInv, $cant, (string) ($producto['nombre'] ?? ''));
        } else {
            $usados = [['id_inventario' => $idInv, 'cantidad' => $cant]];
        }
        $usados = repartirSubtotal($usados, $precio, (float) $producto['subtotal']);

        foreach ($usados as $u) {
            $stmtDetalle->execute([
                $idPedido,
                $u['id_inventario'],
                $producto['codigo'] ?? null,
                $producto['nombre'] ?? null,
                $u['cantidad'],
                $precio,
                $u['subtotal']
            ]);
            if ($u['id_inventario']) {
                $lineasVenta[] = ['id_inventario' => $u['id_inventario'], 'cantidad' => $u['cantidad'], 'precio' => $precio, 'subtotal' => $u['subtotal']];
            }
        }
    }

    // Crear la venta automáticamente (no cotizaciones).
    // Las ventas a crédito también generan registro para Reportes y su
    // número VEN-...; su forma de pago se registra al marcar como Pagado.
    if (!$esCotizacion) {
        $esCredito = ($data['tipo_pago_estado'] === 'Crédito');
        $numeroVenta = generarNumeroVenta($conn);
        $stmtVenta = $conn->prepare("
            INSERT INTO ventas (
                numero_venta, id_usuario, id_sucursal, cliente_nombre, cliente_nit, venta_personal,
                tipo_documento, es_credito, id_pedido, total, descuento, total_final, estado
            ) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, 'Completada')
        ");
        $stmtVenta->execute([
            $numeroVenta,
            $_SESSION['user_id'],
            $userSucursal,
            $data['cliente_nombre'],
            'CF',
            $data['tipo_documento'],
            $esCredito ? 1 : 0,
            $idPedido,
            $total,
            $descuento,
            $total
        ]);

        $idVenta = $conn->lastInsertId();

        $stmtDetalleVenta = $conn->prepare("
            INSERT INTO detalle_ventas (id_venta, id_inventario, cantidad, precio_unitario, subtotal)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($lineasVenta as $lv) {
            $stmtDetalleVenta->execute([
                $idVenta,
                $lv['id_inventario'],
                $lv['cantidad'],
                $lv['precio'],
                $lv['subtotal']
            ]);
        }

        // La forma de pago solo se registra si el cobro ya se realizó (contado).
        if (!$esCredito) {
            $stmtFormaPago = $conn->prepare("
                INSERT INTO formas_pago (id_venta, tipo_pago, monto)
                VALUES (?, ?, ?)
            ");
            $stmtFormaPago->execute([$idVenta, formaPagoDesdeMetodo($metodoPago), $total]);
        }

        $stmtUpdatePedido = $conn->prepare("UPDATE pedidos SET id_venta = ? WHERE id_pedido = ?");
        $stmtUpdatePedido->execute([$idVenta, $idPedido]);
    }

    if ($idPedidoWeb) {
        $stmt = $conn->prepare("
            UPDATE pedidos_web
            SET id_pedido = ?, id_usuario_gestion = ?,
                estado = IF(estado = 'Pendiente', 'Confirmado', estado)
            WHERE id_pedido_web = ? AND id_pedido IS NULL
        ");
        $stmt->execute([$idPedido, $_SESSION['user_id'], $idPedidoWeb]);
        if (!$stmt->rowCount()) throw new Exception('Este pedido en línea ya fue convertido');
    }

    $conn->commit();

    echo json_encode([
        'success' => true,
        'message' => $esCotizacion ? 'Cotización creada exitosamente' : 'Pedido creado exitosamente',
        'id_pedido' => $idPedido,
        'es_cotizacion' => $esCotizacion,
        'cotizacion_numero' => $cotizacionNumero,
        'numero_venta' => $numeroVenta ?? null,
        'subtotal' => $subtotal,
        'descuento' => $descuento,
        'descuento_especial' => $esp['monto'],
        'total' => $total
    ]);

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
