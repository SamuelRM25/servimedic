<?php
/**
 * CLINOVA - Auditoría de movimientos
 *
 * Registra en la tabla `auditoria` cada cambio que el sistema hace en la base de datos
 * (crear, editar y eliminar en cualquier tabla), con el usuario, la fecha, la página,
 * la IP y una copia de los datos ANTES y DESPUÉS del cambio. También registra inicios
 * y cierres de sesión.
 *
 * Funciona de forma automática: config/database.php crea la conexión con AuditPDO en
 * lugar de PDO, así que ningún módulo necesita cambios para quedar auditado.
 *
 * Reglas:
 *  - Si la auditoría falla por cualquier motivo, la operación del usuario NO se detiene.
 *  - Dentro de una transacción, los registros se guardan junto con el commit; si la
 *    operación se revierte (rollback), tampoco queda registrada, porque no ocurrió.
 *  - La tabla `auditoria` no se puede modificar ni borrar desde el sistema.
 */

if (!class_exists('AuditPDO')) {

class AuditoriaProtegidaException extends RuntimeException {}

class AuditPDO extends PDO
{
    /** Máximo de filas que se copian por operación (antes/después). */
    const MAX_FILAS = 300;

    public $auditoriaActiva = true;
    private $enAuditoria = false;
    private $ultimoIdApp = null;
    private $pendientes = [];
    private $enTransaccion = false;
    private static $llavesPrimarias = null;
    private static $idSolicitud = null;
    private static $tablaVerificada = [];

    public function __construct($dsn, $username = null, $password = null, $options = null)
    {
        parent::__construct($dsn, $username, $password, $options ?? []);
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, ['AuditStmt', [$this]]);
        $this->asegurarTabla($dsn);
    }

    /* ------------------------------------------------------------------ */
    /*  Tabla                                                              */
    /* ------------------------------------------------------------------ */

    private function asegurarTabla($dsn)
    {
        $clave = md5($dsn . '|auditoria_v1');
        if (!empty(self::$tablaVerificada[$clave])) return;
        $marca = rtrim(sys_get_temp_dir(), '/\\') . '/clinova_auditoria_' . $clave;
        if (@is_file($marca)) { self::$tablaVerificada[$clave] = true; return; }
        $this->enAuditoria = true;
        try {
            parent::exec("
                CREATE TABLE IF NOT EXISTS auditoria (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    fecha DATETIME NOT NULL COMMENT 'UTC',
                    id_usuario INT NULL,
                    usuario VARCHAR(150) NULL,
                    rol VARCHAR(50) NULL,
                    accion VARCHAR(20) NOT NULL,
                    tabla VARCHAR(64) NULL,
                    id_registro VARCHAR(64) NULL,
                    resumen VARCHAR(500) NULL,
                    antes LONGTEXT NULL,
                    despues LONGTEXT NULL,
                    cambios LONGTEXT NULL,
                    sql_texto TEXT NULL,
                    parametros MEDIUMTEXT NULL,
                    pagina VARCHAR(255) NULL,
                    metodo VARCHAR(10) NULL,
                    ip VARCHAR(45) NULL,
                    navegador VARCHAR(255) NULL,
                    id_solicitud CHAR(16) NULL,
                    INDEX idx_aud_fecha (fecha),
                    INDEX idx_aud_registro (tabla, id_registro),
                    INDEX idx_aud_usuario (id_usuario, fecha),
                    INDEX idx_aud_accion (accion, fecha),
                    INDEX idx_aud_solicitud (id_solicitud)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            self::$tablaVerificada[$clave] = true;
            @file_put_contents($marca, date('c'));
        } catch (Throwable $e) {
            error_log('Auditoría: no se pudo crear la tabla: ' . $e->getMessage());
        } finally {
            $this->enAuditoria = false;
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Métodos de PDO que se interceptan                                  */
    /* ------------------------------------------------------------------ */

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        $info = $this->auditAntes($statement, []);
        $res = parent::exec($statement);
        if ($info) $this->auditDespues($info, (int) $res);
        return $res;
    }

    #[\ReturnTypeWillChange]
    public function query($statement, $mode = null, ...$args)
    {
        $info = $this->auditAntes($statement, []);
        $res = $mode === null ? parent::query($statement) : parent::query($statement, $mode, ...$args);
        if ($info && $res) $this->auditDespues($info, $res->rowCount());
        return $res;
    }

    #[\ReturnTypeWillChange]
    public function lastInsertId($name = null)
    {
        if ($this->ultimoIdApp !== null) return (string) $this->ultimoIdApp;
        return $name === null ? parent::lastInsertId() : parent::lastInsertId($name);
    }

    #[\ReturnTypeWillChange]
    public function beginTransaction()
    {
        $ok = parent::beginTransaction();
        if ($ok) { $this->enTransaccion = true; $this->pendientes = []; }
        return $ok;
    }

    #[\ReturnTypeWillChange]
    public function commit()
    {
        // Los registros se guardan dentro de la misma transacción, justo antes del commit
        if ($this->pendientes) $this->guardar($this->pendientes);
        $this->pendientes = [];
        $this->enTransaccion = false;
        return parent::commit();
    }

    #[\ReturnTypeWillChange]
    public function rollBack()
    {
        $this->pendientes = [];
        $this->enTransaccion = false;
        return parent::rollBack();
    }

    /* ------------------------------------------------------------------ */
    /*  Antes / después                                                    */
    /* ------------------------------------------------------------------ */

    /** @internal Llamado por AuditStmt y por exec/query antes de ejecutar. */
    public function auditAntes($sql, $params)
    {
        if (!$this->auditoriaActiva || $this->enAuditoria) return null;
        try {
            $limpio = self::quitarComentarios($sql);
            if (!preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE|TRUNCATE|DROP\s+TABLE)\b/i', $limpio, $m)) return null;
            $verbo = strtoupper(preg_replace('/\s+/', ' ', $m[1]));
            $info = [
                'verbo' => $verbo, 'sql' => $sql, 'params' => is_array($params) ? $params : [],
                'tabla' => null, 'antes' => null, 'simple' => false, 'masAntes' => 0,
            ];
            $mask = self::enmascarar($limpio);
            $tabla = self::detectarTabla($verbo, $limpio, $mask, $simple);
            if ($tabla !== null && strtolower($tabla) === 'auditoria') {
                // Nadie puede modificar la auditoría desde el sistema
                if ($verbo !== 'INSERT') {
                    throw new AuditoriaProtegidaException('La tabla de auditoría no se puede modificar ni borrar.');
                }
                return null;
            }
            $info['tabla'] = $tabla;
            $info['simple'] = $simple;

            if ($simple && ($verbo === 'UPDATE' || $verbo === 'DELETE')) {
                $this->enAuditoria = true;
                try {
                    [$where, $whereParams] = self::extraerWhere($limpio, $mask, $info['params']);
                    $sel = 'SELECT * FROM `' . str_replace('`', '', $tabla) . '`' . ($where !== '' ? ' WHERE ' . $where : '');
                    $st = parent::prepare($sel . ' LIMIT ' . (self::MAX_FILAS + 1));
                    $st->execute($whereParams);
                    $filas = $st->fetchAll(PDO::FETCH_ASSOC);
                    $st->closeCursor();
                    if (count($filas) > self::MAX_FILAS) { $info['masAntes'] = 1; array_pop($filas); }
                    $info['antes'] = $filas;
                } catch (Throwable $e) {
                    $info['antes'] = null; // no se pudo leer; se registra igual con la consulta
                } finally {
                    $this->enAuditoria = false;
                }
            }
            return $info;
        } catch (AuditoriaProtegidaException $e) {
            throw $e;
        } catch (Throwable $e) {
            error_log('Auditoría (antes): ' . $e->getMessage());
            return null;
        }
    }

    /** @internal Llamado después de ejecutar con éxito. */
    public function auditDespues($info, $filasAfectadas)
    {
        $this->enAuditoria = true;
        try {
            $verbo = $info['verbo'];
            $tabla = $info['tabla'];
            // Leer el id generado ANTES de cualquier otra consulta (una SELECT lo reinicia a 0)
            $idGenerado = ($verbo === 'INSERT' || $verbo === 'REPLACE') ? parent::lastInsertId() : null;
            $pk = $tabla ? $this->llavePrimaria($tabla) : [];
            $entradas = [];

            if ($verbo === 'INSERT' || $verbo === 'REPLACE') {
                $id = $idGenerado;
                $this->ultimoIdApp = $id;
                $odku = (bool) preg_match('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i', self::enmascarar($info['sql']));
                $accionIns = ($odku && $filasAfectadas == 2) || $verbo === 'REPLACE' && $filasAfectadas >= 2 ? 'EDITAR' : 'CREAR';
                $despues = [];
                if ($id && $id !== '0') {
                    if (count($pk) === 1 && $tabla) {
                        $n = $odku ? 1 : max(1, min((int) $filasAfectadas, self::MAX_FILAS));
                        $st = parent::prepare('SELECT * FROM `' . $tabla . '` WHERE `' . $pk[0] . '` BETWEEN ? AND ? LIMIT ' . self::MAX_FILAS);
                        $st->execute([$id, (int) $id + $n - 1]);
                        $despues = $st->fetchAll(PDO::FETCH_ASSOC);
                        $st->closeCursor();
                    }
                }
                if (!$despues) {
                    $despues = [self::valoresInsert($info['sql'], $info['params'])];
                    if ($despues === [null]) $despues = [];
                }
                if (!$despues && $filasAfectadas <= 0) return;
                if (!$despues) $despues = [null];
                foreach ($despues as $fila) {
                    $entradas[] = $this->entrada($accionIns, $tabla, self::idDeFila($fila, $pk), null, $fila, null, $info);
                }
            } elseif ($verbo === 'UPDATE') {
                $antes = $info['antes'];
                if (is_array($antes)) {
                    if (!$antes) return; // no afectó ninguna fila
                    $despuesPorId = [];
                    if ($pk) {
                        $despuesPorId = $this->releer($tabla, $pk, $antes);
                    }
                    foreach ($antes as $fila) {
                        $id = self::idDeFila($fila, $pk);
                        $nueva = $despuesPorId[$id] ?? null;
                        $cambios = $nueva !== null ? self::diferencias($fila, $nueva) : null;
                        if ($nueva !== null && !$cambios) continue; // nada cambió realmente
                        $entradas[] = $this->entrada('EDITAR', $tabla, $id, $fila, $nueva, $cambios, $info);
                    }
                } else {
                    if ($filasAfectadas <= 0) return;
                    $entradas[] = $this->entrada('EDITAR', $tabla, null, null, null, null, $info);
                }
            } elseif ($verbo === 'DELETE') {
                $antes = $info['antes'];
                if (is_array($antes)) {
                    if (!$antes) return;
                    foreach ($antes as $fila) {
                        $entradas[] = $this->entrada('ELIMINAR', $tabla, self::idDeFila($fila, $pk), $fila, null, null, $info);
                    }
                } else {
                    if ($filasAfectadas <= 0) return;
                    $entradas[] = $this->entrada('ELIMINAR', $tabla, null, null, null, null, $info);
                }
            } else { // TRUNCATE / DROP TABLE
                $entradas[] = $this->entrada('ELIMINAR', $tabla, null, null, null, null, $info, 'Vació o eliminó la tabla completa');
            }

            if (!empty($info['masAntes']) && $entradas) {
                $entradas[] = $this->entrada($entradas[0]['accion'], $tabla, null, null, null, null, $info,
                    'La operación afectó más de ' . self::MAX_FILAS . ' filas; solo se copiaron las primeras ' . self::MAX_FILAS);
            }

            if (!$entradas) return;
            if ($this->enTransaccion && $this->inTransaction()) {
                array_push($this->pendientes, ...$entradas);
            } else {
                $this->guardar($entradas);
            }
        } catch (Throwable $e) {
            error_log('Auditoría (después): ' . $e->getMessage());
        } finally {
            $this->enAuditoria = false;
        }
    }

    /** Vuelve a leer las filas por su llave primaria para obtener cómo quedaron. */
    private function releer($tabla, array $pk, array $filas)
    {
        $res = [];
        foreach (array_chunk($filas, 100) as $grupo) {
            if (count($pk) === 1) {
                $ids = array_column($grupo, $pk[0]);
                if (!$ids) continue;
                $st = parent::prepare('SELECT * FROM `' . $tabla . '` WHERE `' . $pk[0] . '` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
                $st->execute(array_values($ids));
            } else {
                $cond = []; $vals = [];
                foreach ($grupo as $f) {
                    $partes = [];
                    foreach ($pk as $c) { $partes[] = '`' . $c . '` <=> ?'; $vals[] = $f[$c] ?? null; }
                    $cond[] = '(' . implode(' AND ', $partes) . ')';
                }
                $st = parent::prepare('SELECT * FROM `' . $tabla . '` WHERE ' . implode(' OR ', $cond));
                $st->execute($vals);
            }
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) $res[self::idDeFila($f, $pk)] = $f;
            $st->closeCursor();
        }
        return $res;
    }

    private function entrada($accion, $tabla, $id, $antes, $despues, $cambios, $info, $nota = null)
    {
        $u = self::usuarioActual();
        $params = $info['params'];
        return [
            'accion' => $accion,
            'tabla' => $tabla,
            'id_registro' => $id !== null ? substr((string) $id, 0, 64) : null,
            'resumen' => self::resumen($accion, $tabla, $id, $antes, $despues, $cambios, $nota),
            'antes' => $antes !== null ? self::json(self::limpiarFila($antes)) : null,
            'despues' => $despues !== null ? self::json(self::limpiarFila($despues)) : null,
            'cambios' => $cambios ? self::json($cambios) : null,
            'sql_texto' => mb_substr(trim(preg_replace('/\s+/', ' ', $info['sql'])), 0, 60000),
            'parametros' => $params ? self::json(self::ocultarSecretos($info['tabla'], $params)) : null,
        ] + $u;
    }

    private function guardar(array $entradas)
    {
        if (!$entradas) return;
        $prev = $this->enAuditoria;
        $this->enAuditoria = true;
        try {
            $cols = ['id_usuario', 'usuario', 'rol', 'accion', 'tabla', 'id_registro', 'resumen', 'antes', 'despues',
                     'cambios', 'sql_texto', 'parametros', 'pagina', 'metodo', 'ip', 'navegador', 'id_solicitud'];
            foreach (array_chunk($entradas, 50) as $grupo) {
                $fila = '(UTC_TIMESTAMP(),' . implode(',', array_fill(0, count($cols), '?')) . ')';
                $sql = 'INSERT INTO auditoria (fecha,' . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($grupo), $fila));
                $vals = [];
                foreach ($grupo as $e) foreach ($cols as $c) $vals[] = $e[$c] ?? null;
                $st = parent::prepare($sql);
                $st->execute($vals);
            }
        } catch (Throwable $e) {
            error_log('Auditoría (guardar): ' . $e->getMessage());
        } finally {
            $this->enAuditoria = $prev;
        }
    }

    /** Registra un evento que no es un cambio de datos (inicio de sesión, etc.). */
    public function registrarEvento($accion, $resumen, $datos = null, $usuarioForzado = null)
    {
        $u = self::usuarioActual();
        if ($usuarioForzado) $u = array_merge($u, array_filter($usuarioForzado, fn($v) => $v !== null));
        $e = [
            'accion' => $accion, 'tabla' => null, 'id_registro' => null,
            'resumen' => mb_substr($resumen, 0, 500),
            'antes' => null, 'despues' => $datos !== null ? self::json($datos) : null, 'cambios' => null,
            'sql_texto' => null, 'parametros' => null,
        ] + $u;
        if ($this->enTransaccion && $this->inTransaction()) $this->pendientes[] = $e;
        else $this->guardar([$e]);
    }

    private function llavePrimaria($tabla)
    {
        if (self::$llavesPrimarias === null) {
            self::$llavesPrimarias = [];
            try {
                $st = parent::query("
                    SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY'
                    ORDER BY TABLE_NAME, ORDINAL_POSITION");
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    self::$llavesPrimarias[strtolower($r['TABLE_NAME'])][] = $r['COLUMN_NAME'];
                }
            } catch (Throwable $e) { /* sin llaves: se registra sin "después" */ }
        }
        return self::$llavesPrimarias[strtolower($tabla)] ?? [];
    }

    /* ------------------------------------------------------------------ */
    /*  Utilidades                                                         */
    /* ------------------------------------------------------------------ */

    public static function usuarioActual()
    {
        if (self::$idSolicitud === null) {
            self::$idSolicitud = substr(bin2hex(random_bytes(8)), 0, 16);
        }
        $s = (session_status() === PHP_SESSION_ACTIVE) ? $_SESSION : [];
        $nombre = trim(($s['nombre'] ?? '') . ' ' . ($s['apellido'] ?? ''));
        $esCli = PHP_SAPI === 'cli';
        $pagina = $esCli ? ('cli:' . ($_SERVER['argv'][0] ?? '')) : ($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (empty($s['user_id']) && !$esCli && strpos($pagina, '/api/') !== false) $nombre = 'Tienda web';
        return [
            'id_usuario' => isset($s['user_id']) ? (int) $s['user_id'] : null,
            'usuario' => $nombre !== '' ? mb_substr($nombre, 0, 150) : null,
            'rol' => isset($s['rol']) ? mb_substr((string) $s['rol'], 0, 50) : null,
            'pagina' => mb_substr((string) $pagina, 0, 255),
            'metodo' => $esCli ? 'CLI' : substr($_SERVER['REQUEST_METHOD'] ?? '', 0, 10),
            'ip' => substr(self::ipCliente(), 0, 45),
            'navegador' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'id_solicitud' => self::$idSolicitud,
        ];
    }

    private static function ipCliente()
    {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $k) {
            if (!empty($_SERVER[$k])) return trim(explode(',', $_SERVER[$k])[0]);
        }
        return '';
    }

    private static function json($v)
    {
        $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        return $j === false ? null : $j;
    }

    /** Las contraseñas no se guardan en la auditoría. */
    private static function ocultarSecretos($tabla, $params)
    {
        if (!is_array($params)) return $params;
        if (strtolower((string) $tabla) === 'usuarios') {
            foreach ($params as $k => $v) {
                if (is_string($k) && stripos($k, 'pass') !== false) $params[$k] = '••••';
            }
        }
        return $params;
    }

    private static function limpiarFila($fila)
    {
        if (!is_array($fila)) return $fila;
        foreach ($fila as $k => $v) {
            if (stripos((string) $k, 'password') !== false || stripos((string) $k, 'contrasena') !== false) $fila[$k] = '••••';
        }
        return $fila;
    }

    private static function idDeFila($fila, array $pk)
    {
        if (!is_array($fila) || !$pk) return null;
        $v = [];
        foreach ($pk as $c) { if (!array_key_exists($c, $fila)) return null; $v[] = $fila[$c]; }
        return implode('-', $v);
    }

    private static function diferencias($a, $b)
    {
        $d = [];
        $ignorar = ['updated_at' => 1, 'fecha_actualizacion' => 1, 'ultima_modificacion' => 1];
        foreach ($b as $k => $v) {
            if (isset($ignorar[strtolower((string) $k)])) continue;
            $old = $a[$k] ?? null;
            if ((string) $old !== (string) $v || ($old === null) !== ($v === null)) {
                $secreto = stripos((string) $k, 'password') !== false;
                $d[$k] = ['antes' => $secreto ? '••••' : $old, 'despues' => $secreto ? '••••' : $v];
            }
        }
        return $d;
    }

    private static function resumen($accion, $tabla, $id, $antes, $despues, $cambios, $nota)
    {
        $verbos = ['CREAR' => 'Creó', 'EDITAR' => 'Editó', 'ELIMINAR' => 'Eliminó'];
        $t = Auditoria::nombreTabla($tabla);
        $s = ($verbos[$accion] ?? $accion) . ' ' . $t . ($id !== null ? ' #' . $id : '');
        $fila = $despues ?: $antes;
        if (is_array($fila)) {
            $desc = Auditoria::describirFila($tabla, $fila);
            if ($desc !== '') $s .= ' · ' . $desc;
        }
        if ($cambios) {
            $partes = [];
            foreach ($cambios as $k => $c) {
                $partes[] = $k . ': ' . Auditoria::corto($c['antes']) . ' → ' . Auditoria::corto($c['despues']);
                if (count($partes) >= 4) break;
            }
            $s .= ' · ' . implode(', ', $partes) . (count($cambios) > 4 ? ' (+' . (count($cambios) - 4) . ')' : '');
        }
        if ($nota) $s .= ' · ' . $nota;
        return mb_substr($s, 0, 500);
    }

    /** Reemplaza el contenido de textos entre comillas por "x" (misma longitud). */
    private static function enmascarar($sql)
    {
        $out = $sql; $n = strlen($sql); $i = 0;
        while ($i < $n) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $j = $i + 1;
                while ($j < $n) {
                    if ($sql[$j] === '\\' && $ch !== '`') { $j += 2; continue; }
                    if ($sql[$j] === $ch) {
                        if ($j + 1 < $n && $sql[$j + 1] === $ch) { $j += 2; continue; }
                        break;
                    }
                    $j++;
                }
                for ($k = $i + 1; $k < min($j, $n); $k++) $out[$k] = 'x';
                $i = $j + 1;
                continue;
            }
            $i++;
        }
        return $out;
    }

    /** Además oculta lo que está entre paréntesis (subconsultas, funciones). */
    private static function nivelCero($mask)
    {
        $out = $mask; $depth = 0;
        for ($i = 0, $n = strlen($mask); $i < $n; $i++) {
            $c = $mask[$i];
            if ($c === '(') { $depth++; continue; }
            if ($c === ')') { $depth = max(0, $depth - 1); continue; }
            if ($depth > 0) $out[$i] = ' ';
        }
        return $out;
    }

    private static function quitarComentarios($sql)
    {
        $sql = preg_replace('~/\*.*?\*/~s', ' ', $sql);
        return ltrim($sql);
    }

    private static function detectarTabla($verbo, $sql, $mask, &$simple)
    {
        $simple = false;
        $id = '`?([A-Za-z0-9_]+)`?(?:\s*\.\s*`?([A-Za-z0-9_]+)`?)?';
        $tablaDe = function ($m) { return !empty($m[2]) ? $m[2] : $m[1]; };
        if ($verbo === 'INSERT' || $verbo === 'REPLACE') {
            if (preg_match('/^\s*(?:INSERT|REPLACE)\s+(?:LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+)*(?:INTO\s+)?' . $id . '/i', $sql, $m)) {
                $simple = true;
                return $tablaDe($m);
            }
            return null;
        }
        $cero = self::nivelCero($mask);
        if ($verbo === 'UPDATE') {
            if (!preg_match('/^\s*UPDATE\s+(?:LOW_PRIORITY\s+|IGNORE\s+)*' . $id . '/i', $sql, $m)) return null;
            if (preg_match('/^\s*UPDATE\s+(.*?)\bSET\b/is', $cero, $mm)) {
                $simple = !preg_match('/\bJOIN\b|,/i', $mm[1]);
            }
            return $tablaDe($m);
        }
        if ($verbo === 'DELETE') {
            if (preg_match('/^\s*DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*FROM\s+' . $id . '/i', $sql, $m)) {
                $simple = !preg_match('/\bJOIN\b|\bUSING\b/i', $cero) && !preg_match('/^\s*DELETE\s+(?:LOW_PRIORITY\s+|QUICK\s+|IGNORE\s+)*FROM\s+[^\s,]+\s*,/i', $cero);
                return $tablaDe($m);
            }
            if (preg_match('/^\s*DELETE\s+' . $id . '/i', $sql, $m)) return $tablaDe($m); // DELETE t FROM ...
            return null;
        }
        if (preg_match('/^\s*(?:TRUNCATE(?:\s+TABLE)?|DROP\s+TABLE(?:\s+IF\s+EXISTS)?)\s+' . $id . '/i', $sql, $m)) return $tablaDe($m);
        return null;
    }

    /** Devuelve [condición WHERE (con ORDER BY / LIMIT), parámetros que le corresponden]. */
    private static function extraerWhere($sql, $mask, $params)
    {
        $cero = self::nivelCero($mask);
        if (!preg_match('/\bWHERE\b/i', $cero, $m, PREG_OFFSET_CAPTURE)) {
            return ['', []];
        }
        $pos = $m[0][1];
        $where = substr($sql, $pos + 5);
        $antesWhere = substr($mask, 0, $pos);
        $whereMask = substr($mask, $pos + 5);

        // Parámetros: posicionales (?) o con nombre (:x)
        $wp = [];
        $esLista = $params === array_values($params);
        if ($esLista) {
            $saltar = substr_count($antesWhere, '?');
            $cuantos = substr_count($whereMask, '?');
            $wp = array_slice($params, $saltar, $cuantos);
        } else {
            preg_match_all('/:([A-Za-z0-9_]+)/', $whereMask, $nm);
            foreach (array_unique($nm[1]) as $n) {
                if (array_key_exists(':' . $n, $params)) $wp[':' . $n] = $params[':' . $n];
                elseif (array_key_exists($n, $params)) $wp[$n] = $params[$n];
            }
        }
        return [trim($where), $wp];
    }

    /** Para INSERT sin id autoincremental: arma la fila con las columnas y los valores enviados. */
    private static function valoresInsert($sql, $params)
    {
        if (!preg_match('/\(\s*([^()]+?)\s*\)\s*VALUES\s*\((.*)\)/is', $sql, $m)) return $params ?: null;
        $cols = array_map(fn($c) => trim($c, " `\t\n\r"), explode(',', $m[1]));
        $vals = self::partirValores($m[2]);
        if (count($cols) !== count($vals)) return $params ?: null;
        $fila = []; $i = 0; $esLista = $params === array_values($params);
        foreach ($cols as $k => $c) {
            $v = trim($vals[$k]);
            if ($v === '?') { $fila[$c] = $params[$i++] ?? null; }
            elseif ($v !== '' && $v[0] === ':' && !$esLista) { $fila[$c] = $params[$v] ?? ($params[substr($v, 1)] ?? null); }
            else { $fila[$c] = trim($v, "'\""); }
        }
        return $fila;
    }

    private static function partirValores($s)
    {
        $res = []; $act = ''; $depth = 0; $q = null;
        for ($i = 0, $n = strlen($s); $i < $n; $i++) {
            $c = $s[$i];
            if ($q) { $act .= $c; if ($c === $q) $q = null; continue; }
            if ($c === "'" || $c === '"') { $q = $c; $act .= $c; continue; }
            if ($c === '(') $depth++;
            if ($c === ')') { if ($depth === 0) break; $depth--; }
            if ($c === ',' && $depth === 0) { $res[] = $act; $act = ''; continue; }
            $act .= $c;
        }
        $res[] = $act;
        return $res;
    }
}

