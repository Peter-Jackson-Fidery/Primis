<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_dashboard.php';
require_login();

$canOrg = user_can('view_attendance_dashboard'); $canMine = user_can('view_my_attendance_dashboard');
if (!$canOrg && !$canMine) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$view = (string)($_GET['view'] ?? ''); $view = ($view === 'me' && $canMine) || !$canOrg ? 'me' : 'org';
$title = 'Attendance Dashboard'; $error = ''; $d = null;
try { $d = $view === 'org' ? attd_org_dashboard($pdo) : attd_my_dashboard($pdo); }
catch (Throwable $e) { $error = 'The dashboard could not be loaded. Have the attendance database updates been run?'; error_log('PRIMIS attendance dashboard: ' . $e->getMessage()); }
$statusColor = ['Present' => 'success', 'Late' => 'orange', 'Incomplete' => 'warning', 'Absent' => 'danger', 'On Leave' => 'purple', 'Holiday' => 'primary', 'Weekend' => 'secondary', 'Not yet in' => 'secondary'];
$hour = (int)date('G'); $greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim((string)(auth_user()['full_name'] ?? 'User')))[0] ?: 'User';
/** Blue dashboard hero card, the same as the Tasks Management and Help Desk dashboards. $links: [[href, icon, label], ...] */
$attHero = static function (string $kicker, string $heading, string $line, array $links): string {
    $h = '<section class="dashboard-hero dashboard-hero-modern mb-3"><div class="dashboard-hero-content"><div class="dashboard-eyebrow"><i class="fa fa-clock-o" aria-hidden="true"></i> ' . e($kicker) . '</div>'
       . '<h2>' . e($heading) . '</h2>' . ($line !== '' ? '<p>' . $line . '</p>' : '') . '<div class="dashboard-hero-actions">';
    foreach ($links as $i => [$href, $icon, $label]) $h .= '<a class="btn ' . ($i === 0 ? 'btn-primary' : 'dashboard-hero-secondary') . '" href="' . e($href) . '"><i class="fa ' . e($icon) . ' me-1" aria-hidden="true"></i> ' . e($label) . '</a>';
    return $h . '</div></div><div class="dashboard-hero-art" aria-hidden="true"><span><i class="fa fa-clock-o"></i></span><span><i class="fa fa-calendar-check-o"></i></span><span><i class="fa fa-check-circle-o"></i></span></div></section>';
};
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
<?php if ($canOrg && $canMine): ?>
  <div class="settings-tabs nav nav-pills mb-3"><a class="nav-link <?= $view === 'org' ? 'active' : '' ?>" href="attendance-dashboard.php"><i class="fa fa-building me-1"></i> Organisation</a><a class="nav-link <?= $view === 'me' ? 'active' : '' ?>" href="attendance-dashboard.php?view=me"><i class="fa fa-user me-1"></i> My dashboard</a></div>
