<?php
/** Panel: analytics.bezares.com (con usuario y contraseña). Mismo aspecto que el panel de Bezares Chat. */
class Admin
{
    const REMEMBER_COOKIE = 'bza_remember';
    const REMEMBER_DAYS = 30;
    const MIN_PASS = 10;

    private static $me = null;

    /* ================================================================ utilidades */

    public static function csrf()
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = random_token(16);
        }
        return $_SESSION['csrf'];
    }

    public static function csrf_field()
    {
        return '<input type="hidden" name="csrf" value="' . self::csrf() . '">';
    }

    private static function check_csrf()
    {
        if (!isset($_POST['csrf']) || !hash_equals(self::csrf(), (string) $_POST['csrf'])) {
            http_response_code(400);
            exit('Formulario caducado: vuelve atrás y recarga la página.');
        }
    }

    public static function flash($msg = null, $bad = false)
    {
        if ($msg !== null) {
            $_SESSION['flash'] = array($msg, $bad);
            return '';
        }
        if (empty($_SESSION['flash'])) {
            return '';
        }
        list($m, $b) = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return self::alert($m, $b);
    }

    private static function alert($msg, $bad = false)
    {
        return '<div class="alert ' . ($bad ? 'alert-bad' : 'alert-ok') . '" role="' . ($bad ? 'alert' : 'status') . '">' . ($bad ? '⚠️ ' : '✓ ') . h($msg) . '</div>';
    }

    private static function password_input($name, $attrs = '', $id = '')
    {
        $id = $id !== '' ? $id : 'pw_' . preg_replace('/\W/', '', $name);
        return '<div class="pw"><input type="password" id="' . $id . '" name="' . h($name) . '" ' . $attrs . '>'
            . '<button type="button" class="pw-toggle" data-target="' . $id . '" aria-label="Mostrar contraseña" aria-pressed="false">Mostrar</button></div>';
    }

    private static function asset($file)
    {
        return '/' . $file . '?v=' . (int) @filemtime(BZA_ROOT . '/public/' . $file);
    }

    /* ================================================================ sesión */

    private static function set_remember_cookie($value, $expires)
    {
        setcookie(self::REMEMBER_COOKIE, $value, array('expires' => $expires, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => embed_cross_site() ? 'None' : 'Strict'));
    }

    /** Huella de la contraseña: si cambia, las sesiones abiertas con la anterior dejan de valer. */
    private static function pass_mark(array $u)
    {
        return hash('sha256', 'bza-session|' . $u['pass_hash']);
    }

    private static function start_session(array $u)
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        $_SESSION['pw'] = self::pass_mark($u);
        DB::exec('UPDATE users SET last_login = ? WHERE id = ?', array(date('Y-m-d H:i:s'), (int) $u['id']));
    }

    private static function user($id)
    {
        return DB::row('SELECT * FROM users WHERE id = ?', array((int) $id));
    }

    public static function me()
    {
        if (self::$me !== null) {
            return self::$me ?: null;
        }
        $u = !empty($_SESSION['uid']) ? self::user($_SESSION['uid']) : null;
        if ($u && !hash_equals(self::pass_mark($u), (string) ($_SESSION['pw'] ?? ''))) {
            $_SESSION = array();
            session_regenerate_id(true);
            $u = null;
        }
        if (!$u && !empty($_COOKIE[self::REMEMBER_COOKIE]) && is_string($_COOKIE[self::REMEMBER_COOKIE])) {
            $t = DB::row('SELECT user_id FROM tokens WHERE token_hash = ? AND expires_at > ?', array(hash('sha256', $_COOKIE[self::REMEMBER_COOKIE]), time()));
            $u = $t ? self::user($t['user_id']) : null;
            if ($u) {
                self::start_session($u);
            } else {
                self::set_remember_cookie('', time() - 3600);
            }
        }
        self::$me = $u ?: false;
        return $u ?: null;
    }

    private static function hash_password($p)
    {
        return password_hash($p, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    }

    private static function check_password_rules($p)
    {
        if (mb_strlen($p) < self::MIN_PASS || !preg_match('/\pL/u', $p) || !preg_match('/\d/', $p)) {
            return 'La contraseña ha de tener al menos ' . self::MIN_PASS . ' caracteres, con letras y números.';
        }
        return '';
    }

    /* ================================================================ enrutado */

    public static function handle($method, $path)
    {
        session_name('bza');
        security_headers(); // antes de la sesión: decide si las cookies han de valer dentro de un iframe de otra web
        // Dentro de un iframe de otra web, el navegador solo manda la cookie con SameSite=None (y Secure); el formulario
        // sigue protegido por su clave (csrf) y frame-ancestors solo deja enmarcar el panel a las webs autorizadas.
        session_set_cookie_params(array('lifetime' => 0, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => embed_cross_site() ? 'None' : 'Lax'));
        session_start();
        header('Cache-Control: no-store');

        if (!is_file(BZA_ROOT . '/config.php')) {
            self::auth_page('Falta la configuración', '<p>Copia <code>config.sample.php</code> como <code>config.php</code> y rellena la base de datos y la clave de instalación.</p>');
        }
        try {
            DB::ensure_schema();
            $users = (int) DB::val('SELECT COUNT(*) FROM users');
        } catch (PDOException $e) {
            log_error('BD: ' . $e->getMessage());
            self::auth_page('Sin conexión', self::alert('No se puede conectar con la base de datos. Revisa config.php.', true));
        }
        if ($users === 0) {
            self::setup($method);
        }
        if ($path === '/login') {
            self::login($method);
        }
        $me = self::me();
        if (!$me) {
            if (get('ahora') !== '') { // la actualización de «Ahora en la web» con la sesión caducada
                http_response_code(401);
                json_out(array('error' => 'login'));
            }
            redirect('/login');
        }
        if ($method === 'POST') {
            self::check_csrf();
        }
        switch ($path) {
            case '/':
                if ($method === 'POST') {
                    Web::post();
                }
                list($o, $actions) = Web::screen();
                self::layout('Visitas', 'De dónde llegan, qué miran y cuántas acaban en contacto. Sin cookies.', $o, $me, $actions);
                break;
            case '/install':
                self::install($method, $me);
                break;
            case '/settings':
                self::settings($method, $me);
                break;
            case '/users':
                self::users($method, $me);
                break;
            case '/logout':
                if ($method === 'POST') {
                    if (!empty($_COOKIE[self::REMEMBER_COOKIE]) && is_string($_COOKIE[self::REMEMBER_COOKIE])) {
                        DB::exec('DELETE FROM tokens WHERE token_hash = ?', array(hash('sha256', $_COOKIE[self::REMEMBER_COOKIE])));
                    }
                    self::set_remember_cookie('', time() - 3600);
                    $_SESSION = array();
                    session_destroy();
                }
                redirect('/login');
        }
        http_response_code(404);
        self::layout('No encontrado', '', '<div class="card"><p>Esta página no existe.</p><a class="btn btn-primary" href="/">Ir a las visitas</a></div>', $me);
    }

    /* ================================================================ páginas */

    private static function head($title)
    {
        return '<!doctype html><html lang="es" class="no-js"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="referrer" content="no-referrer"><meta name="robots" content="noindex,nofollow"><link rel="icon" href="/favicon.svg" type="image/svg+xml"><title>' . h($title) . ' · Bezares Analytics</title>'
            . '<link rel="stylesheet" href="' . self::asset('admin.css') . '">'
            . '<script src="' . self::asset('admin.js') . '" defer></script><script src="' . self::asset('charts.js') . '" defer></script></head>';
    }

    private static function layout($title, $subtitle, $body, array $me, $headActions = '')
    {
        $cur = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $items = array('/' => '📊  Visitas', '/install' => '🧩  Instalar', '/settings' => '⚙️  Configuración', '/users' => '👥  Usuarios');
        $nav = '';
        foreach ($items as $k => $l) {
            $nav .= '<a class="btn' . ($cur === $k ? ' on' : '') . '" href="' . $k . '"' . ($cur === $k ? ' aria-current="page"' : '') . '>' . $l . '</a>';
        }
        echo self::head($title) . '<body><div class="layout">'
            . '<aside class="side"><div class="brand"><img class="logo" src="/brand/bezares-analytics-icon-dark.svg" alt="" width="38" height="38">Bezares Analytics</div><nav class="nav" aria-label="Menú">' . $nav . '</nav>'
            . '<div class="side-foot"><div class="who">' . h($me['name']) . '</div><div class="role">' . h($me['username']) . '</div>'
            . '<form method="post" action="/logout" class="inline">' . self::csrf_field() . '<button class="btn btn-sm">Cerrar sesión</button></form></div></aside>'
            . '<main class="main"><div class="page-head"><div><h1>' . h($title) . '</h1>' . ($subtitle ? '<p>' . h($subtitle) . '</p>' : '') . '</div>' . $headActions . '</div>'
            . self::flash() . $body . '</main></div>'
            . '<div class="app-version" title="Versión del programa">v' . h(BZA_VERSION) . '</div></body></html>';
        exit;
    }

    private static function auth_page($title, $body, $sub = '')
    {
        echo self::head($title) . '<body><div class="auth"><div class="auth-card"><img class="logo" src="/brand/bezares-analytics-icon.svg" alt="Bezares Analytics" width="64" height="64"><h1>' . h($title) . '</h1>'
            . '<p class="sub">' . h($sub ?: 'Bezares Analytics') . '</p>' . self::flash() . $body . '</div></div></body></html>';
        exit;
    }

    /* ------------------------------------------------------------ instalación */

    private static function setup($method)
    {
        $err = '';
        $key = (string) cfg('setup_key', '');
        $bad = strlen($key) < 16 || $key === 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA';
        if ($method === 'POST') {
            self::check_csrf();
            if (!rate_limit('setup', 10, 900)) {
                $err = 'Demasiados intentos. Espera 15 minutos.';
            } elseif ($bad || !hash_equals($key, post('setup_key'))) {
                $err = 'Clave de instalación incorrecta (setup_key de config.php; no puede ser la de ejemplo).';
            } else {
                $err = self::save_user(post('name'), post('username'), (string) ($_POST['password'] ?? ''));
                if ($err === '') {
                    self::start_session(DB::row('SELECT * FROM users ORDER BY id LIMIT 1'));
                    self::flash('Instalación completada. Añade ahora la web que quieres medir.');
                    redirect('/settings');
                }
            }
        }
        self::auth_page('Instalación', ($err ? self::alert($err, true) : '') . ($bad ? self::alert('Pon una setup_key larga (16 caracteres o más) en config.php antes de seguir.', true) : '')
            . '<form method="post">' . self::csrf_field()
            . '<p class="muted">Base de datos lista. Crea el primer usuario.</p>'
            . '<div class="field"><label for="pw_setup_key">Clave de instalación (setup_key)</label>' . self::password_input('setup_key', 'required') . '</div>'
            . self::user_fields()
            . '<button class="btn btn-primary btn-block">Crear usuario</button></form>', 'Primera puesta en marcha');
    }

    private static function user_fields()
    {
        return '<div class="field"><label for="n">Nombre</label><input id="n" type="text" name="name" required maxlength="120" value="' . h(post('name')) . '"></div>'
            . '<div class="field"><label for="u">Usuario</label><input id="u" type="text" name="username" required maxlength="80" autocomplete="username" autocapitalize="none" spellcheck="false" value="' . h(post('username')) . '"><small>Para entrar. Puede ser tu correo.</small></div>'
            . '<div class="field"><label for="pw_password">Contraseña</label>' . self::password_input('password', 'required minlength="' . self::MIN_PASS . '" autocomplete="new-password"') . '<small>Mínimo ' . self::MIN_PASS . ' caracteres, con letras y números.</small></div>';
    }

    /** Crea un usuario; '' si va bien o el motivo si no. */
    private static function save_user($name, $username, $password)
    {
        $name = mb_substr(trim($name), 0, 120);
        $username = mb_strtolower(mb_substr(trim($username), 0, 80));
        if ($name === '' || $username === '') {
            return 'Escribe el nombre y el usuario.';
        }
        if (!preg_match('/^[\pL\d._@+\-]{3,80}$/u', $username)) {
            return 'El usuario solo puede llevar letras, números y . _ @ + - (de 3 a 80).';
        }
        if (($e = self::check_password_rules($password)) !== '') {
            return $e;
        }
        if (DB::val('SELECT 1 FROM users WHERE username = ?', array($username))) {
            return 'Ya hay un usuario ' . $username . '.';
        }
        DB::insert('users', array('username' => $username, 'name' => $name, 'pass_hash' => self::hash_password($password), 'created_at' => date('Y-m-d H:i:s')));
        return '';
    }

    /* ------------------------------------------------------------ acceso */

    private static function login($method)
    {
        if (self::me()) {
            redirect('/');
        }
        $err = '';
        $username = '';
        if ($method === 'POST') {
            self::check_csrf();
            $username = mb_strtolower(mb_substr(post('username'), 0, 80));
            $pass = (string) ($_POST['password'] ?? '');
            // límite por IP y por usuario (aunque cambie la IP): 10 y 20 intentos cada 15 minutos
            if (rate_exceeded('login', 10) || rate_exceeded('login-u|' . $username, 20, false)) {
                $err = 'Demasiados intentos. Espera 15 minutos y vuelve a probar.';
            } else {
                $u = DB::row('SELECT * FROM users WHERE username = ?', array($username));
                $ok = $u ? password_verify($pass, $u['pass_hash']) : (password_hash($pass, PASSWORD_DEFAULT) && false); // tarda lo mismo exista o no el usuario
                if ($u && $ok) {
                    if (password_needs_rehash($u['pass_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                        DB::exec('UPDATE users SET pass_hash = ? WHERE id = ?', array(self::hash_password($pass), (int) $u['id']));
                        $u = self::user($u['id']);
                    }
                    self::start_session($u);
                    if (!empty($_POST['remember'])) {
                        $token = random_token(32);
                        DB::insert('tokens', array('user_id' => (int) $u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => time() + self::REMEMBER_DAYS * 86400));
                        self::set_remember_cookie($token, time() + self::REMEMBER_DAYS * 86400);
                    }
                    redirect('/');
                }
                rate_limit('login', 10, 900);
                rate_limit('login-u|' . $username, 20, 900, false);
                $err = 'Usuario o contraseña incorrectos.';
            }
        }
        self::auth_page('Iniciar sesión', ($err ? self::alert($err, true) : '')
            . '<form method="post" action="/login" novalidate>' . self::csrf_field()
            . '<div class="field"><label for="username">Usuario</label><input id="username" type="text" name="username" required autofocus autocomplete="username" autocapitalize="none" spellcheck="false" value="' . h($username) . '"></div>'
            . '<div class="field"><label for="pw_password">Contraseña</label>' . self::password_input('password', 'required autocomplete="current-password"') . '</div>'
            . '<div class="auth-row"><label class="check"><input type="checkbox" name="remember" value="1"> Recordar sesión ' . self::REMEMBER_DAYS . ' días</label></div>'
            . '<button class="btn btn-primary btn-block">Entrar</button></form>'
            . '<p class="auth-alt muted">¿Has olvidado la contraseña? Pide a otro usuario que te ponga una nueva en «Usuarios».</p>');
    }

    /* ------------------------------------------------------------ instalar en la web */

    /** «Comprobar la instalación»: una web autorizada y, si se quiere, una página suya. */
    private static function check_card($result)
    {
        $origins = trusted_origins();
        if (!$origins) {
            return '';
        }
        $sel = '<select name="origin" id="ck-o" aria-label="Web">';
        foreach ($origins as $o) {
            $sel .= '<option value="' . h($o) . '"' . (post('origin') === $o ? ' selected' : '') . '>' . h(preg_replace('#^https?://#', '', $o)) . '</option>';
        }
        $sel .= '</select>';
        return '<form method="post" action="/install#resultado" class="card check-form" id="comprobar">' . self::csrf_field() . '<input type="hidden" name="accion" value="check">'
            . '<h2>Comprobar la instalación</h2><p class="muted">Abre la página como un visitante y mira si lleva el código de seguimiento (del plugin o puesto a mano), si manda las visitas a este servidor, qué versión del plugin tiene y cuándo llegó la última visita.</p>'
            . '<div class="check-row"><div class="field"><label for="ck-o">Web</label>' . (count($origins) > 1 ? $sel : '<input type="hidden" name="origin" value="' . h($origins[0]) . '"><input type="text" id="ck-o" value="' . h(preg_replace('#^https?://#', '', $origins[0])) . '" readonly>') . '</div>'
            . '<div class="field"><label for="ck-p">Página <span class="muted">(opcional)</span></label><input type="text" id="ck-p" name="path" placeholder="/" value="' . h(post('path')) . '"></div>'
            . '<button class="btn btn-primary">Comprobar</button></div></form>' . ($result ? Check::html($result) : '');
    }

    private static function install($method, array $me)
    {
        $result = null;
        if ($method === 'POST' && post('accion') === 'check') {
            if (!rate_limit('check', 20, 600)) {
                self::flash('Demasiadas comprobaciones seguidas. Espera unos minutos.', true);
            } else {
                $origin = in_array(post('origin'), trusted_origins(), true) ? post('origin') : '';
                $path = '/' . ltrim(preg_replace('#^https?://[^/]+#i', '', post('path')), '/');
                $result = $origin !== '' ? Check::run($origin . $path) : array('bad', post('origin'), array(array('bad', 'Esa web no está entre las autorizadas', '')));
            }
        }
        $code = Web::snippet();
        $box = function ($id, $t, $rows) { return '<textarea class="codebox" id="' . $id . '" rows="' . $rows . '" readonly>' . h($t) . '</textarea><button type="button" class="btn btn-primary btn-sm" data-copy="' . $id . '">Copiar código</button>'; };
        $got = Web::sites(false);
        $o = (trusted_origins() ? '' : '<div class="alert alert-bad" role="alert">⚠️ Todavía no hay ninguna web autorizada: hasta que añadas la tuya en <a href="/settings">Configuración</a>, no se cuenta ninguna visita.</div>')
            . ($got ? '<p><span class="pill ok">Recibiendo visitas de ' . h(implode(', ', array_slice($got, 0, 3))) . '</span></p>' : '')
            . self::check_card($result)
            . '<div class="two"><div>'
            . '<div class="card"><h2>WordPress (recomendado)</h2><p>El plugin <b>Bezares Chat Widget</b> (el mismo del chat, versión 1.2 o posterior) añade el código solo. En <b>Ajustes → Bezares Chat</b> deja marcada la casilla <b>«Contar las visitas en Bezares Analytics»</b>.</p>'
            . '<h3>Con Complianz</h3><p>El plugin lo detecta: por defecto el código <b>espera a que el visitante acepte las estadísticas</b> en el aviso de cookies de Complianz y deja de contar si las rechaza o retira el permiso. Si prefieres contar a todos (no usa cookies ni guarda nada en el navegador), elige «Contar siempre» en los ajustes del plugin.</p>'
            . '<p class="muted">En Complianz, añade en el asistente (paso «Servicios» / «Estadísticas») un servicio llamado «Bezares Analytics», de estadísticas, sin cookies, para que salga en la política de cookies.</p></div>'
            . '<div class="card"><h2>Cualquier otra web (HTML)</h2><p>Pega este código antes de <code>&lt;/head&gt;</code> o de <code>&lt;/body&gt;</code> en todas las páginas. Pesa unos 4 KB y no usa cookies.</p>' . $box('web-code', $code, 2)
            . '<details><summary><b>Google Tag Manager</b></summary><p>Crea una etiqueta <b>HTML personalizado</b> con el mismo código y el activador <b>Todas las páginas</b> (o el de consentimiento de estadísticas).</p></details>'
            . '<details><summary><b>Conversiones propias</b></summary><p>Los chats de Bezares Chat y los formularios de Contact Form 7, WPForms, Gravity Forms, Elementor y Ninja Forms se cuentan solos. Para contar otra cosa (una descarga, un clic en «Pedir presupuesto»), llama a:</p>' . $box('web-conv', "bzaConversion('Descarga del catálogo');", 1) . '</details>'
            . '<details><summary><b>Si tu web usa una política de seguridad (CSP)</b></summary><p>Permite <code>' . h(base_url()) . '</code> en <code>script-src</code> y <code>connect-src</code>.</p></details></div>'
            . '</div><div><div class="card"><h2>Qué se recoge</h2><ul class="muted">'
            . '<li>La página (sin parámetros, salvo los utm_*), el dominio desde el que llegan, el tipo de dispositivo, la familia del navegador y del sistema, el país, el idioma, el ancho de pantalla redondeado y el tiempo en cada página.</li>'
            . '<li>Sin cookies ni nada guardado en el navegador: cada visitante se reconoce con un resumen que cambia cada día y se borra a los 2 días. Nunca se guarda la IP.</li>'
            . '<li>Quien tiene activado «No rastrear» (Do Not Track) o Global Privacy Control no se cuenta.</li>'
            . '<li>' . (Web::keep_months() ? 'Las visitas se guardan ' . Web::keep_text() . '; los totales de cada día, siempre.' : 'Las visitas y los totales de cada día se guardan siempre.') . ' <a href="/settings#guardar">Cambiar</a></li>'
            . '<li>Los robots que se presentan como tales no cuentan; de ellos solo se guarda su nombre y cuántas páginas piden.</li>'
            . '</ul><p class="muted">Menciónalo en la política de privacidad de tu web.</p></div></div></div>';
        self::layout('Instalar', 'El código de seguimiento para tu web.', $o, $me);
    }

    /* ------------------------------------------------------------ configuración */

    private static function settings($method, array $me)
    {
        if ($method === 'POST') {
            if (post('accion') === 'keep') {
                $m = max(0, min(120, (int) post('keep_months')));
                Settings::set('keep_months', $m);
                self::flash($m ? 'Guardado: las visitas sueltas se guardan ' . $m . ' meses; las más antiguas se borran en la limpieza de cada día.' : 'Guardado: las visitas no se borran nunca.');
                redirect('/settings');
            }
            if (post('accion') === 'frames') {
                $list = parse_origins(post('frame_origins'));
                $bad = array_filter($list, function ($o) { return strpos($o, 'https://') !== 0 && !preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $o); });
                $list = array_values(array_diff($list, $bad));
                Settings::set('frame_origins', implode("\n", $list));
                self::flash(($list ? 'Guardado: el panel se puede mostrar dentro de ' . implode(', ', $list) . '.' : 'Guardado: el panel no se puede mostrar dentro de otras webs.')
                    . ($bad ? ' Se han quitado ' . implode(', ', $bad) . ': solo valen webs con https://.' : ''), (bool) $bad);
                redirect('/settings');
            }
            $list = parse_origins(post('origins'));
            Settings::set('origins', implode("\n", $list));
            self::flash($list ? 'Webs autorizadas guardadas.' : 'Sin webs autorizadas: no se cuenta ninguna visita.', !$list);
            redirect('/settings');
        }
        $extra = (array) cfg('allowed_origins', array());
        $o = '<form method="post" class="card">' . self::csrf_field() . '<h2>Webs autorizadas</h2>'
            . '<p class="muted">Solo se cuentan las visitas de estas webs (con o sin www, por http o https). Una por línea. Esta lista no deja mostrar el panel dentro de otra web: eso va en «Mostrar el panel en otras webs», aquí debajo.</p>'
            . '<div class="field"><textarea name="origins" rows="5" placeholder="https://www.bezares.com" aria-label="Webs autorizadas">' . h((string) Settings::get('origins', '')) . '</textarea>'
            . ($extra ? '<small>Además, desde config.php: ' . h(implode(', ', $extra)) . '</small>' : '') . '</div>'
            . '<button class="btn btn-primary">Guardar</button></form>'
            . '<form method="post" class="card">' . self::csrf_field() . '<input type="hidden" name="accion" value="frames"><h2>Mostrar el panel en otras webs</h2>'
            . '<p class="muted">Páginas que pueden mostrar Bezares Analytics dentro de un marco (iframe), por ejemplo la intranet o Nextcloud → Sitios externos. Una por línea, con https://. Solo cuenta el dominio: vale para todas sus páginas. Vacío: ninguna (el panel no se puede enmarcar).</p>'
            . '<div class="field"><textarea name="frame_origins" rows="4" placeholder="https://cloud.bezares.com" aria-label="Webs que pueden mostrar el panel">' . h((string) Settings::get('frame_origins', '')) . '</textarea>'
            . '<small>Dentro del marco hay que iniciar sesión igual. Si una web es de otro dominio (no *.' . h(site_of_host((string) parse_url(base_url(), PHP_URL_HOST))) . '), la sesión se guarda aparte para ese marco: el navegador lo exige.</small></div>'
            . (frame_origins() ? '<p><b>Código para la otra web:</b></p><textarea class="codebox" id="frame-code" rows="2" readonly>' . h('<iframe src="' . base_url() . '/" title="Bezares Analytics" style="width:100%;height:90vh;border:0"></iframe>') . '</textarea><button type="button" class="btn btn-secondary btn-sm" data-copy="frame-code">Copiar código</button><p></p>' : '')
            . '<button class="btn btn-primary">Guardar</button></form>'
            . '<form method="post" class="card" id="guardar">' . self::csrf_field() . '<input type="hidden" name="accion" value="keep"><h2>Cuánto tiempo se guardan las visitas</h2>'
            . '<p class="muted">Las visitas sueltas (páginas, tiempo, de dónde llegan…) se borran cuando pasan este plazo, en la limpieza de cada día. Los totales de cada día (visitas, visitantes, páginas vistas, conversiones) se guardan siempre, así que las gráficas largas siguen saliendo.</p>'
            . '<div class="field"><label for="keep">Meses</label><input type="number" id="keep" name="keep_months" min="0" max="120" value="' . Web::keep_months() . '" style="max-width:120px">'
            . '<small>Por defecto, ' . Web::KEEP_MONTHS . '. 0 = no se borran nunca. Al bajarlo, las visitas más antiguas se borran en la próxima limpieza y no se pueden recuperar.</small></div>'
            . '<button class="btn btn-primary">Guardar</button></form>'
            . '<div class="card"><h2>Datos guardados</h2><ul class="muted"><li>Visitas sueltas: ' . h(Web::keep_text()) . '. Totales de cada día: siempre.</li><li>La limpieza se hace sola una vez al día.</li>'
            . '<li>Base de datos: ' . (DB::sqlite() ? 'SQLite (pruebas)' : 'MySQL') . ' · Zona horaria: ' . h(date_default_timezone_get()) . '</li></ul></div>';
        self::layout('Configuración', '', $o, $me);
    }

    /* ------------------------------------------------------------ usuarios */

    private static function users($method, array $me)
    {
        if ($method === 'POST') {
            $a = post('accion');
            if ($a === 'add') {
                $err = self::save_user(post('name'), post('username'), (string) ($_POST['password'] ?? ''));
                self::flash($err ?: 'Usuario creado.', $err !== '');
            } elseif ($a === 'pass') {
                $id = (int) post('id');
                $u = self::user($id);
                $p = (string) ($_POST['password'] ?? '');
                if ($id === (int) $me['id'] && !password_verify((string) ($_POST['current'] ?? ''), $me['pass_hash'])) {
                    self::flash('La contraseña actual no es correcta.', true);
                } elseif (!$u) {
                    self::flash('Ese usuario ya no existe.', true);
                } elseif (($e = self::check_password_rules($p)) !== '') {
                    self::flash($e, true);
                } else {
                    DB::exec('UPDATE users SET pass_hash = ? WHERE id = ?', array(self::hash_password($p), $id));
                    DB::exec('DELETE FROM tokens WHERE user_id = ?', array($id)); // cierra sus sesiones recordadas
                    if ($id === (int) $me['id']) {
                        self::start_session(self::user($id));
                    }
                    self::flash('Contraseña cambiada' . ($id === (int) $me['id'] ? '.' : ' a ' . $u['username'] . ': sus sesiones abiertas se han cerrado.'));
                }
            } elseif ($a === 'delete') {
                $id = (int) post('id');
                if ($id === (int) $me['id']) {
                    self::flash('No puedes borrar tu propio usuario.', true);
                } else {
                    DB::exec('DELETE FROM tokens WHERE user_id = ?', array($id));
                    DB::exec('DELETE FROM users WHERE id = ?', array($id));
                    self::flash('Usuario borrado.');
                }
            }
            redirect('/users');
        }
        $rows = '';
        foreach (DB::rows('SELECT * FROM users ORDER BY name') as $u) {
            $self = (int) $u['id'] === (int) $me['id'];
            $rows .= '<tr><td><b>' . h($u['name']) . '</b>' . ($self ? ' <span class="pill">Tú</span>' : '') . '<br><small>' . h($u['username']) . '</small></td>'
                . '<td>' . ($u['last_login'] ? h(date('d/m/Y H:i', strtotime($u['last_login']))) : '–') . '</td><td class="acts">'
                . '<details><summary class="btn btn-secondary btn-sm">Cambiar contraseña</summary><form method="post" class="pass-form">' . self::csrf_field() . '<input type="hidden" name="accion" value="pass"><input type="hidden" name="id" value="' . (int) $u['id'] . '">'
                . ($self ? '<div class="field"><label for="pw_cur' . (int) $u['id'] . '">Contraseña actual</label>' . self::password_input('current', 'required autocomplete="current-password"', 'pw_cur' . (int) $u['id']) . '</div>' : '')
                . '<div class="field"><label for="pw_new' . (int) $u['id'] . '">Nueva contraseña</label>' . self::password_input('password', 'required minlength="' . self::MIN_PASS . '" autocomplete="new-password"', 'pw_new' . (int) $u['id']) . '</div><button class="btn btn-primary btn-sm">Guardar</button></form></details>'
                . (!$self ? '<form method="post" class="inline" data-confirm="¿Borrar a ' . h($u['name']) . '? No podrá volver a entrar.">' . self::csrf_field() . '<input type="hidden" name="accion" value="delete"><input type="hidden" name="id" value="' . (int) $u['id'] . '"><button class="btn btn-danger btn-sm">Borrar</button></form>' : '')
                . '</td></tr>';
        }
        $o = '<div class="card"><h2>Usuarios</h2><p class="muted">Todos los usuarios ven las mismas cifras y pueden cambiar la configuración.</p><div class="tw"><table><thead><tr><th>Usuario</th><th>Última entrada</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div></div>'
            . '<form method="post" class="card narrow">' . self::csrf_field() . '<input type="hidden" name="accion" value="add"><h2>Añadir usuario</h2>' . self::user_fields() . '<button class="btn btn-primary">Crear usuario</button></form>';
        self::layout('Usuarios', 'Quién puede entrar en Bezares Analytics.', $o, $me);
    }
}