class AuditStmt extends PDOStatement
{
    private $pdo;
    private $enlazados = [];

    protected function __construct($pdo)
    {
        $this->pdo = $pdo;
    }

    #[\ReturnTypeWillChange]
    public function bindValue($param, $value, $type = PDO::PARAM_STR)
    {
        $this->enlazados[$param] = $value;
        return parent::bindValue($param, $value, $type);
    }

    #[\ReturnTypeWillChange]
    public function bindParam($param, &$var, $type = PDO::PARAM_STR, $maxLength = 0, $driverOptions = null)
    {
        $this->enlazados[$param] = &$var;
        return func_num_args() >= 4
            ? parent::bindParam($param, $var, $type, $maxLength, $driverOptions)
            : parent::bindParam($param, $var, $type);
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $p = $params;
        if ($p === null && $this->enlazados) {
            $p = [];
            foreach ($this->enlazados as $k => $v) $p[$k] = $v;
            // Los enlazados por posición empiezan en 1
            if (array_keys($p) === range(1, count($p))) $p = array_values($p);
        }
        $info = $this->pdo->auditAntes($this->queryString, $p ?? []);
        $ok = $params === null ? parent::execute() : parent::execute($params);
        if ($ok && $info) $this->pdo->auditDespues($info, $this->rowCount());
        return $ok;
    }
}

