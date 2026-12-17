<?php
/**
 * CLINOVA - Auditoría: consulta de todos los movimientos registrados.
 * Solo los usuarios de USUARIOS_AUDITORIA (includes/permisos.php).
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../index.php");
    exit();
}
if (!puedeVerAuditoria()) {
    header("Location: ../dashboard/index.php");
    exit();
}

$database = new Database();
$conn = $database->getConnection();

if (!class_exists('Auditoria')) {
    echo '<p style="font-family:sans-serif;padding:2rem">La auditoría no está activa: falta <code>includes/auditoria.php</code> o la línea que la carga en <code>config/database.php</code>.</p>';
    exit();
}

$tz = new DateTimeZone('America/Guatemala');
$utc = new DateTimeZone('UTC');
$hoyGT = (new DateTime('now', $tz))->format('Y-m-d');

function aUtc($fechaGT, $hora, $tz, $utc) {
    $d = DateTime::createFromFormat('Y-m-d H:i:s', $fechaGT . ' ' . $hora, $tz);
    if (!$d) return null;
    return $d->setTimezone($utc)->format('Y-m-d H:i:s');
}

/* ---------- Detalle (JSON) ---------- */
if (isset($_GET['detalle'])) {
    header('Content-Type: application/json; charset=utf-8');
    $st = $conn->prepare("SELECT * FROM auditoria WHERE id = ?");
    $st->execute([(int) $_GET['detalle']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { echo json_encode(['success' => false]); exit; }
    $r['fecha_gt'] = fechaGT($r['fecha'], 'd/m/Y h:i:s A');
    $r['tabla_nombre'] = Auditoria::nombreTabla($r['tabla']);
    foreach (['antes', 'despues', 'cambios', 'parametros'] as $k) {
        $r[$k] = $r[$k] !== null ? json_decode($r[$k], true) : null;
    }
    // Otros movimientos de la misma operación (mismo clic / misma solicitud)
    $op = [];
    if ($r['id_solicitud']) {
        $st = $conn->prepare("SELECT id, accion, tabla, id_registro, resumen FROM auditoria WHERE id_solicitud = ? ORDER BY id LIMIT 200");
        $st->execute([$r['id_solicitud']]);
        $op = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    // Historial del mismo registro
    $hist = [];
    if ($r['tabla'] && $r['id_registro'] !== null) {
        $st = $conn->prepare("SELECT id, fecha, accion, usuario, resumen FROM auditoria WHERE tabla = ? AND id_registro = ? ORDER BY id DESC LIMIT 100");
        $st->execute([$r['tabla'], $r['id_registro']]);
        $hist = array_map(function ($h) { $h['fecha_gt'] = fechaGT($h['fecha'], 'd/m/Y h:i A'); return $h; }, $st->fetchAll(PDO::FETCH_ASSOC));
    }
    echo json_encode(['success' => true, 'registro' => $r, 'operacion' => $op, 'historial' => $hist], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/* ---------- Filtros ---------- */
$desde = $_GET['desde'] ?? (new DateTime('-6 days', $tz))->format('Y-m-d');
$hasta = $_GET['hasta'] ?? $hoyGT;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) $desde = $hoyGT;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta)) $hasta = $hoyGT;
$fUsuario = $_GET['usuario'] ?? '';
$fAccion = $_GET['accion'] ?? '';
$fModulo = $_GET['modulo'] ?? '';
$fTabla = $_GET['tabla'] ?? '';
$fRegistro = trim($_GET['registro'] ?? '');
$fTexto = trim($_GET['q'] ?? '');
$pagina = max(1, (int) ($_GET['p'] ?? 1));
$porPagina = 100;

$where = ['fecha BETWEEN ? AND ?'];
$params = [aUtc($desde, '00:00:00', $tz, $utc), aUtc($hasta, '23:59:59', $tz, $utc)];
if ($fUsuario !== '') {
    if ($fUsuario === 'sin') { $where[] = 'id_usuario IS NULL'; }
    else { $where[] = 'id_usuario = ?'; $params[] = (int) $fUsuario; }
}
if ($fAccion === 'SESION') { $where[] = "accion IN ('LOGIN','LOGOUT','LOGIN_FALLIDO')"; }
elseif ($fAccion !== '') { $where[] = 'accion = ?'; $params[] = $fAccion; }
if ($fModulo !== '' && isset(Auditoria::$modulos[$fModulo])) {
    $ts = Auditoria::$modulos[$fModulo];
    $where[] = 'tabla IN (' . implode(',', array_fill(0, count($ts), '?')) . ')';
    array_push($params, ...$ts);
}
if ($fTabla !== '') { $where[] = 'tabla = ?'; $params[] = $fTabla; }
if ($fRegistro !== '') { $where[] = 'id_registro = ?'; $params[] = ltrim($fRegistro, '#'); }
if ($fTexto !== '') {
    $where[] = '(resumen LIKE ? OR antes LIKE ? OR despues LIKE ? OR usuario LIKE ?)';
    $like = '%' . $fTexto . '%';
    array_push($params, $like, $like, $like, $like);
}
$sqlWhere = implode(' AND ', $where);

$st = $conn->prepare("SELECT COUNT(*) AS total,
        SUM(accion='CREAR') AS crear, SUM(accion='EDITAR') AS editar, SUM(accion='ELIMINAR') AS eliminar,
        SUM(accion IN ('LOGIN','LOGOUT','LOGIN_FALLIDO','EXPORTAR')) AS sesion
    FROM auditoria WHERE $sqlWhere");
$st->execute($params);
$tot = $st->fetch(PDO::FETCH_ASSOC);
$total = (int) $tot['total'];
$paginas = max(1, (int) ceil($total / $porPagina));
$pagina = min($pagina, $paginas);

/* Exportar CSV */
if (($_GET['export'] ?? '') === 'csv') {
    $st = $conn->prepare("SELECT id, fecha, usuario, rol, accion, tabla, id_registro, resumen, pagina, ip FROM auditoria WHERE $sqlWhere ORDER BY id DESC LIMIT 20000");
    $st->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="auditoria_' . $desde . '_a_' . $hasta . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['#', 'Fecha', 'Usuario', 'Rol', 'Acción', 'Módulo', 'Registro', 'Detalle', 'Página', 'IP']);
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [$r['id'], fechaGT($r['fecha'], 'd/m/Y H:i:s'), $r['usuario'], $r['rol'], $r['accion'],
            Auditoria::nombreTabla($r['tabla']), $r['id_registro'], $r['resumen'], $r['pagina'], $r['ip']]);
    }
    exit;
}

$st = $conn->prepare("SELECT id, fecha, id_usuario, usuario, rol, accion, tabla, id_registro, resumen, pagina, ip, id_solicitud
    FROM auditoria WHERE $sqlWhere ORDER BY id DESC LIMIT $porPagina OFFSET " . (($pagina - 1) * $porPagina));
$st->execute($params);
$filas = $st->fetchAll(PDO::FETCH_ASSOC);

$usuarios = [];
try {
    $usuarios = $conn->query("SELECT id, CONCAT(nombre, ' ', COALESCE(apellido,'')) AS nombre, rol FROM usuarios ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
$tablasUsadas = $conn->query("SELECT DISTINCT tabla FROM auditoria WHERE tabla IS NOT NULL ORDER BY tabla")->fetchAll(PDO::FETCH_COLUMN);

function urlCon(array $cambios) {
    $q = array_merge($_GET, $cambios);
    unset($q['detalle']);
    foreach ($q as $k => $v) if ($v === null || $v === '') unset($q[$k]);
    return '?' . http_build_query($q);
}
$acciones = [
    'CREAR' => ['Creó', 'a-crear', 'bi-plus-circle'],
    'EDITAR' => ['Editó', 'a-editar', 'bi-pencil'],
    'ELIMINAR' => ['Eliminó', 'a-eliminar', 'bi-trash3'],
    'LOGIN' => ['Inicio de sesión', 'a-sesion', 'bi-box-arrow-in-right'],
    'LOGOUT' => ['Cierre de sesión', 'a-sesion', 'bi-box-arrow-right'],
    'LOGIN_FALLIDO' => ['Intento fallido', 'a-eliminar', 'bi-shield-exclamation'],
    'EXPORTAR' => ['Exportó', 'a-sesion', 'bi-download'],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Auditoría - CLINOVA</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        :root {
            --orange: #FF3D00; --blue: #1FA8FF; --text: #2D3748; --muted: #718096; --bg: #F7FAFC;
            --border: #E2E8F0; --green: #38A169; --red: #E53E3E; --amber: #D69E2E; --purple: #6B46C1;
        }
        body { font-family: 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: var(--bg); color: var(--text); font-size: 14px; }
        .container { max-width: 1600px; margin: 0 auto; padding: 1.75rem; }
        .page-header { display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.5rem; }
        .title-wrap { display: flex; align-items: center; gap: 1rem; }
        .back-btn { width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; background: #fff; border: 1px solid var(--border); border-radius: 10px; color: var(--text); text-decoration: none; }
        .back-btn:hover { background: linear-gradient(135deg, var(--orange), var(--blue)); color: #fff; border-color: transparent; }
        h1 { font-size: 1.6rem; font-weight: 700; }
        .subtitle { color: var(--muted); font-size: .85rem; }
        .btn { display: inline-flex; align-items: center; gap: .45rem; padding: .6rem 1.1rem; border-radius: 10px; font-weight: 600; font-size: .85rem; cursor: pointer; border: none; text-decoration: none; font-family: inherit; }
        .btn-primary { background: linear-gradient(135deg, var(--orange), #E63400); color: #fff; }
        .btn-light { background: #fff; color: var(--text); border: 1px solid var(--border); }
        .btn-light:hover { border-color: #CBD5E0; }

        .card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,.05); padding: 1.25rem; margin-bottom: 1.25rem; }
        .filters { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .85rem; align-items: end; }
        label { display: block; font-size: .78rem; font-weight: 600; margin-bottom: .3rem; color: var(--muted); }
        .fc { width: 100%; padding: .55rem .75rem; border: 2px solid var(--border); border-radius: 10px; font-family: inherit; font-size: .85rem; background: #fff; }
        .fc:focus { outline: none; border-color: var(--blue); }
        .chips { display: flex; gap: .5rem; flex-wrap: wrap; margin-top: .9rem; }
        .chip { padding: .35rem .8rem; border-radius: 999px; border: 1px solid var(--border); background: #fff; color: var(--text); text-decoration: none; font-size: .8rem; font-weight: 500; }
        .chip:hover { border-color: var(--blue); color: var(--blue); }
        .chip.on { background: var(--text); color: #fff; border-color: var(--text); }

        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: .85rem; margin-bottom: 1.25rem; }
        .stat { background: #fff; border-radius: 14px; padding: 1rem 1.1rem; box-shadow: 0 2px 10px rgba(0,0,0,.05); border-left: 4px solid var(--blue); }
        .stat.g { border-left-color: var(--green); } .stat.a { border-left-color: var(--amber); } .stat.r { border-left-color: var(--red); } .stat.p { border-left-color: var(--purple); }
        .stat .l { color: var(--muted); font-size: .78rem; } .stat .v { font-size: 1.45rem; font-weight: 700; }

        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: .72rem; text-transform: uppercase; letter-spacing: .03em; color: var(--muted); padding: .7rem .75rem; border-bottom: 2px solid var(--border); white-space: nowrap; }
        td { padding: .7rem .75rem; border-bottom: 1px solid #EDF2F7; vertical-align: top; }
        tbody tr { cursor: pointer; }
        tbody tr:hover { background: #F7FAFC; }
        .fecha { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .fecha small, .usr small, .pag { color: var(--muted); font-size: .75rem; display: block; }
        .badge { display: inline-flex; align-items: center; gap: .3rem; padding: .25rem .6rem; border-radius: 999px; font-size: .74rem; font-weight: 600; white-space: nowrap; }
        .a-crear { background: #F0FFF4; color: #276749; } .a-editar { background: #FFFAF0; color: #975A16; }
        .a-eliminar { background: #FFF5F5; color: #C53030; } .a-sesion { background: #F3F0FF; color: #553C9A; }
        .reg { white-space: nowrap; font-weight: 600; }
        .reg a { color: var(--blue); text-decoration: none; } .reg a:hover { text-decoration: underline; }
        .resumen { max-width: 640px; }
        .empty { text-align: center; color: var(--muted); padding: 3rem 1rem; }
        .pager { display: flex; justify-content: space-between; align-items: center; margin-top: 1rem; color: var(--muted); font-size: .82rem; }
        .pager .btns { display: flex; gap: .4rem; }

        /* Modal */
        .modal-bg { position: fixed; inset: 0; background: rgba(26,32,44,.55); display: none; align-items: flex-start; justify-content: center; z-index: 50; padding: 3vh 1rem; overflow-y: auto; }
        .modal-bg.show { display: flex; }
        .modal { background: #fff; border-radius: 18px; width: 100%; max-width: 980px; box-shadow: 0 20px 50px rgba(0,0,0,.25); }
        .modal-h { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; padding: 1.2rem 1.4rem; border-bottom: 1px solid var(--border); }
        .modal-h h3 { font-size: 1.05rem; }
        .modal-b { padding: 1.2rem 1.4rem; }
        .x { background: none; border: none; font-size: 1.4rem; cursor: pointer; color: var(--muted); }
        .meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: .6rem 1rem; margin-bottom: 1rem; font-size: .82rem; }
        .meta b { display: block; color: var(--muted); font-weight: 500; font-size: .74rem; }
        .sec { font-weight: 700; margin: 1.1rem 0 .5rem; font-size: .9rem; }
        .kv td, .kv th { padding: .4rem .6rem; font-size: .82rem; }
        .kv td:first-child { color: var(--muted); white-space: nowrap; width: 1%; }
        .kv .old { color: #C53030; text-decoration: line-through; text-decoration-color: rgba(197,48,48,.4); }
        .kv .new { color: #276749; font-weight: 600; }
        .kv tr.ch { background: #FFFFF0; }
        .kv tbody tr { cursor: default; }
        .list li { list-style: none; padding: .45rem .6rem; border-radius: 8px; font-size: .82rem; display: flex; gap: .5rem; align-items: baseline; cursor: pointer; }
        .list li:hover { background: #F7FAFC; }
        .list li.cur { background: #EBF8FF; }
        pre { background: #1A202C; color: #E2E8F0; padding: .8rem; border-radius: 10px; font-size: .75rem; white-space: pre-wrap; word-break: break-all; max-height: 220px; overflow: auto; }
        details summary { cursor: pointer; color: var(--muted); font-size: .8rem; margin-top: 1rem; }
        @media (max-width: 800px) { .pag-col, .ip-col { display: none; } }
    </style>
</head>
<body>
<div class="container">
    <div class="page-header">
        <div class="title-wrap">
            <a href="../dashboard/index.php" class="back-btn" title="Volver"><i class="bi bi-arrow-left"></i></a>
            <div>
                <h1><i class="bi bi-shield-check"></i> Auditoría</h1>
                <div class="subtitle">Cada cambio del sistema queda registrado: quién, cuándo, desde dónde y qué había antes y después.</div>
            </div>
        </div>
        <a class="btn btn-light" href="<?= htmlspecialchars(urlCon(['export' => 'csv', 'p' => null])) ?>"><i class="bi bi-filetype-csv"></i> Exportar CSV</a>
    </div>

    <form class="card" method="get" id="filtros">
        <div class="filters">
            <div><label>Desde</label><input class="fc" type="date" name="desde" value="<?= htmlspecialchars($desde) ?>"></div>
            <div><label>Hasta</label><input class="fc" type="date" name="hasta" value="<?= htmlspecialchars($hasta) ?>"></div>
            <div><label>Usuario</label>
                <select class="fc" name="usuario">
                    <option value="">Todos</option>
                    <?php foreach ($usuarios as $u): ?>
                    <option value="<?= (int) $u['id'] ?>" <?= (string) $fUsuario === (string) $u['id'] ? 'selected' : '' ?>><?= htmlspecialchars(trim($u['nombre']) . ' (' . $u['rol'] . ')') ?></option>
                    <?php endforeach; ?>
                    <option value="sin" <?= $fUsuario === 'sin' ? 'selected' : '' ?>>Sin sesión (tienda web / sistema)</option>
                </select>
            </div>
            <div><label>Acción</label>
                <select class="fc" name="accion">
                    <option value="">Todas</option>
                    <option value="CREAR" <?= $fAccion === 'CREAR' ? 'selected' : '' ?>>Creó</option>
                    <option value="EDITAR" <?= $fAccion === 'EDITAR' ? 'selected' : '' ?>>Editó</option>
                    <option value="ELIMINAR" <?= $fAccion === 'ELIMINAR' ? 'selected' : '' ?>>Eliminó</option>
                    <option value="SESION" <?= $fAccion === 'SESION' ? 'selected' : '' ?>>Inicios / cierres de sesión</option>
                    <option value="EXPORTAR" <?= $fAccion === 'EXPORTAR' ? 'selected' : '' ?>>Exportaciones</option>
                </select>
            </div>
            <div><label>Módulo</label>
                <select class="fc" name="modulo">
                    <option value="">Todos</option>
                    <?php foreach (array_keys(Auditoria::$modulos) as $m): ?>
                    <option <?= $fModulo === $m ? 'selected' : '' ?>><?= htmlspecialchars($m) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label>Tabla</label>
                <select class="fc" name="tabla">
                    <option value="">Todas</option>
                    <?php foreach ($tablasUsadas as $t): ?>
                    <option value="<?= htmlspecialchars($t) ?>" <?= $fTabla === $t ? 'selected' : '' ?>><?= htmlspecialchars(Auditoria::nombreTabla($t)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label>N.º de registro</label><input class="fc" name="registro" placeholder="Ej. 149" value="<?= htmlspecialchars($fRegistro) ?>"></div>
            <div><label>Buscar texto</label><input class="fc" name="q" placeholder="Cliente, producto, número…" value="<?= htmlspecialchars($fTexto) ?>"></div>
            <div style="display:flex;gap:.5rem">
                <button class="btn btn-primary" type="submit"><i class="bi bi-funnel"></i> Filtrar</button>
                <a class="btn btn-light" href="index.php" title="Limpiar filtros"><i class="bi bi-x-lg"></i></a>
            </div>
        </div>
        <div class="chips">
            <a class="chip <?= $desde === $hoyGT && $hasta === $hoyGT ? 'on' : '' ?>" href="<?= htmlspecialchars(urlCon(['desde' => $hoyGT, 'hasta' => $hoyGT, 'p' => null])) ?>">Hoy</a>
            <a class="chip" href="<?= htmlspecialchars(urlCon(['desde' => (new DateTime('-6 days', $tz))->format('Y-m-d'), 'hasta' => $hoyGT, 'p' => null])) ?>">Últimos 7 días</a>
            <a class="chip" href="<?= htmlspecialchars(urlCon(['desde' => (new DateTime('first day of this month', $tz))->format('Y-m-d'), 'hasta' => $hoyGT, 'p' => null])) ?>">Este mes</a>
            <a class="chip <?= $fAccion === 'ELIMINAR' ? 'on' : '' ?>" href="<?= htmlspecialchars(urlCon(['accion' => $fAccion === 'ELIMINAR' ? null : 'ELIMINAR', 'p' => null])) ?>"><i class="bi bi-trash3"></i> Solo eliminaciones</a>
            <a class="chip <?= $fTabla === 'pedidos' ? 'on' : '' ?>" href="<?= htmlspecialchars(urlCon(['tabla' => $fTabla === 'pedidos' ? null : 'pedidos', 'modulo' => null, 'p' => null])) ?>">Pedidos</a>
            <a class="chip <?= $fTabla === 'compras' ? 'on' : '' ?>" href="<?= htmlspecialchars(urlCon(['tabla' => $fTabla === 'compras' ? null : 'compras', 'modulo' => null, 'p' => null])) ?>">Compras</a>
            <a class="chip <?= $fTabla === 'inventario' ? 'on' : '' ?>" href="<?= htmlspecialchars(urlCon(['tabla' => $fTabla === 'inventario' ? null : 'inventario', 'modulo' => null, 'p' => null])) ?>">Inventario</a>
        </div>
    </form>

    <div class="stats">
        <div class="stat"><div class="l">Movimientos</div><div class="v"><?= number_format($total) ?></div></div>
        <div class="stat g"><div class="l">Creaciones</div><div class="v"><?= number_format((int) $tot['crear']) ?></div></div>
        <div class="stat a"><div class="l">Ediciones</div><div class="v"><?= number_format((int) $tot['editar']) ?></div></div>
        <div class="stat r"><div class="l">Eliminaciones</div><div class="v"><?= number_format((int) $tot['eliminar']) ?></div></div>
        <div class="stat p"><div class="l">Sesiones y exportaciones</div><div class="v"><?= number_format((int) $tot['sesion']) ?></div></div>
    </div>

    <div class="card" style="padding:.5rem 1rem 1rem; overflow-x:auto">
        <?php if (!$filas): ?>
            <div class="empty"><i class="bi bi-inbox" style="font-size:2rem;display:block;margin-bottom:.5rem"></i>No hay movimientos con estos filtros.</div>
        <?php else: ?>
        <table id="tablaAud">
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>Registro</th><th>Detalle</th><th class="pag-col">Página</th><th class="ip-col">IP</th></tr></thead>
            <tbody>
            <?php foreach ($filas as $f):
                $a = $acciones[$f['accion']] ?? [$f['accion'], 'a-sesion', 'bi-dot'];
            ?>
                <tr data-id="<?= (int) $f['id'] ?>">
                    <td class="fecha"><?= fechaGT($f['fecha'], 'd/m/Y') ?><small><?= fechaGT($f['fecha'], 'h:i:s A') ?></small></td>
                    <td class="usr"><?= htmlspecialchars($f['usuario'] ?: '—') ?><small><?= htmlspecialchars($f['rol'] ?? '') ?></small></td>
                    <td><span class="badge <?= $a[1] ?>"><i class="bi <?= $a[2] ?>"></i> <?= $a[0] ?></span></td>
                    <td class="reg">
                        <?php if ($f['tabla']): ?>
                            <?= htmlspecialchars(Auditoria::nombreTabla($f['tabla'])) ?>
                            <?php if ($f['id_registro'] !== null): ?>
                                <a href="<?= htmlspecialchars(urlCon(['tabla' => $f['tabla'], 'registro' => $f['id_registro'], 'modulo' => null, 'p' => null, 'desde' => '2000-01-01'])) ?>" onclick="event.stopPropagation()" title="Ver todo el historial de este registro">#<?= htmlspecialchars($f['id_registro']) ?></a>
                            <?php endif; ?>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="resumen"><?= htmlspecialchars($f['resumen'] ?? '') ?></td>
                    <td class="pag-col"><span class="pag"><?= htmlspecialchars(preg_replace('~^.*?/php/~', '', parse_url($f['pagina'] ?? '', PHP_URL_PATH) ?? '')) ?></span></td>
                    <td class="ip-col"><span class="pag"><?= htmlspecialchars($f['ip'] ?? '') ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="pager">
            <span>Mostrando <?= number_format(($pagina - 1) * $porPagina + 1) ?>–<?= number_format(min($total, $pagina * $porPagina)) ?> de <?= number_format($total) ?></span>
            <div class="btns">
                <?php if ($pagina > 1): ?><a class="btn btn-light" href="<?= htmlspecialchars(urlCon(['p' => $pagina - 1])) ?>"><i class="bi bi-chevron-left"></i> Anterior</a><?php endif; ?>
                <?php if ($pagina < $paginas): ?><a class="btn btn-light" href="<?= htmlspecialchars(urlCon(['p' => $pagina + 1])) ?>">Siguiente <i class="bi bi-chevron-right"></i></a><?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="modal-bg" id="modalAud" onclick="if(event.target===this)cerrarDetalle()">
    <div class="modal">
        <div class="modal-h">
            <div><h3 id="mdTitulo">Movimiento</h3><div class="subtitle" id="mdSub"></div></div>
            <button class="x" onclick="cerrarDetalle()" aria-label="Cerrar">&times;</button>
        </div>
        <div class="modal-b" id="mdCuerpo">Cargando…</div>
    </div>
</div>

<script>
const ACC = <?= json_encode(array_map(fn($a) => ['t' => $a[0], 'c' => $a[1], 'i' => $a[2]], $acciones), JSON_UNESCAPED_UNICODE) ?>;
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const val = v => v === null || v === undefined ? '<span style="color:#A0AEC0">vacío</span>' : esc(typeof v === 'object' ? JSON.stringify(v) : v);
const badge = a => { const x = ACC[a] || {t:a,c:'a-sesion',i:'bi-dot'}; return `<span class="badge ${x.c}"><i class="bi ${x.i}"></i> ${esc(x.t)}</span>`; };

document.querySelectorAll('#tablaAud tbody tr').forEach(tr => tr.addEventListener('click', () => verDetalle(tr.dataset.id)));

function tablaFila(fila, cambios) {
    if (!fila || typeof fila !== 'object') return '<div class="subtitle">Sin datos.</div>';
    let h = '<table class="kv"><tbody>';
    for (const [k, v] of Object.entries(fila)) {
        const ch = cambios && Object.prototype.hasOwnProperty.call(cambios, k);
        h += `<tr class="${ch ? 'ch' : ''}"><td>${esc(k)}</td><td>${ch ? `<span class="old">${val(cambios[k].antes)}</span> → <span class="new">${val(cambios[k].despues)}</span>` : val(v)}</td></tr>`;
    }
    return h + '</tbody></table>';
}

async function verDetalle(id) {
    document.getElementById('modalAud').classList.add('show');
    document.getElementById('mdCuerpo').innerHTML = 'Cargando…';
    let d;
    try { d = await (await fetch('index.php?detalle=' + encodeURIComponent(id))).json(); }
    catch (e) { document.getElementById('mdCuerpo').textContent = 'No se pudo cargar el detalle.'; return; }
    if (!d.success) { document.getElementById('mdCuerpo').textContent = 'No se encontró el movimiento.'; return; }
    const r = d.registro;
    document.getElementById('mdTitulo').innerHTML = `${badge(r.accion)} &nbsp;${esc(r.tabla_nombre)}${r.id_registro !== null ? ' #' + esc(r.id_registro) : ''}`;
    document.getElementById('mdSub').textContent = r.resumen || '';
    let h = `<div class="meta">
        <div><b>Fecha y hora</b>${esc(r.fecha_gt)}</div>
        <div><b>Usuario</b>${esc(r.usuario || '—')} ${r.rol ? '(' + esc(r.rol) + ')' : ''}</div>
        <div><b>Página</b>${esc(r.pagina || '—')} ${r.metodo ? '· ' + esc(r.metodo) : ''}</div>
        <div><b>IP</b>${esc(r.ip || '—')}</div>
        <div style="grid-column:1/-1"><b>Navegador</b>${esc(r.navegador || '—')}</div>
    </div>`;

    if (r.accion === 'EDITAR' && r.cambios) {
        h += '<div class="sec">Qué cambió</div><table class="kv"><thead><tr><th>Campo</th><th>Antes</th><th>Después</th></tr></thead><tbody>';
        for (const [k, c] of Object.entries(r.cambios)) h += `<tr><td>${esc(k)}</td><td class="old">${val(c.antes)}</td><td class="new">${val(c.despues)}</td></tr>`;
        h += '</tbody></table>';
        h += `<details><summary>Ver el registro completo</summary>${tablaFila(r.despues || r.antes, r.cambios)}</details>`;
    } else if (r.accion === 'ELIMINAR') {
        h += '<div class="sec" style="color:#C53030">Datos que tenía antes de eliminarse</div>' + tablaFila(r.antes);
    } else if (r.despues) {
        h += '<div class="sec">Datos guardados</div>' + tablaFila(r.despues);
    }

    if (d.operacion && d.operacion.length > 1) {
        h += `<div class="sec">Todo lo que se hizo en esta misma operación (${d.operacion.length})</div><ul class="list">`;
        d.operacion.forEach(o => h += `<li class="${o.id == r.id ? 'cur' : ''}" onclick="verDetalle(${o.id})">${badge(o.accion)} <span>${esc(o.resumen)}</span></li>`);
        h += '</ul>';
    }
    if (d.historial && d.historial.length > 1) {
        h += `<div class="sec">Historial de este registro (${d.historial.length})</div><ul class="list">`;
        d.historial.forEach(o => h += `<li class="${o.id == r.id ? 'cur' : ''}" onclick="verDetalle(${o.id})"><span class="fecha" style="color:#718096">${esc(o.fecha_gt)}</span> ${badge(o.accion)} <span>${esc(o.usuario || '—')}: ${esc(o.resumen)}</span></li>`);
        h += '</ul>';
    }
    if (r.sql_texto) {
        h += `<details><summary>Detalle técnico (consulta SQL)</summary><pre>${esc(r.sql_texto)}${r.parametros ? '\n\nParámetros: ' + esc(JSON.stringify(r.parametros)) : ''}</pre></details>`;
    }
    document.getElementById('mdCuerpo').innerHTML = h;
}
function cerrarDetalle() { document.getElementById('modalAud').classList.remove('show'); }
document.addEventListener('keydown', e => { if (e.key === 'Escape') cerrarDetalle(); });
</script>
</body>
</html>
