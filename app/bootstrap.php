<?php
/**
 * Bezares Analytics: arranque común (configuración, base de datos, utilidades de seguridad).
 * Sin dependencias: PHP 7.4+ con pdo_mysql (o pdo_sqlite para probar en local).
 */
define('BZA_ROOT', dirname(__DIR__));
define('BZA_VERSION', trim((string) @file_get_contents(__DIR__ . '/VERSION')) ?: '1.0.0');

$cfgFile = BZA_ROOT . '/config.php';
$GLOBALS['BZA_CFG'] = is_file($cfgFile) ? (array) require $cfgFile : array();
date_default_timezone_set((string) cfg('timezone', 'Europe/Madrid'));

function cfg($key, $default = null)
{
    return array_key_exists($key, $GLOBALS['BZA_CFG']) ? $GLOBALS['BZA_CFG'][$key] : $default;
}

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Texto con {variables}. Las variables van tal cual: escápalas antes si vienen de fuera. */
function t($s, array $vars = array())
{
    foreach ($vars as $k => $v) {
        $s = str_replace('{' . $k . '}', (string) $v, $s);
    }
    return $s;
}

function get($k, $default = '')
{
    return isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : $default;
}

function post($k, $default = '')
{
    return isset($_POST[$k]) && is_string($_POST[$k]) ? trim($_POST[$k]) : $default;
}

function redirect($to)
{
    header('Location: ' . $to);
    exit;
}

function json_out($data)
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function random_token($bytes = 32)
{
    return bin2hex(random_bytes($bytes));
}

function log_error($msg)
{
    $dir = BZA_ROOT . '/storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    @file_put_contents($dir . '/error.log', date('c') . ' ' . str_replace(array("\r", "\n"), ' ', $msg) . "\n", FILE_APPEND);
}

/* ------------------------------------------------------------ IP, proxies y HTTPS */

function ip_in_ranges($ip, array $ranges)
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    foreach ($ranges as $r) {
        $r = trim((string) $r);
        if ($r === '') {
            continue;
        }
        list($net, $bits) = strpos($r, '/') !== false ? explode('/', $r, 2) : array($r, null);
        $nb = @inet_pton($net);
        if ($nb === false || strlen($nb) !== strlen($bin)) {
            continue;
        }
        $bits = $bits === null ? strlen($nb) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) {
            continue;
        }
        if ($rest && ((ord($bin[$bytes]) ^ ord($nb[$bytes])) & (0xFF << (8 - $rest)) & 0xFF)) {
            continue;
        }
        return true;
    }
    return false;
}

/** La conexión llega de uno de los proxies de confianza (config trusted_proxies). */
function from_trusted_proxy()
{
    $p = (array) cfg('trusted_proxies', array());
    return $p && ip_in_ranges((string) ($_SERVER['REMOTE_ADDR'] ?? ''), $p);
}

function client_ip()
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $hdr = (string) cfg('client_ip_header', '');
    if ($hdr !== '' && !empty($_SERVER[$hdr]) && from_trusted_proxy()) {
        $first = trim(explode(',', (string) $_SERVER[$hdr])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            $ip = $first;
        }
    }
    return $ip;
}