class Auditoria
{
    /** Nombres amigables de las tablas. */
    public static $tablas = [
        'pedidos' => 'Pedido', 'detalle_pedidos' => 'Detalle de pedido', 'ventas' => 'Venta',
        'detalle_ventas' => 'Detalle de venta', 'formas_pago' => 'Pago de cliente', 'recibos' => 'Recibo',
        'compras' => 'Compra', 'abonos_compras' => 'Abono a compra', 'devoluciones_compras' => 'Devolución de compra',
        'inventario' => 'Inventario', 'medicamentos' => 'Medicamento', 'proveedores' => 'Proveedor',
        'clientes' => 'Cliente', 'usuarios' => 'Usuario', 'caja_chica' => 'Caja chica',
        'transferencias' => 'Transferencia', 'casas_farmaceuticas' => 'Casa farmacéutica',
        'contact_log' => 'Contacto con cliente', 'ordenes_cobro' => 'Orden de cobro', 'recetas' => 'Receta',
        'sucursales' => 'Sucursal', 'pedidos_web' => 'Pedido en línea', 'detalle_pedidos_web' => 'Detalle de pedido en línea',
        'tienda_productos' => 'Producto de tienda', 'tienda_presentaciones' => 'Presentación de tienda',
        'tienda_cupones' => 'Cupón', 'tienda_promociones' => 'Promoción', 'tienda_categorias' => 'Categoría de tienda',
        'tienda_ajustes' => 'Ajuste de tienda', 'citas' => 'Cita',
    ];

