<?php
/**
 * Las visitas de las webs, con el script /visitas.js (o el plugin de WordPress de Bezares Chat).
 * Portado de Lumen (Analítica → Web).
 *
 * Privacidad (RGPD), sin cookies ni almacenamiento en el navegador:
 *  - Cada visitante se reconoce con un resumen (HMAC-SHA256) de su IP, su navegador y la web, con una clave que cambia
 *    cada día: no se puede seguir a nadie de un día a otro ni volver a la IP. El resumen se borra a los 2 días.
 *  - Nunca se guardan la IP ni el navegador entero: solo el tipo de dispositivo, la familia del navegador y del sistema,
 *    el país, el idioma, el ancho de pantalla redondeado, la página (sin parámetros, salvo los utm_*) y el dominio de la
 *    referencia.
 *  - Con Do Not Track o Global Privacy Control no se cuenta nada (lo mira el script y también el servidor).
 *  - Las visitas sueltas se guardan los meses de Configuración (25 si no se cambia; 0 = siempre); los totales de cada día (web_days), siempre.
 * Solo cuentan las webs autorizadas y el envío tiene límite de peticiones por IP.
 *
 * Robots: los que se presentan como tales (Googlebot, GPTBot, vistas previas de las redes…) no son visitas; de ellos solo
 * se cuenta, por día, su nombre, su tipo y cuántas páginas piden (web_bots). Los que dicen ser un navegador pero se
 * comportan como un robot se marcan como sospechosos (web_visits.bot = el motivo) y sus totales van aparte en web_days
 * (sus_*): las cifras son de personas salvo que se elija incluirlos (?robots=todo) o verlos solos (?robots=sus).
 */
class Web
{
    const KEEP_MONTHS = 25; // por defecto; se cambia en Configuración (0 = no se borran nunca)

    /** Meses que se guardan las visitas sueltas (0 = siempre). */
    public static function keep_months()
    {
        $v = Settings::get('keep_months');
        return $v === null || $v === '' ? self::KEEP_MONTHS : max(0, min(120, (int) $v));
    }

    /** «25 meses» o «siempre», para los textos. */
    public static function keep_text()
    {
        $m = self::keep_months();
        return $m ? $m . ' meses' : 'siempre';
    }
    const LIVE_MIN = 5; // «ahora en la web»: actividad en los últimos 5 minutos
    const VISIT_GAP = 1800; // 30 minutos sin actividad: visita nueva
    const BOTS = '/bot|crawl|spider|slurp|facebookexternalhit|embedly|preview|lighthouse|headless|curl|wget|python|java\/|go-http|okhttp|monitor|uptime|pingdom|scan/i';
    /** Robots conocidos: patrón del navegador => [nombre, tipo]. El primero que coincide. */
    const BOT_LIST = array(
        '/googlebot|google-inspectiontool|adsbot-google|mediapartners-google|storebot-google/i' => array('Googlebot', 'search'), '/bingbot|bingpreview|adidxbot/i' => array('Bingbot', 'search'),
        '/yandexbot/i' => array('YandexBot', 'search'), '/duckduckbot|duckassistbot/i' => array('DuckDuckBot', 'search'), '/baiduspider/i' => array('Baiduspider', 'search'),
        '/applebot/i' => array('Applebot', 'search'), '/slurp/i' => array('Yahoo', 'search'), '/petalbot/i' => array('PetalBot', 'search'), '/seznambot/i' => array('SeznamBot', 'search'), '/qwantbot|qwantify/i' => array('Qwant', 'search'),
        '/gptbot|oai-searchbot|chatgpt-user/i' => array('OpenAI (ChatGPT)', 'ai'), '/claudebot|claude-user|claude-searchbot|anthropic-ai/i' => array('Anthropic (Claude)', 'ai'),
        '/perplexitybot|perplexity-user/i' => array('Perplexity', 'ai'), '/ccbot/i' => array('Common Crawl', 'ai'), '/bytespider/i' => array('Bytespider (TikTok)', 'ai'), '/amazonbot/i' => array('Amazonbot', 'ai'),
        '/meta-externalagent|meta-externalfetcher/i' => array('Meta IA', 'ai'), '/cohere-ai/i' => array('Cohere', 'ai'), '/diffbot/i' => array('Diffbot', 'ai'), '/mistralai-user/i' => array('Mistral', 'ai'),
        '/ahrefs/i' => array('AhrefsBot', 'seo'), '/semrush/i' => array('SemrushBot', 'seo'), '/mj12bot/i' => array('Majestic', 'seo'), '/dotbot|rogerbot/i' => array('Moz', 'seo'),
        '/screaming frog/i' => array('Screaming Frog', 'seo'), '/serpstat/i' => array('Serpstat', 'seo'), '/blexbot/i' => array('BLEXBot', 'seo'), '/dataforseo/i' => array('DataForSEO', 'seo'), '/sistrix/i' => array('Sistrix', 'seo'),
        '/facebookexternalhit|facebot|facebookcatalog/i' => array('Facebook', 'social'), '/twitterbot/i' => array('X (Twitter)', 'social'), '/linkedinbot/i' => array('LinkedIn', 'social'),
        '/^whatsapp\//i' => array('WhatsApp', 'social'), '/telegrambot/i' => array('Telegram', 'social'), '/slackbot|slack-imgproxy/i' => array('Slack', 'social'), '/discordbot/i' => array('Discord', 'social'),
        '/pinterestbot/i' => array('Pinterest', 'social'), '/redditbot/i' => array('Reddit', 'social'), '/embedly|skypeuripreview|iframely/i' => array('Vista previa de enlaces', 'social'),
        '/uptimerobot/i' => array('UptimeRobot', 'monitor'), '/pingdom/i' => array('Pingdom', 'monitor'), '/statuscake/i' => array('StatusCake', 'monitor'), '/site24x7/i' => array('Site24x7', 'monitor'),
        '/betteruptime|better stack/i' => array('Better Stack', 'monitor'), '/monitor|uptime/i' => array('Monitor de disponibilidad', 'monitor'),
        '/lighthouse|pagespeed|gtmetrix/i' => array('Lighthouse / PageSpeed', 'tool'), '/headless|phantomjs|puppeteer|playwright|selenium/i' => array('Navegador sin ventana', 'tool'),
        '/curl|wget|python|java\/|go-http|okhttp|axios|node-fetch|libwww|httpclient/i' => array('Programa (curl, Python…)', 'tool'),
    );
    const BOT_KINDS = array('search' => 'Buscadores', 'ai' => 'Inteligencia artificial', 'seo' => 'Herramientas SEO', 'social' => 'Redes sociales (vistas previas)',
        'monitor' => 'Monitores de disponibilidad', 'tool' => 'Programas y navegadores automáticos', 'other' => 'Otros robots');
    /** Por qué una visita es sospechosa (web_visits.bot): [nombre, explicación]. */
    const BOT_WHY = array(
        1 => array('Navegador automatizado', 'El navegador dice que lo maneja un programa.'),
        2 => array('Demasiado rápido', 'Más de 20 páginas en un minuto.'),
        3 => array('Sin señales de una persona', 'Tres páginas o más sin un solo segundo a la vista.'), // si luego llegan segundos a la vista (pestañas de fondo), vuelve a ser de una persona
        4 => array('Pantalla imposible', 'Sin tamaño de pantalla o sin idioma del navegador (si luego se ve la página, vuelve a ser de una persona).'),
    );
    const FAST_PAGES = 20;
    const KINDS = array('form' => 'Formulario enviado', 'chat' => 'Chat abierto', 'cita' => 'Cita pedida', 'custom' => 'Conversión propia');
    const SEARCH = array('google' => 'Google', 'bing' => 'Bing', 'duckduckgo' => 'DuckDuckGo', 'yahoo' => 'Yahoo', 'ecosia' => 'Ecosia', 'facebook' => 'Facebook', 'fb' => 'Facebook',
        'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'lnkd' => 'LinkedIn', 't' => 'X', 'twitter' => 'X', 'x' => 'X', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
        'pinterest' => 'Pinterest', 'chatgpt' => 'ChatGPT', 'perplexity' => 'Perplexity', 'wa' => 'WhatsApp', 'whatsapp' => 'WhatsApp');

