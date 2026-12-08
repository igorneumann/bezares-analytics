<?php
/**
 * «Comprobar»: descarga una página de una web autorizada (como un visitante sin sesión) y mira si lleva el código de
 * seguimiento (del plugin de WordPress, el cargador de Complianz o puesto a mano), si apunta a este servidor y cuándo
 * llegó la última visita de esa web. Solo webs autorizadas, sin seguir redirecciones a otras webs ni a direcciones internas.
 */
class Check
{
    const TIMEOUT = 10;
    const MAX_BYTES = 3145728; // 3 MB de HTML como mucho

    /** [estado global ok|warn|bad, url comprobada, [[estado, título, detalle html], …]] */
    public static function run($url)
    {
        $items = array();
        $add = function ($s, $title, $detail = '') use (&$items) { $items[] = array($s, $title, $detail); };
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        if (Web::site_of((string) preg_replace('#^(https?://[^/?\#]+).*$#i', '$1', $url)) === '') {
            $add('bad', 'Esa web no está entre las autorizadas', 'Solo se pueden comprobar las webs de <a href="/settings">Configuración</a>.');
            return array('bad', $url, $items);
        }
        $page = self::fetch($url, $err);
        if (!$page) {
            $add('bad', 'No se ha podido abrir la página', h($err));
            return array('bad', $url, $items);
        }
        $url = $page['url'];
        if ($page['code'] !== 200) {
            $add('bad', 'La página responde con el código ' . $page['code'], 'Prueba con la portada o con otra página que se vea en el navegador.');
            return array('bad', $url, $items);
        }
        $add('ok', 'La página se abre', h($url) . ($page['redirects'] ? ' <span class="muted">(después de ' . $page['redirects'] . ' redirección' . ($page['redirects'] > 1 ? 'es' : '') . ')</span>' : ''));
        $html = $page['body'];
        $base = strtolower((string) parse_url(base_url(), PHP_URL_HOST));

        // 1. El código: plugin (data-bzcw), cargador de Complianz o a mano (cualquier …/visitas.js)
        $how = '';
        $src = '';
        $ver = '';
        foreach (self::scripts($html) as $s) {
            list($attrs, $inline) = $s;
            $a = self::attrs($attrs);
            if (($a['data-bzcw'] ?? '') === 'analytics-consent' && preg_match('#u\s*=\s*"((?:[^"\\\\]|\\\\.)*visitas\.js)"#', $inline, $m)) {
                $how = 'consent';
                $src = stripcslashes($m[1]);
                $ver = $a['data-v'] ?? '';
                break;
            }
            if (isset($a['src']) && preg_match('#/visitas\.js(\?|$)#', $a['src'])) {
                $how = ($a['data-bzcw'] ?? '') === 'analytics' ? 'plugin' : 'manual';
                $src = $a['src'];
                $ver = $a['data-v'] ?? '';
                if ($how === 'plugin') {
                    break;
                }
            }
        }
        $chat = (bool) preg_match('#<script[^>]+src="https://[^"]+/widget\.js[^"]*"[^>]*data-position#i', $html);
        $complianz = stripos($html, 'complianz') !== false || stripos($html, 'cmplz') !== false;
        $cache = self::cache_plugin($html);
        if ($how === '') {
            $why = array();
            if ($chat) {
                $why[] = 'Sí está el chat de Bezares Chat: el plugin está activo, pero es anterior a la versión 1.2.0 o tiene desmarcada «Contar las visitas en Bezares Analytics» (Ajustes → Bezares Chat).';
            } else {
                $why[] = 'Tampoco está el chat de Bezares Chat: el plugin <b>Bezares Chat Widget</b> no está instalado o no está activo.';
            }
            if ($cache) {
                $why[] = 'La web usa ' . h($cache) . ': después de instalar o cambiar el plugin, vacía la caché.';
            }
            $add('bad', 'No se encuentra el código de seguimiento en la página', implode('<br>', $why));
            return array('bad', $url, $items);
        }
        $what = array('plugin' => 'el plugin Bezares Chat Widget', 'consent' => 'el plugin Bezares Chat Widget, esperando al consentimiento de Complianz', 'manual' => 'a mano: no viene del plugin')[$how];
        $add('ok', 'El código está en la página', ($how === 'manual' ? 'Puesto ' : 'Lo pone ') . $what . '.' . ($how !== 'manual' ? ' Versión del plugin: <b>' . h($ver !== '' ? $ver : '1.2.0') . '</b>.' : ''));

        // 2. ¿Apunta a este servidor?
        $host = strtolower((string) parse_url($src, PHP_URL_HOST));
        if ($host !== '' && $host !== $base) {
            $add('bad', 'El código manda las visitas a otro servidor', 'Apunta a <code>' . h($host) . '</code> y este es <code>' . h($base) . '</code>. ' . ($how === 'manual' ? 'Cambia el código por el de esta página.' : 'Cambia «Servidor de analítica» en Ajustes → Bezares Chat.'));
        } else {
            $add('ok', 'Manda las visitas a este servidor', '<code>' . h($src) . '</code>');
        }

        // 3. Consentimiento
        if ($how === 'consent') {
            $add('warn', 'Solo se cuenta a quien acepta las estadísticas en el aviso de cookies', 'Es lo esperado con Complianz. Para probarlo, abre la web en una ventana privada y acepta las estadísticas.');
        } elseif ($complianz && $how === 'plugin') {
            $add('ok', 'Complianz está activo y el plugin cuenta siempre', 'Has elegido «Contar siempre» (no usa cookies). Si prefieres esperar al consentimiento, cámbialo en Ajustes → Bezares Chat.');
        } elseif ($complianz && $how === 'manual') {
            $add('warn', 'Complianz está activo, pero el código puesto a mano no espera al consentimiento', 'Mejor quitarlo y usar el plugin Bezares Chat Widget, que sí lo espera.');
        }
        if ($how === 'manual' && $chat) {
            $add('warn', 'El chat viene del plugin, pero el código de visitas está puesto a mano', 'Puede contar dos veces si además marcas «Contar las visitas» en el plugin. Deja solo uno.');
        }

        // 4. ¿Llegan visitas?
        list($ok, $title, $detail) = self::received((string) parse_url($url, PHP_URL_HOST));
        $add($ok, $title, $detail);

        $worst = 'ok';
        foreach ($items as $i) {
            if ($i[0] === 'bad') {
                $worst = 'bad';
            } elseif ($i[0] === 'warn' && $worst === 'ok') {
                $worst = 'warn';
            }
        }
        return array($worst, $url, $items);
    }

