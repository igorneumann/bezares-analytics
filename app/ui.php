<?php
/** Piezas de la pantalla: periodo, cifras, barras, tablas y gráficos (los dibuja public/charts.js). */
class UI
{
    const PERIODS = array('7' => 'Últimos 7 días', '30' => 'Últimos 30 días', '90' => 'Últimos 90 días', 'this' => 'Este mes', 'month' => 'Mes pasado', 'year' => 'Este año', 'custom' => 'Personalizado');

    private static function valid($d)
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) ? $d : '';
    }

    /** Periodo elegido y el anterior de la misma duración: [clave, desde, hasta, antes desde, antes hasta]. */
    public static function period()
    {
        $p = get('p', '30');
        $p = isset(self::PERIODS[$p]) ? (string) $p : '30';
        $to = date('Y-m-d');
        if ($p === 'custom' && (!self::valid(get('desde')) || !self::valid(get('hasta')))) {
            $p = '30';
        }
        if ($p === 'custom') {
            $from = min(get('desde'), get('hasta'));
            $to = max(get('desde'), get('hasta'));
        } elseif ($p === 'this') {
            $from = date('Y-m-01');
        } elseif ($p === 'month') {
            $from = date('Y-m-01', strtotime('first day of last month'));
            $to = date('Y-m-t', strtotime($from));
        } elseif ($p === 'year') {
            $from = date('Y-01-01');
        } else {
            $from = date('Y-m-d', strtotime('-' . ((int) $p - 1) . ' days'));
        }
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400);
        $pto = date('Y-m-d', strtotime($from . ' -1 day'));
        $pfrom = $p === 'month' ? date('Y-m-01', strtotime($pto)) : date('Y-m-d', strtotime($pto . ' -' . $days . ' days'));
        return array($p, $from, $to, $pfrom, $pto);
    }

    /** Tramos del gráfico: días (hasta 92) o meses. [clave => etiqueta], y la función que da la clave de una fecha. */
    public static function buckets($from, $to)
    {
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $month = $days > 92;
        $key = function ($t) use ($month) { return $month ? date('Y-m', $t) : date('Y-m-d', $t); };
        $mon = array('ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic');
        $out = array();
        for ($t = strtotime($from); $t <= strtotime($to) && count($out) < 400; $t = strtotime('+1 day', $t)) {
            $k = $key($t);
            if (!isset($out[$k])) {
                $out[$k] = $month ? $mon[(int) date('n', $t) - 1] . ' ' . date('y', $t) : date('j/n', $t);
            }
        }
        return array($out, $key);
    }

    public static function select($name, array $opts, $cur, $attrs = '')
    {
        $o = '<select name="' . h($name) . '" ' . $attrs . '>';
        foreach ($opts as $k => $l) {
            $o .= '<option value="' . h($k) . '"' . ((string) $k === (string) $cur ? ' selected' : '') . '>' . h($l) . '</option>';
        }
        return $o . '</select>';
    }

    /** Barra del periodo. $first: campos justo al lado del periodo; $extra: más campos antes del botón. */
    public static function filter($action, $p, $from, $to, $extra = '', $first = '')
    {
        return '<form method="get" action="' . h($action) . '" class="card stat-bar"><div class="field"><label for="p">Periodo</label>' . self::select('p', self::PERIODS, $p, 'id="p" data-autosubmit') . '</div>' . $first
            . '<div class="field dates dates-a"><label for="desde">Desde</label><input id="desde" type="date" name="desde" value="' . h($from) . '"></div><div class="field dates dates-a"><label for="hasta">Hasta</label><input id="hasta" type="date" name="hasta" value="' . h($to) . '"></div>'
            . $extra . '<button class="btn btn-primary">Ver</button><div class="stat-range">' . self::d($from) . ' – ' . self::d($to) . ' · comparado con el periodo anterior</div></form>';
    }

    private static function d($d)
    {
        return date('d/m/Y', strtotime($d));
    }

    public static function n($v, $dec = 0)
    {
        return $v === null ? '–' : number_format((float) $v, $dec, ',', '.');
    }

    public static function pct($a, $b)
    {
        return $b ? self::n($a / $b * 100, 1) . ' %' : '–';
    }

    public static function delta($a, $b)
    {
        if ($a === null || $b === null || (float) $a === (float) $b) {
            return '<div class="d">Igual que antes</div>';
        }
        $up = $a > $b;
        $txt = (float) $b === 0.0 ? 'antes 0' : ($up ? '+' : '') . self::n(($a - $b) / abs($b) * 100) . ' % (antes ' . self::n($b) . ')';
        return '<div class="d ' . ($up ? 'good' : 'worse') . '">' . $txt . '</div>';
    }

    public static function kpi($label, $value, $sub, $cmp = '', $spark = null)
    {
        return '<div class="kpi"><div class="v">' . $value . '</div><div class="l">' . $label . '</div>' . ($sub !== '' ? '<div class="s">' . $sub . '</div>' : '') . $cmp
            . ($spark && array_sum($spark) ? self::chart('spark', array_fill(0, count($spark), ''), array(array('name' => $label, 'data' => $spark)), 'Evolución en el periodo', array('h' => 32)) : '') . '</div>';
    }

    /** $series: [['name' => …, 'data' => [...], 'color' => 1…8 | 'muted', 'dash' => bool], …] */
    public static function chart($type, array $labels, array $series, $label, array $opt = array())
    {
        $d = array('type' => $type, 'labels' => array_values($labels), 'series' => array_values($series), 'label' => $label);
        return '<div class="chx-box' . ($type === 'spark' ? ' chx-spark' : '') . '" data-chart="' . h(json_encode($d, JSON_UNESCAPED_UNICODE)) . '"' . (isset($opt['h']) ? ' data-h="' . (int) $opt['h'] . '"' : '') . '></div>';
    }

    /** Barras horizontales: [etiqueta, valor, texto]. */
    public static function hbars(array $rows)
    {
        $max = max(1, ...array_map(function ($r) { return $r[1]; }, $rows ?: array(array('', 0))));
        $o = '';
        foreach ($rows as $r) {
            $o .= '<div class="hb"><span>' . h($r[0]) . '</span><span class="trk"><i style="width:' . round($r[1] / $max * 100, 1) . '%"></i></span><b>' . ($r[2] ?? self::n($r[1])) . '</b></div>';
        }
        return $o ?: '<p class="empty">Sin datos en este periodo.</p>';
    }

    /** Tabla: la primera columna es texto y el resto cifras. Las celdas van ya escapadas. */
    public static function table(array $head, array $rows)
    {
        $o = '<div class="tw"><table><thead><tr>';
        foreach ($head as $i => $x) {
            $o .= '<th' . ($i ? ' class="num"' : '') . '>' . h($x) . '</th>';
        }
        $o .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $o .= '<tr><td>' . implode('</td><td class="num">', $r) . '</td></tr>';
        }
        return $o . ($rows ? '' : '<tr><td class="empty" colspan="' . count($head) . '">Sin datos en este periodo.</td></tr>') . '</tbody></table></div>';
    }

    /** Descarga CSV (separado por punto y coma, para Excel en español). */
    public static function csv($name, array $rows)
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9\-]/i', '', $name) . '-' . date('Y-m-d') . '.csv"');
        header('Cache-Control: no-store');
        $f = fopen('php://output', 'w');
        fwrite($f, "\xEF\xBB\xBF");
        foreach ($rows as $r) {
            // que Excel no tome ninguna celda por una fórmula
            fputcsv($f, array_map(function ($v) { return is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v; }, $r), ';');
        }
        fclose($f);
        exit;
    }
}