    /** Qué se ve: humanos (las personas, por defecto), todo (también las sospechosas) o sus (solo las sospechosas). */
    private static $mode = 'humanos';
    const BASE = '/';

    public static function mode($m = null)
    {
        if ($m !== null) {
            self::$mode = in_array($m, array('humanos', 'todo', 'sus'), true) ? $m : 'humanos';
        }
        return self::$mode;
    }

    /* ============================================================ recogida (POST /visitas, público) */

    /** Lo que manda visitas.js. Responde siempre 204, cuente o no (no da pistas). */
    public static function collect($method)
    {
        try {
            if ($method === 'POST') {
                if (self::dnt() || strpos((string) file_get_contents('php://input', false, null, 0, 16), '"t":"n"') !== false) { // «n»: el navegador pide no ser rastreado
                    self::drop('dnt');
                } else {
                    self::hit();
                }
                if (mt_rand(1, 200) === 1) {
                    self::retention();
                }
            }
        } catch (Throwable $e) {
            log_error('Visitas: ' . $e->getMessage() . ' · ' . basename($e->getFile()) . ':' . $e->getLine());
            self::failed($e);
        }
        http_response_code(204);
        header('Cache-Control: no-store');
        exit;
    }

    private static function dnt()
    {
        return ($_SERVER['HTTP_DNT'] ?? '') === '1' || ($_SERVER['HTTP_SEC_GPC'] ?? '') === '1';
    }

    /** La web que manda la visita (su dominio) si está entre las autorizadas; '' si no. */
    public static function site_of($origin)
    {
        $o = strtolower(rtrim(trim((string) $origin), '/'));
        $host = (string) parse_url($o, PHP_URL_HOST);
        if ($host === '') {
            return '';
        }
        $bare = preg_replace('/^www\./', '', $host);
        $port = parse_url($o, PHP_URL_PORT);
        foreach (trusted_origins() as $u) {
            // con o sin www, por http o https; el puerto, si lo hay, ha de coincidir
            if (preg_replace('/^www\./', '', (string) parse_url($u, PHP_URL_HOST)) === $bare && parse_url($u, PHP_URL_PORT) === $port) {
                return $host;
            }
        }
        return '';
    }

