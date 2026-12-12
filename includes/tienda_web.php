<?php
/**
 * Tienda en línea (sitio web público clinova.com.gt).
 *
 * - Catálogo: productos publicados en el módulo "Tienda en línea". Cada
 *   presentación se vincula a un medicamento del inventario, del que salen
 *   en tiempo real la existencia y el precio (salvo precio web propio).
 * - Promociones y cupones se aplican en el servidor.
 * - Los pedidos llegan a `pedidos_web` y se convierten en venta desde el
 *   módulo (eso descuenta el inventario como cualquier venta).
 *
 * Las tablas se crean solas la primera vez, como en el resto del sistema.
 */

const PEDIDO_WEB_ESTADOS = ['Pendiente', 'Confirmado', 'Enviado', 'Entregado', 'Cancelado'];

const PEDIDO_WEB_PAGOS = [
    'efectivo'      => 'Efectivo contra entrega',
    'transferencia' => 'Transferencia o depósito',
    'tarjeta'       => 'Tarjeta contra entrega',
];

/** Carpeta (relativa a la raíz del sistema) donde se guardan las fotos. */
const TIENDA_DIR_FOTOS = 'uploads/tienda';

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
        `inv_clave` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Medicamento del inventario vinculado al momento del pedido',
        `producto` VARCHAR(150) NOT NULL,
        `presentacion` VARCHAR(100) NOT NULL,
        `cantidad` INT NOT NULL,
        `precio_unitario` DECIMAL(10,2) NOT NULL,
        `subtotal` DECIMAL(10,2) NOT NULL,
        PRIMARY KEY (`id_detalle`),
        KEY `fk_detalle_pedido_web` (`id_pedido_web`),
        CONSTRAINT `fk_detalle_pedido_web` FOREIGN KEY (`id_pedido_web`) REFERENCES `pedidos_web` (`id_pedido_web`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    asegurarColumnas($conn, 'detalle_pedidos_web', [
        'inv_clave' => "VARCHAR(255) NULL DEFAULT NULL",
    ]);

    $listo = true;
}

