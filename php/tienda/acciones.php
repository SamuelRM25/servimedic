<?php
/**
 * Acciones del módulo "Tienda en línea" (respuestas JSON).
 * Todas requieren sesión con rol Administrador o Mayoreo.
 */
session_start();
require_once '../../config/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/tienda_web.php';
require_once __DIR__ . '/../../includes/permisos.php';

header('Content-Type: application/json; charset=utf-8');

function salir(array $r): void { echo json_encode($r, JSON_UNESCAPED_UNICODE); exit(); }

if (!isset($_SESSION['user_id'])) salir(['success' => false, 'message' => 'Sesión no válida']);
if (!in_array($_SESSION['rol'] ?? '', ['Administrador', 'Mayoreo'], true)) {
    salir(['success' => false, 'message' => 'No tienes permiso para la tienda en línea']);
}

function txt($v, int $max): string { return mb_substr(trim((string) $v), 0, $max); }
function txtONull($v, int $max): ?string { $t = txt($v, $max); return $t === '' ? null : $t; }
function fechaONull($v): ?string {
    $v = trim((string) $v);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
}
function decONull($v): ?float {
    if ($v === null || $v === '') return null;
    return round(max(0, (float) $v), 2);
}

/** Guarda una foto subida (redimensionada a 1200 px) y devuelve su ruta relativa. */
function guardarFotoTienda(array $f): string {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new Exception($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE
            ? 'La foto pesa demasiado (máximo 8 MB).' : 'No se pudo subir la foto.');
    }
    if ($f['size'] > 8 * 1024 * 1024) throw new Exception('La foto pesa demasiado (máximo 8 MB).');
    $info = @getimagesize($f['tmp_name']);
    $tipos = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
    if (!$info || !isset($tipos[$info[2]])) throw new Exception('La foto debe ser JPG, PNG o WEBP.');

    $raiz = realpath(__DIR__ . '/../..');
    $dir = $raiz . '/' . TIENDA_DIR_FOTOS;
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new Exception('No se pudo crear la carpeta de fotos.');
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess',
            "# Solo imágenes: nunca ejecutar código aquí\n<FilesMatch \"\\.(php\\d?|phtml|phar|pl|py|cgi|sh)$\">\n    Require all denied\n</FilesMatch>\nOptions -Indexes\n");
    }
    $nombre = date('Ymd') . '-' . bin2hex(random_bytes(6));

    if (function_exists('imagecreatetruecolor')) {
        switch ($info[2]) {
            case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($f['tmp_name']); break;
            case IMAGETYPE_PNG:  $src = @imagecreatefrompng($f['tmp_name']); break;
            case IMAGETYPE_WEBP: $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($f['tmp_name']) : false; break;
            default:             $src = @imagecreatefromgif($f['tmp_name']);
        }
        if (!$src) throw new Exception('No se pudo leer la foto.');
        // Fotos de celular giradas
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($f['tmp_name']);
            $rot = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
            if ($rot) { $r = imagerotate($src, $rot, 0); if ($r) { imagedestroy($src); $src = $r; } }
        }
        $w = imagesx($src); $h = imagesy($src);
        $max = 1200;
        $esc = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $esc)); $nh = max(1, (int) round($h * $esc));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false); imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        if (function_exists('imagewebp')) {
            $archivo = $nombre . '.webp';
            $ok = imagewebp($dst, $dir . '/' . $archivo, 82);
        } else {
            $archivo = $nombre . '.jpg';
            $fondo = imagecreatetruecolor($nw, $nh);
            imagefill($fondo, 0, 0, imagecolorallocate($fondo, 255, 255, 255));
            imagecopy($fondo, $dst, 0, 0, 0, 0, $nw, $nh);
            $ok = imagejpeg($fondo, $dir . '/' . $archivo, 85);
            imagedestroy($fondo);
        }
        imagedestroy($dst);
        if (!$ok) throw new Exception('No se pudo guardar la foto.');
    } else {
        $archivo = $nombre . '.' . $tipos[$info[2]];
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $archivo)) throw new Exception('No se pudo guardar la foto.');
    }
    return TIENDA_DIR_FOTOS . '/' . $archivo;
}