    /** Módulo al que pertenece cada tabla (para filtrar). */
    public static $modulos = [
        'Pedidos y ventas' => ['pedidos', 'detalle_pedidos', 'formas_pago', 'recibos', 'contact_log', 'ordenes_cobro', 'ventas', 'detalle_ventas'],
        'Compras' => ['compras', 'abonos_compras', 'devoluciones_compras', 'proveedores'],
        'Inventario' => ['inventario', 'medicamentos', 'transferencias', 'casas_farmaceuticas'],
        'Caja chica' => ['caja_chica'],
        'Clientes' => ['clientes', 'recetas'],
        'Tienda en línea' => ['pedidos_web', 'detalle_pedidos_web', 'tienda_productos', 'tienda_presentaciones', 'tienda_cupones', 'tienda_promociones', 'tienda_categorias', 'tienda_ajustes'],
        'Usuarios' => ['usuarios', 'sucursales'],
    ];

    public static function nombreTabla($t)
    {
        if ($t === null || $t === '') return 'registro';
        return self::$tablas[strtolower($t)] ?? $t;
    }

    public static function corto($v, $max = 40)
    {
        if ($v === null) return 'vacío';
        $v = (string) $v;
        return mb_strlen($v) > $max ? mb_substr($v, 0, $max) . '…' : $v;
    }

