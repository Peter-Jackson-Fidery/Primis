<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_once __DIR__ . '/../includes/task_reports.php';
require_login();
if (!user_can('view_task_reports')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$scope = trp_scope($pdo, $userId);
$o = trp_options($_GET, $scope);
$x = trp_data($pdo, $o);
$depts = $scope['all'] ? trp_departments($pdo) : [];
$impLevels = trp_status_names($pdo, 'tasksmis_imp_statuses');
$isFund = $x['kind'] === 'fund'; $t = $x['totals'];
$primary = TRP_PRIMARY[$o['type']] ?? null; $cols = [['req','Requested'],['ana','Analysed'],['app','Approved'],['paid','Paid'],['rec','Received']];
$q = http_build_query(['type' => $o['type'], 'from' => $o['from'], 'to' => $o['to'], 'department' => $o['department'] > 0 ? $o['department'] : 0, 'level' => $o['level']]);
$limit = 500; $shown = array_slice($x['rows'], 0, $limit);
$title = 'Tasks Management Reports';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<style>
.trp-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.75rem;align-items:end}
.trp-tabs{display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:1rem}
.trp-tabs a{padding:.4rem .85rem;border-radius:999px;border:1px solid #d6deea;text-decoration:none;color:#334155;font-weight:600;font-size:.88rem;background:#fff}
.trp-tabs a.active{background:#1a73b8;border-color:#1a73b8;color:#fff}
.trp-prim{font-weight:700}
.task-request-summary{border:1px solid #cfe0f8;background:linear-gradient(135deg,#f4f8ff 0%,#eef7ff 50%,#f5fbff 100%);color:#17345b;border-radius:14px;padding:1.25rem;box-shadow:0 5px 18px rgba(26,69,120,.08)}
.task-summary-title{font-size:1.05rem;font-weight:800;margin-bottom:1rem;color:#173b68}
.task-summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.8rem;margin-bottom:.85rem}
.task-summary-item{background:#fff;border:1px solid #dce8f7;border-radius:10px;padding:.85rem .7rem;display:flex;flex-direction:column;gap:.35rem}
.task-summary-label{font-size:.78rem;color:#63748d;font-weight:700}
.task-summary-item strong{font-size:1.15rem;color:#0f5c8d;font-variant-numeric:tabular-nums}
.task-request-summary small{color:#64748b}
.task-summary-grid{grid-template-columns:1fr}
.task-request-summary .task-summary-grid{display:grid;gap:.8rem}
@media(max-width:991.98px){.task-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))!important}}
.pm-grid.trp-grid{grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}
/* one row for the tabs and for the filters; every block shares the same vertical spacing as the data-table pages */
.trp-tabs{flex-wrap:nowrap;overflow-x:auto;margin-bottom:1rem}.trp-tabs a{flex:1 1 0;text-align:center;white-space:nowrap}
</style>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-approval-page task-pay-page">
<div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><?php if ($scope['can_download']): ?><div class="hr-downloads"><a class="btn hr-btn-excel" href="task-report-export.php?format=xlsx&amp;<?= e($q) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a><a class="btn hr-btn-pdf" href="task-report-export.php?format=pdf&amp;<?= e($q) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a></div><?php endif; ?></div>

<div class="trp-tabs" role="tablist"><?php foreach (TRP_TYPES as $k => $d): ?><a class="<?= $k === $o['type'] ? 'active' : '' ?>" href="?<?= e(http_build_query(['type' => $k, 'from' => $o['from'], 'to' => $o['to'], 'department' => max(0, $o['department']), 'level' => 0])) ?>"><?= e($d[0]) ?></a><?php endforeach; ?></div>

<form method="get" class="row g-2 mb-3 align-items-end" autocomplete="off">
  <input type="hidden" name="type" value="<?= e($o['type']) ?>">
  <!-- months of the tasks (tasksmis_tasks.month / .year), at most 12 months -->
  <div class="col-lg"><label class="form-label small fw-semibold" for="from">From (month and year)</label><input class="form-control" type="month" id="from" name="from" value="<?= e($o['from']) ?>" pattern="\d{4}-\d{2}" placeholder="YYYY-MM" required></div>
  <div class="col-lg"><label class="form-label small fw-semibold" for="to">To (month and year)</label><input class="form-control" type="month" id="to" name="to" value="<?= e($o['to']) ?>" min="<?= e($o['from']) ?>" pattern="\d{4}-\d{2}" placeholder="YYYY-MM" required></div>
  <?php if ($scope['all']): ?><div class="col-lg"><label class="form-label small fw-semibold" for="department">Section/Unit</label><select class="form-select" id="department" name="department"><option value="0">All sections/units</option><?php foreach ($depts as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $o['department'] === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <?php if ($o['type'] === 'implementation'): ?><div class="col-lg"><label class="form-label small fw-semibold" for="level">Level</label><select class="form-select" id="level" name="level"><option value="0">All levels</option><?php foreach ($impLevels as $id => $nm): ?><option value="<?= (int)$id ?>" <?= $o['level'] === $id ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <div class="col-lg"><button class="btn btn-primary w-100" type="submit"><i class="fa fa-search me-1"></i> Show report</button></div>
</form>

<?php if (!empty($x['empty_reason'])): ?><div class="alert alert-warning"><?= e($x['empty_reason']) ?></div><?php endif; ?>

<?php
$kpi = [];
if ($isFund) { $kpi[] = ['Requests', (int)($t['n'] ?? 0), 'fa-file-text-o', 'c1']; $ci = 2; foreach ($cols as [$k, $lab]) { $kpi[] = [$lab . ' (Tsh)', trp_money($t[$k] ?? 0), 'fa-money', 'c' . $ci]; $ci = $ci % 4 + 1; } }
else { $kpi = [['Tasks', (int)($t['n'] ?? 0), 'fa-file-text-o', 'c1'], ['Average completion', number_format((float)($t['avg'] ?? 0), 1) . '%', 'fa-tasks', 'c2'], ['Fund approved (Tsh)', trp_money($t['app'] ?? 0), 'fa-check-circle-o', 'c3'], ['Fund received (Tsh)', trp_money($t['rec'] ?? 0), 'fa-money', 'c4']]; foreach ($x['by_level'] as $lv => $n) $kpi[] = [$lv, (int)$n, 'fa-flag-o', 'c1']; }
?>
<div class="task-request-summary alert mb-3 text-center" role="status"><div class="task-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i><?= e(TRP_TYPES[$o['type']][0]) ?> · <?= e(trp_labels($pdo, $o)['Period']) ?></div><div class="task-summary-grid" style="grid-template-columns:repeat(<?= count($kpi) ?>,minmax(0,1fr))"><?php foreach ($kpi as [$lab, $val]): ?><div class="task-summary-item"><span class="task-summary-label"><?= e($lab) ?></span><strong><?= e((string)$val) ?></strong></div><?php endforeach; ?></div></div>

<?php if (count($x['by_dept']) > 1): ?>
<h2 class="h6 mb-2">Summary per section/unit</h2><div class="table-responsive"><table class="table table-hover align-middle pm-table mb-0">
<?php if ($isFund): ?><thead><tr><th>Section/Unit</th><th class="text-end">Requests</th><?php foreach ($cols as $c): ?><th class="text-end"><?= e($c[1]) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($x['by_dept'] as $d): ?><tr><td><?= e($d['name']) ?></td><td class="pm-num"><?= (int)$d['n'] ?></td><?php foreach ($cols as $c): ?><td class="pm-num"><?= trp_money($d[$c[0]]) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php else: ?><thead><tr><th>Section/Unit</th><th class="text-end">Reports</th><th class="text-end">Average completion</th></tr></thead><tbody>
<?php foreach ($x['by_dept'] as $d): ?><tr><td><?= e($d['name']) ?></td><td class="pm-num"><?= (int)$d['n'] ?></td><td class="pm-num"><?= number_format($d['n'] ? $d['pct_sum'] / $d['n'] : 0, 1) ?>%</td></tr><?php endforeach; ?>
<?php endif; ?></tbody></table></div>
<?php endif; ?>

<h2 class="h6 mb-2 mt-3">Details (<?= count($x['rows']) ?>)</h2><div class="table-responsive"><table class="table table-hover align-middle pm-table mb-0" id="trpTable">
<?php if ($isFund): ?>
<thead><tr><th>S/No.</th><th>Section/Unit</th><th>Task</th><th>Month</th><th>Year</th><th>Status</th><?php foreach ($cols as $c): ?><th class="text-end"><?= e($c[1]) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($shown as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= e($r['abbr'] ?: $r['dep']) ?></td><td><?= e($r['task']) ?></td><td><?= e(trp_month_name($r['m'])) ?></td><td><?= e((string)$r['y']) ?></td><td><?= e($r['status']) ?></td>
<?php foreach (array_column($cols, 0) as $k): ?><td class="pm-num <?= $primary === $k ? 'trp-prim' : '' ?>"><?= trp_money($r[$k]) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php if ($shown): ?><tr class="fw-bold"><td></td><td colspan="5">Total</td><?php foreach (array_column($cols, 0) as $k): ?><td class="pm-num"><?= trp_money($t[$k]) ?></td><?php endforeach; ?></tr><?php endif; ?>
<?php else: ?>
<thead><tr><th>S/No.</th><th>Section/Unit</th><th>Task</th><th>Date requested</th><th>Month</th><th>Year</th><th>Level</th><th class="text-end">Complete</th><th class="text-end">Fund approved</th><th class="text-end">Fund received</th><th>Reported</th></tr></thead><tbody>
<?php foreach ($shown as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= e($r['abbr'] ?: $r['dep']) ?></td><td><?= e($r['task']) ?></td><td><?= e(date('d M Y', strtotime((string)$r['created']))) ?></td><td><?= e(trp_month_name($r['m'])) ?></td><td><?= e((string)$r['y']) ?></td><td><?= e($r['level']) ?></td><td class="pm-num"><?= number_format((float)$r['percentage'], 0) ?>%</td><td class="pm-num"><?= trp_money($r['app']) ?></td><td class="pm-num"><?= trp_money($r['rec']) ?></td><td><?= e(date('d M Y', strtotime($r['reported']))) ?></td></tr><?php endforeach; ?>
<?php endif; ?>
<?php if (!$x['rows']): ?><tr><td colspan="11" class="text-center text-muted py-4">No records for the selected period.</td></tr><?php endif; ?>
</tbody></table></div>
<?php if (count($x['rows']) > $limit): ?><div class="small text-muted mt-2">Showing the first <?= $limit ?> rows. The PDF and Excel downloads contain all <?= count($x['rows']) ?>.</div><?php endif; ?>
<?php if (!$scope['can_download']): ?><div class="small text-muted mt-2">You can view this report but you do not have permission to download it.</div><?php endif; ?>
</div></div>
<script>
/* start the page frame on the same vertical line as the menu (hamburger) button */
(function(){function align(){var f=document.querySelector('.page-content>.settings-table-frame'),b=document.querySelector('.sidebar-hamburger');if(!f||!b)return;f.style.marginLeft='0px';var d=b.getBoundingClientRect().left-f.getBoundingClientRect().left;if(Math.abs(d)>1)f.style.marginLeft=d+'px';}
window.addEventListener('load',align);window.addEventListener('resize',align);setTimeout(align,300);})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
