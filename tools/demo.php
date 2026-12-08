<?php
/**
 * Datos de prueba: 120 días de visitas de ejemplo para www.bezares.com (BORRA las visitas que haya).
 * Uso (en local, con db_driver sqlite): php tools/demo.php
 */
if (PHP_SAPI !== 'cli') {
    exit("Solo desde la línea de órdenes.
");
}
require dirname(__DIR__) . '/app/bootstrap.php';
DB::ensure_schema();

class Demo
{
    public static function seed($now)
    {
        foreach (array('web_hits', 'web_events', 'web_visits', 'web_days', 'web_bots') as $tb) {
            DB::exec('DELETE FROM ' . $tb);
        }
        $site = 'www.bezares.com';
        Settings::set('funnel', array('/', '/productos', '/productos/hornos', '/contacto'));
        mt_srand(20261205);
        $pages = array('/' => 30, '/productos' => 14, '/productos/hornos' => 9, '/productos/cubetas' => 7, '/proyectos' => 8, '/productos/hornos/convector' => 10, '/blog' => 4, '/blog/cocina-profesional' => 6, '/en/products' => 5, '/contacto' => 5, '/empresa' => 2);
        $pick = function (array $w) {
            $r = mt_rand(1, array_sum($w));
            foreach ($w as $k => $n) {
                if (($r -= $n) <= 0) {
                    return $k;
                }
            }
            return key($w);
        };
        // [fuente, referencia, utm_source, utm_medium, utm_campaign] => peso
        $src = array(array('Google', 'www.google.com', '', '', '', 40), array('', '', '', '', '', 24), array('LinkedIn', 'www.linkedin.com', '', '', '', 7), array('Instagram', 'l.instagram.com', '', '', '', 6),
            array('Facebook', 'm.facebook.com', '', '', '', 4), array('Bing', 'www.bing.com', '', '', '', 3), array('', '', 'newsletter', 'email', 'boletin-noviembre', 6),
            array('Google', 'www.google.com', 'google', 'cpc', 'hornos-convectores', 6), array('ChatGPT', 'chatgpt.com', '', '', '', 2), array('directorio-pymes.example', 'directorio-pymes.example', '', '', '', 2));
        $sw = array_map(function ($s) { return $s[5]; }, $src);
        $countries = array('ES' => 82, 'PT' => 5, 'MX' => 4, 'AR' => 2, 'FR' => 2, 'GB' => 2, 'US' => 3);
        $browsers = array('d' => array('Chrome' => 62, 'Edge' => 16, 'Safari' => 12, 'Firefox' => 10), 'm' => array('Chrome' => 52, 'Safari' => 40, 'Samsung Internet' => 8), 't' => array('Safari' => 70, 'Chrome' => 30));
        $os = array('d' => array('Windows' => 70, 'macOS' => 26, 'Linux' => 4), 'm' => array('Android' => 55, 'iOS' => 45), 't' => array('iOS' => 75, 'Android' => 25));
        $V = $H = $E = $D = $BT = array();
        $vid = 0;
        $hid = 0;
        $lang = 'es';
        $labels = array('form' => 'contacto', 'cita' => '', 'chat' => '', 'custom' => 'Descarga del catálogo');
        for ($back = 119; $back >= 0; $back--) {
            $day = date('Y-m-d', $now - $back * 86400);
            $dow = (int) date('N', strtotime($day));
            $n = (int) round((55 + (119 - $back) * 0.35) * ($dow >= 6 ? 0.5 : ($dow === 1 ? 1.15 : 1)) * (0.8 + mt_rand(0, 40) / 100));
            if ($back === 0) {
                $n = (int) round($n * min(1, (date('G', $now) + 1) / 20));
            }
            $tot = array('visits' => 0, 'visitors' => 0, 'views' => 0, 'bounces' => 0, 'secs' => 0, 'conversions' => 0);
            for ($i = 0; $i < $n; $i++) {
                $hour = $dow >= 6 ? mt_rand(10, 22) : $pick(array(8 => 3, 9 => 8, 10 => 10, 11 => 10, 12 => 9, 13 => 7, 14 => 5, 15 => 6, 16 => 8, 17 => 8, 18 => 6, 19 => 5, 20 => 4, 21 => 4, 22 => 3, 23 => 1, 7 => 2));
                $t = strtotime($day . sprintf(' %02d:%02d:%02d', $hour, mt_rand(0, 59), mt_rand(0, 59)));
                if ($t > $now - 600) {
                    continue;
                }
                $s = $src[$pick($sw)];
                $dev = $pick(array('m' => 58, 'd' => 38, 't' => 4));
                $entry = $s[4] === 'hornos-convectores' ? '/productos/hornos' : ($s[0] === 'Google' && mt_rand(0, 2) === 0 ? $pick(array('/blog/cocina-profesional' => 3, '/productos/cubetas' => 3, '/productos/hornos/convector' => 2)) : $pick($pages));
                $path = array($entry);
                $len = $pick(array(1 => 40, 2 => 25, 3 => 17, 4 => 10, 5 => 5, 6 => 3));
                $cur = $entry;
                for ($k = 1; $k < $len; $k++) {
                    $nx = array('/' => array('/productos' => 6, '/proyectos' => 3, '/productos/hornos' => 2, '/blog' => 1), '/productos' => array('/productos/hornos' => 5, '/productos/cubetas' => 3, '/productos/hornos/convector' => 2),
                        '/productos/hornos' => array('/contacto' => 4, '/productos/hornos/convector' => 2, '/proyectos' => 1))[$cur] ?? $pages;
                    $cur = $pick($nx);
                    $path[] = $cur;
                }
                $secs = array();
                foreach ($path as $k => $pp) {
                    $secs[] = $k === count($path) - 1 && $len === 1 ? mt_rand(3, 70) : mt_rand(12, $pp === '/productos/hornos' || strpos($pp, '/blog/') === 0 ? 240 : 120);
                }
                $vid++;
                $conv = 0;
                $evs = array();
                $odds = (in_array('/contacto', $path, true) ? 22 : 0) + (in_array('/productos/hornos', $path, true) ? 6 : 0) + 1;
                if (mt_rand(1, 100) <= $odds) {
                    $kind = $pick(array('form' => 50, 'chat' => 30, 'cita' => 12, 'custom' => 8));
                    $evs[] = array($kind, $labels[$kind]);
                    $conv = 1;
                }
                $last = $t + array_sum($secs);
                $V[] = array($vid, $site, '', $day, date('Y-m-d H:i:s', $t), date('Y-m-d H:i:s', $last), count($path), array_sum($secs), $entry, end($path), $s[0], $s[1], $s[2], $s[3], $s[4], $dev,
                    $pick($browsers[$dev]), $pick($os[$dev]), $pick($countries), $lang, $dev === 'd' ? $pick(array(1920 => 5, 1440 => 3, 1370 => 3, 2560 => 1)) : ($dev === 'm' ? $pick(array(390 => 4, 410 => 3, 360 => 3)) : 820), $conv, 0);
                $ts = $t;
                foreach ($path as $k => $pp) {
                    $H[] = array(++$hid, $vid, date('Y-m-d H:i:s', $ts), $pp, $secs[$k]);
                    $ts += $secs[$k];
                }
                foreach ($evs as $ev) {
                    $E[] = array($vid, date('Y-m-d H:i:s', $last), $ev[0], $ev[1], end($path));
                }
                $tot['visits']++;
                $tot['visitors'] += mt_rand(1, 100) <= 88 ? 1 : 0;
                $tot['views'] += count($path);
                $tot['bounces'] += count($path) === 1 ? 1 : 0;
                $tot['secs'] += array_sum($secs);
                $tot['conversions'] += count($evs);
            }
            // robots: visitas sospechosas (un 6-12 % más) y los robots conocidos que piden páginas cada día
            $sus = array('visits' => 0, 'visitors' => 0, 'views' => 0, 'bounces' => 0, 'secs' => 0);
            $ns = (int) round($n * mt_rand(6, 12) / 100);
            for ($i = 0; $i < $ns; $i++) {
                $t = strtotime($day . sprintf(' %02d:%02d:%02d', mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59)));
                if ($t > $now - 600) {
                    continue;
                }
                $why = $pick(array(1 => 44, 2 => 27, 3 => 20, 4 => 9));
                $len = array(1 => mt_rand(1, 6), 2 => mt_rand(22, 40), 3 => mt_rand(3, 8), 4 => mt_rand(1, 2))[$why];
                $vid++;
                $ts = $t;
                $secsum = 0;
                for ($k = 0; $k < $len; $k++) {
                    $sec = $why === 3 ? 0 : ($why === 2 ? 0 : mt_rand(0, 4));
                    $H[] = array(++$hid, $vid, date('Y-m-d H:i:s', $ts), $pick($pages), $sec);
                    $ts += $why === 2 ? mt_rand(1, 2) : mt_rand(1, 20);
                    $secsum += $sec;
                }
                $V[] = array($vid, $site, '', $day, date('Y-m-d H:i:s', $t), date('Y-m-d H:i:s', $ts), $len, $secsum, '/', '/', '', '', '', '', '', 'd', 'Chrome', $pick(array('Linux' => 3, 'Windows' => 1)), $pick(array('US' => 5, 'DE' => 2, 'NL' => 2, 'ES' => 1)),
                    $why === 4 ? '' : 'en', $why === 4 ? 0 : 1920, 0, $why);
                $sus['visits']++;
                $sus['visitors']++;
                $sus['views'] += $len;
                $sus['bounces'] += $len === 1 ? 1 : 0;
                $sus['secs'] += $secsum;
            }
            $D[] = array($day, $site, $tot['visits'], $tot['visitors'], $tot['views'], $tot['bounces'], $tot['secs'], $tot['conversions'], $sus['visits'], $sus['visitors'], $sus['views'], $sus['bounces'], $sus['secs'], 0);
            foreach (array(array('Googlebot', 'search', 9, 22), array('Bingbot', 'search', 2, 8), array('OpenAI (ChatGPT)', 'ai', 3, 12), array('Anthropic (Claude)', 'ai', 1, 6), array('Perplexity', 'ai', 0, 3),
                array('AhrefsBot', 'seo', 1, 7), array('SemrushBot', 'seo', 0, 4), array('Facebook', 'social', 0, 4), array('WhatsApp', 'social', 0, 3), array('Lighthouse / PageSpeed', 'tool', 0, 2)) as $b) {
                $hits = mt_rand($b[2], $b[3]);
                $last = min($now - 60, strtotime($day . sprintf(' %02d:%02d:00', mt_rand(0, 23), mt_rand(0, 59))));
                if ($hits && $last >= strtotime($day)) {
                    $BT[] = array($day, $site, $b[0], $b[1], $hits, date('Y-m-d H:i:s', $last));
                }
            }
        }
        mt_srand();
        self::bulk('web_visits', array('id', 'site', 'vid', 'day', 'started_at', 'last_at', 'pages', 'secs', 'entry', 'exit_path', 'source', 'ref', 'utm_source', 'utm_medium', 'utm_campaign', 'device', 'browser', 'os', 'country', 'lang', 'screen', 'conv', 'bot'), $V);
        self::bulk('web_hits', array('id', 'visit_id', 'ts', 'path', 'secs'), $H);
        self::bulk('web_events', array('visit_id', 'ts', 'kind', 'label', 'path'), $E);
        self::bulk('web_days', array('day', 'site', 'visits', 'visitors', 'views', 'bounces', 'secs', 'conversions', 'sus_visits', 'sus_visitors', 'sus_views', 'sus_bounces', 'sus_secs', 'sus_conversions'), $D);
        self::bulk('web_bots', array('day', 'site', 'name', 'kind', 'hits', 'last_at'), $BT);
        return count($V);
    }

    private static function bulk($table, array $cols, array $rows)
    {
        $ph = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        foreach (array_chunk($rows, 150) as $chunk) {
            DB::exec('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES ' . implode(', ', array_fill(0, count($chunk), $ph)), array_merge(...$chunk));
        }
    }
}

Settings::set('origins', implode("
", array_unique(array_merge(parse_origins((string) Settings::get('origins', '')), array('https://www.bezares.com')))));
echo Demo::seed(time()), " visitas de prueba creadas.
";