    /** Descripción corta de una fila para el resumen. */
    public static function describirFila($tabla, array $f)
    {
        $t = strtolower((string) $tabla);
        $q = function ($k) use ($f) { return isset($f[$k]) && $f[$k] !== '' ? $f[$k] : null; };
        $money = function ($v) { return $v === null ? null : 'Q' . number_format((float) $v, 2); };
        $p = [];
        switch ($t) {
            case 'pedidos':
                $p[] = $q('cliente_nombre');
                $p[] = $money($q('total'));
                if ($q('estado_pedido')) $p[] = $q('estado_pedido');
                if ($q('es_cotizacion')) $p[] = 'cotización';
                break;
            case 'detalle_pedidos':
            case 'detalle_ventas':
                $p[] = ($q('cantidad') !== null ? $q('cantidad') . ' × ' : '') . ($q('descripcion') ?? $q('nombre_medicamento') ?? ($q('id_inventario') ? 'inventario #' . $q('id_inventario') : ''));
                if ($q('id_pedido')) $p[] = 'pedido #' . $q('id_pedido');
                if ($q('id_venta')) $p[] = 'venta #' . $q('id_venta');
                break;
            case 'ventas':
                $p[] = $q('numero_venta');
                $p[] = $q('cliente_nombre');
                $p[] = $money($q('total_final') ?? $q('total'));
                if ($q('id_pedido')) $p[] = 'pedido #' . $q('id_pedido');
                break;
            case 'compras':
                $p[] = ($q('cantidad') !== null ? $q('cantidad') . ' × ' : '') . ($q('nombre_medicamento') ?? '');
                $p[] = $q('proveedor');
                $p[] = $money($q('total'));
                break;
            case 'inventario':
                $p[] = $q('nom_medicamento') ?? $q('nombre_medicamento') ?? $q('codigo');
                if ($q('cantidad_med') !== null) $p[] = 'existencia ' . $q('cantidad_med');
                elseif ($q('cantidad') !== null) $p[] = 'existencia ' . $q('cantidad');
                break;
            case 'formas_pago':
            case 'recibos':
            case 'abonos_compras':
            case 'caja_chica':
                $p[] = $q('numero_recibo') ?? $q('concepto') ?? $q('persona');
                $p[] = $money($q('monto'));
                break;
            case 'clientes':
            case 'proveedores':
            case 'usuarios':
                $p[] = $q('nombre') ?? $q('nombre_cliente') ?? $q('usuario');
                break;
            default:
                foreach (['nombre', 'descripcion', 'concepto', 'numero', 'codigo'] as $k) {
                    if ($q($k)) { $p[] = $q($k); break; }
                }
        }
        $p = array_filter($p, fn($x) => $x !== null && $x !== '');
        return self::corto(implode(' · ', $p), 160);
    }

    /** Registra un evento (login, logout, etc.) con la conexión que se tenga. */
    public static function evento($conn, $accion, $resumen, $datos = null, $usuario = null)
    {
        try {
            if ($conn instanceof AuditPDO) $conn->registrarEvento($accion, $resumen, $datos, $usuario);
        } catch (Throwable $e) {
            error_log('Auditoría (evento): ' . $e->getMessage());
        }
    }
}

} // class_exists