    /** $raw: el cuerpo (para las pruebas); si no, el de la petición. */
    public static function hit($raw = null)
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($ua === '') {
            return;
        }
        $bot = self::bot_of($ua);
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' || $origin === 'null') { // algunos navegadores no mandan Origin: la web sale de Referer
            $rf = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $origin = preg_match('#^(https?://[^/?\#]+)#i', $rf, $mm) ? $mm[1] : '';
        }
        $site = self::site_of($origin);
        if ($site === '') {
            $o = strtolower(rtrim(trim($origin), '/'));
            if (!$bot && preg_match('#^https?://[a-z0-9.-]{1,120}(:\d{1,5})?$#', $o)) {
                self::drop('origin', $o); // una web sin autorizar: se avisa en la pantalla (con «Autorizar»)
            }
            return;
        }
        $d = json_decode($raw !== null ? substr((string) $raw, 0, 4096) : (string) file_get_contents('php://input', false, null, 0, 4096), true);
        if (!is_array($d) || !in_array($d['t'] ?? '', array('p', 'h', 'x', 'c'), true)) {
            return;
        }
        if ($bot) { // un robot que se presenta como tal: no es una visita; solo se cuenta su página
            if ($d['t'] === 'p' && rate_limit('web-bots', 240, 600)) {
                DB::upsert('web_bots', array('day' => date('Y-m-d'), 'site' => $site, 'name' => $bot[0]), array('hits' => 1), array('kind' => $bot[1], 'last_at' => date('Y-m-d H:i:s')));
            }
            return;
        }
        if (!rate_limit('web-visits', 240, 600)) {
            self::drop('rate', $site);
            return;
        }
        $path = self::path($d['u'] ?? '');
        if ($path === '') {
            return;
        }
        $now = time();
        $day = date('Y-m-d', $now);
        $vid = substr(hash_hmac('sha256', client_ip() . '|' . $ua . '|' . $site, sign('web-visits|' . $day)), 0, 32);
        $v = DB::row('SELECT * FROM web_visits WHERE vid = ? AND site = ? AND last_at >= ? ORDER BY id DESC LIMIT 1', array($vid, $site, date('Y-m-d H:i:s', $now - self::VISIT_GAP)));
        if ($d['t'] === 'p') {
            self::view($v, $d, $site, $vid, $path, $ua, $now);
            self::seen($site);
        } elseif ($v && $d['t'] === 'c') {
            self::conversion($v, $d, $path, $now);
        } elseif ($v) {
            self::beat($v, $path, (int) ($d['s'] ?? 0), $d['t'] === 'h', $now);
        }
    }

    /* ------------------------------------------------------------ estado del código: qué llega y por qué no se cuenta */

    /** Por qué no se ha contado un envío (dnt, origin, rate), con la web; como mucho una escritura cada 30 s por motivo. */
    private static function drop($why, $host = '')
    {
        try {
            $d = Settings::get('diag');
            $d = is_array($d) ? $d : array();
            $r = $d['r'][$why] ?? array('at' => 0, 'host' => '');
            if ((int) $r['at'] > time() - ($r['host'] === $host ? 30 : 5)) {
                return;
            }
            $d['r'][$why] = array('at' => time(), 'host' => mb_substr((string) $host, 0, 130));
            Settings::set('diag', $d);
        } catch (Throwable $e) {
        }
    }

    /** Un error al guardar una visita: se apunta para enseñarlo en la pantalla (como mucho uno cada 30 s). */
    private static function failed(Throwable $e)
    {
        try {
            $d = Settings::get('diag');
            $d = is_array($d) ? $d : array();
            if ((int) ($d['err']['at'] ?? 0) > time() - 30) {
                return;
            }
            $d['err'] = array('at' => time(), 'msg' => mb_substr($e->getMessage(), 0, 300) . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            Settings::set('diag', $d);
        } catch (Throwable $e2) {
        }
    }

    /** Última página vista contada (como mucho una escritura por minuto). */
    private static function seen($site)
    {
        try {
            $d = Settings::get('diag');
            $d = is_array($d) ? $d : array();
            if ((int) ($d['ok'] ?? 0) > time() - 60) {
                return;
            }
            $d['ok'] = time();
            $d['site'] = $site;
            Settings::set('diag', $d);
        } catch (Throwable $e) {
        }
    }

    public static function ago($ts)
    {
        $m = (int) floor((time() - $ts) / 60);
        if ($m < 1) {
            return 'hace un momento';
        }
        if ($m < 60) {
            return 'hace ' . $m . ' min';
        }
        return date('Y-m-d', $ts) === date('Y-m-d') ? 'hoy a las ' . date('G:i', $ts) : 'el ' . date('d/m/Y H:i', $ts);
    }

    /** «Estado del código»: la última visita contada y, de los últimos 14 días, lo que ha llegado y no se cuenta. */
    private static function status_card($bot = null)
    {
        $d = Settings::get('diag');
        $d = is_array($d) ? $d : array();
        $since = time() - 14 * 86400;
        $r = array_filter((array) ($d['r'] ?? array()), function ($x) use ($since) { return (int) ($x['at'] ?? 0) >= $since; });
        $items = '';
        if (isset($r['origin']) && self::site_of($r['origin']['host']) !== '') { // ya se ha autorizado: el aviso sobra
            unset($r['origin']);
        }
        if (isset($r['origin'])) {
            $o = $r['origin']['host'];
            $items .= '<li class="bad"><b>Llegan visitas de ' . h($o) . ', que no está entre las webs autorizadas: no se cuentan.</b> <span class="muted">(' . h(self::ago((int) $r['origin']['at'])) . ')</span>'
                . ' <form method="post" class="inline">' . Admin::csrf_field() . '<input type="hidden" name="accion" value="autorizar"><input type="hidden" name="origin" value="' . h($o) . '"><button class="btn btn-primary btn-sm">Autorizar ' . h(preg_replace('#^https?://#', '', $o)) . '</button></form></li>';
        }
        if (isset($r['dnt'])) {
            $items .= '<li>Algunas visitas no se cuentan porque el navegador pide no ser rastreado («No rastrear» o Global Privacy Control; Brave y algunos Firefox lo traen activado). Se respeta siempre. <span class="muted">(la última, ' . h(self::ago((int) $r['dnt']['at'])) . ')</span></li>';
        }
        if (isset($r['rate'])) {
            $items .= '<li>Se ha pasado el límite de envíos desde una misma dirección (240 cada 10 minutos): lo que pasa del límite no se cuenta. <span class="muted">(' . h(self::ago((int) $r['rate']['at'])) . ')</span></li>';
        }
        $ok = (int) ($d['ok'] ?? 0);
        $err = (array) ($d['err'] ?? array());
        if ((int) ($err['at'] ?? 0) >= $since && (int) $err['at'] > $ok) {
            $items = '<li class="bad"><b>Llegan visitas, pero no se han podido guardar por un error del servidor.</b> <span class="muted">(' . h(self::ago((int) $err['at'])) . ')</span><br><code>' . h((string) ($err['msg'] ?? '')) . '</code></li>' . $items;
        }
        $sus = '';
        try { // la última visita, si se apartó como sospechosa: no sale en las cifras de personas
            $last = $ok ? DB::row('SELECT bot FROM web_visits ORDER BY id DESC LIMIT 1') : null;
            if ($last && isset(self::BOT_WHY[(int) $last['bot']])) {
                $why = self::BOT_WHY[(int) $last['bot']];
                $sus = '<li>La última visita se ha apartado como sospechosa (' . h($why[0]) . ': ' . h(rtrim($why[1], '.')) . '), así que no sale en las cifras de personas. <a href="/?robots=todo">Ver incluyendo las sospechosas</a></li>';
            }
        } catch (Throwable $e) {
        }
        $items = $sus . $items;
        if ($bot) { // el aviso de robots va en la misma línea: resumido arriba y entero al desplegar
            $items = '<li>' . $bot['full'] . ' <a href="#robots">Ver los robots</a></li>' . $items;
        }
        $head = $ok ? '<span class="pill ok">Funcionando</span> Última visita contada: ' . h(self::ago($ok)) . (!empty($d['site']) ? ' · ' . h($d['site']) : '')
            : '<span class="pill' . (isset($r['origin']) ? ' no' : '') . '">Sin visitas todavía</span> Todavía no se ha contado ninguna visita. ' . (trusted_origins() ? 'Instala el código en tu web y <a href="/install#comprobar">compruébalo</a>.' : 'Primero añade tu web en <a href="/settings">Configuración</a>.');
        if (strpos($items, 'class="bad"') !== false) { // cerrado, el aviso tiene que verse en la línea
            $head = str_replace('<span class="pill ok">Funcionando</span>', '<span class="pill no">Hay algo que revisar</span>', $head);
        }
        if ($bot) {
            $head .= '<span class="web-status-bots"><span aria-hidden="true">🤖</span> ' . $bot['short'] . '</span>';
        }
        if ($ok) { // «Comprobar la instalación», dentro: la línea cerrada no pasa de una
            $items .= '<li><a href="/install#comprobar">Comprobar la instalación</a></li>';
        }
        $more = ($items !== '' ? '<ul>' . $items . '</ul>' : '') . self::recent();
        if ($more === '') {
            return '<div class="card web-status"><p class="web-status-h">' . $head . '</p></div>';
        }
        // una línea que se despliega; cerrada por defecto (si hay algo que arreglar, la píldora lo dice en rojo)
        return '<details class="card web-status"><summary class="web-status-h">' . $head . '</summary>' . $more . '</details>';
    }

    /** Las últimas visitas recibidas, con lo que mandó el navegador y si se apartó (para ver por qué una visita no cuenta). */
    private static function recent()
    {
        try {
            $rows = DB::rows('SELECT site, started_at, last_at, pages, secs, browser, os, device, screen, lang, bot FROM web_visits ORDER BY id DESC LIMIT 10');
        } catch (Throwable $e) {
            return '';
        }
        if (!$rows) {
            return '';
        }
        return '<details class="web-recent"><summary>Últimas visitas recibidas</summary>' . UI::table(array('Hora', 'Web', 'Navegador', 'Páginas', 'Segundos', 'Pantalla', 'Idioma', 'Cuenta como'), array_map(function ($r) {
            $why = self::BOT_WHY[(int) $r['bot']] ?? null;
            return array(h(date('d/m H:i', strtotime($r['started_at']))), h($r['site']), h(trim($r['browser'] . ' · ' . $r['os'], ' ·')),
                UI::n($r['pages']), UI::n($r['secs']), $r['screen'] ? UI::n($r['screen']) . ' px' : '<b>0</b>', $r['lang'] !== '' ? h($r['lang']) : '<b>—</b>',
                $why ? '<span class="pill no">Sospechosa</span> ' . h($why[0]) : '<span class="pill ok">Persona</span>');
        }, $rows)) . '</details>';
    }

    /** [nombre, tipo] si el navegador es un robot que se presenta como tal; null si no. */
    public static function bot_of($ua)
    {
        foreach (self::BOT_LIST as $re => $b) {
            if (preg_match($re, $ua)) {
                return $b;
            }
        }
        if (!preg_match(self::BOTS, $ua)) {
            return null;
        }
        return preg_match('/([a-z][a-z0-9_\-]{1,30}(?:bot|crawler|spider))/i', $ua, $m) ? array(mb_substr($m[1], 0, 40), 'other') : array('Otro robot', 'other');
    }

    /** Página sin dominio ni parámetros, hasta 255 caracteres; '' si no vale. */
    public static function path($u)
    {
        $p = (string) parse_url((string) $u, PHP_URL_PATH);
        $p = preg_replace('#/{2,}#', '/', $p);
        if ($p === '' || $p[0] !== '/' || preg_match('/[\x00-\x1f\x7f\s<>"]/', $p)) {
            return '';
        }
        $p = strlen($p) > 1 ? rtrim($p, '/') : $p;
        return mb_substr($p === '' ? '/' : $p, 0, 255);
    }

    /** Suma a los totales del día: a los de personas o, si la visita es sospechosa, a los suyos (sus_*). */
    private static function add(array $v, array $n)
    {
        if (!empty($v['bot'])) {
            $n = array_combine(array_map(function ($k) { return 'sus_' . $k; }, array_keys($n)), array_values($n));
        }
        DB::upsert('web_days', array('day' => $v['day'], 'site' => $v['site']), $n);
    }

    /**
     * Marca como sospechosa una visita que se contaba como de persona, con el motivo (BOT_WHY), y pasa lo que ya llevaba
     * de los totales de personas a los de sospechosas. Con $why = 0, al revés: vuelve a ser de una persona.
     */
    private static function flag($id, $why)
    {
        $v = DB::row('SELECT * FROM web_visits WHERE id = ?', array((int) $id));
        if (!$v || ((int) $v['bot'] > 0) === ($why > 0)) {
            return;
        }
        DB::exec('UPDATE web_visits SET bot = ? WHERE id = ?', array((int) $why, (int) $id));
        list($from, $to) = $why > 0 ? array('', 'sus_') : array('sus_', '');
        $first = $v['vid'] !== '' && !DB::val('SELECT 1 FROM web_visits WHERE vid = ? AND site = ? AND day = ? AND id < ? LIMIT 1', array($v['vid'], $v['site'], $v['day'], (int) $id));
        $n = array('visits' => 1, 'visitors' => $first ? 1 : 0, 'views' => (int) $v['pages'], 'bounces' => (int) $v['pages'] === 1 ? 1 : 0, 'secs' => (int) $v['secs'],
            'conversions' => (int) DB::val('SELECT COUNT(*) FROM web_events WHERE visit_id = ?', array((int) $id)));
        $set = array();
        $p = array();
        foreach ($n as $k => $x) {
            $set[] = $k === 'bounces' ? "$from$k = $from$k - ?" : "$from$k = GREATEST(CAST($from$k AS SIGNED) - ?, 0)";
            $set[] = "$to$k = $to$k + ?";
            array_push($p, $x, $x);
        }
        DB::exec('UPDATE web_days SET ' . implode(', ', $set) . ' WHERE day = ? AND site = ?', array_merge($p, array($v['day'], $v['site'])));
    }

    private static function view($v, array $d, $site, $vid, $path, $ua, $now)
    {
        $at = date('Y-m-d H:i:s', $now);
        $day = date('Y-m-d', $now);
        if (!$v) {
            $q = is_array($d['q'] ?? null) ? $d['q'] : array();
            $utm = function ($k) use ($q) { return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', '', (string) ($q[$k] ?? ''))), 0, 80); };
            $ref = strtolower(preg_replace('/[^a-z0-9.\-]/i', '', (string) ($d['r'] ?? '')));
            $ref = $ref !== '' && preg_replace('/^www\./', '', $ref) !== preg_replace('/^www\./', '', $site) ? substr($ref, 0, 120) : '';
            $new = !DB::val('SELECT 1 FROM web_visits WHERE vid = ? AND site = ? AND day = ? LIMIT 1', array($vid, $site, $day));
            $lang = strtolower(substr(preg_replace('/[^a-z]/i', '', (string) ($d['l'] ?? '')), 0, 2));
            $screen = max(0, min(9999, (int) round(((int) ($d['w'] ?? 0)) / 10) * 10));
            $bot = !empty($d['b']) ? 1 : ($screen === 0 || $lang === '' ? 4 : 0); // navegador manejado por un programa, o sin pantalla ni idioma
            $id = DB::insert('web_visits', array('site' => $site, 'vid' => $vid, 'day' => $day, 'started_at' => $at, 'last_at' => $at, 'pages' => 0, 'secs' => 0, 'entry' => $path, 'exit_path' => $path,
                'source' => self::source($ref), 'ref' => $ref, 'utm_source' => $utm('source'), 'utm_medium' => $utm('medium'), 'utm_campaign' => $utm('campaign'),
                'device' => self::device($ua), 'browser' => self::browser($ua), 'os' => self::os($ua), 'country' => self::country((string) ($d['z'] ?? '')),
                'lang' => $lang, 'screen' => $screen, 'conv' => 0, 'bot' => $bot));
            $v = array('id' => $id, 'pages' => 0, 'secs' => 0, 'site' => $site, 'day' => $day, 'bot' => $bot);
            self::add($v, array('visits' => 1, 'visitors' => $new ? 1 : 0, 'bounces' => 1));
        } elseif ((int) $v['bot'] === 4) { // apartada por llegar sin pantalla o sin idioma: si esta página los trae, es una persona
            $lang = strtolower(substr(preg_replace('/[^a-z]/i', '', (string) ($d['l'] ?? '')), 0, 2));
            $screen = max(0, min(9999, (int) round(((int) ($d['w'] ?? 0)) / 10) * 10));
            if ($screen > 0 && $lang !== '') {
                DB::exec('UPDATE web_visits SET screen = ?, lang = ? WHERE id = ?', array($screen, $lang, (int) $v['id']));
                self::flag($v['id'], 0);
                $v['bot'] = 0;
            }
        }
        DB::insert('web_hits', array('visit_id' => (int) $v['id'], 'ts' => $at, 'path' => $path, 'secs' => 0));
        DB::exec('UPDATE web_visits SET pages = pages + 1, last_at = ?, exit_path = ? WHERE id = ?', array($at, $path, (int) $v['id']));
        self::add($v, array('views' => 1, 'bounces' => (int) $v['pages'] === 1 ? -1 : 0));
        if (empty($v['bot'])) {
            if ((int) $v['pages'] + 1 > self::FAST_PAGES && (int) DB::val('SELECT COUNT(*) FROM web_hits WHERE visit_id = ? AND ts >= ?', array((int) $v['id'], date('Y-m-d H:i:s', $now - 60))) > self::FAST_PAGES) {
                self::flag($v['id'], 2);
            } elseif ((int) $v['pages'] + 1 >= 3 && !(int) $v['secs'] && !(int) DB::val('SELECT COALESCE(SUM(secs), 0) FROM web_hits WHERE visit_id = ?', array((int) $v['id']))) {
                self::flag($v['id'], 3); // tres páginas y ni un segundo a la vista en ninguna: nadie las ha mirado
            }
        }
    }

    /** Latido (cada 30 s con la pestaña a la vista) o salida: segundos a la vista en la página. */
    private static function beat(array $v, $path, $secs, $alive, $now)
    {
        $secs = max(0, min(3600, $secs));
        $h = DB::row('SELECT id, secs FROM web_hits WHERE visit_id = ? AND path = ? ORDER BY id DESC LIMIT 1', array((int) $v['id'], $path));
        if (!$h || $secs <= (int) $h['secs']) {
            return;
        }
        $add = $secs - (int) $h['secs'];
        if (in_array((int) ($v['bot'] ?? 0), array(3, 4), true)) { // «sin señales» o «pantalla imposible» (pestaña cargada sin verse): ahora alguien la mira, así que es una persona
            self::flag($v['id'], 0);
            $v['bot'] = 0;
        }
        DB::exec('UPDATE web_hits SET secs = ? WHERE id = ?', array($secs, (int) $h['id']));
        DB::exec('UPDATE web_visits SET secs = secs + ?' . ($alive ? ', last_at = ?' : '') . ' WHERE id = ?', $alive ? array($add, date('Y-m-d H:i:s', $now), (int) $v['id']) : array($add, (int) $v['id']));
        self::add($v, array('secs' => $add));
    }

    private static function conversion(array $v, array $d, $path, $now)
    {
        $kind = isset(self::KINDS[$d['k'] ?? '']) ? $d['k'] : 'custom';
        $label = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', '', (string) ($d['n'] ?? ''))), 0, 80);
        // una vez por visita y tipo (y nombre): recargar la página o reabrir el chat no suma otra
        if (DB::val('SELECT 1 FROM web_events WHERE visit_id = ? AND kind = ? AND label = ? LIMIT 1', array((int) $v['id'], $kind, $label))) {
            return;
        }
        DB::insert('web_events', array('visit_id' => (int) $v['id'], 'ts' => date('Y-m-d H:i:s', $now), 'kind' => $kind, 'label' => $label, 'path' => $path));
        DB::exec('UPDATE web_visits SET conv = 1, last_at = ? WHERE id = ?', array(date('Y-m-d H:i:s', $now), (int) $v['id']));
        self::add($v, array('conversions' => 1));
    }

    /* ------------------------------------------------------------ de dónde viene y con qué */

    public static function source($ref)
    {
        if ($ref === '') {
            return '';
        }
        $parts = explode('.', preg_replace('/^(www|m|l|lm|out)\./', '', $ref));
        foreach ($parts as $i => $p) {
            if ($i < count($parts) - 1 && isset(self::SEARCH[$p]) && (strlen($p) > 2 || count($parts) === 2)) {
                return self::SEARCH[$p];
            }
        }
        return preg_replace('/^www\./', '', $ref);
    }

    public static function device($ua)
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua) || (preg_match('/Android/i', $ua) && !preg_match('/Mobile/i', $ua))) {
            return 't';
        }
        return preg_match('/Mobi|iPhone|iPod|Android.*Mobile|Windows Phone|BlackBerry|Opera Mini/i', $ua) ? 'm' : 'd';
    }

    public static function browser($ua)
    {
        foreach (array('Edg/' => 'Edge', 'EdgiOS' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox', 'FxiOS' => 'Firefox',
            'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari') as $k => $n) {
            if (stripos($ua, $k) !== false) {
                return $n;
            }
        }
        return 'Otro';
    }

    public static function os($ua)
    {
        foreach (array('/iPhone|iPad|iPod/' => 'iOS', '/Android/' => 'Android', '/Windows/' => 'Windows', '/CrOS/' => 'ChromeOS', '/Mac OS X|Macintosh/' => 'macOS', '/Linux/' => 'Linux') as $re => $n) {
            if (preg_match($re, $ua)) {
                return $n;
            }
        }
        return 'Otro';
    }

    private static function cc($c)
    {
        $c = strtoupper(trim((string) $c));
        return preg_match('/^[A-Z]{2}$/', $c) && !in_array($c, array('XX', 'T1', 'EU', 'AP', 'ZZ'), true) ? $c : '';
    }

    /** País sin mandar la IP a nadie: cabecera del proxy de confianza, GeoIP local, zona horaria del navegador o idioma. */
    public static function country($tz)
    {
        $h = (string) cfg('country_header', 'HTTP_CF_IPCOUNTRY');
        if ($h !== '' && !empty($_SERVER[$h]) && from_trusted_proxy() && ($c = self::cc($_SERVER[$h]))) {
            return $c;
        }
        $db = (string) cfg('geoip_db', '');
        if ($db !== '' && class_exists('MaxMind\Db\Reader') && is_file($db)) {
            try {
                $r = new \MaxMind\Db\Reader($db);
                $rec = $r->get(client_ip());
                $r->close();
                if ($c = self::cc($rec['country']['iso_code'] ?? '')) {
                    return $c;
                }
            } catch (Throwable $e) {
            }
        }
        if (preg_match('#^[A-Za-z]+/[A-Za-z_\-/]+$#', $tz)) {
            try {
                $loc = (new DateTimeZone($tz))->getLocation();
                if ($loc && ($c = self::cc($loc['country_code'] ?? ''))) {
                    return $c;
                }
            } catch (Throwable $e) {
            }
        }
        return preg_match('/^[a-z]{2,3}[-_]([a-z]{2})\b/i', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), $m) ? self::cc($m[1]) : '';
    }

    /* ============================================================ limpieza (una vez al día) */

    public static function retention()
    {
        if (Settings::get('cleaned') === date('Y-m-d')) {
            return 0;
        }
        Settings::set('cleaned', date('Y-m-d'));
        DB::exec('DELETE FROM rate_limits WHERE window_end < ?', array(time()));
        DB::exec('DELETE FROM tokens WHERE expires_at < ?', array(time()));
        // el resumen que reconoce al visitante solo sirve el mismo día: a los 2 días se borra
        $n = DB::exec("UPDATE web_visits SET vid = '' WHERE vid <> '' AND day < ?", array(date('Y-m-d', strtotime('-2 days'))))->rowCount();
        $keep = self::keep_months();
        if (!$keep) {
            return $n; // se guardan siempre
        }
        $cut = date('Y-m-d', strtotime('-' . $keep . ' months'));
        $min = (int) DB::val('SELECT COALESCE(MAX(id), 0) FROM web_visits WHERE day < ?', array($cut));
        if ($min) {
            DB::exec('DELETE FROM web_hits WHERE visit_id <= ?', array($min));
            DB::exec('DELETE FROM web_events WHERE visit_id <= ?', array($min));
            $n += DB::exec('DELETE FROM web_visits WHERE id <= ?', array($min))->rowCount();
        }
        $n += DB::exec('DELETE FROM web_bots WHERE day < ?', array($cut))->rowCount();
        return $n;
    }

    /* ============================================================ cifras */

    private static function where($from, $to, $site, $col = 'day', $visits = true)
    {
        return array(" $col BETWEEN ? AND ?" . ($site !== '' ? ' AND site IN (?, ?)' : '') . ($visits ? self::bot_sql(strpos($col, 'v.') === 0 ? 'v.' : '') : ''),
            array_merge(array($from, $to), self::hosts($site)));
    }

    /** Una web, con y sin www (las visitas se guardan con el dominio tal cual llega). '' = todas. */
    private static function hosts($site)
    {
        return $site !== '' ? array($site, 'www.' . $site) : array();
    }

    private static function bare($host)
    {
        return preg_replace('/^www\./', '', strtolower((string) $host));
    }

    private static function bot_sql($pre = '')
    {
        return array('humanos' => " AND {$pre}bot = 0", 'sus' => " AND {$pre}bot > 0", 'todo' => '')[self::$mode];
    }

    private static function dc($c)
    {
        return array('humanos' => $c, 'sus' => "sus_$c", 'todo' => "($c + sus_$c)")[self::$mode];
    }

    public static function totals($from, $to, $site = '')
    {
        list($w, $p) = self::where($from, $to, $site, 'day', false);
        $sum = array();
        foreach (array('visits', 'visitors', 'views', 'bounces', 'secs', 'conversions') as $c) {
            $sum[] = 'COALESCE(SUM(' . self::dc($c) . "), 0) $c";
        }
        $r = DB::row('SELECT ' . implode(', ', $sum) . " FROM web_days WHERE $w", $p) ?: array();
        $r = array_map('intval', $r + array('visits' => 0, 'visitors' => 0, 'views' => 0, 'bounces' => 0, 'secs' => 0, 'conversions' => 0));
        $r['bounce'] = $r['visits'] ? $r['bounces'] / $r['visits'] * 100 : null;
        $r['avg'] = $r['visits'] ? $r['secs'] / $r['visits'] : null;
        $r['ppv'] = $r['visits'] ? $r['views'] / $r['visits'] : null;
        return $r;
    }

    public static function trend($from, $to, $site = '')
    {
        list($b, $key) = UI::buckets($from, $to);
        $zero = array_fill_keys(array_keys($b), 0);
        $o = array('labels' => array_values($b), 'visits' => $zero, 'visitors' => $zero, 'views' => $zero, 'conversions' => $zero);
        list($w, $p) = self::where($from, $to, $site, 'day', false);
        foreach (DB::rows('SELECT day, SUM(' . self::dc('visits') . ') visits, SUM(' . self::dc('visitors') . ') visitors, SUM(' . self::dc('views') . ') views, SUM(' . self::dc('conversions') . ") conversions FROM web_days WHERE $w GROUP BY day", $p) as $r) {
            $k = $key(strtotime($r['day']));
            foreach (array('visits', 'visitors', 'views', 'conversions') as $c) {
                if (isset($o[$c][$k])) {
                    $o[$c][$k] += (int) $r[$c];
                }
            }
        }
        foreach (array('visits', 'visitors', 'views', 'conversions') as $c) {
            $o[$c] = array_values($o[$c]);
        }
        return $o;
    }

    /** Las webs (sin www): las que tienen visitas y, con $authorized, también las autorizadas aunque aún no tengan. */
    public static function sites($authorized = true)
    {
        $list = array();
        foreach (DB::col('SELECT site FROM web_days GROUP BY site ORDER BY SUM(visits) DESC LIMIT 40') as $h) {
            $list[self::bare($h)] = 1;
        }
        foreach ($authorized ? trusted_origins() : array() as $o) {
            $list[self::bare(parse_url($o, PHP_URL_HOST))] = 1;
        }
        unset($list['']);
        return array_keys($list);
    }

    public static function live($site = '')
    {
        $p = array_merge(array(date('Y-m-d H:i:s', time() - self::LIVE_MIN * 60)), self::hosts($site));
        $w = 'last_at >= ?' . ($site !== '' ? ' AND site IN (?, ?)' : '') . self::bot_sql();
        $rows = DB::rows("SELECT exit_path path, COUNT(*) n FROM web_visits WHERE $w GROUP BY exit_path ORDER BY n DESC, exit_path LIMIT 8", $p);
        return array('n' => (int) DB::val("SELECT COUNT(*) FROM web_visits WHERE $w", $p), 'pages' => $rows);
    }

    public static function pages($from, $to, $site = '')
    {
        list($w, $p) = self::where($from, $to, $site, 'v.day');
        $w = str_replace(' site IN (?, ?)', ' v.site IN (?, ?)', $w);
        $rows = DB::rows("SELECT h.path, COUNT(*) views, AVG(NULLIF(h.secs, 0)) secs FROM web_hits h JOIN web_visits v ON v.id = h.visit_id WHERE $w GROUP BY h.path ORDER BY views DESC LIMIT 12", $p);
        list($w2, $p2) = self::where($from, $to, $site);
        $entry = array();
        foreach (DB::rows("SELECT entry, COUNT(*) n, SUM(pages = 1) b FROM web_visits WHERE $w2 GROUP BY entry", $p2) as $r) {
            $entry[$r['entry']] = $r;
        }
        foreach ($rows as &$r) {
            $e = $entry[$r['path']] ?? null;
            $r['entries'] = $e ? (int) $e['n'] : 0;
            $r['bounce'] = $e && $e['n'] ? $e['b'] / $e['n'] * 100 : null;
        }
        return $rows;
    }

    public static function by($col, $from, $to, $site = '', $limit = 8)
    {
        if (!in_array($col, array('source', 'device', 'browser', 'os', 'country', 'lang', 'entry'), true)) {
            return array();
        }
        list($w, $p) = self::where($from, $to, $site);
        return DB::rows("SELECT $col k, COUNT(*) n, SUM(conv) c FROM web_visits WHERE $w GROUP BY $col ORDER BY n DESC LIMIT " . (int) $limit, $p);
    }

    public static function campaigns($from, $to, $site = '')
    {
        list($w, $p) = self::where($from, $to, $site);
        return DB::rows("SELECT utm_campaign, utm_source, utm_medium, COUNT(*) n, SUM(conv) c FROM web_visits WHERE $w AND (utm_campaign <> '' OR utm_source <> '')
            GROUP BY utm_campaign, utm_source, utm_medium ORDER BY n DESC LIMIT 8", $p);
    }

    public static function conversions($from, $to, $site = '')
    {
        $p = array_merge(array($from . ' 00:00:00', $to . ' 23:59:59'), self::hosts($site));
        return DB::rows('SELECT e.kind, e.label, COUNT(*) n FROM web_events e JOIN web_visits v ON v.id = e.visit_id WHERE e.ts BETWEEN ? AND ?' . ($site !== '' ? ' AND v.site IN (?, ?)' : '') . self::bot_sql('v.')
            . ' GROUP BY e.kind, e.label ORDER BY n DESC LIMIT 10', $p);
    }

    /** Visitas por día de la semana (0 = lunes) y hora: [día][hora] => n. */
    public static function heat($from, $to, $site = '')
    {
        list($w, $p) = self::where($from, $to, $site);
        $o = array_fill(0, 7, array_fill(0, 24, 0));
        foreach (DB::rows("SELECT WEEKDAY(started_at) d, HOUR(started_at) h, COUNT(*) n FROM web_visits WHERE $w GROUP BY d, h", $p) as $r) {
            $o[(int) $r['d']][(int) $r['h']] = (int) $r['n'];
        }
        return $o;
    }

    public static function steps()
    {
        $s = Settings::get('funnel');
        return array_values(array_filter(array_map(array(self::class, 'path'), is_array($s) ? $s : array()), 'strlen'));
    }

    /** Embudo: de las visitas que pasan por el primer paso, cuántas llegan después a cada uno de los siguientes, en orden, y cuántas convierten. */
    public static function funnel($from, $to, $site = '')
    {
        $steps = self::steps();
        if (!$steps) {
            return array();
        }
        list($w, $p) = self::where($from, $to, $site, 'v.day');
        $w = str_replace(' site IN (?, ?)', ' v.site IN (?, ?)', $w);
        $in = implode(',', array_fill(0, count($steps), '?'));
        $first = array();
        foreach (DB::rows("SELECT h.visit_id, h.path, MIN(h.id) f FROM web_hits h JOIN web_visits v ON v.id = h.visit_id WHERE $w AND h.path IN ($in) GROUP BY h.visit_id, h.path LIMIT 300000", array_merge($p, $steps)) as $r) {
            $first[(int) $r['visit_id']][$r['path']] = (int) $r['f'];
        }
        $conv = array();
        foreach (array_chunk(array_keys($first), 5000) as $ids) {
            foreach (DB::col('SELECT DISTINCT visit_id FROM web_events WHERE visit_id IN (' . implode(',', array_map('intval', $ids)) . ')') as $id) {
                $conv[(int) $id] = true;
            }
        }
        $count = array_fill(0, count($steps) + 1, 0);
        foreach ($first as $id => $seen) {
            $last = 0;
            foreach ($steps as $i => $s) {
                if (!isset($seen[$s]) || $seen[$s] < $last) {
                    continue 2;
                }
                $last = $seen[$s];
                $count[$i]++;
                if ($i === count($steps) - 1 && isset($conv[$id])) {
                    $count[$i + 1]++;
                }
            }
        }
        $out = array();
        foreach ($steps as $i => $s) {
            $out[] = array($s, $count[$i]);
        }
        $out[] = array('Conversión', $count[count($steps)]);
        return $out;
    }

    public static function bot_stats($from, $to, $site = '')
    {
        $w = 'day BETWEEN ? AND ?' . ($site !== '' ? ' AND site IN (?, ?)' : '');
        $p = array_merge(array($from, $to), self::hosts($site));
        $kinds = array();
        foreach (DB::rows("SELECT kind, SUM(hits) n FROM web_bots WHERE $w GROUP BY kind", $p) as $r) {
            $kinds[$r['kind']] = (int) $r['n'];
        }
        $why = array();
        foreach (DB::rows("SELECT bot, COUNT(*) n FROM web_visits WHERE $w AND bot > 0 GROUP BY bot", $p) as $r) {
            $why[(int) $r['bot']] = (int) $r['n'];
        }
        $d = DB::row("SELECT COALESCE(SUM(visits), 0) people, COALESCE(SUM(sus_visits), 0) sus FROM web_days WHERE $w", $p) ?: array();
        return array('known' => array_sum($kinds), 'kinds' => $kinds, 'why' => $why, 'people' => (int) ($d['people'] ?? 0), 'sus' => (int) ($d['sus'] ?? 0),
            'top' => DB::rows("SELECT name, kind, SUM(hits) n, COUNT(DISTINCT day) days, MAX(last_at) last FROM web_bots WHERE $w GROUP BY name, kind ORDER BY n DESC LIMIT 8", $p));
    }

    private static function bot_field($site)
    {
        $o = '<div class="field"><span class="label" id="bots-l">Robots</span><div class="bot-seg" role="radiogroup" aria-labelledby="bots-l">';
        foreach (array('humanos' => 'Solo personas', 'todo' => 'Incluir sospechosos', 'sus' => 'Solo sospechosos') as $k => $l) {
            $o .= '<label><input type="radio" name="robots" value="' . $k . '"' . (self::$mode === $k ? ' checked' : '') . ' data-autosubmit> ' . $l . '</label>';
        }
        return $o . '</div></div>';
    }

    /** «Web», al lado del periodo: todas o una (con y sin www juntas). */
    private static function site_field(array $sites, $site)
    {
        if (!$sites) {
            return '';
        }
        return '<div class="field"><label for="web">Web</label>' . UI::select('web', array('' => 'Todas') + array_combine($sites, $sites), $site, 'id="web" data-autosubmit') . '</div>';
    }

    private static function bot_note(array $B)
    {
        if (!$B['known'] && !$B['sus']) {
            return null;
        }
        $sus = $B['sus'] === 1 ? '1 visita sospechosa' : UI::n($B['sus']) . ' visitas sospechosas';
        $t = array(
            'humanos' => 'Cifras de personas: apartadas <b>' . $sus . '</b> y ' . UI::n($B['known']) . ' páginas pedidas por robots conocidos.',
            'todo' => 'Las cifras incluyen <b>' . $sus . '</b>: el rebote y el tiempo medio salen peor de lo que son.',
            'sus' => 'Ves solo las visitas sospechosas: sirve para comprobar que el filtro no aparta a personas.',
        )[self::$mode];
        $short = array(
            'humanos' => '<b>' . UI::n($B['sus']) . '</b> sospechosas y ' . UI::n($B['known']) . ' páginas de robots apartadas',
            'todo' => 'Incluye <b>' . $sus . '</b>',
            'sus' => 'Solo visitas sospechosas',
        )[self::$mode];
        return array('short' => $short, 'full' => $t);
    }

    private static function bot_card(array $B)
    {
        $o = '<div class="card" id="robots"><h2>Robots filtrados</h2><p class="muted">Los robots no cuentan nunca en las cifras de personas. Los conocidos (Google, las redes sociales, las herramientas de IA…) se reconocen por su nombre y se descartan al llegar: de ellos solo se guarda su nombre y cuántas páginas piden cada día. Los sospechosos dicen ser un navegador pero se comportan como un robot: se apartan salvo que elijas incluirlos.</p>';
        if (!$B['known'] && !$B['sus']) {
            return $o . '<p class="empty">Ningún robot en este periodo.</p></div>';
        }
        $all = $B['people'] + $B['sus'];
        $o .= '<div class="kpis">' . UI::kpi('Páginas pedidas por robots conocidos', UI::n($B['known']), 'Descartadas al llegar')
            . UI::kpi('Visitas sospechosas apartadas', UI::n($B['sus']), $all ? 'El ' . UI::pct($B['sus'], $all) . ' del tráfico que parecía de personas' : '')
            . UI::kpi('Visitas de personas', UI::n($B['people']), 'Las de las cifras') . '</div>';
        $kinds = array();
        foreach (self::BOT_KINDS as $k => $l) {
            if (!empty($B['kinds'][$k])) {
                $kinds[] = array($l, $B['kinds'][$k]);
            }
        }
        if ($B['sus']) {
            $kinds[] = array('Visitas sospechosas', $B['sus']);
        }
        $why = '';
        foreach (self::BOT_WHY as $k => $x) {
            if (!empty($B['why'][$k])) {
                $why .= '<li><b>' . $x[0] . '</b> · ' . UI::n($B['why'][$k]) . '<br><small>' . $x[1] . '</small></li>';
            }
        }
        $o .= '<div class="two"><div><h3>Por tipo</h3>' . UI::hbars($kinds) . '</div><div><h3>Por qué son sospechosas</h3>'
            . ($why !== '' ? '<ul class="bot-why">' . $why . '</ul>' : '<p class="empty">Ninguna visita sospechosa en este periodo.</p>') . '</div></div>';
        if ($B['top']) {
            $o .= '<h3>Robots conocidos más activos</h3>' . UI::table(array('Robot', 'Tipo', 'Páginas', 'Días', 'Última vez'), array_map(function ($r) {
                return array(h($r['name']), '<span class="bot-tag">' . h(self::BOT_KINDS[$r['kind']] ?? 'Otros robots') . '</span>', UI::n($r['n']), UI::n($r['days']),
                    $r['last'] ? date('d/m H:i', strtotime($r['last'])) : '–');
            }, $B['top']));
        }
        return $o . '</div>';
    }

    /* ============================================================ pantalla */

    public static function device_name($k)
    {
        return array('d' => 'Ordenador', 'm' => 'Móvil', 't' => 'Tablet')[$k] ?? 'Otro';
    }

    public static function country_name($cc)
    {
        static $names = null;
        if ($cc === '') {
            return 'Desconocido';
        }
        if ($names === null) {
            $names = require __DIR__ . '/countries.php';
        }
        return $names[$cc] ?? $cc;
    }

    /** El código para pegar en la web. */
    public static function snippet()
    {
        return '<script src="' . base_url() . '/visitas.js" defer></script>';
    }

    /** POST de la pantalla: el embudo o «Autorizar» una web del estado del código. */
    public static function post()
    {
        if (post('accion') === 'embudo') {
            $steps = array_slice(array_values(array_filter(array_map(array(self::class, 'path'), preg_split('/[\r\n,]+/', post('funnel'))), 'strlen')), 0, 5);
            Settings::set('funnel', $steps);
            Admin::flash($steps ? 'Embudo guardado.' : 'Embudo quitado.');
        } elseif (post('accion') === 'autorizar') {
            $add = parse_origins(post('origin'));
            if ($add) {
                Settings::set('origins', implode("\n", array_values(array_unique(array_merge(parse_origins((string) Settings::get('origins', '')), $add)))));
                $d = Settings::get('diag');
                if (is_array($d)) {
                    unset($d['r']['origin']);
                    Settings::set('diag', $d);
                }
                Admin::flash($add[0] . ' autorizada: sus visitas se cuentan desde ahora.');
            }
        }
        redirect('/');
    }

    /** La pantalla de las visitas: [html, botones de arriba]. */
    public static function screen()
    {
        Web::retention();
        $sites = self::sites();
        $site = in_array(self::bare(get('web')), $sites, true) ? self::bare(get('web')) : '';
        self::mode(get('robots'));
        if (get('ahora') !== '') {
            $L = self::live($site);
            json_out(array('n' => $L['n'], 'html' => self::live_list($L)));
        }
        list($p, $from, $to, $a, $b) = UI::period();
        $x = self::totals($from, $to, $site);
        $y = self::totals($a, $b, $site);
        $keep = array('p' => $p) + ($p === 'custom' ? array('desde' => $from, 'hasta' => $to) : array()) + (self::$mode !== 'humanos' ? array('robots' => self::$mode) : array());
        if (get('exportar') !== '') {
            $rows = array(array('Página', 'Vistas', 'Entradas', 'Tiempo medio (s)'));
            foreach (self::pages($from, $to, $site) as $r) {
                $rows[] = array($r['path'], (int) $r['views'], (int) $r['entries'], $r['secs'] === null ? '' : round($r['secs']));
            }
            UI::csv('visitas', $rows);
        }
        $T = self::trend($from, $to, $site);
        $P = self::trend($a, $b, $site);
        $L = self::live($site);
        $pad = function ($s) use ($T) { return array_slice(array_pad($s, count($T['labels']), 0), 0, count($T['labels'])); };
        $q = function (array $add) use ($keep) { return self::BASE . '?' . h(http_build_query($keep + $add)); };
        $B = self::bot_stats($from, $to, $site);
        $o = UI::filter(self::BASE, $p, $from, $to, self::bot_field($site), self::site_field($sites, $site));
        $o .= self::status_card(self::bot_note($B));
        $bounceCmp = $x['bounce'] !== null && $y['bounce'] !== null ? '<div class="d">' . ($x['bounce'] > $y['bounce'] ? '+' : '') . UI::n($x['bounce'] - $y['bounce'], 1) . ' puntos (antes ' . UI::n($y['bounce'], 1) . ' %)</div>' : '';
        $o .= '<div class="kpis">'
            . '<div class="kpi web-live" data-web-live="' . $q(array('ahora' => 1) + ($site !== '' ? array('web' => $site) : array())) . '"><div class="v"><span class="web-dot" aria-hidden="true"></span><span data-live-n>' . UI::n($L['n']) . '</span></div><div class="l">Ahora en la web</div><div class="s">Actividad en los últimos ' . self::LIVE_MIN . ' minutos</div></div>'
            . UI::kpi('Visitas', UI::n($x['visits']), UI::n($x['views']) . ' páginas vistas', UI::delta($x['visits'], $y['visits']), $T['visits'])
            . UI::kpi('Visitantes únicos', UI::n($x['visitors']), 'Suma de los de cada día', UI::delta($x['visitors'], $y['visitors']), $T['visitors'])
            . UI::kpi('Rebote', $x['bounce'] === null ? '–' : UI::n($x['bounce'], 1) . ' %', 'Visitas que solo ven una página', $bounceCmp)
            . UI::kpi('Tiempo medio por visita', self::secs($x['avg']), $x['ppv'] === null ? '' : UI::n($x['ppv'], 1) . ' páginas por visita', UI::delta($x['avg'] === null ? null : round($x['avg']), $y['avg'] === null ? null : round($y['avg'])))
            . UI::kpi('Conversiones', UI::n($x['conversions']), UI::pct($x['conversions'], $x['visits']) . ' de las visitas', UI::delta($x['conversions'], $y['conversions']), $T['conversions'])
            . '</div>';
        $o .= '<div class="card"><h2>Visitas y visitantes</h2><p class="muted">La línea discontinua son las visitas del periodo anterior.</p>'
            . UI::chart('line', $T['labels'], array(array('name' => 'Visitas', 'data' => $T['visits'], 'color' => 1), array('name' => 'Visitantes únicos', 'data' => $T['visitors'], 'color' => 2),
                array('name' => 'Periodo anterior', 'data' => $pad($P['visits']), 'color' => 'muted', 'dash' => true)), 'Visitas y visitantes por día', array('h' => 220)) . '</div>';
        // ahora mismo y embudo
        $F = self::funnel($from, $to, $site);
        $top = $F ? max(1, $F[0][1]) : 1;
        $o .= '<div class="two"><div class="card"><h2>En este momento</h2><div data-live-list>' . self::live_list($L) . '</div></div>'
            . '<div class="card"><h2>Embudo</h2>' . ($F ? '<p class="muted">De las visitas que entran en el primer paso, cuántas siguen, en ese orden.</p>'
                . UI::hbars(array_map(function ($s) use ($top) { return array($s[0], $s[1], UI::n($s[1]) . ' · ' . round($s[1] / $top * 100) . ' %'); }, $F))
                : '<p class="empty">Elige las páginas del embudo (por ejemplo, la portada, los productos y el contacto) para ver cuántas visitas llegan hasta el final.</p>')
            . '<details><summary>Cambiar los pasos</summary><form method="post">' . Admin::csrf_field() . '<input type="hidden" name="accion" value="embudo">'
            . '<div class="field"><label for="funnel">Páginas, en orden</label><textarea id="funnel" name="funnel" rows="4" placeholder="/' . "\n/productos\n/contacto" . '">' . h(implode("\n", self::steps())) . '</textarea><small>Una por línea, hasta 5. Al final se añade «Conversión».</small></div>'
            . '<button class="btn btn-primary btn-sm">Guardar</button></form></details></div></div>';
        // páginas y fuentes
        $pages = self::pages($from, $to, $site);
        $src = self::by('source', $from, $to, $site);
        $camp = self::campaigns($from, $to, $site);
        $o .= '<div class="card"><h2>Páginas más vistas</h2>' . UI::table(array('Página', 'Vistas', 'Tiempo medio', 'Entradas', 'Rebote'), array_map(function ($r) {
                return array(h($r['path']), UI::n($r['views']), self::secs($r['secs']), UI::n($r['entries']), $r['bounce'] === null ? '–' : UI::n($r['bounce']) . ' %');
            }, $pages)) . '</div>'
            . '<div class="two"><div class="card"><h2>De dónde llegan</h2>' . UI::hbars(array_map(function ($r) { return array($r['k'] !== '' ? $r['k'] : 'Directo', (int) $r['n']); }, $src)) . '</div>'
            . '<div class="card"><h2>Campañas (UTM)</h2>' . ($camp ? UI::table(array('Campaña', 'Fuente / medio', 'Visitas', 'Conversiones'), array_map(function ($r) {
                return array(h($r['utm_campaign'] !== '' ? $r['utm_campaign'] : '–'), h(trim($r['utm_source'] . ($r['utm_medium'] !== '' ? ' / ' . $r['utm_medium'] : ''))), UI::n($r['n']), UI::n($r['c']));
            }, $camp)) : '<p class="empty">Ninguna visita con utm_source o utm_campaign en este periodo.</p>') . '</div></div>';
        // dispositivo, navegador, sistema y conversiones
        $tot = max(1, $x['visits'] ?: array_sum(array_column(self::by('device', $from, $to, $site), 'n')));
        $share = function (array $rows, $name) use ($tot) { return array_map(function ($r) use ($name, $tot) { return array($name($r['k']), (int) $r['n'], UI::n($r['n'] / $tot * 100) . ' %'); }, $rows); };
        $same = function ($k) { return $k !== '' ? $k : 'Desconocido'; };
        $o .= '<div class="two"><div class="card"><h2>Dispositivo, navegador y sistema</h2>' . UI::hbars($share(self::by('device', $from, $to, $site), array(self::class, 'device_name')))
            . '<h3>Navegador</h3>' . UI::hbars($share(self::by('browser', $from, $to, $site, 6), $same))
            . '<h3>Sistema</h3>' . UI::hbars($share(self::by('os', $from, $to, $site, 6), $same)) . '</div>';
        $o .= '<div class="card"><h2>Conversiones desde la web</h2><p class="muted">Chats abiertos, formularios enviados (Contact Form 7, WPForms, Gravity Forms…) y las conversiones que marques tú con <code>bzaConversion(\'Nombre\')</code>.</p>'
            . UI::hbars(array_map(function ($r) { return array(self::KINDS[$r['kind']] . ($r['label'] !== '' ? ': ' . $r['label'] : ''), (int) $r['n']); }, self::conversions($from, $to, $site))) . '</div></div>';
        // el mapa de países, las horas y los robots
        $C = self::by('country', $from, $to, $site, 300);
        $o .= '<div class="card"><h2>Visitas por país</h2><div class="wm-wrap">' . self::map_html($C, $tot)
            . '<div class="wm-list">' . UI::hbars($share(array_slice($C, 0, 10), array(self::class, 'country_name'))) . '</div></div></div>'
            . '<div class="card"><h2>Horas y días con más visitas</h2>' . self::heat_html(self::heat($from, $to, $site)) . '</div>'
            . self::bot_card($B);
        $exp = self::BASE . '?' . h(http_build_query($keep + ($site !== '' ? array('web' => $site) : array()) + array('exportar' => 1)));
        return array($o, '<a class="btn btn-secondary" href="' . $exp . '">Exportar</a>');
    }

    /** Mapa del mundo: cada país del color de la marca, más oscuro cuantas más visitas (raíz cuadrada). */
    public static function map_html(array $rows, $tot)
    {
        $paths = require __DIR__ . '/world-map.php';
        $n = array();
        foreach ($rows as $r) {
            if ($r['k'] !== '' && isset($paths[$r['k']])) {
                $n[$r['k']] = (int) $r['n'];
            }
        }
        $max = $n ? max($n) : 0;
        $o = '';
        foreach ($paths as $cc => $d) {
            $v = $n[$cc] ?? 0;
            $lvl = $v && $max ? max(1, (int) ceil(sqrt($v / $max) * 5)) : 0; // 1 (pocas) a 5 (las que más)
            $tip = self::country_name($cc) . ($v ? ': ' . ($v === 1 ? '1 visita' : UI::n($v) . ' visitas') . ' (' . UI::n($v / max(1, $tot) * 100) . ' %)' : ': sin visitas');
            $o .= '<path class="wm-' . $lvl . '" d="' . $d . '"><title>' . h($tip) . '</title></path>';
        }
        $unk = 0;
        foreach ($rows as $r) {
            if (!isset($n[$r['k']])) {
                $unk += (int) $r['n'];
            }
        }
        return '<figure class="wm"><svg viewBox="0 0 1000 394" role="img" aria-label="Mapa del mundo con las visitas de cada país">' . $o . '</svg>'
            . '<figcaption><span class="wm-leg"><span>Menos</span>' . implode('', array_map(function ($i) { return '<i class="wm-' . $i . '"></i>'; }, range(1, 5))) . '<span>Más</span></span>'
            . ($unk ? '<span class="muted">' . UI::n($unk) . ' visitas sin país conocido</span>' : '') . '</figcaption></figure>';
    }

    public static function secs($s)
    {
        if ($s === null) {
            return '–';
        }
        $s = (int) round($s);
        return $s < 60 ? $s . ' s' : intdiv($s, 60) . ' min ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . ' s';
    }

    private static function live_list(array $L)
    {
        return $L['pages'] ? UI::hbars(array_map(function ($r) { return array($r['path'], (int) $r['n']); }, $L['pages'])) : '<p class="empty">Nadie en la web ahora mismo.</p>';
    }

    private static function heat_html(array $H)
    {
        $max = max(1, max(array_map('max', $H)));
        $days = array('Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom');
        $o = '<div class="web-heat" role="table" aria-label="Visitas por día de la semana y hora">';
        foreach ($H as $d => $hours) {
            $o .= '<div class="web-heat-r" role="row"><span role="rowheader">' . $days[$d] . '</span>';
            foreach ($hours as $hr => $n) {
                $o .= '<i role="cell" title="' . $days[$d] . ' ' . $hr . ' h: ' . $n . '" style="opacity:' . ($n ? round(0.12 + 0.88 * $n / $max, 2) : 0.05) . '"></i>';
            }
            $o .= '</div>';
        }
        $o .= '<div class="web-heat-r web-heat-h" aria-hidden="true"><span></span>';
        for ($hr = 0; $hr < 24; $hr++) {
            $o .= '<b>' . ($hr % 3 === 0 ? $hr : '') . '</b>';
        }
        return $o . '</div></div>';
    }
}