    /** Las visitas recibidas de esa web: [estado, título, detalle]. */
    private static function received($host)
    {
        $bare = preg_replace('/^www\./', '', strtolower($host));
        $sites = array($bare, 'www.' . $bare);
        $last = DB::val('SELECT MAX(last_at) FROM web_visits WHERE site IN (?, ?)', $sites);
        $day = (int) DB::val('SELECT COUNT(*) FROM web_visits WHERE site IN (?, ?) AND last_at >= ?', array_merge($sites, array(date('Y-m-d H:i:s', time() - 86400))));
        $bots = (int) DB::val('SELECT COALESCE(SUM(hits), 0) FROM web_bots WHERE site IN (?, ?) AND day >= ?', array_merge($sites, array(date('Y-m-d', time() - 86400))));
        if (!$last) {
            return array('warn', 'Todavía no ha llegado ninguna visita de esta web',
                'Abre la web en una ventana privada (sin sesión de WordPress: quien edita la web no cuenta), acepta las estadísticas si sale el aviso de cookies y vuelve a comprobar. Si el navegador tiene «No rastrear» activado, tampoco cuenta.'
                . ($bots ? ' Sí han llegado ' . UI::n($bots) . ' páginas pedidas por robots en las últimas 24 horas: el código funciona.' : ''));
        }
        $ts = strtotime($last);
        $txt = 'Última visita: ' . h(Web::ago($ts)) . ' · ' . ($day === 1 ? '1 visita' : UI::n($day) . ' visitas') . ' en las últimas 24 horas.';
        return $ts >= time() - 86400 ? array('ok', 'Llegan visitas', $txt) : array('warn', 'Hace más de un día que no llega ninguna visita', $txt . ' Si la web tiene visitas, revisa que el plugin siga activo y vacía la caché.');
    }

