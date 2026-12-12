<?php
/**
 * Pedidos de la tienda en línea (sitio web público servimedic.com.gt).
 *
 * El sitio envía los pedidos a api/tienda.php y quedan en `pedidos_web`
 * y `detalle_pedidos_web`. En el sistema aparecen en Pedidos → pestaña
 * "En línea", desde donde se confirman y se convierten en venta o
 * cotización (eso sí descuenta inventario y crea el registro en `pedidos`).
 *
 * Las tablas se crean solas la primera vez, como en el resto del sistema.
 */

const PEDIDO_WEB_ESTADOS = ['Pendiente', 'Confirmado', 'Enviado', 'Entregado', 'Cancelado'];

const PEDIDO_WEB_PAGOS = [
    'efectivo'      => 'Efectivo contra entrega',
    'transferencia' => 'Transferencia o depósito',
    'tarjeta'       => 'Tarjeta contra entrega',
];

function asegurarTablasPedidosWeb(PDO $conn): void {
    static $listo = false;
    if ($listo) return;

    $conn->exec("CREATE TABLE IF NOT EXISTS `pedidos_web` (
        `id_pedido_web` INT NOT NULL AUTO_INCREMENT,
        `numero` VARCHAR(30) NOT NULL,
        `estado` ENUM('Pendiente','Confirmado','Enviado','Entregado','Cancelado') NOT NULL DEFAULT 'Pendiente',
        `cliente_nombre` VARCHAR(100) NOT NULL,
        `cliente_telefono` VARCHAR(20) NOT NULL,
        `cliente_correo` VARCHAR(100) NULL DEFAULT NULL,
        `departamento` VARCHAR(40) NOT NULL,
        `municipio` VARCHAR(60) NOT NULL,
        `direccion` VARCHAR(160) NOT NULL,
        `referencias` VARCHAR(160) NULL DEFAULT NULL,
        `nit` VARCHAR(15) NOT NULL DEFAULT 'CF',
        `metodo_pago` VARCHAR(20) NOT NULL,
        `nota` VARCHAR(500) NULL DEFAULT NULL,
        `cupon` VARCHAR(30) NULL DEFAULT NULL,
        `subtotal` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `descuento` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `envio` DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'NULL = por confirmar',
        `total` DECIMAL(10,2) NOT NULL DEFAULT '0.00',
        `id_pedido` INT NULL DEFAULT NULL COMMENT 'Venta/cotización creada a partir de este pedido',
        `id_usuario_gestion` INT NULL DEFAULT NULL COMMENT 'Último usuario que lo gestionó',
        `ip_hash` CHAR(64) NULL DEFAULT NULL,
        `fecha_pedido` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `fecha_actualizacion` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_pedido_web`),
        UNIQUE KEY `uq_pedido_web_numero` (`numero`),
        KEY `idx_pedido_web_estado` (`estado`),
        KEY `idx_pedido_web_fecha` (`fecha_pedido`),
        KEY `idx_pedido_web_ip` (`ip_hash`, `fecha_pedido`),
        KEY `idx_pedido_web_pedido` (`id_pedido`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `detalle_pedidos_web` (
        `id_detalle` INT NOT NULL AUTO_INCREMENT,
        `id_pedido_web` INT NOT NULL,
        `presentacion_id` VARCHAR(60) NOT NULL COMMENT 'id de presentación del catálogo web',
        `producto` VARCHAR(150) NOT NULL,
        `presentacion` VARCHAR(100) NOT NULL,
        `cantidad` INT NOT NULL,
        `precio_unitario` DECIMAL(10,2) NOT NULL,
        `subtotal` DECIMAL(10,2) NOT NULL,
        PRIMARY KEY (`id_detalle`),
        KEY `fk_detalle_pedido_web` (`id_pedido_web`),
        CONSTRAINT `fk_detalle_pedido_web` FOREIGN KEY (`id_pedido_web`) REFERENCES `pedidos_web` (`id_pedido_web`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $listo = true;
}

/** Catálogo de la tienda que usa el servidor para poner precios (api/tienda_catalogo.json). */
function catalogoTiendaWeb(): array {
    static $cat = null;
    if ($cat !== null) return $cat;
    $ruta = __DIR__ . '/../api/tienda_catalogo.json';
    $json = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
    $cat = is_array($json) ? $json : ['categorias' => [], 'productos' => []];
    return $cat;
}

/** id de presentación → ['producto', 'presentacion', 'precio', 'stock'] */
function presentacionesTiendaWeb(): array {
    $mapa = [];
    foreach (catalogoTiendaWeb()['productos'] ?? [] as $p) {
        if (!empty($p['oculto'])) continue;
        foreach ($p['presentaciones'] ?? [] as $pr) {
            $mapa[(string) $pr['id']] = [
                'producto'     => (string) $p['nombre'],
                'presentacion' => (string) $pr['nombre'],
                'precio'       => round((float) $pr['precio'], 2),
                'stock'        => array_key_exists('stock', $pr) && $pr['stock'] !== null ? (int) $pr['stock'] : null,
            ];
        }
    }
    return $mapa;
}

function generarNumeroPedidoWeb(PDO $conn, string $prefijo = 'CL'): string {
    $ymd = (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('ymd');
    $abc = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $stmt = $conn->prepare("SELECT 1 FROM pedidos_web WHERE numero = ?");
    for ($intento = 0; $intento < 10; $intento++) {
        $rnd = '';
        for ($i = 0; $i < 4; $i++) $rnd .= $abc[random_int(0, strlen($abc) - 1)];
        $numero = $prefijo . '-' . $ymd . '-' . $rnd;
        $stmt->execute([$numero]);
        if (!$stmt->fetchColumn()) return $numero;
    }
    throw new Exception('No se pudo generar el número de pedido');
}

/**
 * Estado que ve el cliente en "Mis pedidos". Si el pedido ya se convirtió en
 * venta con guía, el avance de la guía lo actualiza solo.
 */
function estadoPublicoPedidoWeb(array $pw): string {
    $estado = $pw['estado'];
    if (in_array($estado, ['Cancelado', 'Entregado'], true)) return $estado;
    $guia = $pw['guia_estado'] ?? null;
    $ped  = $pw['estado_pedido'] ?? null;
    if ($ped === 'Cancelado') return 'Cancelado';
    if ($guia === 'Entregada' || $ped === 'Entregado') return 'Entregado';
    if ($guia === 'En tránsito' || $ped === 'Enviado') return 'Enviado';
    return $estado;
}

/** Método de pago del sitio → metodo_pago del módulo Pedidos. */
function metodoPedidoDesdeWeb(string $pagoWeb): string {
    switch ($pagoWeb) {
        case 'transferencia': return 'Transferencia';
        case 'tarjeta':       return 'Tarjeta';
        case 'efectivo':
        default:              return 'COD';
    }
}