function asegurarTablasTienda(PDO $conn): void {
    static $listo = false;
    if ($listo) return;
    asegurarTablasPedidosWeb($conn);

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_categorias` (
        `id_categoria` INT NOT NULL AUTO_INCREMENT,
        `slug` VARCHAR(40) NOT NULL,
        `nombre` VARCHAR(80) NOT NULL,
        `corto` VARCHAR(30) NULL DEFAULT NULL,
        `descripcion` VARCHAR(200) NULL DEFAULT NULL,
        `icono` VARCHAR(40) NOT NULL DEFAULT 'fa-capsules',
        `color` VARCHAR(9) NOT NULL DEFAULT '#1E88FF',
        `orden` INT NOT NULL DEFAULT 0,
        `activa` TINYINT(1) NOT NULL DEFAULT 1,
        PRIMARY KEY (`id_categoria`),
        UNIQUE KEY `uq_tienda_cat_slug` (`slug`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_productos` (
        `id_producto` INT NOT NULL AUTO_INCREMENT,
        `slug` VARCHAR(80) NOT NULL,
        `nombre` VARCHAR(150) NOT NULL,
        `corto` VARCHAR(30) NULL DEFAULT NULL COMMENT 'Texto corto para la etiqueta del frasco (si no hay foto)',
        `etiqueta` VARCHAR(30) NULL DEFAULT NULL COMMENT 'Distintivo en la tarjeta, ej. Nuevo',
        `id_categoria` INT NULL DEFAULT NULL,
        `descripcion` TEXT NULL,
        `foto` VARCHAR(200) NULL DEFAULT NULL,
        `publicado` TINYINT(1) NOT NULL DEFAULT 0,
        `orden` INT NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_producto`),
        UNIQUE KEY `uq_tienda_prod_slug` (`slug`),
        KEY `idx_tienda_prod_cat` (`id_categoria`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_presentaciones` (
        `id_presentacion` INT NOT NULL AUTO_INCREMENT,
        `id_producto` INT NOT NULL,
        `slug` VARCHAR(80) NOT NULL COMMENT 'id que guarda el carrito del sitio',
        `nombre` VARCHAR(100) NOT NULL,
        `inv_clave` VARCHAR(255) NULL DEFAULT NULL COMMENT 'Medicamento del inventario (código o nombre|presentación|casa)',
        `inv_nombre` VARCHAR(255) NULL DEFAULT NULL,
        `precio` DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'NULL = precio de venta del inventario',
        `stock_manual` INT NULL DEFAULT NULL COMMENT 'Solo sin vincular. NULL = sin límite',
        `foto` VARCHAR(200) NULL DEFAULT NULL,
        `activa` TINYINT(1) NOT NULL DEFAULT 1,
        `orden` INT NOT NULL DEFAULT 0,
        PRIMARY KEY (`id_presentacion`),
        UNIQUE KEY `uq_tienda_pres_slug` (`slug`),
        KEY `idx_tienda_pres_prod` (`id_producto`),
        CONSTRAINT `fk_tienda_pres_prod` FOREIGN KEY (`id_producto`) REFERENCES `tienda_productos` (`id_producto`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_cupones` (
        `id_cupon` INT NOT NULL AUTO_INCREMENT,
        `codigo` VARCHAR(30) NOT NULL,
        `descripcion` VARCHAR(150) NULL DEFAULT NULL,
        `tipo` ENUM('porcentaje','monto') NOT NULL DEFAULT 'porcentaje',
        `valor` DECIMAL(10,2) NOT NULL,
        `minimo` DECIMAL(10,2) NOT NULL DEFAULT '0.00' COMMENT 'Compra mínima',
        `fecha_inicio` DATE NULL DEFAULT NULL,
        `fecha_fin` DATE NULL DEFAULT NULL,
        `usos_max` INT NULL DEFAULT NULL COMMENT 'NULL = sin límite',
        `usos` INT NOT NULL DEFAULT 0,
        `activo` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_cupon`),
        UNIQUE KEY `uq_tienda_cupon` (`codigo`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_promociones` (
        `id_promocion` INT NOT NULL AUTO_INCREMENT,
        `nombre` VARCHAR(100) NOT NULL,
        `tipo` ENUM('porcentaje','monto') NOT NULL DEFAULT 'porcentaje',
        `valor` DECIMAL(10,2) NOT NULL,
        `alcance` ENUM('todo','categoria','producto') NOT NULL DEFAULT 'producto',
        `id_categoria` INT NULL DEFAULT NULL,
        `id_producto` INT NULL DEFAULT NULL,
        `etiqueta` VARCHAR(30) NULL DEFAULT NULL COMMENT 'Texto en la tarjeta, ej. -20% o 2x1',
        `fecha_inicio` DATE NULL DEFAULT NULL,
        `fecha_fin` DATE NULL DEFAULT NULL,
        `activa` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id_promocion`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $conn->exec("CREATE TABLE IF NOT EXISTS `tienda_ajustes` (
        `clave` VARCHAR(40) NOT NULL,
        `valor` VARCHAR(255) NULL DEFAULT NULL,
        PRIMARY KEY (`clave`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    importarCatalogoInicialTienda($conn);
    $listo = true;
}

/**
 * La primera vez, copia el catálogo que ya tenía el sitio (api/tienda_catalogo.json)
 * para que la tienda siga igual hasta que se vinculen los medicamentos.
 */
function importarCatalogoInicialTienda(PDO $conn): void {
    $hay = (int) $conn->query("SELECT COUNT(*) FROM tienda_categorias")->fetchColumn()
         + (int) $conn->query("SELECT COUNT(*) FROM tienda_productos")->fetchColumn();
    $hecho = $conn->query("SELECT valor FROM tienda_ajustes WHERE clave = 'catalogo_importado'")->fetchColumn();
    if ($hay || $hecho) return;

    $ruta = __DIR__ . '/../api/tienda_catalogo.json';
    $cat = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
    $conn->beginTransaction();
    try {
        if (is_array($cat)) {
            $idsCat = [];
            $stC = $conn->prepare("INSERT INTO tienda_categorias (slug, nombre, corto, descripcion, icono, color, orden) VALUES (?, ?, ?, ?, ?, ?, ?)");
            foreach (($cat['categorias'] ?? []) as $i => $c) {
                $stC->execute([$c['id'], $c['nombre'], $c['corto'] ?? null, $c['descripcion'] ?? null, $c['icono'] ?? 'fa-capsules', $c['color'] ?? '#1E88FF', $i]);
                $idsCat[$c['id']] = (int) $conn->lastInsertId();
            }
            $stP = $conn->prepare("INSERT INTO tienda_productos (slug, nombre, corto, etiqueta, id_categoria, descripcion, publicado, orden) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
            $stPr = $conn->prepare("INSERT INTO tienda_presentaciones (id_producto, slug, nombre, precio, stock_manual, orden) VALUES (?, ?, ?, ?, ?, ?)");
            foreach (($cat['productos'] ?? []) as $i => $p) {
                $stP->execute([$p['id'], $p['nombre'], $p['corto'] ?? null, $p['etiqueta'] ?? null, $idsCat[$p['categoria']] ?? null, $p['descripcion'] ?? null, $i]);
                $idP = (int) $conn->lastInsertId();
                foreach (($p['presentaciones'] ?? []) as $j => $pr) {
                    $stPr->execute([$idP, $pr['id'], $pr['nombre'], $pr['precio'], $pr['stock'] ?? null, $j]);
                }
            }
        }
        $conn->exec("REPLACE INTO tienda_ajustes (clave, valor) VALUES ('catalogo_importado', '1')");
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollBack();
        throw $e;
    }
}

function ajusteTienda(PDO $conn, string $clave, $defecto = null) {
    $st = $conn->prepare("SELECT valor FROM tienda_ajustes WHERE clave = ?");
    $st->execute([$clave]);
    $v = $st->fetchColumn();
    return $v === false || $v === null || $v === '' ? $defecto : $v;
}

function guardarAjusteTienda(PDO $conn, string $clave, $valor): void {
    $conn->prepare("REPLACE INTO tienda_ajustes (clave, valor) VALUES (?, ?)")->execute([$clave, $valor === null ? null : (string) $valor]);
}

/** Clave de un medicamento del inventario sin la sucursal (la que se guarda en inv_clave). */
function claveMedicamentoTienda(array $lote): string {
    $k = claveGrupoInventario($lote);
    return substr($k, strpos($k, '|') + 1);
}

/**
 * Medicamentos del inventario disponibles para la tienda: clave → datos con
 * existencia total (lotes ingresados y no vencidos) y precio del lote que vence primero.
 */
function inventarioParaTienda(PDO $conn): array {
    $suc = (int) ajusteTienda($conn, 'id_sucursal', 0);
    $sql = "SELECT * FROM inventario
            WHERE estado_ingreso = 'Ingresado' AND cantidad_med > 0
              AND (fecha_vencimiento IS NULL OR fecha_vencimiento >= CURDATE())"
         . ($suc ? " AND id_sucursal = " . $suc : "");
    $res = [];
    foreach ($conn->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $k = claveMedicamentoTienda($l);
        $v = $l['fecha_vencimiento'] ?: '9999-12-31';
        if (!isset($res[$k])) {
            $res[$k] = [
                'clave' => $k,
                'nombre' => $l['nom_medicamento'],
                'molecula' => $l['mol_medicamento'],
                'presentacion' => $l['presentacion_med'],
                'casa' => $l['casa_farmaceutica'],
                'codigo' => $l['codigo_medicamento'] ?: $l['codigo_referencia'],
                'stock' => 0,
                'precio' => null,
                '_venc' => null,
            ];
        }
        $res[$k]['stock'] += (int) $l['cantidad_med'];
        if ($res[$k]['_venc'] === null || $v < $res[$k]['_venc']) {
            $res[$k]['_venc'] = $v;
            $res[$k]['precio'] = $l['precio_venta'] !== null ? (float) $l['precio_venta'] : null;
        }
    }
    foreach ($res as &$r) unset($r['_venc']);
    unset($r);
    return $res;
}

/** Último precio de venta registrado de cada medicamento (aunque no tenga existencia). */
function preciosInventarioTodos(PDO $conn): array {
    $res = [];
    foreach ($conn->query("SELECT * FROM inventario WHERE precio_venta IS NOT NULL ORDER BY id_inventario")->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $res[claveMedicamentoTienda($l)] = (float) $l['precio_venta'];
    }
    return $res;
}

/** Unidades apartadas por pedidos web que aún no se convierten en venta (por slug de presentación). */
function reservadoPedidosWeb(PDO $conn): array {
    $res = [];
    $q = $conn->query("
        SELECT d.presentacion_id, SUM(d.cantidad) AS cant
        FROM detalle_pedidos_web d
        JOIN pedidos_web pw ON pw.id_pedido_web = d.id_pedido_web
        WHERE pw.id_pedido IS NULL AND pw.estado IN ('Pendiente', 'Confirmado')
        GROUP BY d.presentacion_id
    ");
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $res[$r['presentacion_id']] = (int) $r['cant'];
    return $res;
}

function promoVigente(array $x): bool {
    $hoy = (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('Y-m-d');
    return !empty($x['activa'] ?? $x['activo'] ?? 0)
        && (empty($x['fecha_inicio']) || $x['fecha_inicio'] <= $hoy)
        && (empty($x['fecha_fin']) || $x['fecha_fin'] >= $hoy);
}

function montoDescuento(string $tipo, float $valor, float $base): float {
    $d = $tipo === 'monto' ? $valor : $base * min(100, max(0, $valor)) / 100;
    return round(min(max(0, $d), $base), 2);
}

/** URL pública de una foto guardada (ruta relativa a la raíz del sistema). */
function urlFotoTienda(?string $ruta, string $base): ?string {
    if (!$ruta) return null;
    if (preg_match('#^https?://#', $ruta)) return $ruta;
    return rtrim($base, '/') . '/' . ltrim($ruta, '/');
}

/** URL base del sistema (para armar URLs de fotos), p. ej. https://app.clinova.com.gt */
function urlBaseSistema(int $niveles = 1): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    for ($i = 1; $i < $niveles; $i++) $dir = dirname($dir);
    $dir = rtrim($dir, '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/**
 * Catálogo en vivo para el sitio: solo productos publicados, con existencia
 * y precios tomados del inventario y las promociones vigentes aplicadas.
 *
 * @return array{categorias:array, productos:array, presentaciones:array}
 *   presentaciones = slug → datos para validar un pedido.
 */
function catalogoTiendaEnVivo(PDO $conn, string $baseUrl): array {
    asegurarTablasTienda($conn);
    $inv = inventarioParaTienda($conn);
    $reservado = reservadoPedidosWeb($conn);

    $cats = $conn->query("SELECT * FROM tienda_categorias WHERE activa = 1 ORDER BY orden, nombre")->fetchAll(PDO::FETCH_ASSOC);
    $slugCat = [];
    foreach ($cats as $c) $slugCat[(int) $c['id_categoria']] = $c['slug'];

    $promos = array_values(array_filter(
        $conn->query("SELECT * FROM tienda_promociones WHERE activa = 1")->fetchAll(PDO::FETCH_ASSOC),
        'promoVigente'
    ));

    $prods = $conn->query("SELECT * FROM tienda_productos WHERE publicado = 1 ORDER BY orden, nombre")->fetchAll(PDO::FETCH_ASSOC);
    $presRows = $conn->query("
        SELECT pr.* FROM tienda_presentaciones pr
        JOIN tienda_productos p ON p.id_producto = pr.id_producto
        WHERE pr.activa = 1 AND p.publicado = 1
        ORDER BY pr.orden, pr.id_presentacion
    ")->fetchAll(PDO::FETCH_ASSOC);
    $presPorProd = [];
    foreach ($presRows as $r) $presPorProd[(int) $r['id_producto']][] = $r;

    $productos = [];
    $mapa = [];
    $preciosTodos = null;
    foreach ($prods as $p) {
        $idP = (int) $p['id_producto'];
        if (empty($presPorProd[$idP])) continue;

        // Mejor promoción para este producto
        $promosProd = array_filter($promos, fn($pm) =>
            $pm['alcance'] === 'todo'
            || ($pm['alcance'] === 'categoria' && (int) $pm['id_categoria'] === (int) $p['id_categoria'])
            || ($pm['alcance'] === 'producto' && (int) $pm['id_producto'] === $idP));

        $lista = [];
        $etiquetaPromo = null;
        foreach ($presPorProd[$idP] as $pr) {
            $vinc = $pr['inv_clave'] ? ($inv[$pr['inv_clave']] ?? null) : null;
            if ($pr['inv_clave']) {
                $stock = $vinc ? (int) $vinc['stock'] : 0;
                $precioBase = $pr['precio'] !== null ? (float) $pr['precio'] : ($vinc['precio'] ?? null);
                if ($precioBase === null) {     // sin existencia: se muestra agotado con su último precio
                    if ($preciosTodos === null) $preciosTodos = preciosInventarioTodos($conn);
                    $precioBase = $preciosTodos[$pr['inv_clave']] ?? null;
                }
            } else {
                $stock = $pr['stock_manual'] !== null ? (int) $pr['stock_manual'] : null;
                $precioBase = $pr['precio'] !== null ? (float) $pr['precio'] : null;
            }
            if ($precioBase === null || $precioBase <= 0) continue;     // sin precio no se vende
            if ($stock !== null) $stock = max(0, $stock - ($reservado[$pr['slug']] ?? 0));

            $mejor = 0.0;
            $promoUsada = null;
            foreach ($promosProd as $pm) {
                $d = montoDescuento($pm['tipo'], (float) $pm['valor'], $precioBase);
                if ($d > $mejor) { $mejor = $d; $promoUsada = $pm; }
            }
            $precio = round($precioBase - $mejor, 2);
            if ($promoUsada) {
                $etiquetaPromo = $promoUsada['etiqueta'] ?: ($promoUsada['tipo'] === 'porcentaje'
                    ? '-' . rtrim(rtrim(number_format((float) $promoUsada['valor'], 2), '0'), '.') . '%'
                    : 'Oferta');
            }

            $item = ['id' => $pr['slug'], 'nombre' => $pr['nombre'], 'precio' => $precio];
            if ($mejor > 0) $item['precio_antes'] = round($precioBase, 2);
            if ($stock !== null) $item['stock'] = $stock;
            $foto = urlFotoTienda($pr['foto'], $baseUrl);
            if ($foto) $item['foto'] = $foto;
            $lista[] = $item;

            $mapa[$pr['slug']] = [
                'id_presentacion' => (int) $pr['id_presentacion'],
                'producto' => $p['nombre'],
                'presentacion' => $pr['nombre'],
                'precio' => $precio,
                'stock' => $stock,
                'inv_clave' => $pr['inv_clave'],
            ];
        }
        if (!$lista) continue;

        $prod = [
            'id' => $p['slug'],
            'nombre' => $p['nombre'],
            'categoria' => $slugCat[(int) $p['id_categoria']] ?? '',
            'descripcion' => (string) $p['descripcion'],
            'presentaciones' => $lista,
        ];
        if ($p['corto']) $prod['corto'] = $p['corto'];
        $etq = $etiquetaPromo ?: $p['etiqueta'];
        if ($etq) $prod['etiqueta'] = $etq;
        if ($etiquetaPromo) $prod['promo'] = true;
        $foto = urlFotoTienda($p['foto'], $baseUrl);
        if ($foto) $prod['foto'] = $foto;
        $productos[] = $prod;
    }

    $categorias = array_map(fn($c) => [
        'id' => $c['slug'],
        'corto' => $c['corto'] ?: $c['nombre'],
        'nombre' => $c['nombre'],
        'descripcion' => (string) $c['descripcion'],
        'icono' => $c['icono'],
        'color' => $c['color'],
    ], $cats);

    return ['categorias' => $categorias, 'productos' => $productos, 'presentaciones' => $mapa];
}

/**
 * Valida un cupón contra un subtotal.
 * @return array{ok:bool, descuento?:float, mensaje?:string, error?:string, cupon?:array}
 */
function validarCuponTienda(PDO $conn, string $codigo, float $subtotal, bool $bloquear = false): array {
    $codigo = strtoupper(trim($codigo));
    if ($codigo === '') return ['ok' => false, 'error' => 'Escribe un cupón.'];
    $st = $conn->prepare("SELECT * FROM tienda_cupones WHERE codigo = ?" . ($bloquear ? " FOR UPDATE" : ""));
    $st->execute([$codigo]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c || !$c['activo']) return ['ok' => false, 'error' => 'Este cupón no es válido.'];
    $hoy = (new DateTime('now', new DateTimeZone('America/Guatemala')))->format('Y-m-d');
    if ($c['fecha_inicio'] && $c['fecha_inicio'] > $hoy) return ['ok' => false, 'error' => 'Este cupón todavía no está vigente.'];
    if ($c['fecha_fin'] && $c['fecha_fin'] < $hoy) return ['ok' => false, 'error' => 'Este cupón ya venció.'];
    if ($c['usos_max'] !== null && (int) $c['usos'] >= (int) $c['usos_max']) return ['ok' => false, 'error' => 'Este cupón ya se agotó.'];
    if ($subtotal < (float) $c['minimo']) {
        return ['ok' => false, 'error' => 'Este cupón es para compras desde Q' . number_format((float) $c['minimo'], 2) . '.'];
    }
    $d = montoDescuento($c['tipo'], (float) $c['valor'], $subtotal);
    $txt = $c['tipo'] === 'porcentaje'
        ? rtrim(rtrim(number_format((float) $c['valor'], 2), '0'), '.') . '% de descuento'
        : 'Q' . number_format((float) $c['valor'], 2) . ' de descuento';
    return ['ok' => true, 'descuento' => $d, 'mensaje' => 'Cupón aplicado: ' . $txt . '.', 'cupon' => $c];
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

/** Slug url-friendly a partir de un texto. */
function slugTienda(string $txt, int $max = 60): string {
    $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $txt);
    $s = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', (string) $s));
    $s = trim($s, '-');
    return substr($s ?: 'item', 0, $max);
}

function slugUnicoTienda(PDO $conn, string $tabla, string $base, ?int $excluirId = null, string $colId = ''): string {
    $base = slugTienda($base);
    $slug = $base;
    $st = $conn->prepare("SELECT COUNT(*) FROM `$tabla` WHERE slug = ?" . ($excluirId ? " AND `$colId` <> " . (int) $excluirId : ''));
    for ($i = 2; $i < 500; $i++) {
        $st->execute([$slug]);
        if (!(int) $st->fetchColumn()) return $slug;
        $slug = substr($base, 0, 55) . '-' . $i;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}