function borrarFotoTienda(?string $ruta): void {
    if (!$ruta || strpos($ruta, TIENDA_DIR_FOTOS . '/') !== 0) return;
    $abs = realpath(__DIR__ . '/../../' . $ruta);
    $dir = realpath(__DIR__ . '/../../' . TIENDA_DIR_FOTOS);
    if ($abs && $dir && strpos($abs, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($abs)) @unlink($abs);
}

try {
    $conn = (new Database())->getConnection();
    asegurarTablasTienda($conn);

    $esJson = strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
    $d = $esJson ? (json_decode((string) file_get_contents('php://input'), true) ?: []) : $_POST;
    $accion = $_GET['accion'] ?? ($d['accion'] ?? '');
    $uid = (int) $_SESSION['user_id'];

    if ($accion !== 'contar' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new Exception('Método no permitido');

    switch ($accion) {

        // ---------------- Pedidos ----------------
        case 'contar':
            $r = $conn->query("SELECT SUM(estado = 'Pendiente') AS pendientes, MAX(id_pedido_web) AS ultimo_id FROM pedidos_web")->fetch(PDO::FETCH_ASSOC);
            salir(['success' => true, 'pendientes' => (int) ($r['pendientes'] ?? 0), 'ultimo_id' => (int) ($r['ultimo_id'] ?? 0)]);

        case 'pedido_estado':
            $id = (int) ($d['id'] ?? 0);
            $estado = (string) ($d['estado'] ?? '');
            if (!in_array($estado, PEDIDO_WEB_ESTADOS, true)) throw new Exception('Estado no válido');
            $st = $conn->prepare("SELECT id_pedido_web FROM pedidos_web WHERE id_pedido_web = ?");
            $st->execute([$id]);
            if (!$st->fetchColumn()) throw new Exception('Pedido no encontrado');
            $conn->prepare("UPDATE pedidos_web SET estado = ?, id_usuario_gestion = ? WHERE id_pedido_web = ?")->execute([$estado, $uid, $id]);
            salir(['success' => true, 'message' => 'Estado actualizado: ' . $estado]);

        // ---------------- Productos ----------------
        case 'producto_guardar':
            $id = (int) ($d['id_producto'] ?? 0);
            $nombre = txt($d['nombre'] ?? '', 150);
            if (mb_strlen($nombre) < 2) throw new Exception('Escribe el nombre del producto.');
            $idCat = (int) ($d['id_categoria'] ?? 0) ?: null;
            $pres = json_decode((string) ($d['presentaciones'] ?? '[]'), true);
            if (!is_array($pres) || !$pres) throw new Exception('Agrega al menos una presentación.');

            $fotoNueva = null;
            if (!empty($_FILES['foto']) && ($_FILES['foto']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $fotoNueva = guardarFotoTienda($_FILES['foto']);
            }

            $conn->beginTransaction();
            $fotoAnterior = null;
            if ($id) {
                $st = $conn->prepare("SELECT foto FROM tienda_productos WHERE id_producto = ? FOR UPDATE");
                $st->execute([$id]);
                $fila = $st->fetch(PDO::FETCH_ASSOC);
                if (!$fila) throw new Exception('Producto no encontrado');
                $fotoAnterior = $fila['foto'];
                $foto = $fotoNueva ?: (!empty($d['quitar_foto']) ? null : $fotoAnterior);
                $conn->prepare("UPDATE tienda_productos SET nombre=?, corto=?, etiqueta=?, id_categoria=?, descripcion=?, foto=?, publicado=? WHERE id_producto=?")
                    ->execute([$nombre, txtONull($d['corto'] ?? '', 30), txtONull($d['etiqueta'] ?? '', 30), $idCat,
                               txtONull($d['descripcion'] ?? '', 2000), $foto, !empty($d['publicado']) ? 1 : 0, $id]);
            } else {
                $foto = $fotoNueva;
                $slug = slugUnicoTienda($conn, 'tienda_productos', $nombre);
                $orden = (int) $conn->query("SELECT COALESCE(MAX(orden), 0) + 1 FROM tienda_productos")->fetchColumn();
                $conn->prepare("INSERT INTO tienda_productos (slug, nombre, corto, etiqueta, id_categoria, descripcion, foto, publicado, orden) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$slug, $nombre, txtONull($d['corto'] ?? '', 30), txtONull($d['etiqueta'] ?? '', 30), $idCat,
                               txtONull($d['descripcion'] ?? '', 2000), $foto, !empty($d['publicado']) ? 1 : 0, $orden]);
                $id = (int) $conn->lastInsertId();
            }

            // Presentaciones: actualizar las que vienen con id, crear las nuevas, quitar las demás
            $ids = [];
            $stUpd = $conn->prepare("UPDATE tienda_presentaciones SET nombre=?, inv_clave=?, inv_nombre=?, precio=?, stock_manual=?, activa=?, orden=? WHERE id_presentacion=? AND id_producto=?");
            $stIns = $conn->prepare("INSERT INTO tienda_presentaciones (id_producto, slug, nombre, inv_clave, inv_nombre, precio, stock_manual, activa, orden) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach (array_values($pres) as $i => $pr) {
                $nom = txt($pr['nombre'] ?? '', 100);
                if ($nom === '') throw new Exception('Cada presentación necesita un nombre (ej. 10 ml).');
                $clave = txtONull($pr['inv_clave'] ?? '', 255);
                $precio = decONull($pr['precio'] ?? null);
                if (!$clave && $precio === null) throw new Exception('La presentación "' . $nom . '" necesita precio o un medicamento del inventario.');
                $stockM = $clave ? null : (($pr['stock_manual'] ?? '') === '' || $pr['stock_manual'] === null ? null : max(0, (int) $pr['stock_manual']));
                $args = [$nom, $clave, $clave ? txtONull($pr['inv_nombre'] ?? '', 255) : null, $precio, $stockM, !isset($pr['activa']) || $pr['activa'] ? 1 : 0, $i];
                $idPr = (int) ($pr['id_presentacion'] ?? 0);
                if ($idPr) {
                    $stUpd->execute(array_merge($args, [$idPr, $id]));
                    $ids[] = $idPr;
                } else {
                    $slug = slugUnicoTienda($conn, 'tienda_presentaciones', $nombre . '-' . $nom);
                    $stIns->execute(array_merge([$id, $slug], $args));
                    $ids[] = (int) $conn->lastInsertId();
                }
            }
            $in = implode(',', array_map('intval', $ids));
            $conn->exec("DELETE FROM tienda_presentaciones WHERE id_producto = " . (int) $id . " AND id_presentacion NOT IN ($in)");
            $conn->commit();

            if ($fotoAnterior && $fotoAnterior !== ($foto ?? null)) borrarFotoTienda($fotoAnterior);
            salir(['success' => true, 'message' => 'Producto guardado', 'id_producto' => $id]);

        case 'producto_publicar':
            $conn->prepare("UPDATE tienda_productos SET publicado = ? WHERE id_producto = ?")->execute([!empty($d['publicado']) ? 1 : 0, (int) ($d['id'] ?? 0)]);
            salir(['success' => true, 'message' => !empty($d['publicado']) ? 'Producto publicado en la página' : 'Producto oculto de la página']);

        case 'producto_eliminar':
            exigirPermisoEliminar('json');
            $st = $conn->prepare("SELECT foto FROM tienda_productos WHERE id_producto = ?");
            $st->execute([(int) ($d['id'] ?? 0)]);
            $foto = $st->fetchColumn();
            $conn->prepare("DELETE FROM tienda_productos WHERE id_producto = ?")->execute([(int) ($d['id'] ?? 0)]);
            borrarFotoTienda($foto ?: null);
            salir(['success' => true, 'message' => 'Producto eliminado de la tienda']);

        // ---------------- Categorías ----------------
        case 'categoria_guardar':
            $id = (int) ($d['id_categoria'] ?? 0);
            $nombre = txt($d['nombre'] ?? '', 80);
            if (mb_strlen($nombre) < 2) throw new Exception('Escribe el nombre de la categoría.');
            $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($d['color'] ?? '')) ? $d['color'] : '#1E88FF';
            $icono = preg_match('/^fa-[a-z0-9-]{2,30}$/', (string) ($d['icono'] ?? '')) ? $d['icono'] : 'fa-capsules';
            $args = [$nombre, txtONull($d['corto'] ?? '', 30), txtONull($d['descripcion'] ?? '', 200), $icono, $color, !isset($d['activa']) || $d['activa'] ? 1 : 0];
            if ($id) {
                $conn->prepare("UPDATE tienda_categorias SET nombre=?, corto=?, descripcion=?, icono=?, color=?, activa=? WHERE id_categoria=?")->execute(array_merge($args, [$id]));
            } else {
                $orden = (int) $conn->query("SELECT COALESCE(MAX(orden), 0) + 1 FROM tienda_categorias")->fetchColumn();
                $conn->prepare("INSERT INTO tienda_categorias (slug, nombre, corto, descripcion, icono, color, activa, orden) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute(array_merge([slugUnicoTienda($conn, 'tienda_categorias', $nombre)], $args, [$orden]));
            }
            salir(['success' => true, 'message' => 'Categoría guardada']);

        case 'categoria_eliminar':
            exigirPermisoEliminar('json');
            $id = (int) ($d['id'] ?? 0);
            $conn->prepare("UPDATE tienda_productos SET id_categoria = NULL WHERE id_categoria = ?")->execute([$id]);
            $conn->prepare("DELETE FROM tienda_promociones WHERE alcance = 'categoria' AND id_categoria = ?")->execute([$id]);
            $conn->prepare("DELETE FROM tienda_categorias WHERE id_categoria = ?")->execute([$id]);
            salir(['success' => true, 'message' => 'Categoría eliminada']);

        // ---------------- Cupones ----------------
        case 'cupon_guardar':
            $id = (int) ($d['id_cupon'] ?? 0);
            $codigo = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($d['codigo'] ?? '')));
            if (strlen($codigo) < 3) throw new Exception('El código debe tener al menos 3 letras o números (sin espacios).');
            $tipo = ($d['tipo'] ?? '') === 'monto' ? 'monto' : 'porcentaje';
            $valor = (float) ($d['valor'] ?? 0);
            if ($valor <= 0 || ($tipo === 'porcentaje' && $valor > 100)) throw new Exception('Revisa el valor del descuento.');
            $st = $conn->prepare("SELECT id_cupon FROM tienda_cupones WHERE codigo = ? AND id_cupon <> ?");
            $st->execute([$codigo, $id]);
            if ($st->fetchColumn()) throw new Exception('Ya existe un cupón con ese código.');
            $usosMax = ($d['usos_max'] ?? '') === '' ? null : max(1, (int) $d['usos_max']);
            $args = [$codigo, txtONull($d['descripcion'] ?? '', 150), $tipo, round($valor, 2), decONull($d['minimo'] ?? 0) ?? 0,
                     fechaONull($d['fecha_inicio'] ?? ''), fechaONull($d['fecha_fin'] ?? ''), $usosMax, !isset($d['activo']) || $d['activo'] ? 1 : 0];
            if ($id) {
                $conn->prepare("UPDATE tienda_cupones SET codigo=?, descripcion=?, tipo=?, valor=?, minimo=?, fecha_inicio=?, fecha_fin=?, usos_max=?, activo=? WHERE id_cupon=?")->execute(array_merge($args, [$id]));
            } else {
                $conn->prepare("INSERT INTO tienda_cupones (codigo, descripcion, tipo, valor, minimo, fecha_inicio, fecha_fin, usos_max, activo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute($args);
            }
            salir(['success' => true, 'message' => 'Cupón ' . $codigo . ' guardado']);

        case 'cupon_activo':
            $conn->prepare("UPDATE tienda_cupones SET activo = ? WHERE id_cupon = ?")->execute([!empty($d['activo']) ? 1 : 0, (int) ($d['id'] ?? 0)]);
            salir(['success' => true, 'message' => !empty($d['activo']) ? 'Cupón activado' : 'Cupón desactivado']);

        case 'cupon_eliminar':
            exigirPermisoEliminar('json');
            $conn->prepare("DELETE FROM tienda_cupones WHERE id_cupon = ?")->execute([(int) ($d['id'] ?? 0)]);
            salir(['success' => true, 'message' => 'Cupón eliminado']);

        // ---------------- Promociones ----------------
        case 'promo_guardar':
            $id = (int) ($d['id_promocion'] ?? 0);
            $nombre = txt($d['nombre'] ?? '', 100);
            if (mb_strlen($nombre) < 2) throw new Exception('Escribe un nombre para la promoción.');
            $tipo = ($d['tipo'] ?? '') === 'monto' ? 'monto' : 'porcentaje';
            $valor = (float) ($d['valor'] ?? 0);
            if ($valor <= 0 || ($tipo === 'porcentaje' && $valor > 100)) throw new Exception('Revisa el valor del descuento.');
            $alcance = in_array($d['alcance'] ?? '', ['todo', 'categoria', 'producto'], true) ? $d['alcance'] : 'producto';
            $idCat = $alcance === 'categoria' ? ((int) ($d['id_categoria'] ?? 0) ?: null) : null;
            $idProd = $alcance === 'producto' ? ((int) ($d['id_producto'] ?? 0) ?: null) : null;
            if ($alcance === 'categoria' && !$idCat) throw new Exception('Elige la categoría.');
            if ($alcance === 'producto' && !$idProd) throw new Exception('Elige el producto.');
            $ini = fechaONull($d['fecha_inicio'] ?? ''); $fin = fechaONull($d['fecha_fin'] ?? '');
            if ($ini && $fin && $fin < $ini) throw new Exception('La fecha final es antes que la inicial.');
            $args = [$nombre, $tipo, round($valor, 2), $alcance, $idCat, $idProd, txtONull($d['etiqueta'] ?? '', 30), $ini, $fin, !isset($d['activa']) || $d['activa'] ? 1 : 0];
            if ($id) {
                $conn->prepare("UPDATE tienda_promociones SET nombre=?, tipo=?, valor=?, alcance=?, id_categoria=?, id_producto=?, etiqueta=?, fecha_inicio=?, fecha_fin=?, activa=? WHERE id_promocion=?")->execute(array_merge($args, [$id]));
            } else {
                $conn->prepare("INSERT INTO tienda_promociones (nombre, tipo, valor, alcance, id_categoria, id_producto, etiqueta, fecha_inicio, fecha_fin, activa) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute($args);
            }
            salir(['success' => true, 'message' => 'Promoción guardada']);

        case 'promo_activa':
            $conn->prepare("UPDATE tienda_promociones SET activa = ? WHERE id_promocion = ?")->execute([!empty($d['activa']) ? 1 : 0, (int) ($d['id'] ?? 0)]);
            salir(['success' => true, 'message' => !empty($d['activa']) ? 'Promoción activada' : 'Promoción pausada']);

        case 'promo_eliminar':
            exigirPermisoEliminar('json');
            $conn->prepare("DELETE FROM tienda_promociones WHERE id_promocion = ?")->execute([(int) ($d['id'] ?? 0)]);
            salir(['success' => true, 'message' => 'Promoción eliminada']);

        // ---------------- Ajustes ----------------
        case 'ajustes_guardar':
            $suc = (int) ($d['id_sucursal'] ?? 0);
            guardarAjusteTienda($conn, 'id_sucursal', $suc ?: null);
            salir(['success' => true, 'message' => 'Ajustes guardados']);
    }

    throw new Exception('Acción no válida');
} catch (Throwable $e) {
    if (isset($conn) && $conn->inTransaction()) $conn->rollBack();
    if (!empty($fotoNueva)) borrarFotoTienda($fotoNueva);
    if (!($e instanceof Exception) || $e instanceof PDOException) error_log('Tienda: ' . $e->getMessage());
    salir(['success' => false, 'message' => $e instanceof PDOException ? 'Error al guardar en la base de datos' : $e->getMessage()]);
}