function is_https()
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return from_trusted_proxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function enforce_https()
{
    if (cfg('force_https', true) && !is_https() && PHP_SAPI !== 'cli') {
        $host = preg_replace('/[^a-z0-9.\-:]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
}

/** Webs que pueden mostrar el panel dentro de un iframe (Configuración → «Mostrar el panel en otras webs»). */
function frame_origins()
{
    static $v = null;
    if ($v === null) {
        try {
            $v = parse_origins((string) Settings::get('frame_origins', ''));
        } catch (Throwable $e) {
            $v = array(); // sin base de datos (antes de instalar): ninguna
        }
    }
    return $v;
}

/** El dominio registrable (bezares.com de analytics.bezares.com), para saber si una web es «del mismo sitio». */
function site_of_host($host)
{
    $p = explode('.', strtolower((string) $host));
    $n = count($p);
    // dominios de segundo nivel por países (co.uk, com.es, com.mx…): una etiqueta más
    $keep = $n >= 3 && strlen($p[$n - 1]) === 2 && in_array($p[$n - 2], array('co', 'com', 'org', 'net', 'gob', 'gov', 'edu', 'ac'), true) ? 3 : 2;
    return implode('.', array_slice($p, -$keep));
}

/**
 * Si alguna web autorizada para el iframe es de otro sitio (otro dominio): entonces las cookies de la sesión han de ir con
 * SameSite=None; Secure; Partitioned para que el navegador las mande dentro del marco. Las de *.bezares.com no lo necesitan.
 */
function embed_cross_site()
{
    if (!is_https()) {
        return false; // SameSite=None exige https
    }
    $me = site_of_host((string) parse_url(base_url(), PHP_URL_HOST));
    foreach (frame_origins() as $o) {
        if (site_of_host((string) parse_url($o, PHP_URL_HOST)) !== $me) {
            return true;
        }
    }
    return false;
}

/** Cabeceras del panel: solo scripts y estilos propios, sin enviar la dirección a otras webs; en marcos, solo las webs autorizadas. */
function security_headers()
{
    $frames = frame_origins();
    // frame-ancestors admite una lista; X-Frame-Options no (solo DENY o SAMEORIGIN), así que solo se manda sin webs autorizadas
    $fa = $frames ? "'self' " . implode(' ', $frames) : "'none'";
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; frame-ancestors $fa; base-uri 'none'; form-action 'self'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    if (!$frames) {
        header('X-Frame-Options: DENY');
    }
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    if (embed_cross_site()) {
        // PHP aún no sabe poner «Partitioned» (cookies con partición, CHIPS): se añade a las cookies del panel antes de enviar
        header_register_callback(function () {
            $cookies = array();
            foreach (headers_list() as $hd) {
                if (stripos($hd, 'Set-Cookie:') === 0) {
                    $cookies[] = trim(substr($hd, 11));
                }
            }
            if (!$cookies) {
                return;
            }
            header_remove('Set-Cookie');
            foreach ($cookies as $c) {
                header('Set-Cookie: ' . $c . (preg_match('/^bza(_remember)?=/', $c) && stripos($c, 'partitioned') === false ? '; Partitioned' : ''), false);
            }
        });
    }
}

/* ------------------------------------------------------------ claves */

/** Clave del servidor (config secret o, si no hay, una aleatoria guardada en la base de datos la primera vez). */
function server_secret()
{
    static $s = null;
    if ($s !== null) {
        return $s;
    }
    $s = (string) cfg('secret', '');
    if (strlen($s) < 32 || $s === 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA') {
        $s = (string) Settings::get('secret', '');
        if ($s === '') {
            $s = random_token(32);
            Settings::set('secret', $s);
        }
    }
    return $s;
}

function sign($data)
{
    return hash_hmac('sha256', (string) $data, server_secret());
}

/* ------------------------------------------------------------ base de datos */

class DB
{
    private static $pdo = null;

    public static function sqlite()
    {
        return cfg('db_driver', 'mysql') === 'sqlite';
    }

    public static function pdo()
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $opt = array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false);
        if (self::sqlite()) {
            $file = (string) cfg('db_file', BZA_ROOT . '/storage/analytics.sqlite');
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0770, true);
            }
            self::$pdo = new PDO('sqlite:' . $file, null, null, $opt);
            self::$pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000; PRAGMA synchronous = NORMAL');
            // Las funciones de MySQL que usan las consultas
            self::$pdo->sqliteCreateFunction('GREATEST', function () { return max(func_get_args()); });
            self::$pdo->sqliteCreateFunction('WEEKDAY', function ($d) { return (int) date('N', strtotime((string) $d)) - 1; }, 1);
            self::$pdo->sqliteCreateFunction('HOUR', function ($d) { return (int) date('G', strtotime((string) $d)); }, 1);
        } else {
            self::$pdo = new PDO('mysql:host=' . cfg('db_host', 'localhost') . ';dbname=' . cfg('db_name') . ';charset=utf8mb4', (string) cfg('db_user'), (string) cfg('db_pass'), $opt);
            self::$pdo->exec("SET time_zone = '" . date('P') . "'");
        }
        return self::$pdo;
    }

    public static function exec($sql, array $params = array())
    {
        $st = self::pdo()->prepare($sql);
        $st->execute(array_values($params));
        return $st;
    }

    public static function row($sql, array $params = array())
    {
        $r = self::exec($sql, $params)->fetch();
        return $r ?: null;
    }

    public static function rows($sql, array $params = array())
    {
        return self::exec($sql, $params)->fetchAll();
    }

    public static function val($sql, array $params = array())
    {
        $v = self::exec($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function col($sql, array $params = array())
    {
        return self::exec($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function insert($table, array $data)
    {
        self::exec('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($data)) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')', $data);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Inserta o, si la clave ya existe, suma $add a las columnas y pone $set. $keys: columnas de la clave única => valor.
     */
    public static function upsert($table, array $keys, array $add, array $set = array())
    {
        $data = $keys + $add + $set;
        $cols = implode(', ', array_keys($data));
        $ph = implode(', ', array_fill(0, count($data), '?'));
        $new = self::sqlite() ? function ($c) { return "excluded.$c"; } : function ($c) { return "VALUES($c)"; };
        $upd = array();
        foreach (array_keys($add) as $c) {
            $upd[] = "$c = $c + " . $new($c);
        }
        foreach (array_keys($set) as $c) {
            $upd[] = "$c = " . $new($c);
        }
        $sql = "INSERT INTO $table ($cols) VALUES ($ph) " . (self::sqlite() ? 'ON CONFLICT(' . implode(', ', array_keys($keys)) . ') DO UPDATE SET ' : 'ON DUPLICATE KEY UPDATE ') . implode(', ', $upd);
        self::exec($sql, $data);
    }

    /* ------------------------------------------------------------ tablas */

    const SCHEMA_VERSION = 1;

    /** Tablas: columnas, clave primaria compuesta (o null si la primera es id) e índices. */
    private static function tables()
    {
        $id = 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $sus = array();
        foreach (array('visits' => 'INT UNSIGNED', 'visitors' => 'INT UNSIGNED', 'views' => 'INT UNSIGNED', 'bounces' => 'INT', 'secs' => 'BIGINT UNSIGNED', 'conversions' => 'INT UNSIGNED') as $c => $type) {
            $sus[] = "$c $type NOT NULL DEFAULT 0";
            $sus[] = "sus_$c $type NOT NULL DEFAULT 0";
        }
        return array(
            'settings' => array(array('k VARCHAR(64) NOT NULL', 'v TEXT NOT NULL'), 'k', array()),
            'users' => array(array($id, 'username VARCHAR(80) NOT NULL', 'name VARCHAR(120) NOT NULL', 'pass_hash VARCHAR(255) NOT NULL', 'created_at DATETIME NOT NULL', 'last_login DATETIME NULL'),
                null, array('UNIQUE username (username)')),
            'tokens' => array(array($id, 'user_id INT UNSIGNED NOT NULL', 'token_hash CHAR(64) NOT NULL', 'expires_at INT NOT NULL'), null, array('UNIQUE token_hash (token_hash)', 'user_id (user_id)')),
            'rate_limits' => array(array('k VARCHAR(100) NOT NULL', 'n INT UNSIGNED NOT NULL DEFAULT 0', 'window_end INT NOT NULL'), 'k', array()),
            // Visitas (25 meses por defecto, en Configuración; vid = resumen diario que se vacía a los 2 días; bot = por qué es sospechosa, 0 si es de una persona)
            'web_visits' => array(array($id, 'site VARCHAR(120) NOT NULL', "vid CHAR(32) NOT NULL DEFAULT ''", 'day DATE NOT NULL', 'started_at DATETIME NOT NULL', 'last_at DATETIME NOT NULL',
                'pages SMALLINT UNSIGNED NOT NULL DEFAULT 0', 'secs INT UNSIGNED NOT NULL DEFAULT 0', "entry VARCHAR(255) NOT NULL DEFAULT ''", "exit_path VARCHAR(255) NOT NULL DEFAULT ''",
                "source VARCHAR(120) NOT NULL DEFAULT ''", "ref VARCHAR(120) NOT NULL DEFAULT ''", "utm_source VARCHAR(80) NOT NULL DEFAULT ''", "utm_medium VARCHAR(80) NOT NULL DEFAULT ''",
                "utm_campaign VARCHAR(80) NOT NULL DEFAULT ''", "device CHAR(1) NOT NULL DEFAULT 'd'", "browser VARCHAR(20) NOT NULL DEFAULT ''", "os VARCHAR(20) NOT NULL DEFAULT ''",
                "country CHAR(2) NOT NULL DEFAULT ''", "lang CHAR(2) NOT NULL DEFAULT ''", 'screen SMALLINT UNSIGNED NOT NULL DEFAULT 0', 'conv TINYINT UNSIGNED NOT NULL DEFAULT 0',
                'bot TINYINT UNSIGNED NOT NULL DEFAULT 0'), null, array('vid (vid, site, last_at)', 'day (day, site)', 'last_at (last_at)')),
            'web_hits' => array(array($id, 'visit_id INT UNSIGNED NOT NULL', 'ts DATETIME NOT NULL', 'path VARCHAR(255) NOT NULL', 'secs SMALLINT UNSIGNED NOT NULL DEFAULT 0'), null, array('visit_id (visit_id, path)')),
            'web_events' => array(array($id, 'visit_id INT UNSIGNED NOT NULL', 'ts DATETIME NOT NULL', 'kind VARCHAR(10) NOT NULL', "label VARCHAR(80) NOT NULL DEFAULT ''", "path VARCHAR(255) NOT NULL DEFAULT ''"),
                null, array('visit_id (visit_id)', 'ts (ts)')),
            // Totales de cada día (siempre): los de personas y, aparte (sus_*), los de las visitas sospechosas
            'web_days' => array(array_merge(array('day DATE NOT NULL', 'site VARCHAR(120) NOT NULL'), $sus), 'day, site', array()),
            // Robots que se presentan como tales: solo su nombre y cuántas páginas piden cada día
            'web_bots' => array(array('day DATE NOT NULL', 'site VARCHAR(120) NOT NULL', 'name VARCHAR(40) NOT NULL', 'kind VARCHAR(10) NOT NULL', 'hits INT UNSIGNED NOT NULL DEFAULT 0', 'last_at DATETIME NULL'),
                'day, site, name', array()),
        );
    }

    /** Crea las tablas que falten (una vez por versión del esquema). */
    public static function ensure_schema()
    {
        $flag = BZA_ROOT . '/storage/schema-' . self::SCHEMA_VERSION . '-' . md5((string) cfg('db_driver', 'mysql') . cfg('db_name') . cfg('db_file')) . '.ok';
        if (is_file($flag)) {
            return;
        }
        $sqlite = self::sqlite();
        foreach (self::tables() as $name => $t) {
            list($cols, $pk, $keys) = $t;
            if ($sqlite) {
                $cols = array_map(function ($c) {
                    $c = str_replace('INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $c);
                    return str_replace(' UNSIGNED', '', $c);
                }, $cols);
            }
            $def = $cols;
            if ($pk !== null) {
                $def[] = "PRIMARY KEY ($pk)";
            }
            if (!$sqlite) {
                foreach ($keys as $k) {
                    $def[] = strpos($k, 'UNIQUE ') === 0 ? 'UNIQUE KEY ' . substr($k, 7) : 'KEY ' . $k;
                }
            }
            self::pdo()->exec("CREATE TABLE IF NOT EXISTS $name (" . implode(', ', $def) . ')' . ($sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));
            if ($sqlite) {
                foreach ($keys as $k) {
                    $u = strpos($k, 'UNIQUE ') === 0;
                    $k = $u ? substr($k, 7) : $k;
                    $iname = strtok($k, ' ');
                    self::pdo()->exec('CREATE ' . ($u ? 'UNIQUE ' : '') . "INDEX IF NOT EXISTS {$name}_$iname ON $name " . substr($k, strlen($iname) + 1));
                }
            }
        }
        if (!is_dir(dirname($flag))) {
            @mkdir(dirname($flag), 0770, true);
        }
        @file_put_contents($flag, date('c'));
    }
}

/* ------------------------------------------------------------ ajustes guardados */

class Settings
{
    private static $cache = array();

    public static function get($k, $default = null)
    {
        if (!array_key_exists($k, self::$cache)) {
            $v = DB::val('SELECT v FROM settings WHERE k = ?', array($k));
            self::$cache[$k] = $v === null ? null : json_decode((string) $v, true);
        }
        return self::$cache[$k] === null ? $default : self::$cache[$k];
    }

    public static function set($k, $v)
    {
        self::$cache[$k] = $v;
        DB::exec('REPLACE INTO settings (k, v) VALUES (?, ?)', array($k, json_encode($v, JSON_UNESCAPED_UNICODE)));
    }
}

/* ------------------------------------------------------------ límites de peticiones */

/** true si aún se puede (y lo apunta): como mucho $max veces cada $seconds para $key (por IP). */
function rate_limit($key, $max, $seconds, $perIp = true)
{
    $k = substr($key . ($perIp ? '|' . hash('sha256', client_ip() . '|' . server_secret()) : ''), 0, 100);
    $now = time();
    $r = DB::row('SELECT n, window_end FROM rate_limits WHERE k = ?', array($k));
    if (!$r || (int) $r['window_end'] < $now) {
        DB::exec('REPLACE INTO rate_limits (k, n, window_end) VALUES (?, 1, ?)', array($k, $now + $seconds));
        return true;
    }
    if ((int) $r['n'] >= $max) {
        return false;
    }
    DB::exec('UPDATE rate_limits SET n = n + 1 WHERE k = ?', array($k));
    return true;
}

/** Cuántas veces queda (sin apuntar nada). */
function rate_exceeded($key, $max, $perIp = true)
{
    $k = substr($key . ($perIp ? '|' . hash('sha256', client_ip() . '|' . server_secret()) : ''), 0, 100);
    $r = DB::row('SELECT n, window_end FROM rate_limits WHERE k = ?', array($k));
    return $r && (int) $r['window_end'] >= time() && (int) $r['n'] >= $max;
}

/* ------------------------------------------------------------ webs autorizadas */

/** Normaliza una lista de webs (una por línea o separadas por comas) a https://dominio[:puerto], sin repetir. */
function parse_origins($text)
{
    $out = array();
    foreach (preg_split('/[\s,]+/', (string) $text) as $u) {
        $u = trim($u);
        if ($u === '') {
            continue;
        }
        if (!preg_match('#^https?://#i', $u)) {
            $u = 'https://' . $u;
        }
        $p = parse_url($u);
        if (!$p || empty($p['host']) || !preg_match('/^[a-z0-9.\-]{1,120}$/i', $p['host'])) {
            continue;
        }
        $o = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '');
        $out[$o] = $o;
    }
    return array_values($out);
}

function trusted_origins()
{
    return array_values(array_unique(array_merge(parse_origins((string) Settings::get('origins', '')), parse_origins(implode("\n", (array) cfg('allowed_origins', array()))))));
}

function base_url()
{
    $u = rtrim((string) cfg('base_url', ''), '/');
    if ($u !== '') {
        return $u;
    }
    $host = preg_replace('/[^a-z0-9.\-:]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return (is_https() ? 'https://' : 'http://') . $host;
}
