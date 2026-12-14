<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_login();

$canAll = user_can('view_attendance');
$canMine = user_can('view_my_attendance');
if (!$canAll && !$canMine) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$mine = !$canAll;                       // only "my attendance"
$title = $mine ? 'My Attendance' : 'Daily Attendance';
$error = '';

$validDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$myId = $mine || $canMine ? (int)(hd_my_employee_id() ?? 0) : 0;
$att = ['rows' => [], 'days' => [], 'not_enrolled' => 0]; $cards = null; $departments = [];

try {
    if (!$mine) {
        $date = (string)($_GET['date'] ?? date('Y-m-d')); if (!$validDate($date) || $date > date('Y-m-d')) $date = date('Y-m-d');
        $dept = (int)($_GET['department'] ?? 0); $status = (string)($_GET['status'] ?? ''); $q = trim((string)($_GET['q'] ?? ''));
        $departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        $att = att_compute($pdo, $date, $date, ['department' => $dept, 'search' => $q]);
        $cards = att_day_counts($att['rows'], $date);
        if ($status !== '' && in_array($status, ATT_STATUSES, true)) $att['rows'] = array_values(array_filter($att['rows'], fn($r) => ($r['days'][$date]['status'] ?? '') === $status));
    } else {
        $month = (string)($_GET['month'] ?? date('Y-m')); if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) $month = date('Y-m');
        $from = $month . '-01'; $to = date('Y-m-t', strtotime($from)); if ($to > date('Y-m-d')) $to = date('Y-m-d');
        if ($myId > 0 && $from <= $to) $att = att_compute($pdo, $from, $to, ['employee_id' => $myId]);
    }
} catch (Throwable $e) { $error = 'Attendance data could not be loaded. Has database/migration_attendance.sql been run?'; error_log('PRIMIS attendance: ' . $e->getMessage()); }

$statusColor = ['Present' => 'success', 'Late' => 'orange', 'Incomplete' => 'warning', 'Absent' => 'danger', 'On Leave' => 'purple', 'Holiday' => 'primary', 'Weekend' => 'secondary', 'Not yet in' => 'secondary'];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<?php if (!$mine): ?>
  <div class="hr-head" style="justify-content:flex-end">
    <?php if (user_can('view_attendance_reports')): ?><div class="hr-downloads"><a class="btn btn-light" href="attendance-reports.php?from=<?= e(substr($date, 0, 7)) ?>-01"><i class="fa fa-bar-chart"></i> Reports</a></div><?php endif; ?></div>

  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>Date</label><input type="date" class="form-control" name="date" max="<?= e(date('Y-m-d')) ?>" value="<?= e($date) ?>"></div>
    <div class="hr-f"><label>Department</label><select class="form-select" name="department"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dept === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Status</label><select class="form-select" name="status"><option value="">All statuses</option><?php foreach ([ATT_ST_PRESENT, ATT_ST_LATE, ATT_ST_INCOMPLETE, ATT_ST_ABSENT, ATT_ST_LEAVE, ATT_ST_HOLIDAY, ATT_ST_AWAIT] as $s): ?><option <?= $status === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Search</label><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Name, check no, user ID"></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-daily.php"><i class="fa fa-undo"></i> Today</a></div>
  </form>

  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-users"></i></span><div><strong><?= (int)$cards['total'] ?></strong><small>Enrolled employees</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)($cards[ATT_ST_PRESENT] + $cards[ATT_ST_LATE] + $cards[ATT_ST_INCOMPLETE]) ?></strong><small>Reported to work</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$cards[ATT_ST_LATE] ?></strong><small>Late</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$cards[ATT_ST_ABSENT] ?></strong><small>Absent</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-plane"></i></span><div><strong><?= (int)$cards[ATT_ST_LEAVE] ?></strong><small>On leave</small></div></div>
  </div>

  <div class="hr-panel hr-table-panel">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h3 class="mb-0">Attendance list <small class="text-muted">(<?= count($att['rows']) ?>)</small></h3></div>
    <div class="table-responsive"><table data-export="Daily attendance" class="table hr-table">
      <thead><tr><th>#</th><th>Employee</th><th>Check no.</th><th>Department</th><th>User ID</th><th>Schedule</th><th>Check-in</th><th>Check-out</th><th>Hours</th><th>Status</th><th>Remarks</th></tr></thead><tbody>
      <?php foreach ($att['rows'] as $i => $r): $d = $r['days'][$date]; ?>
        <tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($r['name']) ?></td><td><?= e((string)$r['check_no']) ?></td><td><?= e((string)($r['department'] ?: '—')) ?></td><td><code><?= e($r['pin']) ?></code></td>
          <td class="small"><?= e($r['start']) ?>–<?= e($r['end']) ?></td><td><?= e($d['in'] ?? '—') ?></td><td><?= e($d['out'] ?? '—') ?></td><td><?= $d['minutes'] ? e(att_hm((int)$d['minutes'])) : '—' ?></td>
          <td><?php if ($d['status'] !== ''): ?><span class="hr-pill st-<?= e($statusColor[$d['status']] ?? 'secondary') ?>"><?= e($d['status']) ?></span><?php if ($d['late'] > 0): ?> <span class="small text-muted"><?= (int)$d['late'] ?> min</span><?php endif; ?><?php else: ?>—<?php endif; ?></td>
          <td class="small text-muted"><?= e($d['note']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$att['rows']): ?><tr><td colspan="11" class="text-center text-muted py-4"><?= $att['not_enrolled'] && !$cards['total'] ? 'No employee is enrolled yet. Go to Configuration → Enrolments.' : 'No employees match the selected filters.' ?></td></tr><?php endif; ?>
      </tbody></table></div>
  </div>