<?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<?php if ($d && $view === 'org'): $c = $d['counts']; $reported = $c[ATT_ST_PRESENT] + $c[ATT_ST_LATE] + $c[ATT_ST_INCOMPLETE]; ?>
  <?= $attHero('ATTENDANCE OVERVIEW', $greet . ', ' . $firstName . '.', e(date('l, d F Y')) . ' &middot; ' . (int)$c['total'] . ' enrolled employees' . ($d['not_enrolled'] ? ' &middot; ' . (int)$d['not_enrolled'] . ' not enrolled' : ''),
      array_merge([['attendance-daily.php', 'fa-calendar-check-o', 'Daily attendance']], user_can('view_attendance_reports') ? [['attendance-reports.php', 'fa-bar-chart', 'Reports']] : [])) ?>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)$reported ?></strong><small>Reported today<?= $c['total'] ? ' (' . round($reported * 100 / $c['total']) . '%)' : '' ?></small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$c[ATT_ST_LATE] ?></strong><small>Late today</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$c[ATT_ST_ABSENT] ?></strong><small>Absent today</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-plane"></i></span><div><strong><?= (int)$c[ATT_ST_LEAVE] ?></strong><small>On leave</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-hourglass-half"></i></span><div><strong><?= (int)$c[ATT_ST_AWAIT] ?></strong><small>Not yet in</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-percent"></i></span><div><strong><?= $d['rate14'] === null ? '—' : e(number_format((float)$d['rate14'], 1)) . '%' ?></strong><small>Attendance rate, last 14 days</small></div></div>
  </div>
  <?php if ($d['exceptions'] && user_can('view_attendance_exceptions')): ?><div class="alert alert-warning py-2"><i class="fa fa-exclamation-triangle"></i> <strong><?= (int)$d['exceptions'] ?></strong> day(s) in the last 14 days have a missing check-in or check-out. <a href="attendance-exceptions.php">Review exceptions</a></div><?php endif; ?>
  <div class="hr-split">
    <div class="hr-panel" style="grid-column:span 2"><h3>Last 14 days</h3>
      <?php if (!$d['trend']): ?><div class="text-muted small">No attendance data yet.</div><?php endif; ?>
      <?php foreach ($d['trend'] as $t): $w = fn($v) => round($v * 100 / $t['total'], 1); ?>
        <div class="hr-bar-row"><span class="hr-bar-l" style="min-width:90px"><?= e(date('D d M', strtotime($t['date']))) ?></span>
          <span class="hr-bar-t d-flex" style="overflow:hidden" title="Present <?= (int)$t['present'] ?>, late <?= (int)$t['late'] ?>, absent <?= (int)$t['absent'] ?>, leave <?= (int)$t['leave'] ?>">
            <span style="width:<?= $w($t['present']) ?>%;background:#22a06b"></span><span style="width:<?= $w($t['late']) ?>%;background:#f08c2a"></span><span style="width:<?= $w($t['leave']) ?>%;background:#8b5cf6"></span><span style="width:<?= $w($t['absent']) ?>%;background:#e5484d"></span></span>
          <span class="hr-bar-n small text-muted"><?= (int)($t['present'] + $t['late']) ?>/<?= (int)$t['total'] ?></span></div>
      <?php endforeach; ?>
      <div class="small text-muted mt-2"><span style="color:#22a06b">&#9632;</span> Present &nbsp;<span style="color:#f08c2a">&#9632;</span> Late &nbsp;<span style="color:#8b5cf6">&#9632;</span> Leave &nbsp;<span style="color:#e5484d">&#9632;</span> Absent</div>
    </div>
    <div class="hr-panel"><h3>Terminals</h3>
      <?php if (!$d['devices']): ?><div class="text-muted small">No active device.</div><?php endif; ?>
      <?php foreach ($d['devices'] as $v): ?><div class="mb-2"><strong><?= e($v['name']) ?></strong> <span class="hr-pill st-<?= $v['last_sync_status'] === 'Success' ? 'success' : ($v['last_sync_status'] ? 'danger' : 'secondary') ?>"><?= e((string)($v['last_sync_status'] ?: 'Never synced')) ?></span>
        <div class="small text-muted"><?= e($v['ip_address']) ?><?= $v['last_sync_at'] ? ' &middot; last download ' . e(date('d M H:i', strtotime((string)$v['last_sync_at']))) : '' ?></div></div><?php endforeach; ?>
    </div>
  </div>
  <div class="hr-split">
    <div class="hr-panel"><h3>Late today <small class="text-muted">(<?= count($d['late']) ?>)</small></h3>
      <?php if (!$d['late']): ?><div class="text-muted small">Nobody is late.</div><?php endif; ?>
      <?php foreach ($d['late'] as $l): ?><div class="d-flex justify-content-between small py-1 border-bottom"><span><strong><?= e($l['name']) ?></strong> <span class="text-muted"><?= e((string)$l['dept']) ?></span></span><span><?= e((string)$l['in']) ?> <span class="text-muted">(+<?= (int)$l['late'] ?> min)</span></span></div><?php endforeach; ?></div>
    <div class="hr-panel"><h3>Not in / absent today <small class="text-muted">(<?= (int)$d['absent_total'] ?>)</small></h3>
      <?php if (!$d['absent']): ?><div class="text-muted small">Everyone is accounted for.</div><?php endif; ?>
      <?php foreach ($d['absent'] as $l): ?><div class="d-flex justify-content-between small py-1 border-bottom"><span><strong><?= e($l['name']) ?></strong> <span class="text-muted"><?= e((string)$l['dept']) ?></span></span><span class="hr-pill st-<?= $l['status'] === 'Absent' ? 'danger' : 'secondary' ?>"><?= e($l['status']) ?></span></div><?php endforeach; ?>
      <?php if ($d['absent_total'] > count($d['absent'])): ?><div class="small mt-2"><a href="attendance-daily.php?status=Absent">See all</a></div><?php endif; ?></div>
  </div>
  <div class="hr-panel hr-table-panel"><h3>By department today</h3><div class="table-responsive"><table data-export="Attendance today by department" class="table hr-table"><thead><tr><th>Department</th><th class="text-center">Employees</th><th class="text-center">Present</th><th class="text-center">Late</th><th class="text-center">Absent / not in</th><th class="text-center">Leave</th></tr></thead><tbody>
    <?php foreach ($d['dept'] as $name => $x): ?><tr><td class="fw-semibold"><?= e((string)$name) ?></td><td class="text-center"><?= (int)$x['total'] ?></td><td class="text-center"><?= (int)$x['present'] ?></td><td class="text-center"><?= (int)$x['late'] ?></td><td class="text-center"><?= (int)$x['absent'] ?></td><td class="text-center"><?= (int)$x['leave'] ?></td></tr><?php endforeach; ?>
    <?php if (!$d['dept']): ?><tr><td colspan="6" class="text-center text-muted py-4">No employee is enrolled yet.</td></tr><?php endif; ?></tbody></table></div></div>

