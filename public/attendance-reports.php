<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_login();

if (!user_can('view_attendance_reports')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canExport = user_can('export_attendance_reports');
$title = 'Attendance Reports'; $error = '';
$okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01')); if (!$okDate($from)) $from = date('Y-m-01');
$to = (string)($_GET['to'] ?? date('Y-m-t', strtotime($from))); if (!$okDate($to) || $to < $from) $to = date('Y-m-t', strtotime($from));
if ((strtotime($to) - strtotime($from)) / 86400 > 365) $to = date('Y-m-d', strtotime($from) + 365 * 86400);
$dept = (int)($_GET['department'] ?? 0); $emp = (int)($_GET['employee'] ?? 0);
$pm = date('Y-m', strtotime($from));   // month used by the quick-range buttons
$presets = ['1st - 15th' => [$pm . '-01', $pm . '-15'], '16th - end of month' => [$pm . '-16', date('Y-m-t', strtotime($pm . '-01'))], 'Whole month' => [$pm . '-01', date('Y-m-t', strtotime($pm . '-01'))]];
$att = ['rows' => [], 'days' => [], 'not_enrolled' => 0]; $departments = []; $empLabel = '';
try {
    $departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    if ($emp > 0) { $q = $pdo->prepare("SELECT CONCAT(CONCAT_WS(' ', firstname, NULLIF(middlename,''), surname), ' (', check_no, ')') FROM employees WHERE id=?"); $q->execute([$emp]); $empLabel = (string)$q->fetchColumn(); }   // the employee chosen in the filter
    $att = att_compute($pdo, $from, $to, ['department' => $dept, 'employee_id' => $emp]);
} catch (Throwable $e) { $error = 'The report could not be loaded. Has database/migration_attendance.sql been run?'; error_log('PRIMIS attendance report: ' . $e->getMessage()); }
$tot = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'minutes' => 0, 'working' => 0];
foreach ($att['rows'] as $r) foreach ($tot as $k => $_) $tot[$k] += $r['sum'][$k];
$due = $tot['working'] - $tot['leave']; $rate = $due > 0 ? round($tot['present'] * 100 / $due, 1) : null;
$qs = http_build_query(['from' => $from, 'to' => $to, 'department' => $dept, 'employee' => $emp]);
$cell = ['Present' => 'P', 'Late' => 'L', 'Incomplete' => 'I', 'Absent' => 'A', 'On Leave' => 'V', 'Holiday' => 'H', 'Weekend' => '', 'Not yet in' => '', '' => ''];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($canExport): ?><div class="hr-downloads">
      <a class="btn hr-btn-excel" href="attendance-report-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
      <a class="btn hr-btn-pdf" href="attendance-report-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a></div><?php endif; ?></div>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>" required></div>
    <div class="hr-f"><label>To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>" required></div>
    <div class="hr-f"><label>Department</label><select class="form-select" name="department"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dept === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label for="fltEmpSearch">Employee</label><div class="search-select" data-search-select data-url="api/search.php?type=attendance_employees"><input class="form-control search-select-input" type="text" id="fltEmpSearch" placeholder="All employees: type to search" value="<?= e($empLabel) ?>" autocomplete="off"><input type="hidden" name="employee" value="<?= $emp > 0 ? $emp : '' ?>"><div class="search-results"></div></div></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-reports.php"><i class="fa fa-undo"></i> Reset</a></div>
  </form>
  <div class="d-flex flex-wrap gap-2 mb-3 align-items-center"><span class="small text-muted">Quick range for <?= e(date('F Y', strtotime($pm . '-01'))) ?>:</span>
    <?php foreach ($presets as $lab => [$pf, $pt]): ?><a class="btn btn-sm <?= $from === $pf && $to === $pt ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-reports.php?<?= e(http_build_query(['from' => $pf, 'to' => $pt, 'department' => $dept, 'employee' => $emp])) ?>"><?= e($lab) ?></a><?php endforeach; ?>
    <a class="btn btn-sm btn-outline-secondary" href="attendance-reports.php?<?= e(http_build_query(['from' => date('Y-m-01', strtotime($pm . '-01 -1 month')), 'to' => date('Y-m-t', strtotime($pm . '-01 -1 month')), 'department' => $dept, 'employee' => $emp])) ?>"><i class="fa fa-chevron-left"></i> Previous month</a>
    <a class="btn btn-sm <?= $from === date('Y-m-01') && $to === date('Y-m-t') ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-reports.php?<?= e(http_build_query(['from' => date('Y-m-01'), 'to' => date('Y-m-t'), 'department' => $dept, 'employee' => $emp])) ?>">This month</a>
    <?php $nm = date('Y-m-01', strtotime($pm . '-01 +1 month')); ?><a class="btn btn-sm btn-outline-secondary <?= $nm > date('Y-m-01') ? 'disabled' : '' ?>" <?= $nm > date('Y-m-01') ? 'aria-disabled="true" tabindex="-1"' : '' ?> href="attendance-reports.php?<?= e(http_build_query(['from' => $nm, 'to' => date('Y-m-t', strtotime($nm)), 'department' => $dept, 'employee' => $emp])) ?>">Next month <i class="fa fa-chevron-right"></i></a></div>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-users"></i></span><div><strong><?= count($att['rows']) ?></strong><small>Employees</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-percent"></i></span><div><strong><?= $rate === null ? '—' : e(number_format($rate, 1)) . '%' ?></strong><small>Attendance rate</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$tot['late'] ?></strong><small>Late arrivals</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$tot['absent'] ?></strong><small>Absent days</small></div></div>
  </div>
  <div class="hr-panel hr-table-panel">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h3 class="mb-0">Summary <small class="text-muted">(<?= count($att['rows']) ?>)</small></h3><input type="search" class="form-control form-control-sm hr-search" id="hrSearch" placeholder="Search within results"></div>
    <div class="table-responsive"><table class="table hr-table" id="hrTable"><thead><tr><th>#</th><th>Employee</th><th>Check no.</th><th>Department</th><th class="text-center">Working days</th><th class="text-center">Present</th><th class="text-center">Late</th><th class="text-center">Absent</th><th class="text-center">Leave</th><th class="text-center" title="Days with a missing check-in or check-out">Incomplete</th><th class="text-center" title="Weekend / holiday days worked">Extra days</th><th class="text-center">Hours</th><th class="text-center">Rate</th></tr></thead><tbody>
    <?php foreach ($att['rows'] as $i => $r): $s = $r['sum']; ?>
      <tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($r['name']) ?></td><td><?= e((string)$r['check_no']) ?></td><td><?= e((string)($r['department'] ?: '—')) ?></td>
        <td class="text-center"><?= (int)$s['working'] ?></td><td class="text-center"><?= (int)$s['present'] ?></td><td class="text-center"><?= (int)$s['late'] ?></td><td class="text-center <?= $s['absent'] ? 'text-danger fw-semibold' : '' ?>"><?= (int)$s['absent'] ?></td>
        <td class="text-center"><?= (int)$s['leave'] ?><?php if ((int)($s['excused'] ?? 0)): ?><div class="small text-muted"><?= (int)$s['excused'] ?> excused sick</div><?php endif; ?></td><td class="text-center"><?= (int)$s['incomplete'] ?></td><td class="text-center"><?= (int)$s['extra'] ?></td><td class="text-center"><?= e(att_hm((int)$s['minutes'])) ?></td><td class="text-center"><?= $s['rate'] === null ? '—' : e(number_format((float)$s['rate'], 1)) . '%' ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$att['rows']): ?><tr><td colspan="13" class="text-center text-muted py-4">No enrolled employees match the selected filters.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
  <?php if ($att['rows'] && count($att['rows']) <= 60 && count($att['days']) <= 31): ?>
  <div class="hr-panel hr-table-panel"><h3>Attendance grid <small class="text-muted">P present · L late · I no check-out · A absent · V leave · H holiday</small></h3>
    <div class="table-responsive"><table class="table table-sm hr-table text-center" style="font-size:.78rem"><thead><tr><th class="text-start">Employee</th><?php foreach ($att['days'] as $d): ?><th style="min-width:26px"><?= (int)substr($d, 8) ?><div class="text-muted fw-normal"><?= e(substr(date('D', strtotime($d)), 0, 1)) ?></div></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach ($att['rows'] as $r): ?><tr><td class="text-start text-nowrap"><?= e($r['name']) ?></td>
      <?php foreach ($att['days'] as $d): $x = $r['days'][$d]['status']; ?><td class="<?= $x === 'Absent' ? 'text-danger fw-bold' : ($x === 'Late' ? 'text-warning fw-bold' : ($x === 'Present' ? 'text-success' : 'text-muted')) ?>"><?= e($cell[$x] ?? '') ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>
</div>
<script>(function(){var s=document.getElementById('hrSearch'),t=document.getElementById('hrTable');if(!s||!t)return;s.addEventListener('input',function(){var q=s.value.toLowerCase().trim();t.querySelectorAll('tbody tr').forEach(function(tr){tr.hidden=q!==''&&tr.textContent.toLowerCase().indexOf(q)===-1;});});})();</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
