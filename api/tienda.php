<?php
/**
 * API pública de la tienda en línea (sitio web Clinova → sistema).
 *
 *   GET  tienda.php?a=catalogo            → { ok, categorias, productos }
 *   POST tienda.php?a=pedido              → { ok, numero, estado, subtotal, descuento, envio, total }
 *   GET  tienda.php?a=estado&numero=XXX   → { ok, estado }
 *   POST tienda.php?a=cupon               → { ok, descuento, mensaje }
 *
 * No usa sesión. El sitio nunca manda precios: aquí se recalculan con el
 * catálogo del módulo "Tienda en línea" (existencia y precio del inventario,
 * promociones y cupones). Los pedidos aparecen en ese mismo módulo.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/tienda_web.php';

// Sitios que pueden llamar a esta API (además de los de config/tienda.php, si existe)
$origenesPermitidos = [
    'https://clinova.com.gt',
    'https://www.clinova.com.gt',
    'https://servimedic.com.gt',
    'https://www.servimedic.com.gt',
    'https://clinova.onrender.com',
];
$cfgTienda = is_file(__DIR__ . '/../config/tienda.php') ? (include __DIR__ . '/../config/tienda.php') : [];
if (!empty($cfgTienda['origenes']) && is_array($cfgTienda['origenes'])) {
    $origenesPermitidos = array_merge($origenesPermitidos, $cfgTienda['origenes']);
}

$origen = $_SERVER['HTTP_ORIGIN'] ?? '';
$origenLocal = (bool) preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#', $origen);
if ($origen && (in_array($origen, $origenesPermitidos, true) || $origenLocal)) {
    header('Access-Control-Allow-Origin: ' . $origen);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function responder(array $data, int $codigo = 200): void {
    http_response_code($codigo);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

function texto($v, int $max): string {
    $s = trim(preg_replace('/\s+/u', ' ', (string) $v));
    return mb_substr($s, 0, $max);
}

$accion = $_GET['a'] ?? '';

try {
    switch ($accion) {

        case 'catalogo':
            $conn = (new Database())->getConnection();
            $cat = catalogoTiendaEnVivo($conn, urlBaseSistema(2));
            unset($cat['presentaciones']);
            responder(['ok' => true, 'actualizado' => date('c')] + $cat);

        case 'estado':
            $numero = strtoupper(texto($_GET['numero'] ?? '', 30));
            if (!preg_match('/^[A-Z]{1,5}-\d{6}-[A-Z0-9]{4}$/', $numero)) {
                responder(['ok' => false, 'error' => 'Número de pedido no válido'], 400);
            }
            $conn = (new Database())->getConnection();
            asegurarTablasPedidosWeb($conn);
            $stmt = $conn->prepare("
                SELECT pw.estado, p.estado_pedido, p.guia_estado
                FROM pedidos_web pw
                LEFT JOIN pedidos p ON p.id_pedido = pw.id_pedido
                WHERE pw.numero = ?
            ");
            $stmt->execute([$numero]);
            $pw = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$pw) responder(['ok' => false, 'error' => 'Pedido no encontrado'], 404);
            responder(['ok' => true, 'numero' => $numero, 'estado' => estadoPublicoPedidoWeb($pw)]);

        case 'cupon':
            $d = json_decode((string) file_get_contents('php://input'), true);
            if (!is_array($d)) responder(['ok' => false, 'error' => 'Datos inválidos'], 400);
            $conn = (new Database())->getConnection();
            $cat = catalogoTiendaEnVivo($conn, urlBaseSistema(2));
            $sub = 0.0;
            foreach ((array) ($d['items'] ?? []) as $it) {
                $pr = $cat['presentaciones'][(string) ($it['presentacion'] ?? '')] ?? null;
                $cant = max(0, min(99, (int) ($it['cantidad'] ?? 0)));
                if ($pr) $sub += $pr['precio'] * $cant;
            }
            $r = validarCuponTienda($conn, texto($d['codigo'] ?? '', 30), round($sub, 2));
            unset($r['cupon']);
            responder($r);

        case 'pedido':
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                responder(['ok' => false, 'error' => 'Método no permitido'], 405);
            }
            $raw = file_get_contents('php://input');
            if (strlen($raw) > 20000) responder(['ok' => false, 'error' => 'Pedido demasiado grande'], 413);
            $d = json_decode($raw, true);
            if (!is_array($d)) responder(['ok' => false, 'error' => 'Datos inválidos'], 400);

            // Bots: el campo oculto "website" debe venir vacío
            if (!empty($d['website'])) responder(['ok' => false, 'error' => 'No se pudo registrar el pedido'], 400);

            // ---------- Cliente ----------
            $c = is_array($d['cliente'] ?? null) ? $d['cliente'] : [];
            $cli = [
                'nombre'       => texto($c['nombre'] ?? '', 80),
                'telefono'     => preg_replace('/\D/', '', (string) ($c['telefono'] ?? '')),
                'correo'       => texto($c['correo'] ?? '', 100),
                'departamento' => texto($c['departamento'] ?? '', 40),
                'municipio'    => texto($c['municipio'] ?? '', 60),
                'direccion'    => texto($c['direccion'] ?? '', 160),
                'referencias'  => texto($c['referencias'] ?? '', 160),
                'nit'          => strtoupper(texto($c['nit'] ?? '', 15)) ?: 'CF',
                'pago'         => texto($c['pago'] ?? '', 20),
            ];
            $errores = [];
            if (mb_strlen($cli['nombre']) < 3) $errores[] = 'nombre';
            if (!preg_match('/^\d{8}$/', $cli['telefono'])) $errores[] = 'teléfono (8 dígitos)';
            if ($cli['correo'] !== '' && !filter_var($cli['correo'], FILTER_VALIDATE_EMAIL)) $errores[] = 'correo';
            if ($cli['departamento'] === '') $errores[] = 'departamento';
            if (mb_strlen($cli['municipio']) < 2) $errores[] = 'municipio';
            if (mb_strlen($cli['direccion']) < 6) $errores[] = 'dirección';
            if (!preg_match('/^(CF|[0-9]{1,12}-?[0-9K]?)$/', $cli['nit'])) $errores[] = 'NIT';
            if (!isset(PEDIDO_WEB_PAGOS[$cli['pago']])) $errores[] = 'método de pago';
            if ($errores) responder(['ok' => false, 'error' => 'Revisa estos datos: ' . implode(', ', $errores) . '.']);

            // ---------- Productos (precios del servidor) ----------
            $items = is_array($d['items'] ?? null) ? $d['items'] : [];
            if (!$items) responder(['ok' => false, 'error' => 'Tu carrito está vacío.']);
            if (count($items) > 50) responder(['ok' => false, 'error' => 'Demasiados productos en un pedido.']);

            $conn = (new Database())->getConnection();
            $catalogo = catalogoTiendaEnVivo($conn, urlBaseSistema(2))['presentaciones'];
            $lineas = [];
            $faltantes = [];
            foreach ($items as $it) {
                $pid = texto($it['presentacion'] ?? '', 60);
                $cant = (int) ($it['cantidad'] ?? 0);
                if ($cant < 1 || $cant > 99) responder(['ok' => false, 'error' => 'Cantidad no válida.']);
                $pr = $catalogo[$pid] ?? null;
                if (!$pr || $pr['stock'] === 0) { $faltantes[] = $pid; continue; }
                if (isset($lineas[$pid])) $lineas[$pid]['cantidad'] += $cant;
                else $lineas[$pid] = $pr + ['id' => $pid, 'cantidad' => $cant];
            }
            foreach ($lineas as $l) {
                if ($l['stock'] !== null && $l['cantidad'] > $l['stock']) {
                    responder(['ok' => false, 'recargar' => true, 'error' => 'Solo hay ' . $l['stock'] . ' unidad(es) disponibles de ' . $l['producto'] . ' ' . $l['presentacion'] . '.']);
                }
            }
            if ($faltantes) {
                responder(['ok' => false, 'recargar' => true, 'error' => 'Algunos productos de tu carrito ya no están disponibles. Revisa tu carrito e intenta de nuevo.']);
            }

            $subtotal = 0.0;
            foreach ($lineas as &$l) {
                $l['subtotal'] = round($l['precio'] * $l['cantidad'], 2);
                $subtotal += $l['subtotal'];
            }
            unset($l);
            $subtotal = round($subtotal, 2);
            $envio = null;      // se confirma por WhatsApp
            $codigoCupon = strtoupper(texto($d['cupon'] ?? '', 30));

            // Límite simple: máximo 5 pedidos por conexión cada 10 minutos
            $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|clinova');
            $stmt = $conn->prepare("SELECT COUNT(*) FROM pedidos_web WHERE ip_hash = ? AND fecha_pedido > (NOW() - INTERVAL 10 MINUTE)");
            $stmt->execute([$ipHash]);
            if ((int) $stmt->fetchColumn() >= 5) {
                responder(['ok' => false, 'error' => 'Recibimos varios pedidos seguidos. Espera unos minutos o escríbenos por WhatsApp.'], 429);
            }

            $conn->beginTransaction();
            $descuento = 0.0;
            if ($codigoCupon !== '') {
                $cup = validarCuponTienda($conn, $codigoCupon, $subtotal, true);
                if (!$cup['ok']) {
                    $conn->rollBack();
                    responder(['ok' => false, 'error' => $cup['error']]);
                }
                $descuento = $cup['descuento'];
                $conn->prepare("UPDATE tienda_cupones SET usos = usos + 1 WHERE id_cupon = ?")->execute([$cup['cupon']['id_cupon']]);
            }
            $total = round($subtotal - $descuento, 2);
            $numero = generarNumeroPedidoWeb($conn, $cfgTienda['prefijo'] ?? 'CL');
            $stmt = $conn->prepare("
                INSERT INTO pedidos_web (
                    numero, estado, cliente_nombre, cliente_telefono, cliente_correo,
                    departamento, municipio, direccion, referencias, nit, metodo_pago,
                    nota, cupon, subtotal, descuento, envio, total, ip_hash
                ) VALUES (?, 'Pendiente', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $numero, $cli['nombre'], $cli['telefono'], $cli['correo'] ?: null,
                $cli['departamento'], $cli['municipio'], $cli['direccion'], $cli['referencias'] ?: null,
                $cli['nit'], $cli['pago'],
                texto($d['nota'] ?? '', 500) ?: null,
                $codigoCupon ?: null,
                $subtotal, $descuento, $envio, $total, $ipHash,
            ]);
            $idPw = (int) $conn->lastInsertId();

            $stmt = $conn->prepare("
                INSERT INTO detalle_pedidos_web (id_pedido_web, presentacion_id, inv_clave, producto, presentacion, cantidad, precio_unitario, subtotal)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($lineas as $l) {
                $stmt->execute([$idPw, $l['id'], $l['inv_clave'], $l['producto'], $l['presentacion'], $l['cantidad'], $l['precio'], $l['subtotal']]);
            }
            $conn->commit();

            responder([
                'ok' => true,
                'numero' => $numero,
                'estado' => 'Pendiente',
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'envio' => $envio,
                'total' => $total,
            ]);

        default:
            responder(['ok' => false, 'error' => 'Acción no válida'], 400);
    }
} catch (Throwable $e) {
    if (isset($conn) && $conn instanceof PDO && $conn->inTransaction()) $conn->rollBack();
    error_log('API tienda: ' . $e->getMessage());
    responder(['ok' => false, 'error' => 'No pudimos registrar tu pedido en este momento. Intenta de nuevo o escríbenos por WhatsApp.'], 500);
}