    /** Las etiquetas <script> de la página: [[atributos, contenido], …]. */
    private static function scripts($html)
    {
        preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER);
        return array_map(function ($x) { return array($x[1], $x[2]); }, $m);
    }

    private static function attrs($s)
    {
        preg_match_all('#([a-z][a-z0-9_:-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $s, $m, PREG_SET_ORDER);
        $o = array();
        foreach ($m as $x) {
            $o[strtolower($x[1])] = html_entity_decode($x[3] !== '' ? $x[3] : (($x[4] ?? '') !== '' ? $x[4] : ($x[5] ?? '')), ENT_QUOTES);
        }
        return $o;
    }

    /** Nombre del plugin de caché que se nota en la página (para recordar vaciarla), o ''. */
    private static function cache_plugin($html)
    {
        foreach (array('WP Rocket' => '/wp-rocket|WP Rocket/i', 'LiteSpeed Cache' => '/litespeed/i', 'W3 Total Cache' => '/W3 Total Cache/i', 'WP Super Cache' => '/WP-Super-Cache|WP Super Cache/i',
            'Autoptimize' => '/autoptimize/i', 'WP Fastest Cache' => '/WP Fastest Cache/i', 'SiteGround Optimizer' => '/sg-optimizer|siteground/i', 'Cloudflare' => '/cdn-cgi\//i') as $n => $re) {
            if (preg_match($re, $html)) {
                return $n;
            }
        }
        return '';
    }

    /**
     * Descarga la página siguiendo como mucho 3 redirecciones, solo dentro de las webs autorizadas y nunca a direcciones
     * internas (salvo en pruebas en local, con force_https desactivado). ['code', 'url', 'body', 'redirects'] o null.
     */
    private static function fetch($url, &$err)
    {
        $err = '';
        for ($i = 0; $i <= 3; $i++) {
            $p = parse_url($url);
            $host = strtolower($p['host'] ?? '');
            if ($host === '' || !in_array(strtolower($p['scheme'] ?? ''), array('http', 'https'), true) || isset($p['user'])) {
                $err = 'Dirección no válida.';
                return null;
            }
            if ($i && Web::site_of($p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '')) === '') {
                $err = 'La página redirige a ' . $host . ', que no está entre las webs autorizadas.';
                return null;
            }
            $ips = self::resolve(trim($host, '[]'));
            if (!$ips) {
                $err = 'No se encuentra el dominio ' . $host . '.';
                return null;
            }
            if (cfg('force_https', true)) {
                foreach ($ips as $ip) {
                    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        $err = 'El dominio ' . $host . ' apunta a una dirección interna: no se comprueba.';
                        return null;
                    }
                }
            }
            $r = null;
            foreach (array_slice($ips, 0, 4) as $ip) { // IPv4 e IPv6: la primera que conteste
                if ($r = self::get($url, $ip, $err)) {
                    break;
                }
            }
            if (!$r) {
                return null;
            }
            if ($r['code'] >= 300 && $r['code'] < 400 && $r['location'] !== '') {
                $url = self::absolute($r['location'], $url);
                continue;
            }
            return array('code' => $r['code'], 'url' => $url, 'body' => $r['body'], 'redirects' => $i);
        }
        $err = 'Demasiadas redirecciones.';
        return null;
    }

    /** Las IP del dominio, IPv4 e IPv6 (solo IPv6 también vale). */
    private static function resolve($host)
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return array($host);
        }
        $ips = gethostbynamel($host) ?: array();
        if (function_exists('dns_get_record') && $host !== 'localhost') {
            foreach ((array) @dns_get_record($host, DNS_AAAA) as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = $r['ipv6'];
                }
            }
        }
        if ($host === 'localhost') {
            $ips[] = '::1';
        }
        return array_values(array_unique($ips));
    }

    private static function absolute($loc, $base)
    {
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }
        $p = parse_url($base);
        $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        return $loc !== '' && $loc[0] === '/' ? $root . $loc : $root . rtrim(dirname($p['path'] ?? '/'), '/') . '/' . $loc;
    }

    /** Una petición GET sin seguir redirecciones, a la IP ya comprobada (curl) o con file_get_contents si no hay curl. */
    private static function get($url, $ip, &$err)
    {
        $ua = 'Mozilla/5.0 (compatible; BezaresAnalytics-Check/' . BZA_VERSION . '; +' . base_url() . ')';
        if (function_exists('curl_init')) {
            $p = parse_url($url);
            $port = (int) ($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
            $body = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RESOLVE => array($p['host'] . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)), // a la IP comprobada, no a otra
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false, CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_USERAGENT => $ua,
                CURLOPT_HTTPHEADER => array('Accept: text/html', 'Accept-Language: es-ES,es;q=0.9'), CURLOPT_ENCODING => '',
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body) {
                    $body .= $chunk;
                    return strlen($body) > self::MAX_BYTES ? 0 : strlen($chunk);
                },
            ));
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $loc = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $e = curl_errno($ch) && strlen($body) <= self::MAX_BYTES ? curl_error($ch) : '';
            curl_close($ch);
            if (!$code) {
                $err = 'No responde: ' . $e;
                return null;
            }
            return array('code' => $code, 'location' => $loc, 'body' => $body);
        }
        $ctx = stream_context_create(array('http' => array('method' => 'GET', 'follow_location' => 0, 'timeout' => self::TIMEOUT, 'ignore_errors' => true,
            'header' => "User-Agent: $ua\r\nAccept: text/html\r\n")));
        $body = @file_get_contents($url, false, $ctx, 0, self::MAX_BYTES);
        $hdrs = isset($http_response_header) ? $http_response_header : array();
        if ($body === false && !$hdrs) {
            $err = 'No responde.';
            return null;
        }
        $code = 0;
        $loc = '';
        foreach ($hdrs as $hd) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hd, $m)) {
                $code = (int) $m[1];
            } elseif (stripos($hd, 'Location:') === 0) {
                $loc = trim(substr($hd, 9));
            }
        }
        return array('code' => $code, 'location' => $loc, 'body' => (string) $body);
    }

    /** El resultado, para la página «Instalar». */
    public static function html(array $r)
    {
        list($worst, $url, $items) = $r;
        $head = array('ok' => array('alert-ok', '✓ Todo en orden'), 'warn' => array('alert-warn', '⚠️ Instalado, con avisos'), 'bad' => array('alert-bad', '✗ No funciona'))[$worst];
        $o = '<div class="card check-res" id="resultado"><h2>Comprobación de ' . h(preg_replace('#^https?://#', '', $url)) . '</h2><div class="alert ' . $head[0] . '">' . $head[1] . '</div><ul class="checks">';
        foreach ($items as $i) {
            $o .= '<li class="ck-' . $i[0] . '"><span class="ck-i" aria-hidden="true">' . array('ok' => '✓', 'warn' => '!', 'bad' => '✗')[$i[0]] . '</span><div><b>' . h($i[1]) . '</b>' . ($i[2] !== '' ? '<br><small>' . $i[2] . '</small>' : '') . '</div></li>';
        }
        return $o . '</ul></div>';
    }
}