<?php elseif ($d && $view === 'me'): ?>
  <?php if (empty($d['enrolled'])): ?>
    <?= $attHero('MY ATTENDANCE OVERVIEW', $greet . ', ' . $firstName . '.', '', []) ?>
    <div class="alert alert-info">You are not enrolled on the attendance terminal, or your account is not linked to an employee record. Please contact HR or the administrator.</div>
  <?php else: $s = $d['month']['sum']; $t = $d['today']; ?>
  <?= $attHero('MY ATTENDANCE OVERVIEW', $greet . ', ' . (explode(' ', (string)$d['month']['name'])[0] ?: $firstName) . '.', 'Your attendance for ' . e(date('F Y')) . ' &middot; schedule ' . e($d['month']['start']) . '–' . e($d['month']['end']),
      array_merge([['attendance-daily.php', 'fa-calendar-check-o', 'My attendance']], user_can('view_my_attendance_report') ? [['attendance-my-report.php', 'fa-file-text-o', 'My report']] : [])) ?>
  <div class="hr-panel mb-3"><div class="d-flex flex-wrap align-items-center gap-3"><div><div class="small text-muted">Today</div>
    <?php if ($t && $t['status'] !== ''): ?><span class="hr-pill st-<?= e($statusColor[$t['status']] ?? 'secondary') ?>" style="font-size:.95rem"><?= e($t['status']) ?></span><?php else: ?><span class="text-muted">—</span><?php endif; ?></div>
    <div><div class="small text-muted">Check-in</div><strong><?= e($t['in'] ?? '—') ?></strong></div><div><div class="small text-muted">Check-out</div><strong><?= e($t['out'] ?? '—') ?></strong></div>
    <?php if ($t && $t['note']): ?><div class="small text-muted"><?= e($t['note']) ?></div><?php endif; ?></div></div>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-calendar"></i></span><div><strong><?= (int)$s['working'] ?></strong><small>Working days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)$s['present'] ?></strong><small>Days present</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$s['late'] ?></strong><small>Days late</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$s['absent'] ?></strong><small>Days absent</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-plane"></i></span><div><strong><?= (int)$s['leave'] ?></strong><small>Leave days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-percent"></i></span><div><strong><?= $s['rate'] === null ? '—' : e(number_format((float)$s['rate'], 1)) . '%' ?></strong><small>Attendance rate</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-hourglass-half"></i></span><div><strong><?= e(att_hm((int)$s['minutes'])) ?></strong><small>Hours worked<?= $d['avg_arrival'] ? ' &middot; avg. arrival ' . e($d['avg_arrival']) : '' ?></small></div></div>
  </div>
  <?php if ($d['exceptions']): ?><div class="alert alert-warning py-2"><i class="fa fa-exclamation-triangle"></i> <strong><?= (int)$d['exceptions'] ?></strong> day(s) this month have a missing check-in or check-out. If you were at work, ask HR to correct them.</div><?php endif; ?>
  <div class="hr-split">
    <div class="hr-panel" style="grid-column:span 2"><h3>Last 14 days</h3><div class="table-responsive"><table data-export="My attendance this month" class="table hr-table"><thead><tr><th>Date</th><th>Check-in</th><th>Check-out</th><th>Hours</th><th>Status</th><th>Remarks</th></tr></thead><tbody>
      <?php foreach (array_reverse($d['recent']['days']) as $x): if ($x['status'] === '') continue; ?>
        <tr><td><?= e(date('D d M', strtotime($x['date']))) ?></td><td><?= e($x['in'] ?? '—') ?></td><td><?= e($x['out'] ?? '—') ?></td><td><?= $x['minutes'] ? e(att_hm((int)$x['minutes'])) : '—' ?></td><td><span class="hr-pill st-<?= e($statusColor[$x['status']] ?? 'secondary') ?>"><?= e($x['status']) ?></span></td><td class="small text-muted"><?= e($x['note']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div></div>
    <div class="hr-panel"><h3>Upcoming leave</h3>
      <?php if (!$d['leaves']): ?><div class="text-muted small">No leave recorded.</div><?php endif; ?>
      <?php foreach ($d['leaves'] as $l): ?><div class="small py-1 border-bottom"><strong><?= e($l['leave_type']) ?></strong><br><?= e(date('d M Y', strtotime($l['from_date']))) ?> – <?= e(date('d M Y', strtotime($l['to_date']))) ?></div><?php endforeach; ?></div>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
