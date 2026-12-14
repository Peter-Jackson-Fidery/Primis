<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_dashboard.php';
require_login();

if (!user_can('view_my_attendance_report')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$title = 'My Attendance Report'; $error = '';
$okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01')); if (!$okDate($from)) $from = date('Y-m-01');
$to = (string)($_GET['to'] ?? date('Y-m-t', strtotime($from))); if (!$okDate($to) || $to < $from) $to = date('Y-m-t', strtotime($from));
if ((strtotime($to) - strtotime($from)) / 86400 > 365) $to = date('Y-m-d', strtotime($from) + 365 * 86400);
$pm = date('Y-m', strtotime($from));
$presets = ['1st - 15th' => [$pm . '-01', $pm . '-15'], '16th - end of month' => [$pm . '-16', date('Y-m-t', strtotime($pm . '-01'))], 'Whole month' => [$pm . '-01', date('Y-m-t', strtotime($pm . '-01'))]];
$row = null;
try { $row = attd_mine($pdo, $from, $to); } catch (Throwable $e) { $error = 'Your report could not be loaded.'; error_log('PRIMIS my report: ' . $e->getMessage()); }
$qs = http_build_query(['mine' => 1, 'from' => $from, 'to' => $to]);
$statusColor = ['Present' => 'success', 'Late' => 'orange', 'Incomplete' => 'warning', 'Absent' => 'danger', 'On Leave' => 'purple', 'Holiday' => 'primary', 'Weekend' => 'secondary', 'Not yet in' => 'secondary'];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($row): ?><div class="hr-downloads"><a class="btn hr-btn-excel" href="attendance-report-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a><a class="btn hr-btn-pdf" href="attendance-report-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a></div><?php endif; ?></div>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="get" class="hr-filters" autocomplete="off"><div class="hr-f"><label>From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>" required></div><div class="hr-f"><label>To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>" required></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-my-report.php"><i class="fa fa-undo"></i> Reset</a></div></form>
  <div class="d-flex flex-wrap gap-2 mb-3 align-items-center"><span class="small text-muted">Quick range for <?= e(date('F Y', strtotime($pm . '-01'))) ?>:</span>
    <?php foreach ($presets as $lab => [$pf, $pt]): ?><a class="btn btn-sm <?= $from === $pf && $to === $pt ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-my-report.php?<?= e(http_build_query(['from' => $pf, 'to' => $pt])) ?>"><?= e($lab) ?></a><?php endforeach; ?>
    <a class="btn btn-sm btn-outline-secondary" href="attendance-my-report.php?<?= e(http_build_query(['from' => date('Y-m-01', strtotime($pm . '-01 -1 month')), 'to' => date('Y-m-t', strtotime($pm . '-01 -1 month'))])) ?>"><i class="fa fa-chevron-left"></i> Previous month</a>
    <a class="btn btn-sm <?= $from === date('Y-m-01') && $to === date('Y-m-t') ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-my-report.php?<?= e(http_build_query(['from' => date('Y-m-01'), 'to' => date('Y-m-t')])) ?>">This month</a>
    <?php $nm = date('Y-m-01', strtotime($pm . '-01 +1 month')); ?><a class="btn btn-sm btn-outline-secondary <?= $nm > date('Y-m-01') ? 'disabled' : '' ?>" <?= $nm > date('Y-m-01') ? 'aria-disabled="true" tabindex="-1"' : '' ?> href="attendance-my-report.php?<?= e(http_build_query(['from' => $nm, 'to' => date('Y-m-t', strtotime($nm))])) ?>">Next month <i class="fa fa-chevron-right"></i></a></div>
  <?php if (!$row): ?><div class="alert alert-info">You are not enrolled on the attendance terminal, or your account is not linked to an employee record. Please contact HR or the administrator.</div>
  <?php else: $s = $row['sum']; ?>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-calendar"></i></span><div><strong><?= (int)$s['working'] ?></strong><small>Working days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)$s['present'] ?></strong><small>Days present</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-clock-o"></i></span><div><strong><?= (int)$s['late'] ?></strong><small>Days late</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-user-times"></i></span><div><strong><?= (int)$s['absent'] ?></strong><small>Days absent</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-plane"></i></span><div><strong><?= (int)$s['leave'] ?></strong><small>Leave days</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-percent"></i></span><div><strong><?= $s['rate'] === null ? '—' : e(number_format((float)$s['rate'], 1)) . '%' ?></strong><small>Attendance rate</small></div></div>
  </div>
  <div class="hr-panel hr-table-panel"><div class="table-responsive"><table class="table hr-table"><thead><tr><th>Date</th><th>Day</th><th>Check-in</th><th>Check-out</th><th>Hours</th><th>Status</th><th>Remarks</th></tr></thead><tbody>
    <?php foreach ($row['days'] as $x): if ($x['status'] === '') continue; ?>
      <tr><td><?= e(date('d M Y', strtotime($x['date']))) ?></td><td><?= e(date('D', strtotime($x['date']))) ?></td><td><?= e($x['in'] ?? '—') ?></td><td><?= e($x['out'] ?? '—') ?></td><td><?= $x['minutes'] ? e(att_hm((int)$x['minutes'])) : '—' ?></td><td><span class="hr-pill st-<?= e($statusColor[$x['status']] ?? 'secondary') ?>"><?= e($x['status']) ?></span></td><td class="small text-muted"><?= e($x['note']) ?></td></tr>
    <?php endforeach; ?></tbody></table></div></div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
