<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_extra.php';
require_login();

if (!user_can('view_attendance_reports')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canExport = user_can('export_attendance_reports');
$title = 'Extra Duty Report'; $error = '';
$okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01')); if (!$okDate($from)) $from = date('Y-m-01');
$to = (string)($_GET['to'] ?? date('Y-m-t', strtotime($from))); if (!$okDate($to) || $to < $from) $to = date('Y-m-t', strtotime($from));
if ((strtotime($to) - strtotime($from)) / 86400 > 365) $to = date('Y-m-d', strtotime($from) + 365 * 86400);
$dept = (int)($_GET['department'] ?? 0); $emp = (int)($_GET['employee'] ?? 0);
$type = (string)($_GET['type'] ?? 'all'); if (!in_array($type, ['all', 'days', 'hours'], true)) $type = 'all';
$pm = date('Y-m', strtotime($from));
$presets = ['1st - 15th' => [$pm . '-01', $pm . '-15'], '16th - end of month' => [$pm . '-16', date('Y-m-t', strtotime($pm . '-01'))], 'Whole month' => [$pm . '-01', date('Y-m-t', strtotime($pm . '-01'))]];
$x = ['rows' => [], 'people' => [], 'totals' => ['people' => 0, 'off_days' => 0, 'after_days' => 0, 'minutes' => 0]]; $departments = []; $empLabel = '';
try {
    $departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    if ($emp > 0) { $q = $pdo->prepare("SELECT CONCAT(CONCAT_WS(' ', firstname, NULLIF(middlename,''), surname), ' (', check_no, ')') FROM employees WHERE id=?"); $q->execute([$emp]); $empLabel = (string)$q->fetchColumn(); }   // the employee chosen in the filter
    $x = att_extra_duty($pdo, $from, $to, ['department' => $dept, 'employee_id' => $emp], $type);
} catch (Throwable $e) { $error = 'The report could not be loaded.'; error_log('PRIMIS extra duty: ' . $e->getMessage()); }
$t = $x['totals'];
$qs = http_build_query(['from' => $from, 'to' => $to, 'department' => $dept, 'employee' => $emp, 'type' => $type]);
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($canExport): ?><div class="hr-downloads">
      <a class="btn hr-btn-excel" href="attendance-extra-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
      <a class="btn hr-btn-pdf" href="attendance-extra-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a></div><?php endif; ?></div>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>" required></div>
    <div class="hr-f"><label>To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>" required></div>
    <div class="hr-f"><label>Type</label><select class="form-select" name="type"><option value="all" <?= $type === 'all' ? 'selected' : '' ?>>Weekend / holiday and after hours</option><option value="days" <?= $type === 'days' ? 'selected' : '' ?>>Weekends and holidays only</option><option value="hours" <?= $type === 'hours' ? 'selected' : '' ?>>After hours only</option></select></div>
    <div class="hr-f"><label>Department</label><select class="form-select" name="department"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dept === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label for="fltEmpSearch">Employee</label><div class="search-select" data-search-select data-url="api/search.php?type=attendance_employees"><input class="form-control search-select-input" type="text" id="fltEmpSearch" placeholder="All employees: type to search" value="<?= e($empLabel) ?>" autocomplete="off"><input type="hidden" name="employee" value="<?= $emp > 0 ? $emp : '' ?>"><div class="search-results"></div></div></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-extra-duty.php"><i class="fa fa-undo"></i> Reset</a></div>
  </form>
  <div class="d-flex flex-wrap gap-2 mb-3 align-items-center"><span class="small text-muted">Quick range for <?= e(date('F Y', strtotime($pm . '-01'))) ?>:</span>
    <?php foreach ($presets as $lab => [$pf, $pt]): ?><a class="btn btn-sm <?= $from === $pf && $to === $pt ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-extra-duty.php?<?= e(http_build_query(['from' => $pf, 'to' => $pt, 'department' => $dept, 'employee' => $emp, 'type' => $type])) ?>"><?= e($lab) ?></a><?php endforeach; ?></div>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-users"></i></span><div><strong><?= (int)$t['people'] ?></strong><small>Employees with extra duty</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-calendar"></i></span><div><strong><?= (int)$t['off_days'] ?></strong><small>Weekend / holiday days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-moon-o"></i></span><div><strong><?= (int)$t['after_days'] ?></strong><small>After-hours days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-clock-o"></i></span><div><strong><?= e(att_hm((int)$t['minutes'])) ?></strong><small>Total extra hours</small></div></div>
  </div>
  <div class="hr-panel hr-table-panel"><h3>Summary per employee <small class="text-muted">(<?= count($x['people']) ?>)</small></h3>
    <div class="table-responsive"><table class="table hr-table"><thead><tr><th>#</th><th>Employee</th><th>Check no.</th><th>Department</th><th class="text-center">Weekend / holiday days</th><th class="text-center">After-hours days</th><th class="text-center">Total hours</th></tr></thead><tbody>
    <?php foreach ($x['people'] as $i => $p): ?><tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($p['name']) ?></td><td><?= e((string)$p['check_no']) ?></td><td><?= e((string)($p['department'] ?: '—')) ?></td><td class="text-center"><?= (int)$p['off_days'] ?></td><td class="text-center"><?= (int)$p['after_days'] ?></td><td class="text-center fw-semibold"><?= e(att_hm((int)$p['minutes'])) ?></td></tr><?php endforeach; ?>
    <?php if (!$x['people']): ?><tr><td colspan="7" class="text-center text-muted py-4">No extra duty recorded for the selected period.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="hr-panel hr-table-panel"><h3>Daily details <small class="text-muted">(<?= count($x['rows']) ?>)</small></h3>
    <div class="table-responsive"><table class="table hr-table"><thead><tr><th>#</th><th>Employee</th><th>Check no.</th><th>Date</th><th>Day</th><th>Type</th><th>Check-in</th><th>Check-out</th><th class="text-center">Hours</th></tr></thead><tbody>
    <?php foreach ($x['rows'] as $i => $r): ?><tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($r['name']) ?></td><td><?= e((string)$r['check_no']) ?></td><td><?= e(date('d M Y', strtotime($r['date']))) ?></td><td><?= e($r['day']) ?></td><td><?= e($r['kind']) ?></td><td><?= e($r['in'] ?? '—') ?></td>
      <td><?= $r['out'] ? e($r['out']) : '<span class="text-danger small">No check-out</span>' ?></td><td class="text-center"><?= $r['out'] || $r['kind'] === 'After hours' ? e(att_hm((int)$r['minutes'])) : '—' ?></td></tr><?php endforeach; ?>
    <?php if (!$x['rows']): ?><tr><td colspan="9" class="text-center text-muted py-4">Nothing to show.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p class="small text-muted mb-0 mt-2">A weekend or holiday day with no check-out is listed with 0 hours because the end of the work cannot be known. HR can confirm it before paying.</p></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
