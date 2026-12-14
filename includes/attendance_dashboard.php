<?php
declare(strict_types=1);
/** Data for the Attendance dashboards (organisation view and "my" view) and the AMIS card on the PRIMIS portal. */
require_once __DIR__ . '/attendance.php';

/** The signed-in employee's attendance for a period, or null when not enrolled. */
function attd_mine(PDO $pdo, string $from, string $to): ?array
{
    $emp = hd_my_employee_id(); if ($emp < 1) return null;
    $a = att_compute($pdo, $from, $to, ['employee_id' => $emp]);
    return $a['rows'][0] ?? null;
}

/** Figures for the "my" dashboard. */
function attd_my_dashboard(PDO $pdo): array
{
    $today = date('Y-m-d'); $m0 = date('Y-m-01');
    $month = attd_mine($pdo, $m0, $today);
    if (!$month) return ['enrolled' => false];
    $recent = attd_mine($pdo, date('Y-m-d', strtotime('-13 days')), $today) ?? $month;
    $arrive = []; foreach ($month['days'] as $d) if ($d['in'] && $d['kind'] === 'Working') $arrive[] = (int)substr($d['in'], 0, 2) * 60 + (int)substr($d['in'], 3, 2);
    $ex = 0; foreach ($month['days'] as $d) if ($d['exception'] !== null) $ex++;
    $l = $pdo->prepare('SELECT leave_type, from_date, to_date FROM att_leaves WHERE employee_id=? AND is_active=1 AND to_date >= ? ORDER BY from_date LIMIT 5');
    $l->execute([hd_my_employee_id(), $today]);
    return ['enrolled' => true, 'month' => $month, 'today' => $month['days'][$today] ?? null, 'recent' => $recent, 'avg_arrival' => $arrive ? att_hm((int)round(array_sum($arrive) / count($arrive))) : null,
            'exceptions' => $ex, 'leaves' => $l->fetchAll(PDO::FETCH_ASSOC)];
}

/** Figures for the organisation dashboard. */
function attd_org_dashboard(PDO $pdo): array
{
    $today = date('Y-m-d');
    $att = att_compute($pdo, date('Y-m-d', strtotime('-13 days')), $today);
    $rows = $att['rows']; $cnt = att_day_counts($rows, $today);
    $trend = [];
    foreach ($att['days'] as $d) {
        $c = att_day_counts($rows, $d);
        $worked = $c[ATT_ST_PRESENT] + $c[ATT_ST_LATE] + $c[ATT_ST_INCOMPLETE];
        if ($worked + $c[ATT_ST_ABSENT] + $c[ATT_ST_LEAVE] === 0) continue;   // weekend / holiday
        $trend[] = ['date' => $d, 'present' => $c[ATT_ST_PRESENT] + $c[ATT_ST_INCOMPLETE], 'late' => $c[ATT_ST_LATE], 'absent' => $c[ATT_ST_ABSENT], 'leave' => $c[ATT_ST_LEAVE], 'total' => max(1, $c['total'])];
    }
    $dept = []; $late = []; $absent = []; $ex = 0;
    foreach ($rows as $r) {
        $d = $r['days'][$today]; $k = (string)($r['department'] ?: 'No department');
        $dept[$k] ??= ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0]; $dept[$k]['total']++;
        if (in_array($d['status'], [ATT_ST_PRESENT, ATT_ST_INCOMPLETE], true)) $dept[$k]['present']++;
        elseif ($d['status'] === ATT_ST_LATE) { $dept[$k]['late']++; $late[] = ['name' => $r['name'], 'dept' => $r['department'], 'in' => $d['in'], 'late' => $d['late']]; }
        elseif ($d['status'] === ATT_ST_ABSENT || $d['status'] === ATT_ST_AWAIT) { $dept[$k]['absent']++; $absent[] = ['name' => $r['name'], 'dept' => $r['department'], 'status' => $d['status']]; }
        elseif ($d['status'] === ATT_ST_LEAVE) $dept[$k]['leave']++;
        foreach ($r['days'] as $x) if ($x['exception'] !== null) $ex++;
    }
    ksort($dept); usort($late, fn($a, $b) => $b['late'] <=> $a['late']);
    $tot = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'working' => 0]; foreach ($rows as $r) foreach ($tot as $k => $_) $tot[$k] += $r['sum'][$k];
    $due = $tot['working'] - $tot['leave'];
    $devices = []; try { $devices = $pdo->query("SELECT name, ip_address, last_sync_at, last_sync_status, last_sync_message FROM att_devices WHERE is_active=1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    return ['today' => $today, 'counts' => $cnt, 'trend' => $trend, 'dept' => $dept, 'late' => array_slice($late, 0, 10), 'absent' => array_slice($absent, 0, 15), 'absent_total' => count($absent),
            'exceptions' => $ex, 'not_enrolled' => $att['not_enrolled'], 'rate14' => $due > 0 ? round($tot['present'] * 100 / $due, 1) : null, 'devices' => $devices];
}

/** Small summary for the AMIS card on the PRIMIS portal (null = not enrolled / no data). */
function attd_card_summary(PDO $pdo): ?array
{
    try {
        $m = attd_mine($pdo, date('Y-m-01'), date('Y-m-d')); if (!$m) return null;
        return ['present' => $m['sum']['present'], 'late' => $m['sum']['late'], 'absent' => $m['sum']['absent']];
    } catch (Throwable $e) { return null; }
}
