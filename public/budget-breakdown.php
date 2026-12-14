<?php
declare(strict_types=1);
/**
 * Department Budget Breakdown (read only).
 * The active budget lines of any department for the active financial year, grouped objective > target > activity,
 * with budget, consumed (budget - balance = fund committed by saved fund requests) and balance at every level.
 * Holders of "view_all_departmental_budgets" (AAS PC by default) see every department; nothing here can be changed.
 * ?department=ID selects the department; Excel and PDF downloads come from budget-breakdown-export.php.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_breakdown.php';
require_login();
if (!user_can('view_all_departmental_budgets')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$fy = bc_active_fy($pdo);
$departments = $fy ? bb_departments($pdo, (int)$fy['id']) : [];
$deptId = (int)($_GET['department'] ?? 0);
if (!isset($departments[$deptId])) $deptId = (int)(array_key_first($departments) ?? 0);
$dept = $departments[$deptId] ?? null;
// Same data as the Excel/PDF downloads (includes/budget_breakdown.php), so the page and the files always agree.
$x = ($fy && $dept) ? bb_data($pdo, $fy, $dept) : ['lines' => [], 'tree' => [], 'budget' => 0.0, 'used' => 0.0, 'balance' => 0.0, 'ceiling' => null];
$lines = $x['lines']; $tree = $x['tree']; $tBudget = $x['budget']; $tUsed = $x['used']; $tBalance = $x['balance']; $ceiling = $x['ceiling'];
$pct = static fn(float $part, float $whole): string => $whole > 0 ? rtrim(rtrim(number_format($part / $whole * 100, 1), '0'), '.') . '%' : '—';
$money = static fn($v): string => bc_money($v);
$used = static fn(array $x): float => max(0.0, (float)$x['budget'] - (float)$x['balance']);

$title = 'Department Budget Breakdown';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<style>
.bb-tools{display:flex;flex-wrap:wrap;gap:.6rem;align-items:center;margin-bottom:1rem}
.bb-tools .form-select{max-width:380px}.bb-tools .form-control{max-width:300px}
.bb-table td,.bb-table th{vertical-align:middle}
/* Row colours set through Bootstrap's table variables so hover/striping cannot paint over them; dark text on light tints for contrast. */
#bbTable tr.bb-obj > td{--bs-table-bg:#cfe0f7;--bs-table-bg-state:#cfe0f7;--bs-table-color:#0b2545;--bs-table-color-state:#0b2545;color:#0b2545!important;font-weight:800;border-top:2px solid #1d4ed8}
#bbTable tr.bb-tgt > td{--bs-table-bg:#e8f0fb;--bs-table-bg-state:#e8f0fb;--bs-table-color:#12305a;--bs-table-color-state:#12305a;color:#12305a!important;font-weight:700}
#bbTable tr.bb-act > td{--bs-table-bg:#f5f8fc;--bs-table-bg-state:#f5f8fc;--bs-table-color:#1e293b;--bs-table-color-state:#1e293b;color:#1e293b!important;font-weight:600}
#bbTable tr.bb-tgt > td:first-child{padding-left:1.2rem}
#bbTable tr.bb-act > td:first-child{padding-left:2rem}
#bbTable tr.bb-line > td:first-child{padding-left:3.2rem}
.bb-act .bb-toggle{cursor:pointer;user-select:none}
.bb-code{display:inline-block;min-width:3.2em;margin-right:.35rem;padding:.05rem .4rem;border-radius:6px;background:rgba(15,23,42,.08);font-weight:800;letter-spacing:.3px;text-transform:uppercase}
.bb-obj .bb-code{background:#1d4ed8;color:#fff}
.bb-tgt .bb-code{background:#dbeafe;color:#1e3a8a}
.bb-line .bb-code{font-weight:600;color:#475569;background:transparent;padding-left:0}
.bb-zero{color:#b91c1c!important;font-weight:700}
#bbTable tr.bb-total > td{--bs-table-bg:#e2e8f0;--bs-table-bg-state:#e2e8f0;color:#0f172a!important;font-weight:800}
.bb-ro{font-size:.78rem;background:#eef2ff;color:#3730a3;border-radius:99px;padding:.15rem .6rem;font-weight:700}
[data-bs-theme="dark"] #bbTable tr.bb-obj > td{--bs-table-bg:#1e3a64;--bs-table-bg-state:#1e3a64;color:#f1f5ff!important}
[data-bs-theme="dark"] #bbTable tr.bb-tgt > td{--bs-table-bg:#22314a;--bs-table-bg-state:#22314a;color:#dbe7fb!important}
[data-bs-theme="dark"] #bbTable tr.bb-act > td{--bs-table-bg:#1b2433;--bs-table-bg-state:#1b2433;color:#e2e8f0!important}
[data-bs-theme="dark"] #bbTable tr.bb-total > td{--bs-table-bg:#22314a;--bs-table-bg-state:#22314a;color:#f1f5ff!important}
[data-bs-theme="dark"] .bb-tgt .bb-code{background:#1e40af;color:#e0e7ff}[data-bs-theme="dark"] .bb-line .bb-code{color:#94a3b8}
</style>
<section class="page-content management-frame">
<?php if (!$fy): ?><div class="alert alert-warning">No active financial year is configured.</div>
<?php elseif (!$departments): ?><div class="alert alert-info">No department has recorded a budget for <?= e((string)$fy['financial_year']) ?> yet.</div>
<?php else: ?>
<form class="bb-tools" method="get">
  <select class="form-select" name="department" onchange="this.form.submit()" aria-label="Department">
    <?php foreach ($departments as $id => $d): ?><option value="<?= (int)$id ?>"<?= $id === $deptId ? ' selected' : '' ?>><?= e((string)$d['name']) ?> — Tsh <?= $money($d['budget']) ?></option><?php endforeach; ?>
  </select>
  <input class="form-control" id="bbSearch" type="search" placeholder="Search activity, GFS code or item">
  <div class="form-check"><input class="form-check-input" type="checkbox" id="bbBalance"><label class="form-check-label" for="bbBalance">Only lines with balance</label></div>
  <div class="hr-downloads ms-auto">
    <a class="btn hr-btn-excel" href="budget-breakdown-export.php?format=xlsx&amp;department=<?= (int)$deptId ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
    <a class="btn hr-btn-pdf" href="budget-breakdown-export.php?format=pdf&amp;department=<?= (int)$deptId ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a>
  </div>
</form>

<div class="pm-summary"><div class="pm-grid">
  <div class="pm-card"><span class="pm-lbl">Ceiling</span><strong><?= $ceiling !== null ? 'Tsh ' . $money($ceiling) : 'Not set' ?></strong></div>
  <div class="pm-card"><span class="pm-lbl">Total budget</span><strong>Tsh <?= $money($tBudget) ?></strong><?php if ($ceiling): ?><small class="d-block text-muted"><?= $pct($tBudget, $ceiling) ?> of ceiling</small><?php endif; ?></div>
  <div class="pm-card"><span class="pm-lbl">Consumed</span><strong>Tsh <?= $money($tUsed) ?></strong><small class="d-block text-muted"><?= $pct($tUsed, $tBudget) ?> of budget</small></div>
  <div class="pm-card"><span class="pm-lbl">Balance</span><strong>Tsh <?= $money($tBalance) ?></strong><small class="d-block text-muted"><?= $pct($tBalance, $tBudget) ?> remaining</small></div></div></div>

<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive">
<table class="table align-middle pm-table bb-table" id="bbTable">
<thead><tr><th>Code / Item</th><th class="text-end">Budget (Tsh)</th><th class="text-end">Consumed (Tsh)</th><th class="text-end">Balance (Tsh)</th><th class="text-end">% Consumed</th></tr></thead>
<tbody>
<?php $ai = 0; foreach ($tree as $oc => $o): ?>
<tr class="bb-obj" data-obj="<?= e((string)$oc) ?>"><td><span class="bb-code"><?= e((string)$oc) ?></span> <?= e((string)$o['name']) ?></td><td class="pm-num"><?= $money($o['budget']) ?></td><td class="pm-num"><?= $money($used($o)) ?></td><td class="pm-num"><?= $money($o['balance']) ?></td><td class="pm-num"><?= $pct($used($o), (float)$o['budget']) ?></td></tr>
<?php foreach ($o['targets'] as $tc => $t): ?>
<tr class="bb-tgt" data-obj="<?= e((string)$oc) ?>" data-tgt="<?= e($oc . '|' . $tc) ?>"><td><span class="bb-code"><?= e((string)$tc) ?></span> <?= e((string)$t['name']) ?></td><td class="pm-num"><?= $money($t['budget']) ?></td><td class="pm-num"><?= $money($used($t)) ?></td><td class="pm-num"><?= $money($t['balance']) ?></td><td class="pm-num"><?= $pct($used($t), (float)$t['budget']) ?></td></tr>
<?php foreach ($t['activities'] as $ac => $a): $ai++; ?>
<tr class="bb-act" data-obj="<?= e((string)$oc) ?>" data-tgt="<?= e($oc . '|' . $tc) ?>" data-act="a<?= $ai ?>" data-text="<?= e(mb_strtolower($ac . ' ' . $a['name'])) ?>"><td class="bb-toggle" title="Show or hide the lines"><i class="fa fa-caret-down me-1"></i><span class="bb-code"><?= e((string)($ac !== '' ? $ac : '—')) ?></span> <?= e((string)$a['name']) ?></td><td class="pm-num"><?= $money($a['budget']) ?></td><td class="pm-num"><?= $money($used($a)) ?></td><td class="pm-num<?= (float)$a['balance'] <= 0 ? ' bb-zero' : '' ?>"><?= $money($a['balance']) ?></td><td class="pm-num"><?= $pct($used($a), (float)$a['budget']) ?></td></tr>
<?php foreach ($a['lines'] as $l): $lb = (float)$l['budget']; $lbal = (float)$l['balance']; $lu = max(0.0, $lb - $lbal); ?>
<tr class="bb-line" data-act="a<?= $ai ?>" data-balance="<?= $lbal > 0 ? 1 : 0 ?>" data-text="<?= e(mb_strtolower($ac . ' ' . $a['name'] . ' ' . $l['gfs'] . ' ' . $l['descr'])) ?>"><td><span class="bb-code"><?= e((string)$l['gfs']) ?></span> <?= e((string)$l['descr']) ?></td><td class="pm-num"><?= $money($lb) ?></td><td class="pm-num"><?= $money($lu) ?></td><td class="pm-num<?= $lbal <= 0 ? ' bb-zero' : '' ?>"><?= $money($lbal) ?></td><td class="pm-num"><?= $pct($lu, $lb) ?></td></tr>
<?php endforeach; endforeach; endforeach; endforeach; ?>
<tr class="bb-total"><td>Total — <?= e((string)$dept['name']) ?></td><td class="pm-num"><?= $money($tBudget) ?></td><td class="pm-num"><?= $money($tUsed) ?></td><td class="pm-num"><?= $money($tBalance) ?></td><td class="pm-num"><?= $pct($tUsed, $tBudget) ?></td></tr>
<tr id="bbNone" class="d-none"><td colspan="5" class="text-center text-muted py-4">No budget line matches the search.</td></tr>
</tbody>
</table></div></div></div>
<?php endif; ?>
</section>
<script>
(function () {
  var table = document.getElementById('bbTable'); if (!table) return;
  var search = document.getElementById('bbSearch'), onlyBal = document.getElementById('bbBalance');
  var collapsed = {};
  function apply() {
    var q = (search.value || '').trim().toLowerCase(), needBal = onlyBal.checked, shownAct = {}, any = false;
    table.querySelectorAll('tr.bb-line').forEach(function (tr) {
      var ok = (!q || tr.dataset.text.indexOf(q) !== -1) && (!needBal || tr.dataset.balance === '1');
      if (ok) { shownAct[tr.dataset.act] = true; any = true; }
      tr.classList.toggle('d-none', !ok || !!collapsed[tr.dataset.act]);
    });
    var shownTgt = {}, shownObj = {};
    table.querySelectorAll('tr.bb-act').forEach(function (tr) {
      var ok = !!shownAct[tr.dataset.act]; tr.classList.toggle('d-none', !ok);
      if (ok) { shownTgt[tr.dataset.tgt] = true; shownObj[tr.dataset.obj] = true; }
    });
    table.querySelectorAll('tr.bb-tgt').forEach(function (tr) { tr.classList.toggle('d-none', !shownTgt[tr.dataset.tgt]); });
    table.querySelectorAll('tr.bb-obj').forEach(function (tr) { tr.classList.toggle('d-none', !shownObj[tr.dataset.obj]); });
    document.getElementById('bbNone').classList.toggle('d-none', any);
  }
  table.querySelectorAll('tr.bb-act .bb-toggle').forEach(function (td) {
    td.addEventListener('click', function () {
      var id = td.parentNode.dataset.act; collapsed[id] = !collapsed[id];
      var i = td.querySelector('i'); i.className = collapsed[id] ? 'fa fa-caret-right me-1' : 'fa fa-caret-down me-1';
      apply();
    });
  });
  search.addEventListener('input', apply); onlyBal.addEventListener('change', apply);
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
