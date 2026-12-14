<?php
declare(strict_types=1);
/** Shared dashboard widgets (pure HTML/CSS, no chart library): donut, ring gauge and the 12-month grouped bar chart. */

/** Status tones used by the dashboard cards, bars and donuts. */
const DASH_REQUEST_TONES = [1 => '#64748b', 2 => '#f59e0b', 3 => '#eab308', 4 => '#0ea5e9', 5 => '#2563eb', 6 => '#8b5cf6', 7 => '#a855f7', 8 => '#f97316', 9 => '#16a34a'];
const DASH_TICKET_TONES  = ['Open' => '#2563eb', 'Assigned' => '#7c3aed', 'In Progress' => '#f59e0b', 'Pending' => '#ea580c', 'Resolved' => '#16a34a', 'Closed' => '#64748b', 'Cancelled' => '#dc2626'];

/** Donut with a centre label and a legend. $segments: [label => ['v'=>number,'c'=>'#hex']] */
function dash_donut(array $segments, string $centerValue, string $centerLabel, bool $legend = true, string $legendFmt = 'int'): string
{
    $total = 0.0; foreach ($segments as $s) $total += (float)$s['v'];
    $parts = []; $off = 0.0;
    foreach ($segments as $s) {
        $v = (float)$s['v']; if ($total <= 0 || $v <= 0) continue;
        $deg = $v / $total * 360; $parts[] = $s['c'] . ' ' . round($off, 2) . 'deg ' . round($off + $deg, 2) . 'deg'; $off += $deg;
    }
    $bg = $parts ? 'conic-gradient(' . implode(', ', $parts) . ')' : '#e7edf5';
    $h = '<div class="dashboard-donut-wrap"><div class="dashboard-donut" style="background:' . htmlspecialchars($bg, ENT_QUOTES) . '" role="img" aria-label="' . htmlspecialchars($centerLabel, ENT_QUOTES) . '"><div class="dashboard-donut-hole"><strong>'
        . htmlspecialchars($centerValue, ENT_QUOTES) . '</strong><span>' . htmlspecialchars($centerLabel, ENT_QUOTES) . '</span></div></div></div>';
    if ($legend) {
        $h .= '<div class="dashboard-legend">';
        foreach ($segments as $label => $s) {
            $val = $legendFmt === 'money' ? 'Tsh ' . number_format((float)$s['v'], 0, '.', ',') : (string)(int)$s['v'];
            $h .= '<div class="dashboard-legend-item"><span><i style="background:' . htmlspecialchars($s['c'], ENT_QUOTES) . '"></i>' . htmlspecialchars((string)$label, ENT_QUOTES) . '</span><strong>' . $val . '</strong></div>';
        }
        $h .= '</div>';
    }
    return $h;
}

/** Single-value ring gauge (e.g. 62% used). */
function dash_ring(float $pct, string $color, string $label, string $remainColor = 'rgba(148,163,184,.28)'): string
{
    $p = max(0.0, min(100.0, $pct)); $deg = round($p * 3.6, 2);
    $txt = rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%';
    return '<div class="dash-ring" style="background:conic-gradient(' . $color . ' 0deg ' . $deg . 'deg, ' . $remainColor . ' ' . $deg . 'deg 360deg)" role="img" aria-label="' . htmlspecialchars($label . ' ' . $txt, ENT_QUOTES)
        . '"><div class="dash-ring-hole"><strong>' . $txt . '</strong><span>' . htmlspecialchars($label, ENT_QUOTES) . '</span></div></div>';
}

/** Financial-year months in order: financial_year "2026/2027" -> Jul 2026 ... Jun 2027. Returns [[year, month, label], ...]. */
function dash_fy_months(string $financialYear): array
{
    $y = (int)substr($financialYear, 0, 4); if ($y < 2000) $y = (int)date('n') >= 7 ? (int)date('Y') : (int)date('Y') - 1;
    $out = [];
    for ($i = 0; $i < 12; $i++) { $m = (($i + 6) % 12) + 1; $yy = $m >= 7 ? $y : $y + 1; $out[] = [$yy, $m, date('M', mktime(0, 0, 0, $m, 1))]; }
    return $out;
}

/**
 * Grouped bar chart over the 12 months of the financial year.
 * $series: [['name'=>..,'color'=>..,'data'=>[ 'YYYY-M' => value ]], ...]; $months from dash_fy_months().
 */
function dash_month_chart(array $months, array $series, ?string $highlight = null): string
{
    $max = 0.0;
    foreach ($series as $s) foreach ($months as [$yy, $mm]) $max = max($max, (float)($s['data'][$yy . '-' . $mm] ?? 0));
    $step = 1.0; if ($max > 0) { $pow = 10 ** floor(log10($max)); $step = $pow; foreach ([1, 2, 2.5, 5, 10] as $m) { if ($max / ($pow * $m) <= 5) { $step = $pow * $m; break; } } }
    $top = $max > 0 ? ceil($max / $step) * $step : 1.0;
    $fmt = static fn(float $v): string => $v >= 1e9 ? rtrim(rtrim(number_format($v / 1e9, 2), '0'), '.') . 'B' : ($v >= 1e6 ? rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . 'M' : ($v >= 1e3 ? rtrim(rtrim(number_format($v / 1e3, 1), '0'), '.') . 'K' : (string)(int)$v));
    $h = '<div class="dash-mc"><div class="dash-mc-legend">';
    foreach ($series as $s) $h .= '<span><i style="background:' . $s['color'] . '"></i>' . htmlspecialchars($s['name'], ENT_QUOTES) . '</span>';
    $h .= '</div><div class="dash-mc-scroll"><div class="dash-mc-plot"><div class="dash-mc-axis">';
    for ($g = 4; $g >= 0; $g--) $h .= '<span style="bottom:' . ($g * 25) . '%">' . ($g === 0 ? '0' : $fmt($top * $g / 4)) . '</span>';
    $h .= '</div><div class="dash-mc-cols">';
    foreach ($months as [$yy, $mm, $lab]) {
        $key = $yy . '-' . $mm;
        $h .= '<div class="dash-mc-col' . ($highlight === $key ? ' is-current' : '') . '"><div class="dash-mc-bars">';
        foreach ($series as $s) {
            $v = (float)($s['data'][$key] ?? 0); $pct = $top > 0 ? $v / $top * 100 : 0;
            $h .= '<div class="dash-mc-bar" style="height:' . ($v > 0 ? max(1.5, round($pct, 2)) : 0) . '%;background:' . $s['color'] . '" title="' . htmlspecialchars($s['name'] . ' - ' . $lab . ' ' . $yy . ': Tsh ' . number_format($v, 0, '.', ','), ENT_QUOTES) . '">'
                . ($v > 0 ? '<em>' . $fmt($v) . '</em>' : '') . '</div>';
        }
        $h .= '</div><div class="dash-mc-lab">' . $lab . '</div></div>';
    }
    return $h . '</div></div></div></div>';
}