<?php else: $r = $att['rows'][0] ?? null; ?>
  <form method="get" class="hr-filters"><div class="hr-f"><label>Month</label><input type="month" class="form-control" name="month" max="<?= e(date('Y-m')) ?>" value="<?= e($month) ?>"></div><div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Show</button></div></form>
  <?php if (!$r): ?><div class="alert alert-info">You are not enrolled on the attendance terminal (or your account is not linked to an employee record). Please contact the administrator.</div>
  <?php else: $s = $r['sum']; ?>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-calendar"></i></span><div><strong><?= (int)$s['working'] ?></strong><small>Working days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)$s['present'] ?></strong><small>Days present</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$s['late'] ?></strong><small>Days late</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$s['absent'] ?></strong><small>Days absent</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-plane"></i></span><div><strong><?= (int)$s['leave'] ?></strong><small>Leave days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-percent"></i></span><div><strong><?= $s['rate'] === null ? '—' : e(number_format((float)$s['rate'], 1)) . '%' ?></strong><small>Attendance rate</small></div></div>
  </div>
  <div class="hr-panel hr-table-panel"><div class="table-responsive"><table data-export="My attendance" class="table hr-table"><thead><tr><th>Date</th><th>Day</th><th>Check-in</th><th>Check-out</th><th>Hours</th><th>Status</th><th>Remarks</th></tr></thead><tbody>
    <?php foreach (array_reverse($r['days']) as $d): if ($d['status'] === '') continue; ?>
      <tr><td><?= e(date('d M Y', strtotime($d['date']))) ?></td><td><?= e(date('D', strtotime($d['date']))) ?></td><td><?= e($d['in'] ?? '—') ?></td><td><?= e($d['out'] ?? '—') ?></td><td><?= $d['minutes'] ? e(att_hm((int)$d['minutes'])) : '—' ?></td>
        <td><span class="hr-pill st-<?= e($statusColor[$d['status']] ?? 'secondary') ?>"><?= e($d['status']) ?></span></td><td class="small text-muted"><?= e($d['note']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div></div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
