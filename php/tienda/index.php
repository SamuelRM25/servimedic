<?php
/**
 * Módulo "Tienda en línea": pedidos que llegan desde clinova.com.gt,
 * catálogo publicado (vinculado al inventario, con fotos), cupones y promociones.
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/tienda_web.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../index.php');
    exit();
}
if (!in_array($_SESSION['rol'] ?? '', ['Administrador', 'Mayoreo'], true)) {
    header('Location: ../dashboard/index.php');
    exit();
}

const SITIO_TIENDA = 'https://clinova.com.gt';

try {
    $conn = (new Database())->getConnection();
    asegurarTablasTienda($conn);
    $baseUrl = urlBaseSistema(3);

    // ---------- Pedidos ----------
    $pedidos = $conn->query("
        SELECT pw.*, p.cotizacion_numero, p.es_cotizacion, p.estado_pedido, p.guia_estado,
               (SELECT v.numero_venta FROM ventas v WHERE v.id_pedido = pw.id_pedido ORDER BY v.id_venta DESC LIMIT 1) AS numero_venta,
               u.nombre AS gestionado_por
        FROM pedidos_web pw
        LEFT JOIN pedidos p ON p.id_pedido = pw.id_pedido
        LEFT JOIN usuarios u ON u.id = pw.id_usuario_gestion
        ORDER BY pw.fecha_pedido DESC
        LIMIT 500
    ")->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    if ($pedidos) {
        $in = implode(',', array_map(fn($x) => (int) $x['id_pedido_web'], $pedidos));
        foreach ($conn->query("SELECT * FROM detalle_pedidos_web WHERE id_pedido_web IN ($in) ORDER BY id_detalle")->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $items[(int) $it['id_pedido_web']][] = $it;
        }
    }
    foreach ($pedidos as &$pr) {
        $pr['items'] = $items[(int) $pr['id_pedido_web']] ?? [];
        $pr['pago_nombre'] = PEDIDO_WEB_PAGOS[$pr['metodo_pago']] ?? $pr['metodo_pago'];
        $pr['estado_publico'] = estadoPublicoPedidoWeb($pr);
        $pr['fecha_txt'] = fechaGT($pr['fecha_pedido'], 'd/m/Y H:i');
    }
    unset($pr);
    $pendientes = count(array_filter($pedidos, fn($x) => $x['estado'] === 'Pendiente'));
    $ultimoId = $pedidos ? max(array_map(fn($x) => (int) $x['id_pedido_web'], $pedidos)) : 0;

    // ---------- Catálogo ----------
    $categorias = $conn->query("SELECT * FROM tienda_categorias ORDER BY orden, nombre")->fetchAll(PDO::FETCH_ASSOC);
    $productos = $conn->query("SELECT * FROM tienda_productos ORDER BY orden, nombre")->fetchAll(PDO::FETCH_ASSOC);
    $presentaciones = $conn->query("SELECT * FROM tienda_presentaciones ORDER BY orden, id_presentacion")->fetchAll(PDO::FETCH_ASSOC);

    // Lo que ve hoy el cliente (stock y precio en vivo)
    $vivo = catalogoTiendaEnVivo($conn, $baseUrl)['presentaciones'];
    $inv = inventarioParaTienda($conn);

    $presPorProd = [];
    foreach ($presentaciones as $p) {
        $p['vivo'] = $vivo[$p['slug']] ?? null;
        $p['inv'] = $p['inv_clave'] ? ($inv[$p['inv_clave']] ?? null) : null;
        $presPorProd[(int) $p['id_producto']][] = $p;
    }
    foreach ($productos as &$p) {
        $p['presentaciones'] = $presPorProd[(int) $p['id_producto']] ?? [];
        $p['foto_url'] = urlFotoTienda($p['foto'], $baseUrl);
    }
    unset($p);

    // Todos los medicamentos del inventario (también sin existencia) para vincular
    $medicamentos = [];
    foreach ($conn->query("SELECT * FROM inventario ORDER BY nom_medicamento")->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $k = claveMedicamentoTienda($l);
        if (!isset($medicamentos[$k])) {
            $medicamentos[$k] = [
                'clave' => $k,
                'nombre' => $l['nom_medicamento'],
                'molecula' => $l['mol_medicamento'],
                'presentacion' => $l['presentacion_med'],
                'casa' => $l['casa_farmaceutica'],
                'codigo' => $l['codigo_medicamento'] ?: $l['codigo_referencia'],
                'stock' => $inv[$k]['stock'] ?? 0,
                'precio' => $inv[$k]['precio'] ?? ($l['precio_venta'] !== null ? (float) $l['precio_venta'] : null),
            ];
        }
    }
    $medicamentos = array_values($medicamentos);

    $cupones = $conn->query("SELECT * FROM tienda_cupones ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    $promociones = $conn->query("SELECT * FROM tienda_promociones ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cupones as &$c) $c['vigente'] = promoVigente($c) && ($c['usos_max'] === null || (int) $c['usos'] < (int) $c['usos_max']);
    unset($c);
    foreach ($promociones as &$pm) $pm['vigente'] = promoVigente($pm);
    unset($pm);

    $sucursales = $conn->query("SELECT id_sucursal, nombre FROM sucursales WHERE activa = 1 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
    $sucursalTienda = (int) ajusteTienda($conn, 'id_sucursal', 0);

    $nPublicados = count(array_filter($productos, fn($p) => $p['publicado']));
    $nSinVincular = count(array_filter($productos, fn($p) => array_filter($p['presentaciones'], fn($x) => !$x['inv_clave'])));
} catch (Exception $e) {
    die('Error: ' . htmlspecialchars($e->getMessage()));
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tienda en línea - CLINOVA</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        :root {
            --orange: #FF3D00; --blue: #1FA8FF; --blue-dark: #0277BD;
            --text: #2D3748; --muted: #718096; --bg: #F7FAFC; --border: #E2E8F0;
            --ok: #38A169; --warn: #D69E2E; --danger: #E53E3E;
        }
        body { font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: var(--bg); color: var(--text); }
        .container { max-width: 1600px; margin: 0 auto; padding: 2rem; }
        .page-header { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.75rem; }
        .page-title-section { display: flex; align-items: center; gap: 1rem; }
        .back-btn { display: flex; align-items: center; justify-content: center; width: 40px; height: 40px; background: #fff; border: 1px solid var(--border); border-radius: 10px; color: var(--text); text-decoration: none; transition: all .3s; }
        .back-btn:hover { background: linear-gradient(135deg, var(--orange), var(--blue)); color: #fff; border-color: transparent; }
        .page-title { font-size: 1.75rem; font-weight: 700; }
        .page-sub { font-size: .85rem; color: var(--muted); }
        .header-actions { display: flex; gap: .5rem; flex-wrap: wrap; }

        .btn { display: inline-flex; align-items: center; gap: .45rem; padding: .6rem 1.15rem; border-radius: 10px; font-size: .88rem; font-weight: 600; cursor: pointer; border: none; text-decoration: none; transition: all .25s; font-family: inherit; }
        .btn-primary { background: linear-gradient(135deg, var(--orange), #E63400); color: #fff; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(255,107,53,.3); }
        .btn-blue { background: linear-gradient(135deg, var(--blue), var(--blue-dark)); color: #fff; }
        .btn-secondary { background: #fff; color: var(--text); border: 2px solid var(--border); }
        .btn-secondary:hover { border-color: var(--blue); color: var(--blue-dark); }
        .btn-sm { padding: .4rem .8rem; font-size: .8rem; }
        .btn:disabled { opacity: .6; cursor: not-allowed; transform: none; }

        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
        .stat-card { background: #fff; padding: 1.15rem 1.25rem; border-radius: 16px; box-shadow: 0 2px 8px rgba(0,0,0,.05); }
        .stat-label { font-size: .82rem; color: var(--muted); margin-bottom: .35rem; }
        .stat-value { font-size: 1.6rem; font-weight: 700; }

        .tabs { display: flex; gap: .5rem; margin-bottom: 1.25rem; flex-wrap: wrap; }
        .tab { display: inline-flex; align-items: center; gap: .5rem; padding: .6rem 1.2rem; border-radius: 10px; border: 2px solid var(--border); background: #fff; font-size: .9rem; font-weight: 600; color: var(--muted); cursor: pointer; font-family: inherit; transition: all .25s; }
        .tab.active { background: linear-gradient(135deg, var(--blue), var(--blue-dark)); color: #fff; border-color: transparent; }
        .tab-count { background: rgba(0,0,0,.08); border-radius: 999px; padding: .05rem .5rem; font-size: .75rem; }
        .tab.active .tab-count { background: rgba(255,255,255,.25); }
        .tab-count.alert { background: var(--danger); color: #fff; }
        .tab-count.alert.zero { background: rgba(0,0,0,.08); color: inherit; }

        .panel { background: #fff; border-radius: 16px; box-shadow: 0 2px 8px rgba(0,0,0,.05); overflow: hidden; }
        .toolbar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; padding: .9rem 1rem; border-bottom: 1px solid #EDF2F7; }
        .toolbar .grow { flex: 1; min-width: 200px; }
        .toolbar .hint { margin-left: auto; font-size: .78rem; color: var(--muted); }
        .chip { border: 1px solid var(--border); background: #fff; border-radius: 999px; padding: .3rem .8rem; font-size: .8rem; cursor: pointer; font-family: inherit; }
        .chip.active { background: #2B6CB0; border-color: #2B6CB0; color: #fff; }
        .chip b { font-weight: 600; margin-left: .2rem; }
        .search { width: 100%; padding: .55rem .9rem .55rem 2.2rem; border: 2px solid var(--border); border-radius: 10px; font-family: inherit; font-size: .88rem; background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='%23A0AEC0' viewBox='0 0 16 16'%3E%3Cpath d='M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85zm-5.242.656a5 5 0 1 1 0-10 5 5 0 0 1 0 10z'/%3E%3C/svg%3E") no-repeat .7rem center; }
        .search:focus, .form-control:focus { outline: none; border-color: var(--blue); }

        table { width: 100%; border-collapse: collapse; }
        thead th { background: linear-gradient(135deg, var(--orange), var(--blue)); color: #fff; font-size: .82rem; font-weight: 600; text-align: left; padding: .85rem 1rem; white-space: nowrap; }
        tbody td { padding: .85rem 1rem; border-bottom: 1px solid #EDF2F7; font-size: .86rem; vertical-align: middle; }
        tbody tr:hover { background: #FAFCFF; }
        .table-wrapper { overflow-x: auto; }
        .empty td { text-align: center; color: var(--muted); padding: 2.5rem 1rem; }
        small { color: var(--muted); }
        .row-new td:first-child { box-shadow: inset 4px 0 0 var(--danger); }

        .act { display: flex; gap: .35rem; }
        .act-btn { width: 34px; height: 34px; border-radius: 9px; border: 1px solid var(--border); background: #fff; color: var(--text); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; text-decoration: none; transition: all .2s; }
        .act-btn:hover { border-color: var(--blue); color: var(--blue-dark); }
        .act-btn.ok { color: var(--ok); } .act-btn.danger { color: var(--danger); }

        .estado-select { border: 1px solid var(--border); border-radius: 8px; padding: .25rem .4rem; font-family: inherit; font-size: .8rem; font-weight: 600; cursor: pointer; }
        .estado-select[data-estado="Pendiente"] { background: #FED7D7; color: #742A2A; }
        .estado-select[data-estado="Confirmado"] { background: #BEE3F8; color: #2C5282; }
        .estado-select[data-estado="Enviado"] { background: #E9D8FD; color: #44337A; }
        .estado-select[data-estado="Entregado"] { background: #C6F6D5; color: #22543D; }
        .estado-select[data-estado="Cancelado"] { background: #EDF2F7; color: #4A5568; }
        .link-doc { display: inline-block; margin-top: .2rem; font-size: .75rem; color: #2F855A; font-weight: 600; }
        .badge { display: inline-flex; align-items: center; gap: .25rem; padding: .15rem .55rem; border-radius: 999px; font-size: .72rem; font-weight: 600; }
        .b-ok { background: #C6F6D5; color: #22543D; } .b-off { background: #EDF2F7; color: #4A5568; }
        .b-warn { background: #FEFCBF; color: #744210; } .b-bad { background: #FED7D7; color: #742A2A; }
        .b-promo { background: #FFE4D6; color: #C2410C; }

        .new-banner { display: none; align-items: center; gap: .75rem; margin-bottom: 1rem; padding: .75rem 1rem; border-radius: 10px; background: #FFF5F5; border: 1px solid #FEB2B2; color: #742A2A; font-size: .9rem; }
        .new-banner.show { display: flex; }
        .new-banner .btn { margin-left: auto; }

        /* Catálogo */
        .prod-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 1rem; padding: 1rem; }
        .prod-card { border: 1px solid var(--border); border-radius: 14px; overflow: hidden; display: flex; flex-direction: column; background: #fff; transition: box-shadow .2s; }
        .prod-card:hover { box-shadow: 0 6px 20px rgba(15,23,42,.08); }
        .prod-card.oculto { opacity: .72; }
        .prod-photo { position: relative; aspect-ratio: 4 / 3; background: linear-gradient(135deg, #F7FAFC, #EDF2F7); display: flex; align-items: center; justify-content: center; cursor: pointer; }
        .prod-photo img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
        .prod-photo .ph { text-align: center; color: #A0AEC0; font-size: .8rem; }
        .prod-photo .ph i { font-size: 2rem; display: block; margin-bottom: .25rem; }
        .prod-photo .tags { position: absolute; top: .5rem; left: .5rem; display: flex; gap: .3rem; flex-wrap: wrap; }
        .prod-body { padding: .85rem 1rem; flex: 1; display: flex; flex-direction: column; gap: .5rem; }
        .prod-name { font-weight: 600; font-size: .98rem; line-height: 1.3; }
        .prod-cat { font-size: .72rem; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
        .pres-list { list-style: none; display: flex; flex-direction: column; gap: .35rem; }
        .pres-list li { display: grid; grid-template-columns: 1fr auto; gap: .1rem .5rem; font-size: .8rem; background: #F7FAFC; border-radius: 8px; padding: .4rem .55rem; }
        .pres-list .p-inv { grid-column: 1 / -1; font-size: .72rem; color: var(--muted); }
        .pres-list .p-inv.bad { color: #B7791F; }
        .price-now { font-weight: 700; } .price-old { text-decoration: line-through; color: var(--muted); font-size: .75rem; margin-right: .25rem; }
        .prod-foot { display: flex; align-items: center; gap: .5rem; padding: .7rem 1rem; border-top: 1px solid #EDF2F7; }
        .prod-foot .act { margin-left: auto; }
        .switch { position: relative; display: inline-flex; align-items: center; gap: .5rem; cursor: pointer; font-size: .8rem; font-weight: 600; user-select: none; }
        .form-group label.switch { display: inline-flex; margin-bottom: 0; }
        .switch input { display: none; }
        .switch .track { width: 38px; height: 22px; border-radius: 999px; background: #CBD5E0; position: relative; transition: background .2s; }
        .switch .track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #fff; transition: transform .2s; box-shadow: 0 1px 3px rgba(0,0,0,.2); }
        .switch input:checked + .track { background: var(--ok); }
        .switch input:checked + .track::after { transform: translateX(16px); }
        .empty-box { text-align: center; padding: 3rem 1rem; color: var(--muted); grid-column: 1 / -1; }
        .empty-box i { font-size: 2.4rem; display: block; margin-bottom: .5rem; }

        /* Modales */
        .modal-overlay { position: fixed; inset: 0; background: rgba(15,23,42,.55); display: none; align-items: flex-start; justify-content: center; padding: 2rem 1rem; z-index: 1000; overflow-y: auto; }
        .modal-overlay.show { display: flex; }
        .modal { background: #fff; border-radius: 18px; width: 100%; max-width: 760px; box-shadow: 0 20px 60px rgba(0,0,0,.25); overflow: hidden; margin: auto; }
        .modal-header { display: flex; align-items: center; justify-content: space-between; padding: 1.1rem 1.5rem; background: linear-gradient(135deg, var(--orange), var(--blue)); color: #fff; }
        .modal-title { font-size: 1.15rem; font-weight: 600; }
        .modal-close { background: rgba(255,255,255,.2); border: none; color: #fff; width: 34px; height: 34px; border-radius: 9px; cursor: pointer; font-size: 1rem; }
        .modal-body { padding: 1.4rem 1.5rem; }
        .modal-foot { display: flex; gap: .5rem; justify-content: flex-end; padding: 1rem 1.5rem; border-top: 1px solid #EDF2F7; background: #FAFBFC; flex-wrap: wrap; }
        .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: .9rem 1rem; }
        .form-grid .full { grid-column: 1 / -1; }
        .form-group label { display: block; font-size: .8rem; font-weight: 600; margin-bottom: .3rem; }
        .form-group label em { font-weight: 400; color: var(--muted); font-style: normal; }
        .form-control { width: 100%; padding: .55rem .75rem; border: 2px solid var(--border); border-radius: 10px; font-family: inherit; font-size: .88rem; background: #fff; }
        textarea.form-control { resize: vertical; min-height: 80px; }
        .help { font-size: .74rem; color: var(--muted); margin-top: .25rem; }
        .section-title { font-size: .95rem; font-weight: 600; margin: 1.3rem 0 .6rem; display: flex; align-items: center; gap: .4rem; }

        .foto-editor { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
        .foto-prev { width: 140px; height: 140px; border-radius: 14px; border: 2px dashed var(--border); display: flex; align-items: center; justify-content: center; overflow: hidden; background: #F7FAFC; color: #A0AEC0; cursor: pointer; flex-shrink: 0; }
        .foto-prev img { width: 100%; height: 100%; object-fit: contain; background: #fff; }
        .foto-prev.drag { border-color: var(--blue); background: #EBF8FF; }

        .pres-row { border: 1px solid var(--border); border-radius: 12px; padding: .8rem; margin-bottom: .6rem; display: grid; grid-template-columns: 1.1fr 2fr .9fr .8fr auto; gap: .6rem; align-items: end; }
        .pres-row .form-group label { font-size: .72rem; }
        .pres-row .rm { align-self: center; margin-top: 1.1rem; }
        .inv-picker { position: relative; }
        .inv-picker .linked { display: flex; align-items: center; gap: .4rem; padding: .45rem .6rem; border: 2px solid #C6F6D5; background: #F0FFF4; border-radius: 10px; font-size: .78rem; min-height: 40px; }
        .inv-picker .linked span { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .inv-picker .linked button { border: none; background: none; color: var(--danger); cursor: pointer; }
        .inv-results { position: absolute; left: 0; right: 0; top: 100%; background: #fff; border: 1px solid var(--border); border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.12); max-height: 260px; overflow-y: auto; z-index: 20; display: none; }
        .inv-results.show { display: block; }
        .inv-results div { padding: .5rem .7rem; font-size: .8rem; cursor: pointer; border-bottom: 1px solid #F1F5F9; }
        .inv-results div:hover { background: #EBF8FF; }
        .inv-results small { display: block; }

        .detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: .75rem 1.25rem; margin-bottom: 1rem; }
        .detail-grid small { display: block; font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; }
        .detail-grid .full { grid-column: 1 / -1; }
        .dt { width: 100%; border-collapse: collapse; font-size: .86rem; }
        .dt th, .dt td { padding: .45rem .5rem; border-bottom: 1px solid #EDF2F7; text-align: left; background: none; color: inherit; }
        .dt th { font-size: .75rem; color: var(--muted); }
        .dt .num { text-align: right; }
        .dt tfoot td { font-weight: 600; border-bottom: 0; }

        .cat-list { display: flex; flex-direction: column; gap: .5rem; margin-bottom: 1rem; }
        .cat-item { display: flex; align-items: center; gap: .6rem; padding: .55rem .7rem; border: 1px solid var(--border); border-radius: 10px; }
        .cat-dot { width: 14px; height: 14px; border-radius: 50%; flex-shrink: 0; }

        @media (max-width: 760px) {
            .container { padding: 1rem; }
            .form-grid, .detail-grid { grid-template-columns: 1fr; }
            .pres-row { grid-template-columns: 1fr 1fr; }
            .pres-row .inv-picker { grid-column: 1 / -1; }
        }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header">
        <div class="page-title-section">
            <a href="../dashboard/index.php" class="back-btn" title="Volver"><i class="bi bi-arrow-left"></i></a>
            <div>
                <h1 class="page-title">Tienda en línea</h1>
                <div class="page-sub">Pedidos, catálogo, cupones y promociones de <?php echo htmlspecialchars(preg_replace('#^https?://#', '', SITIO_TIENDA)); ?></div>
            </div>
        </div>
        <div class="header-actions">
            <a class="btn btn-secondary" href="<?php echo SITIO_TIENDA; ?>/#tienda" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Ver página</a>
            <button class="btn btn-primary" onclick="abrirProducto()"><i class="bi bi-plus-circle"></i> Publicar medicamento</button>
        </div>
    </div>

    <div class="new-banner" id="newBanner">
        <i class="bi bi-bell-fill"></i>
        <span id="newBannerText">Llegaron pedidos nuevos de la página.</span>
        <button class="btn btn-primary btn-sm" onclick="recargar('pedidos')"><i class="bi bi-arrow-clockwise"></i> Ver pedidos</button>
    </div>

    <div class="stats-grid">
        <div class="stat-card"><div class="stat-label">Pedidos sin atender</div><div class="stat-value" id="stPend"><?php echo $pendientes; ?></div></div>
        <div class="stat-card"><div class="stat-label">Medicamentos publicados</div><div class="stat-value"><?php echo $nPublicados; ?> <small style="font-size:.9rem;">de <?php echo count($productos); ?></small></div></div>
        <div class="stat-card"><div class="stat-label">Cupones vigentes</div><div class="stat-value"><?php echo count(array_filter($cupones, fn($c) => $c['vigente'])); ?></div></div>
        <div class="stat-card"><div class="stat-label">Promociones activas</div><div class="stat-value"><?php echo count(array_filter($promociones, fn($p) => $p['vigente'])); ?></div></div>
    </div>

    <div class="tabs">
        <button class="tab active" data-tab="pedidos" onclick="cambiarTab('pedidos')"><i class="bi bi-bag-check"></i> Pedidos <span class="tab-count alert <?php echo $pendientes ? '' : 'zero'; ?>" id="tabPend"><?php echo $pendientes; ?></span></button>
        <button class="tab" data-tab="catalogo" onclick="cambiarTab('catalogo')"><i class="bi bi-grid"></i> Catálogo <span class="tab-count"><?php echo count($productos); ?></span></button>
        <button class="tab" data-tab="cupones" onclick="cambiarTab('cupones')"><i class="bi bi-ticket-perforated"></i> Cupones <span class="tab-count"><?php echo count($cupones); ?></span></button>
        <button class="tab" data-tab="promos" onclick="cambiarTab('promos')"><i class="bi bi-megaphone"></i> Promociones <span class="tab-count"><?php echo count($promociones); ?></span></button>
    </div>

    <!-- ===================== PEDIDOS ===================== -->
    <div class="panel tab-panel" id="panel-pedidos">
        <div class="toolbar">
            <?php
            $cont = array_count_values(array_column($pedidos, 'estado'));
            $chips = ['activos' => 'Por atender', 'Pendiente' => 'Pendientes', 'Confirmado' => 'Confirmados', 'Enviado' => 'Enviados', 'Entregado' => 'Entregados', 'Cancelado' => 'Cancelados', '' => 'Todos'];
            foreach ($chips as $val => $lab):
                $n = $val === '' ? count($pedidos) : ($val === 'activos' ? ($cont['Pendiente'] ?? 0) + ($cont['Confirmado'] ?? 0) + ($cont['Enviado'] ?? 0) : ($cont[$val] ?? 0));
            ?>
            <button class="chip <?php echo $val === 'activos' ? 'active' : ''; ?>" data-filtro="<?php echo $val; ?>" onclick="filtrarPedidos('<?php echo $val; ?>')"><?php echo $lab; ?><b><?php echo $n; ?></b></button>
            <?php endforeach; ?>
            <span class="hint"><i class="bi bi-arrow-repeat"></i> Revisa pedidos nuevos cada minuto</span>
        </div>
        <div class="table-wrapper">
            <table>
                <thead><tr><th># Pedido</th><th>Fecha</th><th>Cliente</th><th>Entrega</th><th>Productos</th><th>Pago</th><th>Total</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody id="pedidosBody">
                <?php if (!$pedidos): ?>
                    <tr class="empty"><td colspan="9"><i class="bi bi-inbox" style="font-size:1.6rem;display:block;"></i>Aún no han llegado pedidos de la página</td></tr>
                <?php endif; ?>
                <?php foreach ($pedidos as $w): $n = array_sum(array_map(fn($i) => (int) $i['cantidad'], $w['items'])); ?>
                    <tr class="ped-row <?php echo $w['estado'] === 'Pendiente' ? 'row-new' : ''; ?>" data-estado="<?php echo htmlspecialchars($w['estado']); ?>">
                        <td><strong><?php echo htmlspecialchars($w['numero']); ?></strong></td>
                        <td><?php echo htmlspecialchars($w['fecha_txt']); ?></td>
                        <td><strong><?php echo htmlspecialchars($w['cliente_nombre']); ?></strong><br><small><i class="bi bi-whatsapp"></i> <?php echo htmlspecialchars(preg_replace('/(\d{4})(\d{4})/', '$1-$2', $w['cliente_telefono'])); ?></small></td>
                        <td><?php echo htmlspecialchars($w['municipio'] . ', ' . $w['departamento']); ?></td>
                        <td><?php echo $n; ?> unidad<?php echo $n === 1 ? '' : 'es'; ?><br><small><?php echo htmlspecialchars(implode(', ', array_map(fn($i) => $i['cantidad'] . '× ' . $i['producto'], array_slice($w['items'], 0, 2))) . (count($w['items']) > 2 ? '…' : '')); ?></small></td>
                        <td><small><?php echo htmlspecialchars($w['pago_nombre']); ?></small></td>
                        <td><strong>Q<?php echo number_format($w['total'], 2); ?></strong><?php if ((float) $w['descuento'] > 0): ?><br><small>Cupón <?php echo htmlspecialchars($w['cupon']); ?></small><?php endif; ?></td>
                        <td>
                            <select class="estado-select" data-estado="<?php echo htmlspecialchars($w['estado']); ?>" onchange="cambiarEstado(<?php echo (int) $w['id_pedido_web']; ?>, this)" aria-label="Estado">
                                <?php foreach (PEDIDO_WEB_ESTADOS as $e): ?><option <?php echo $e === $w['estado'] ? 'selected' : ''; ?>><?php echo $e; ?></option><?php endforeach; ?>
                            </select>
                            <?php if ($w['id_pedido']): ?><br><span class="link-doc"><i class="bi bi-link-45deg"></i> <?php echo htmlspecialchars($w['numero_venta'] ?: ($w['cotizacion_numero'] ?: 'Doc. #' . $w['id_pedido'])); ?></span><?php endif; ?>
                        </td>
                        <td><div class="act">
                            <button class="act-btn" title="Ver detalle" onclick="verPedido(<?php echo (int) $w['id_pedido_web']; ?>)"><i class="bi bi-eye"></i></button>
                            <button class="act-btn" title="WhatsApp al cliente" onclick="whatsappPedido(<?php echo (int) $w['id_pedido_web']; ?>)"><i class="bi bi-whatsapp"></i></button>
                            <?php if (!$w['id_pedido'] && $w['estado'] !== 'Cancelado'): ?>
                            <a class="act-btn ok" title="Convertir en venta o cotización" href="../orders/index.php?convertir_web=<?php echo (int) $w['id_pedido_web']; ?>"><i class="bi bi-cart-plus"></i></a>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                    <tr class="empty filtro-vacio" style="display:none;"><td colspan="9">No hay pedidos con este estado</td></tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ===================== CATÁLOGO ===================== -->
    <div class="panel tab-panel" id="panel-catalogo" style="display:none;">
        <div class="toolbar">
            <div class="grow"><input type="search" class="search" id="buscarProd" placeholder="Buscar medicamento publicado…" oninput="renderCatalogo()"></div>
            <button class="chip active" data-cfiltro="" onclick="filtrarCatalogo('')">Todos</button>
            <button class="chip" data-cfiltro="publicados" onclick="filtrarCatalogo('publicados')">Publicados</button>
            <button class="chip" data-cfiltro="ocultos" onclick="filtrarCatalogo('ocultos')">Ocultos</button>
            <button class="chip" data-cfiltro="agotados" onclick="filtrarCatalogo('agotados')">Agotados</button>
            <button class="chip" data-cfiltro="sinvincular" onclick="filtrarCatalogo('sinvincular')">Sin vincular <b><?php echo $nSinVincular; ?></b></button>
            <button class="btn btn-secondary btn-sm" onclick="abrirCategorias()"><i class="bi bi-tags"></i> Categorías</button>
        </div>
        <div class="toolbar" style="font-size:.82rem;">
            <i class="bi bi-box-seam"></i> Existencia que se muestra en la página:
            <select class="form-control" style="width:auto;padding:.3rem .6rem;" id="sucursalTienda" onchange="guardarSucursal(this.value)">
                <option value="0">Todas las sucursales</option>
                <?php foreach ($sucursales as $s): ?>
                <option value="<?php echo (int) $s['id_sucursal']; ?>" <?php echo $sucursalTienda === (int) $s['id_sucursal'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['nombre']); ?></option>
                <?php endforeach; ?>
            </select>
            <span class="hint">El stock y el precio salen del inventario en tiempo real (menos lo apartado por pedidos web sin convertir).</span>
        </div>
        <div class="prod-grid" id="prodGrid"></div>
    </div>

    <!-- ===================== CUPONES ===================== -->
    <div class="panel tab-panel" id="panel-cupones" style="display:none;">
        <div class="toolbar">
            <span style="font-size:.85rem;color:var(--muted);">El cliente escribe el código al finalizar su pedido en la página.</span>
            <button class="btn btn-primary btn-sm" style="margin-left:auto;" onclick="abrirCupon()"><i class="bi bi-plus-circle"></i> Nuevo cupón</button>
        </div>
        <div class="table-wrapper">
            <table>
                <thead><tr><th>Código</th><th>Descuento</th><th>Compra mínima</th><th>Vigencia</th><th>Usos</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody id="cuponesBody"></tbody>
            </table>
        </div>
    </div>

    <!-- ===================== PROMOCIONES ===================== -->
    <div class="panel tab-panel" id="panel-promos" style="display:none;">
        <div class="toolbar">
            <span style="font-size:.85rem;color:var(--muted);">Bajan el precio en la página (se muestra el precio anterior tachado). Si aplican varias, se usa la de mayor descuento.</span>
            <button class="btn btn-primary btn-sm" style="margin-left:auto;" onclick="abrirPromo()"><i class="bi bi-plus-circle"></i> Nueva promoción</button>
        </div>
        <div class="table-wrapper">
            <table>
                <thead><tr><th>Promoción</th><th>Descuento</th><th>Aplica a</th><th>Vigencia</th><th>Estado</th><th>Acciones</th></tr></thead>
                <tbody id="promosBody"></tbody>
            </table>
        </div>
    </div>
</div>

<!-- Modal: detalle de pedido -->
<div class="modal-overlay" id="pedidoModal">
    <div class="modal" style="max-width:640px;">
        <div class="modal-header"><h2 class="modal-title" id="pedidoTitulo">Pedido</h2><button class="modal-close" onclick="cerrar('pedidoModal')"><i class="bi bi-x-lg"></i></button></div>
        <div class="modal-body" id="pedidoBody"></div>
    </div>
</div>

<!-- Modal: producto -->
<div class="modal-overlay" id="prodModal">
    <div class="modal" style="max-width:900px;">
        <div class="modal-header"><h2 class="modal-title" id="prodTitulo">Publicar medicamento</h2><button class="modal-close" onclick="cerrar('prodModal')"><i class="bi bi-x-lg"></i></button></div>
        <form id="prodForm" onsubmit="return guardarProducto(event)">
            <div class="modal-body">
                <input type="hidden" name="id_producto" id="pId">
                <div class="foto-editor">
                    <div class="foto-prev" id="fotoPrev" onclick="document.getElementById('pFoto').click()" title="Subir foto"><div style="text-align:center;font-size:.78rem;"><i class="bi bi-camera" style="font-size:1.8rem;display:block;"></i>Subir foto</div></div>
                    <div>
                        <input type="file" id="pFoto" name="foto" accept="image/jpeg,image/png,image/webp" hidden onchange="previsualizarFoto(this.files[0])">
                        <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('pFoto').click()"><i class="bi bi-upload"></i> Elegir foto</button>
                        <button type="button" class="btn btn-secondary btn-sm" id="btnQuitarFoto" onclick="quitarFoto()" style="display:none;"><i class="bi bi-trash"></i> Quitar</button>
                        <p class="help">JPG, PNG o WEBP de hasta 8 MB. Puedes arrastrarla al cuadro. Se ajusta sola a 1200 px.<br>Sin foto, la página muestra la ilustración del frasco.</p>
                    </div>
                </div>

                <h4 class="section-title"><i class="bi bi-capsule"></i> Presentaciones <small style="font-weight:400;">· vincula cada una al inventario para mostrar existencia y precio en tiempo real</small></h4>
                <div id="presRows"></div>
                <button type="button" class="btn btn-secondary btn-sm" onclick="agregarPres()"><i class="bi bi-plus"></i> Agregar presentación</button>

                <h4 class="section-title"><i class="bi bi-card-text"></i> Cómo se ve en la página</h4>
                <div class="form-grid">
                    <div class="form-group"><label>Nombre en la página *</label><input class="form-control" name="nombre" id="pNombre" required maxlength="150"></div>
                    <div class="form-group"><label>Categoría</label>
                        <select class="form-control" name="id_categoria" id="pCat"></select>
                    </div>
                    <div class="form-group"><label>Distintivo <em>(opcional, ej. Nuevo, Más vendido)</em></label><input class="form-control" name="etiqueta" id="pEtiqueta" maxlength="30"></div>
                    <div class="form-group"><label>Texto corto del frasco <em>(si no hay foto)</em></label><input class="form-control" name="corto" id="pCorto" maxlength="30"></div>
                    <div class="form-group full"><label>Descripción</label><textarea class="form-control" name="descripcion" id="pDesc" maxlength="2000" placeholder="Para qué sirve, presentación, indicaciones generales…"></textarea></div>
                    <div class="form-group full"><label class="switch"><input type="checkbox" name="publicado" id="pPub" value="1" checked><span class="track"></span> Publicado en la página</label></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-secondary" onclick="cerrar('prodModal')">Cancelar</button>
                <button type="submit" class="btn btn-primary" id="btnGuardarProd"><i class="bi bi-save"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: categorías -->
<div class="modal-overlay" id="catModal">
    <div class="modal" style="max-width:620px;">
        <div class="modal-header"><h2 class="modal-title">Categorías de la tienda</h2><button class="modal-close" onclick="cerrar('catModal')"><i class="bi bi-x-lg"></i></button></div>
        <div class="modal-body">
            <div class="cat-list" id="catList"></div>
            <form id="catForm" onsubmit="return guardarCategoria(event)">
                <input type="hidden" name="id_categoria" id="cId">
                <h4 class="section-title" id="catFormTitulo" style="margin-top:0;">Nueva categoría</h4>
                <div class="form-grid">
                    <div class="form-group"><label>Nombre *</label><input class="form-control" name="nombre" id="cNombre" required maxlength="80"></div>
                    <div class="form-group"><label>Nombre corto <em>(filtros)</em></label><input class="form-control" name="corto" id="cCorto" maxlength="30"></div>
                    <div class="form-group full"><label>Descripción</label><input class="form-control" name="descripcion" id="cDesc" maxlength="200"></div>
                    <div class="form-group"><label>Ícono <em>(Font Awesome, ej. fa-pills)</em></label><input class="form-control" name="icono" id="cIcono" value="fa-capsules" maxlength="40"></div>
                    <div class="form-group"><label>Color</label><input type="color" class="form-control" name="color" id="cColor" value="#1E88FF" style="height:42px;padding:.2rem;"></div>
                </div>
                <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-top:1rem;">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="limpiarCategoria()">Limpiar</button>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-save"></i> Guardar categoría</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: cupón -->
<div class="modal-overlay" id="cuponModal">
    <div class="modal" style="max-width:600px;">
        <div class="modal-header"><h2 class="modal-title" id="cuponTitulo">Nuevo cupón</h2><button class="modal-close" onclick="cerrar('cuponModal')"><i class="bi bi-x-lg"></i></button></div>
        <form id="cuponForm" onsubmit="return guardarCupon(event)">
            <div class="modal-body">
                <input type="hidden" name="id_cupon" id="kId">
                <div class="form-grid">
                    <div class="form-group"><label>Código *</label><input class="form-control" name="codigo" id="kCodigo" required maxlength="30" style="text-transform:uppercase;" placeholder="NAVIDAD10"></div>
                    <div class="form-group"><label>Descripción <em>(interna)</em></label><input class="form-control" name="descripcion" id="kDesc" maxlength="150"></div>
                    <div class="form-group"><label>Tipo de descuento</label>
                        <select class="form-control" name="tipo" id="kTipo"><option value="porcentaje">Porcentaje (%)</option><option value="monto">Monto fijo (Q)</option></select></div>
                    <div class="form-group"><label>Valor *</label><input class="form-control" type="number" step="0.01" min="0.01" name="valor" id="kValor" required></div>
                    <div class="form-group"><label>Compra mínima (Q)</label><input class="form-control" type="number" step="0.01" min="0" name="minimo" id="kMin" value="0"></div>
                    <div class="form-group"><label>Límite de usos <em>(vacío = sin límite)</em></label><input class="form-control" type="number" min="1" name="usos_max" id="kUsos"></div>
                    <div class="form-group"><label>Desde <em>(opcional)</em></label><input class="form-control" type="date" name="fecha_inicio" id="kIni"></div>
                    <div class="form-group"><label>Hasta <em>(opcional)</em></label><input class="form-control" type="date" name="fecha_fin" id="kFin"></div>
                    <div class="form-group full"><label class="switch"><input type="checkbox" name="activo" id="kActivo" value="1" checked><span class="track"></span> Activo</label></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-secondary" onclick="cerrar('cuponModal')">Cancelar</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: promoción -->
<div class="modal-overlay" id="promoModal">
    <div class="modal" style="max-width:600px;">
        <div class="modal-header"><h2 class="modal-title" id="promoTitulo">Nueva promoción</h2><button class="modal-close" onclick="cerrar('promoModal')"><i class="bi bi-x-lg"></i></button></div>
        <form id="promoForm" onsubmit="return guardarPromo(event)">
            <div class="modal-body">
                <input type="hidden" name="id_promocion" id="mId">
                <div class="form-grid">
                    <div class="form-group full"><label>Nombre *</label><input class="form-control" name="nombre" id="mNombre" required maxlength="100" placeholder="Ej. Semana de vitaminas"></div>
                    <div class="form-group"><label>Tipo de descuento</label>
                        <select class="form-control" name="tipo" id="mTipo"><option value="porcentaje">Porcentaje (%)</option><option value="monto">Monto fijo por unidad (Q)</option></select></div>
                    <div class="form-group"><label>Valor *</label><input class="form-control" type="number" step="0.01" min="0.01" name="valor" id="mValor" required></div>
                    <div class="form-group"><label>Aplica a</label>
                        <select class="form-control" name="alcance" id="mAlcance" onchange="alcancePromo()"><option value="producto">Un medicamento</option><option value="categoria">Una categoría</option><option value="todo">Toda la tienda</option></select></div>
                    <div class="form-group" id="mProdGrp"><label>Medicamento</label><select class="form-control" name="id_producto" id="mProd"></select></div>
                    <div class="form-group" id="mCatGrp" style="display:none;"><label>Categoría</label><select class="form-control" name="id_categoria" id="mCat"></select></div>
                    <div class="form-group"><label>Texto en la tarjeta <em>(opcional, ej. 2x1)</em></label><input class="form-control" name="etiqueta" id="mEtiqueta" maxlength="30" placeholder="Automático: -20%"></div>
                    <div class="form-group"><label>Desde <em>(opcional)</em></label><input class="form-control" type="date" name="fecha_inicio" id="mIni"></div>
                    <div class="form-group"><label>Hasta <em>(opcional)</em></label><input class="form-control" type="date" name="fecha_fin" id="mFin"></div>
                    <div class="form-group full"><label class="switch"><input type="checkbox" name="activa" id="mActiva" value="1" checked><span class="track"></span> Activa</label></div>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-secondary" onclick="cerrar('promoModal')">Cancelar</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-save"></i> Guardar</button>
            </div>
        </form>
    </div>
</div>

<script>
    const PUEDE_ELIMINAR = <?= puedeEliminar() ? 'true' : 'false' ?>;
    const PEDIDOS = <?php echo json_encode($pedidos, JSON_UNESCAPED_UNICODE); ?>;
    const PRODUCTOS = <?php echo json_encode($productos, JSON_UNESCAPED_UNICODE); ?>;
    const CATEGORIAS = <?php echo json_encode($categorias, JSON_UNESCAPED_UNICODE); ?>;
    const MEDICAMENTOS = <?php echo json_encode($medicamentos, JSON_UNESCAPED_UNICODE); ?>;
    const CUPONES = <?php echo json_encode($cupones, JSON_UNESCAPED_UNICODE); ?>;
    const PROMOS = <?php echo json_encode($promociones, JSON_UNESCAPED_UNICODE); ?>;
    let ultimoId = <?php echo (int) $ultimoId; ?>;

    // ---------- utilidades ----------
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
    function q(n) { return 'Q' + (Math.round((parseFloat(n) || 0) * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function fechaCorta(f) { if (!f) return ''; const [y, m, d] = f.split('-'); return d + '/' + m + '/' + y; }
    function cerrar(id) { document.getElementById(id).classList.remove('show'); }
    function abrir(id) { document.getElementById(id).classList.add('show'); }
    function recargar(tab) { try { sessionStorage.setItem('tiendaTab', tab || tabActual); } catch (e) {} location.reload(); }

    async function api(accion, datos, archivo) {
        let opts;
        if (datos instanceof FormData) {
            datos.append('accion', accion);
            opts = { method: 'POST', body: datos };
        } else {
            opts = { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ accion: accion }, datos || {})) };
        }
        const r = await fetch('acciones.php', opts);
        let j;
        try { j = await r.json(); } catch (e) { throw new Error('Respuesta inválida del servidor'); }
        if (!j.success) throw new Error(j.message || 'No se pudo completar');
        return j;
    }
    async function accion(nombre, datos, recargarTab) {
        try {
            showLoading('Guardando…');
            const r = await api(nombre, datos);
            uiToast(r.message, 'success');
            if (recargarTab) setTimeout(() => recargar(recargarTab), 500);
            return r;
        } catch (e) {
            uiToast(e.message, 'error', 5000);
            return null;
        } finally { hideLoading(); }
    }

    // ---------- pestañas ----------
    let tabActual = 'pedidos';
    function cambiarTab(t) {
        tabActual = t;
        document.querySelectorAll('.tab').forEach(b => b.classList.toggle('active', b.dataset.tab === t));
        document.querySelectorAll('.tab-panel').forEach(p => p.style.display = p.id === 'panel-' + t ? '' : 'none');
        try { sessionStorage.setItem('tiendaTab', t); } catch (e) {}
    }

    // ========== PEDIDOS ==========
    const pedido = id => PEDIDOS.find(p => p.id_pedido_web == id);
    function filtrarPedidos(f) {
        document.querySelectorAll('[data-filtro]').forEach(c => c.classList.toggle('active', c.dataset.filtro === f));
        let n = 0;
        document.querySelectorAll('#pedidosBody tr.ped-row').forEach(tr => {
            const e = tr.dataset.estado;
            const ok = f === '' || (f === 'activos' ? ['Pendiente', 'Confirmado', 'Enviado'].includes(e) : e === f);
            tr.style.display = ok ? '' : 'none';
            if (ok) n++;
        });
        document.querySelector('#pedidosBody .filtro-vacio').style.display = (!n && PEDIDOS.length) ? '' : 'none';
        try { sessionStorage.setItem('tiendaFiltro', f); } catch (e) {}
    }
    function contarPendientes() {
        const n = PEDIDOS.filter(p => p.estado === 'Pendiente').length;
        const b = document.getElementById('tabPend');
        b.textContent = n; b.classList.toggle('zero', !n);
        document.getElementById('stPend').textContent = n;
    }
    async function cambiarEstado(id, sel) {
        const p = pedido(id), antes = p.estado, estado = sel.value;
        if (estado === 'Cancelado' && !(await uiConfirm('¿Cancelar el pedido ' + p.numero + '? El cliente lo verá como cancelado en "Mis pedidos".'))) { sel.value = antes; return; }
        try {
            const r = await api('pedido_estado', { id: id, estado: estado });
            p.estado = estado; sel.dataset.estado = estado;
            const tr = sel.closest('tr'); tr.dataset.estado = estado; tr.classList.toggle('row-new', estado === 'Pendiente');
            contarPendientes();
            uiToast(r.message, 'success');
        } catch (e) { sel.value = antes; uiToast(e.message, 'error', 5000); }
    }
    function verPedido(id) {
        const p = pedido(id);
        const envio = p.envio === null ? 'Por confirmar' : (parseFloat(p.envio) === 0 ? 'Gratis' : q(p.envio));
        const doc = p.id_pedido ? (p.numero_venta || p.cotizacion_numero || ('Doc. #' + p.id_pedido)) : '';
        document.getElementById('pedidoTitulo').innerHTML = '<i class="bi bi-globe2"></i> Pedido ' + esc(p.numero);
        document.getElementById('pedidoBody').innerHTML = `
            <div class="detail-grid">
                <div><small>Cliente</small><strong>${esc(p.cliente_nombre)}</strong></div>
                <div><small>WhatsApp</small>${esc(String(p.cliente_telefono).replace(/(\d{4})(\d{4})/, '$1-$2'))}</div>
                <div><small>Fecha</small>${esc(p.fecha_txt)}</div>
                <div><small>Estado</small>${esc(p.estado)}${doc ? ' · <span class="link-doc"><i class="bi bi-link-45deg"></i> ' + esc(doc) + '</span>' : ''}</div>
                <div class="full"><small>Entrega</small>${esc(p.direccion)}, ${esc(p.municipio)}, ${esc(p.departamento)}${p.referencias ? '<br><em>Ref.: ' + esc(p.referencias) + '</em>' : ''}</div>
                <div><small>Pago</small>${esc(p.pago_nombre)}</div>
                <div><small>NIT</small>${esc(p.nit)}</div>
                ${p.cliente_correo ? '<div class="full"><small>Correo</small>' + esc(p.cliente_correo) + '</div>' : ''}
                ${p.nota ? '<div class="full"><small>Nota del cliente</small>' + esc(p.nota) + '</div>' : ''}
                ${p.gestionado_por ? '<div class="full"><small>Gestionado por</small>' + esc(p.gestionado_por) + '</div>' : ''}
            </div>
            <table class="dt">
                <thead><tr><th>Producto</th><th class="num">Cant.</th><th class="num">Precio</th><th class="num">Subtotal</th></tr></thead>
                <tbody>${p.items.map(i => `<tr><td>${esc(i.producto)}<br><small>${esc(i.presentacion)}</small></td><td class="num">${i.cantidad}</td><td class="num">${q(i.precio_unitario)}</td><td class="num">${q(i.subtotal)}</td></tr>`).join('')}</tbody>
                <tfoot>
                    <tr><td colspan="3">Subtotal</td><td class="num">${q(p.subtotal)}</td></tr>
                    ${parseFloat(p.descuento) > 0 ? `<tr><td colspan="3">Cupón ${esc(p.cupon || '')}</td><td class="num">− ${q(p.descuento)}</td></tr>` : ''}
                    <tr><td colspan="3">Envío</td><td class="num">${envio}</td></tr>
                    <tr><td colspan="3">Total</td><td class="num">${q(p.total)}</td></tr>
                </tfoot>
            </table>
            <div style="display:flex;gap:.5rem;justify-content:flex-end;margin-top:1.25rem;flex-wrap:wrap;">
                <button class="btn btn-secondary" onclick="whatsappPedido(${p.id_pedido_web})"><i class="bi bi-whatsapp"></i> WhatsApp</button>
                ${!p.id_pedido && p.estado !== 'Cancelado' ? `<a class="btn btn-primary" href="../orders/index.php?convertir_web=${p.id_pedido_web}"><i class="bi bi-cart-plus"></i> Convertir en venta</a>` : ''}
            </div>`;
        abrir('pedidoModal');
    }
    function whatsappPedido(id) {
        const p = pedido(id);
        const lineas = p.items.map(i => `• ${i.cantidad} × ${i.producto} (${i.presentacion})`).join('\n');
        const msg = `Hola ${(p.cliente_nombre || '').split(' ')[0]}, te saludamos de CLINOVA. Recibimos tu pedido *${p.numero}*:\n${lineas}\n\nTotal: ${q(p.total)}\n\n`;
        let tel = String(p.cliente_telefono).replace(/\D/g, '');
        if (tel.length === 8) tel = '502' + tel;
        window.open('https://wa.me/' + tel + '?text=' + encodeURIComponent(msg), '_blank');
    }
    async function revisarNuevos() {
        try {
            const r = await fetch('acciones.php?accion=contar', { cache: 'no-store' }).then(r => r.json());
            if (!r.success) return;
            const b = document.getElementById('tabPend');
            b.textContent = r.pendientes; b.classList.toggle('zero', !r.pendientes);
            if (r.ultimo_id > ultimoId) {
                document.getElementById('newBannerText').textContent = (r.ultimo_id - ultimoId) === 1 ? 'Llegó un pedido nuevo de la página.' : 'Llegaron pedidos nuevos de la página.';
                document.getElementById('newBanner').classList.add('show');
                document.title = '(' + r.pendientes + ') Tienda en línea - CLINOVA';
            }
        } catch (e) { }
    }
    setInterval(revisarNuevos, 60000);

    // ========== CATÁLOGO ==========
    let cFiltro = '';
    const catPorId = id => CATEGORIAS.find(c => c.id_categoria == id);
    function infoPres(pr) {
        // Lo que ve hoy el cliente en la página
        const v = pr.vivo;
        if (!pr.activa) return { txt: 'Inactiva', clase: 'bad', agotado: true };
        if (pr.inv_clave && !pr.inv) return { txt: 'Sin existencia en inventario: ' + (pr.inv_nombre || ''), clase: 'bad', agotado: true, v };
        if (!v) return { txt: pr.inv_clave ? 'Sin precio de venta en el inventario' : 'Sin precio', clase: 'bad', agotado: true };
        const stock = v.stock === null ? 'sin límite' : v.stock + ' disp.';
        const origen = pr.inv_clave ? ('Inventario: ' + (pr.inv_nombre || pr.inv.nombre) + ' · ' + stock) : ('Sin vincular al inventario · ' + stock);
        return { txt: origen, clase: pr.inv_clave ? '' : 'bad', agotado: v.stock === 0, v };
    }
    function filtrarCatalogo(f) {
        cFiltro = f;
        document.querySelectorAll('[data-cfiltro]').forEach(c => c.classList.toggle('active', c.dataset.cfiltro === f));
        renderCatalogo();
    }
    function renderCatalogo() {
        const term = norm(document.getElementById('buscarProd').value);
        const lista = PRODUCTOS.filter(p => {
            const infos = p.presentaciones.map(infoPres);
            const agotado = infos.length === 0 || infos.every(i => i.agotado);
            if (cFiltro === 'publicados' && !+p.publicado) return false;
            if (cFiltro === 'ocultos' && +p.publicado) return false;
            if (cFiltro === 'agotados' && !agotado) return false;
            if (cFiltro === 'sinvincular' && !p.presentaciones.some(x => !x.inv_clave)) return false;
            if (term && !norm(p.nombre + ' ' + p.presentaciones.map(x => x.nombre + ' ' + (x.inv_nombre || '')).join(' ')).includes(term)) return false;
            return true;
        });
        const g = document.getElementById('prodGrid');
        if (!lista.length) {
            g.innerHTML = '<div class="empty-box"><i class="bi bi-capsule"></i>' + (PRODUCTOS.length ? 'Ningún medicamento coincide con el filtro.' : 'Aún no has publicado medicamentos.<br><br><button class="btn btn-primary" onclick="abrirProducto()"><i class="bi bi-plus-circle"></i> Publicar el primero</button>') + '</div>';
            return;
        }
        g.innerHTML = lista.map(p => {
            const cat = catPorId(p.id_categoria);
            const infos = p.presentaciones.map(infoPres);
            const agotado = infos.length === 0 || infos.every(i => i.agotado);
            return `<div class="prod-card ${+p.publicado ? '' : 'oculto'}">
                <div class="prod-photo" onclick="abrirProducto(${p.id_producto})">
                    ${p.foto_url ? `<img src="${esc(p.foto_url)}" alt="${esc(p.nombre)}" loading="lazy">` : '<div class="ph"><i class="bi bi-image"></i>Sin foto</div>'}
                    <div class="tags">
                        ${+p.publicado ? '<span class="badge b-ok"><i class="bi bi-eye"></i> Publicado</span>' : '<span class="badge b-off"><i class="bi bi-eye-slash"></i> Oculto</span>'}
                        ${agotado ? '<span class="badge b-bad">Agotado</span>' : ''}
                        ${p.etiqueta ? '<span class="badge b-warn">' + esc(p.etiqueta) + '</span>' : ''}
                    </div>
                </div>
                <div class="prod-body">
                    <span class="prod-cat" style="color:${esc(cat ? cat.color : '#718096')}">${esc(cat ? cat.nombre : 'Sin categoría')}</span>
                    <span class="prod-name">${esc(p.nombre)}</span>
                    <ul class="pres-list">${p.presentaciones.map((pr, i) => {
                        const inf = infos[i], v = inf.v;
                        const precio = v ? (v.precio < (pr.precio !== null ? parseFloat(pr.precio) : (pr.inv ? pr.inv.precio : v.precio)) ? `<span class="price-old">${q(pr.precio !== null ? pr.precio : pr.inv.precio)}</span><span class="price-now" style="color:#C2410C">${q(v.precio)}</span>` : `<span class="price-now">${q(v.precio)}</span>`) : '<span class="price-now">—</span>';
                        return `<li><span>${esc(pr.nombre)}</span>${precio}<span class="p-inv ${inf.clase}">${inf.clase === 'bad' ? '<i class="bi bi-exclamation-triangle"></i> ' : '<i class="bi bi-link-45deg"></i> '}${esc(inf.txt)}</span></li>`;
                    }).join('')}</ul>
                </div>
                <div class="prod-foot">
                    <label class="switch" title="Mostrar u ocultar en la página"><input type="checkbox" ${+p.publicado ? 'checked' : ''} onchange="publicar(${p.id_producto}, this)"><span class="track"></span></label>
                    <div class="act">
                        <button class="act-btn" title="Editar" onclick="abrirProducto(${p.id_producto})"><i class="bi bi-pencil"></i></button>
                        ${PUEDE_ELIMINAR ? `<button class="act-btn danger" title="Quitar de la tienda" onclick="eliminarProducto(${p.id_producto})"><i class="bi bi-trash"></i></button>` : ''}
                    </div>
                </div>
            </div>`;
        }).join('');
    }
    async function publicar(id, chk) {
        try {
            const r = await api('producto_publicar', { id: id, publicado: chk.checked ? 1 : 0 });
            const p = PRODUCTOS.find(x => x.id_producto == id); p.publicado = chk.checked ? 1 : 0;
            renderCatalogo();
            uiToast(r.message, 'success');
        } catch (e) { chk.checked = !chk.checked; uiToast(e.message, 'error', 5000); }
    }
    async function eliminarProducto(id) {
        const p = PRODUCTOS.find(x => x.id_producto == id);
        if (!(await uiConfirm('¿Quitar "' + p.nombre + '" de la tienda? No afecta el inventario. Si solo quieres esconderlo, usa el interruptor de publicado.'))) return;
        accion('producto_eliminar', { id: id }, 'catalogo');
    }

    // ---- editor de producto ----
    let presEdit = [], fotoArchivo = null, quitarFotoFlag = false;
    function opcionesCategorias(sel, vacio) {
        return (vacio ? '<option value="">' + vacio + '</option>' : '') + CATEGORIAS.map(c => `<option value="${c.id_categoria}" ${c.id_categoria == sel ? 'selected' : ''}>${esc(c.nombre)}${+c.activa ? '' : ' (inactiva)'}</option>`).join('');
    }
    function abrirProducto(id) {
        const p = id ? PRODUCTOS.find(x => x.id_producto == id) : null;
        document.getElementById('prodForm').reset();
        document.getElementById('pId').value = p ? p.id_producto : '';
        document.getElementById('prodTitulo').textContent = p ? 'Editar ' + p.nombre : 'Publicar medicamento';
        document.getElementById('pNombre').value = p ? p.nombre : '';
        document.getElementById('pCat').innerHTML = opcionesCategorias(p ? p.id_categoria : (CATEGORIAS[0] || {}).id_categoria, 'Sin categoría');
        document.getElementById('pEtiqueta').value = p ? (p.etiqueta || '') : '';
        document.getElementById('pCorto').value = p ? (p.corto || '') : '';
        document.getElementById('pDesc').value = p ? (p.descripcion || '') : '';
        document.getElementById('pPub').checked = p ? !!+p.publicado : true;
        fotoArchivo = null; quitarFotoFlag = false;
        mostrarFoto(p ? p.foto_url : null);
        presEdit = p ? p.presentaciones.map(x => ({ id_presentacion: x.id_presentacion, nombre: x.nombre, inv_clave: x.inv_clave, inv_nombre: x.inv_nombre, precio: x.precio, stock_manual: x.stock_manual, activa: +x.activa })) : [{ nombre: '', inv_clave: null, precio: null, stock_manual: null, activa: 1 }];
        renderPres();
        abrir('prodModal');
        if (!p) setTimeout(() => { const b = document.querySelector('#presRows .inv-search'); if (b) b.focus(); }, 200);
    }
    function mostrarFoto(url) {
        const box = document.getElementById('fotoPrev');
        box.innerHTML = url ? `<img src="${esc(url)}" alt="">` : '<div style="text-align:center;font-size:.78rem;"><i class="bi bi-camera" style="font-size:1.8rem;display:block;"></i>Subir foto</div>';
        document.getElementById('btnQuitarFoto').style.display = url ? '' : 'none';
    }
    function previsualizarFoto(f) {
        if (!f) return;
        if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { uiToast('La foto debe ser JPG, PNG o WEBP', 'warning'); return; }
        if (f.size > 8 * 1024 * 1024) { uiToast('La foto pesa más de 8 MB', 'warning'); return; }
        fotoArchivo = f; quitarFotoFlag = false;
        mostrarFoto(URL.createObjectURL(f));
    }
    function quitarFoto() { fotoArchivo = null; quitarFotoFlag = true; document.getElementById('pFoto').value = ''; mostrarFoto(null); }
    (function () {
        const box = document.getElementById('fotoPrev');
        ['dragenter', 'dragover'].forEach(ev => box.addEventListener(ev, e => { e.preventDefault(); box.classList.add('drag'); }));
        ['dragleave', 'drop'].forEach(ev => box.addEventListener(ev, e => { e.preventDefault(); box.classList.remove('drag'); }));
        box.addEventListener('drop', e => previsualizarFoto(e.dataTransfer.files[0]));
    })();

    function medPorClave(k) { return MEDICAMENTOS.find(m => m.clave === k); }
    function renderPres() {
        document.getElementById('presRows').innerHTML = presEdit.map((pr, i) => {
            const m = pr.inv_clave ? medPorClave(pr.inv_clave) : null;
            const precioInv = m && m.precio !== null ? q(m.precio) : null;
            return `<div class="pres-row">
                <div class="form-group"><label>Presentación *</label><input class="form-control" value="${esc(pr.nombre)}" placeholder="10 ml" maxlength="100" oninput="presEdit[${i}].nombre=this.value"></div>
                <div class="form-group inv-picker"><label>Medicamento del inventario</label>
                    ${pr.inv_clave ? `<div class="linked"><i class="bi bi-link-45deg"></i><span title="${esc(pr.inv_nombre || '')}">${esc(pr.inv_nombre || pr.inv_clave)}${m ? ' · ' + m.stock + ' disp.' : ''}</span><button type="button" title="Desvincular" onclick="desvincular(${i})"><i class="bi bi-x-circle"></i></button></div>`
                    : `<input class="form-control inv-search" placeholder="Buscar por nombre, molécula o código…" oninput="buscarMed(${i}, this)" onfocus="buscarMed(${i}, this)" autocomplete="off"><div class="inv-results" id="invRes${i}"></div>`}
                </div>
                <div class="form-group"><label>Precio web <em>${pr.inv_clave ? '(vacío = inventario)' : '*'}</em></label><input class="form-control" type="number" step="0.01" min="0" value="${pr.precio !== null && pr.precio !== undefined ? pr.precio : ''}" placeholder="${precioInv || 'Q'}" oninput="presEdit[${i}].precio=this.value===''?null:this.value"></div>
                <div class="form-group"><label>Stock <em>${pr.inv_clave ? '' : '(vacío = sin límite)'}</em></label>${pr.inv_clave ? `<input class="form-control" value="Inventario" disabled>` : `<input class="form-control" type="number" min="0" value="${pr.stock_manual !== null && pr.stock_manual !== undefined ? pr.stock_manual : ''}" oninput="presEdit[${i}].stock_manual=this.value===''?null:this.value">`}</div>
                <button type="button" class="act-btn danger rm" title="Quitar presentación" onclick="quitarPres(${i})" ${presEdit.length === 1 ? 'disabled' : ''}><i class="bi bi-trash"></i></button>
            </div>`;
        }).join('');
    }
    function agregarPres() { presEdit.push({ nombre: '', inv_clave: null, precio: null, stock_manual: null, activa: 1 }); renderPres(); }
    function quitarPres(i) { presEdit.splice(i, 1); renderPres(); }
    function desvincular(i) { presEdit[i].inv_clave = null; presEdit[i].inv_nombre = null; renderPres(); }
    function buscarMed(i, input) {
        const res = document.getElementById('invRes' + i);
        const t = norm(input.value.trim());
        const usados = presEdit.map(p => p.inv_clave).filter(Boolean);
        const lista = MEDICAMENTOS.filter(m => !usados.includes(m.clave) && (!t || norm([m.nombre, m.molecula, m.codigo, m.presentacion, m.casa].join(' ')).includes(t))).slice(0, 30);
        res.innerHTML = lista.length ? lista.map(m => `<div onmousedown="elegirMed(${i}, '${esc(m.clave).replace(/'/g, "\\'")}')"><strong>${esc(m.nombre)}</strong> ${m.codigo ? '<span class="badge b-off">' + esc(m.codigo) + '</span>' : ''}<small>${esc([m.presentacion, m.casa].filter(Boolean).join(' · '))} · ${m.stock} disp. · ${m.precio !== null ? q(m.precio) : 'sin precio'}</small></div>`).join('')
            : '<div style="cursor:default;color:var(--muted);">Sin coincidencias en el inventario</div>';
        res.classList.add('show');
        input.onblur = () => setTimeout(() => res.classList.remove('show'), 150);
    }
    function elegirMed(i, clave) {
        const m = medPorClave(clave);
        presEdit[i].inv_clave = m.clave;
        presEdit[i].inv_nombre = [m.nombre, m.presentacion, m.casa].filter(Boolean).join(' · ');
        if (!presEdit[i].nombre) presEdit[i].nombre = m.presentacion || 'Unidad';
        const nom = document.getElementById('pNombre');
        if (!nom.value) nom.value = m.nombre;
        renderPres();
    }

    async function guardarProducto(e) {
        e.preventDefault();
        const fd = new FormData(document.getElementById('prodForm'));
        fd.delete('foto');
        if (fotoArchivo) fd.append('foto', fotoArchivo);
        if (quitarFotoFlag) fd.append('quitar_foto', '1');
        fd.set('publicado', document.getElementById('pPub').checked ? '1' : '');
        fd.append('presentaciones', JSON.stringify(presEdit));
        const btn = document.getElementById('btnGuardarProd');
        btn.disabled = true;
        try {
            showLoading(fotoArchivo ? 'Subiendo foto…' : 'Guardando…');
            const r = await api('producto_guardar', fd);
            uiToast(r.message, 'success');
            setTimeout(() => recargar('catalogo'), 400);
        } catch (err) {
            uiToast(err.message, 'error', 6000);
        } finally { hideLoading(); btn.disabled = false; }
        return false;
    }

    // ---- categorías ----
    function abrirCategorias() { renderCategorias(); limpiarCategoria(); abrir('catModal'); }
    function renderCategorias() {
        document.getElementById('catList').innerHTML = CATEGORIAS.length ? CATEGORIAS.map(c => {
            const n = PRODUCTOS.filter(p => p.id_categoria == c.id_categoria).length;
            return `<div class="cat-item"><span class="cat-dot" style="background:${esc(c.color)}"></span><div style="flex:1;"><strong>${esc(c.nombre)}</strong>${+c.activa ? '' : ' <span class="badge b-off">Inactiva</span>'}<br><small>${n} producto${n === 1 ? '' : 's'}${c.descripcion ? ' · ' + esc(c.descripcion) : ''}</small></div>
                <button class="act-btn" title="Editar" onclick="editarCategoria(${c.id_categoria})"><i class="bi bi-pencil"></i></button>
                ${PUEDE_ELIMINAR ? `<button class="act-btn danger" title="Eliminar" onclick="eliminarCategoria(${c.id_categoria})"><i class="bi bi-trash"></i></button>` : ''}</div>`;
        }).join('') : '<p style="color:var(--muted);font-size:.85rem;">Aún no hay categorías.</p>';
    }
    function limpiarCategoria() { document.getElementById('catForm').reset(); document.getElementById('cId').value = ''; document.getElementById('catFormTitulo').textContent = 'Nueva categoría'; }
    function editarCategoria(id) {
        const c = catPorId(id);
        document.getElementById('cId').value = c.id_categoria;
        document.getElementById('cNombre').value = c.nombre;
        document.getElementById('cCorto').value = c.corto || '';
        document.getElementById('cDesc').value = c.descripcion || '';
        document.getElementById('cIcono').value = c.icono || 'fa-capsules';
        document.getElementById('cColor').value = c.color || '#1E88FF';
        document.getElementById('catFormTitulo').textContent = 'Editar ' + c.nombre;
    }
    function guardarCategoria(e) { e.preventDefault(); accion('categoria_guardar', Object.fromEntries(new FormData(e.target)), 'catalogo'); return false; }
    async function eliminarCategoria(id) {
        const c = catPorId(id);
        if (!(await uiConfirm('¿Eliminar la categoría "' + c.nombre + '"? Sus productos quedan sin categoría.'))) return;
        accion('categoria_eliminar', { id: id }, 'catalogo');
    }
    function guardarSucursal(v) { accion('ajustes_guardar', { id_sucursal: v }, 'catalogo'); }

    // ========== CUPONES ==========
    function textoDesc(x) { return x.tipo === 'porcentaje' ? (+x.valor) + '%' : q(x.valor); }
    function vigencia(x) {
        if (!x.fecha_inicio && !x.fecha_fin) return 'Siempre';
        if (x.fecha_inicio && x.fecha_fin) return fechaCorta(x.fecha_inicio) + ' al ' + fechaCorta(x.fecha_fin);
        return x.fecha_inicio ? 'Desde ' + fechaCorta(x.fecha_inicio) : 'Hasta ' + fechaCorta(x.fecha_fin);
    }
    function estadoBadge(x, activoCampo) {
        const activo = +x[activoCampo];
        if (!activo) return '<span class="badge b-off">' + (activoCampo === 'activa' ? 'Pausada' : 'Inactivo') + '</span>';
        return x.vigente ? '<span class="badge b-ok">Vigente</span>' : '<span class="badge b-warn">Fuera de fecha / agotado</span>';
    }
    function renderCupones() {
        document.getElementById('cuponesBody').innerHTML = CUPONES.length ? CUPONES.map(c => `<tr>
            <td><strong style="font-family:monospace;font-size:.95rem;">${esc(c.codigo)}</strong>${c.descripcion ? '<br><small>' + esc(c.descripcion) + '</small>' : ''}</td>
            <td>${textoDesc(c)}</td>
            <td>${+c.minimo > 0 ? q(c.minimo) : '—'}</td>
            <td>${vigencia(c)}</td>
            <td>${c.usos}${c.usos_max !== null ? ' / ' + c.usos_max : ''}</td>
            <td>${estadoBadge(c, 'activo')}</td>
            <td><div class="act">
                <label class="switch" title="Activar / desactivar"><input type="checkbox" ${+c.activo ? 'checked' : ''} onchange="accion('cupon_activo', {id:${c.id_cupon}, activo:this.checked?1:0}, 'cupones')"><span class="track"></span></label>
                <button class="act-btn" title="Copiar código" onclick="navigator.clipboard.writeText('${esc(c.codigo)}').then(()=>uiToast('Código copiado','success'))"><i class="bi bi-clipboard"></i></button>
                <button class="act-btn" title="Editar" onclick="abrirCupon(${c.id_cupon})"><i class="bi bi-pencil"></i></button>
                ${PUEDE_ELIMINAR ? `<button class="act-btn danger" title="Eliminar" onclick="eliminarCupon(${c.id_cupon})"><i class="bi bi-trash"></i></button>` : ''}
            </div></td></tr>`).join('')
            : '<tr class="empty"><td colspan="7"><i class="bi bi-ticket-perforated" style="font-size:1.6rem;display:block;"></i>Aún no hay cupones</td></tr>';
    }
    function abrirCupon(id) {
        const c = id ? CUPONES.find(x => x.id_cupon == id) : null;
        document.getElementById('cuponForm').reset();
        document.getElementById('cuponTitulo').textContent = c ? 'Editar cupón ' + c.codigo : 'Nuevo cupón';
        document.getElementById('kId').value = c ? c.id_cupon : '';
        if (c) {
            kCodigo.value = c.codigo; kDesc.value = c.descripcion || ''; kTipo.value = c.tipo; kValor.value = c.valor;
            kMin.value = c.minimo; kUsos.value = c.usos_max || ''; kIni.value = c.fecha_inicio || ''; kFin.value = c.fecha_fin || ''; kActivo.checked = !!+c.activo;
        }
        abrir('cuponModal');
    }
    function guardarCupon(e) {
        e.preventDefault();
        const d = Object.fromEntries(new FormData(e.target)); d.activo = kActivo.checked ? 1 : 0;
        accion('cupon_guardar', d, 'cupones'); return false;
    }
    async function eliminarCupon(id) {
        const c = CUPONES.find(x => x.id_cupon == id);
        if (!(await uiConfirm('¿Eliminar el cupón ' + c.codigo + '?'))) return;
        accion('cupon_eliminar', { id: id }, 'cupones');
    }

    // ========== PROMOCIONES ==========
    function aplicaA(m) {
        if (m.alcance === 'todo') return 'Toda la tienda';
        if (m.alcance === 'categoria') { const c = catPorId(m.id_categoria); return 'Categoría: ' + (c ? esc(c.nombre) : '—'); }
        const p = PRODUCTOS.find(x => x.id_producto == m.id_producto); return p ? esc(p.nombre) : '—';
    }
    function renderPromos() {
        document.getElementById('promosBody').innerHTML = PROMOS.length ? PROMOS.map(m => `<tr>
            <td><strong>${esc(m.nombre)}</strong>${m.etiqueta ? ' <span class="badge b-promo">' + esc(m.etiqueta) + '</span>' : ''}</td>
            <td>${textoDesc(m)}</td>
            <td>${aplicaA(m)}</td>
            <td>${vigencia(m)}</td>
            <td>${estadoBadge(m, 'activa')}</td>
            <td><div class="act">
                <label class="switch" title="Activar / pausar"><input type="checkbox" ${+m.activa ? 'checked' : ''} onchange="accion('promo_activa', {id:${m.id_promocion}, activa:this.checked?1:0}, 'promos')"><span class="track"></span></label>
                <button class="act-btn" title="Editar" onclick="abrirPromo(${m.id_promocion})"><i class="bi bi-pencil"></i></button>
                ${PUEDE_ELIMINAR ? `<button class="act-btn danger" title="Eliminar" onclick="eliminarPromo(${m.id_promocion})"><i class="bi bi-trash"></i></button>` : ''}
            </div></td></tr>`).join('')
            : '<tr class="empty"><td colspan="6"><i class="bi bi-megaphone" style="font-size:1.6rem;display:block;"></i>Aún no hay promociones</td></tr>';
    }
    function alcancePromo() {
        const a = mAlcance.value;
        mProdGrp.style.display = a === 'producto' ? '' : 'none';
        mCatGrp.style.display = a === 'categoria' ? '' : 'none';
    }
    function abrirPromo(id) {
        const m = id ? PROMOS.find(x => x.id_promocion == id) : null;
        document.getElementById('promoForm').reset();
        promoTitulo.textContent = m ? 'Editar promoción' : 'Nueva promoción';
        mId.value = m ? m.id_promocion : '';
        mProd.innerHTML = PRODUCTOS.map(p => `<option value="${p.id_producto}">${esc(p.nombre)}${+p.publicado ? '' : ' (oculto)'}</option>`).join('');
        mCat.innerHTML = opcionesCategorias(null);
        if (m) {
            mNombre.value = m.nombre; mTipo.value = m.tipo; mValor.value = m.valor; mAlcance.value = m.alcance;
            if (m.id_producto) mProd.value = m.id_producto; if (m.id_categoria) mCat.value = m.id_categoria;
            mEtiqueta.value = m.etiqueta || ''; mIni.value = m.fecha_inicio || ''; mFin.value = m.fecha_fin || ''; mActiva.checked = !!+m.activa;
        }
        alcancePromo();
        abrir('promoModal');
    }
    function guardarPromo(e) {
        e.preventDefault();
        const d = Object.fromEntries(new FormData(e.target)); d.activa = mActiva.checked ? 1 : 0;
        accion('promo_guardar', d, 'promos'); return false;
    }
    async function eliminarPromo(id) {
        const m = PROMOS.find(x => x.id_promocion == id);
        if (!(await uiConfirm('¿Eliminar la promoción "' + m.nombre + '"?'))) return;
        accion('promo_eliminar', { id: id }, 'promos');
    }

    // ---------- inicio ----------
    renderCatalogo(); renderCupones(); renderPromos();
    try {
        filtrarPedidos(sessionStorage.getItem('tiendaFiltro') ?? 'activos');
        const t = sessionStorage.getItem('tiendaTab');
        if (t && document.getElementById('panel-' + t)) cambiarTab(t);
    } catch (e) { filtrarPedidos('activos'); }
    if (new URLSearchParams(location.search).get('nuevo') === '1') abrirProducto();
    document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.modal-overlay.show').forEach(m => m.classList.remove('show')); });
</script>
<?php include __DIR__ . '/../includes/ui_feedback.php'; ?>
</body>
</html>
