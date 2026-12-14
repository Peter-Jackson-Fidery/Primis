<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_once __DIR__ . '/../includes/dashboard_widgets.php';
require_login();
if (!user_can('view_departmental_budget_utilisation')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$fy = bc_active_fy($pdo);
$canBreakdown = user_can('view_all_departmental_budgets');   // department names open the read-only budget breakdown
$scopeDept = bc_utilisation_scope($pdo, (int)(current_user_id() ?? 0));   // 0 = all departments
$rows = []; $tBudget = $tUsed = $tBalance = 0.0;
if ($fy) {
    // Budget per department for the active financial year. Balance falls when a fund request is saved and is returned when it is deleted,
    // so "consumed" = budget - balance = fund committed by requests.
    $q = $pdo->prepare("SELECT tg.department_id AS dept, COALESCE(SUM(b.budget),0) AS budget, COALESCE(SUM(b.balance),0) AS balance
        FROM tasksmis_budgets b JOIN tasksmis_targets tg ON tg.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id
        JOIN activity_statuses bs ON bs.id=b.is_active WHERE o.financial_year=? AND bs.status='Active' GROUP BY tg.department_id");
    $q->execute([(int)$fy['id']]);
    $byDept = []; foreach ($q->fetchAll() as $r) $byDept[(int)$r['dept']] = $r;
    $list = [];
    $deptSql = 'SELECT id, name, abbreviation FROM departments WHERE is_active=1' . ($scopeDept !== 0 ? ' AND id=' . max(0, $scopeDept) : '') . ' ORDER BY name';
    foreach ($pdo->query($deptSql)->fetchAll() as $d) {
        $b = $byDept[(int)$d['id']] ?? ['budget' => 0, 'balance' => 0];
        $list[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'abbreviation' => $d['abbreviation'], 'budget' => $b['budget'], 'balance' => $b['balance']];
    }
    foreach ($list as $r) {
        $budget = (float)$r['budget']; $balance = (float)$r['balance'];
        if ($budget <= 0 && $balance == 0.0) continue;                      // departments without any budget are left out
        $used = max(0.0, $budget - $balance);
        $used_pct = pm_percent($used, $budget); $rem_pct = $budget > 0 ? max(0.0, 100 - $used_pct) : 0.0;
        $rows[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'abbr' => (string)($r['abbreviation'] ?? ''), 'budget' => $budget, 'used' => $used, 'balance' => $balance, 'used_pct' => $used_pct, 'rem_pct' => $rem_pct];
        $tBudget += $budget; $tUsed += $used; $tBalance += $balance;
    }
}
$tUsedPct = pm_percent($tUsed, $tBudget); $tRemPct = $tBudget > 0 ? max(0.0, 100 - $tUsedPct) : 0.0;
$fmtPct = static fn(float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.') . '%';
$title = 'Departmental Budget Utilisation';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<style>
.db-top{display:grid;grid-template-columns:minmax(0,1fr) 260px;gap:1rem;align-items:stretch;margin-bottom:1rem}
.db-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.9rem}
.db-ring{display:flex;flex-direction:column;align-items:center;justify-content:center;background:#fff;border:1px solid #e3e9f2;border-radius:16px;padding:1rem;box-shadow:0 8px 22px rgba(24,46,82,.07)}
.db-ring .dash-ring{width:150px;height:150px}.db-ring .dash-ring-hole{width:108px;height:108px}.db-ring .dash-ring-hole strong{font-size:24px}
.db-ring small{margin-top:.5rem;color:#64748b;text-align:center}
.db-split{display:flex;height:1.15rem;border-radius:99px;overflow:hidden;background:#e6ecf5;min-width:200px}
.db-split .u{background:linear-gradient(90deg,#2563eb,#3b82f6)}.db-split .u.hi{background:linear-gradient(90deg,#dc2626,#ef4444)}.db-split .u.mid{background:linear-gradient(90deg,#f59e0b,#fbbf24)}.db-split .r{background:#bbf7d0}
.db-pct{font-variant-numeric:tabular-nums;font-weight:700;white-space:nowrap}.db-pct.u{color:#1d4ed8}.db-pct.r{color:#15803d}
.db-total td{font-weight:700;background:#eef3fa}
@media(max-width:767.98px){.db-top{grid-template-columns:1fr}}
</style>
<section class="page-content management-frame">
<?php if (!$fy): ?><div class="alert alert-warning">No active financial year is configured.</div><?php else: ?>
<div class="db-top">
  <div class="db-cards dashboard-modern">
    <div class="dashboard-stat-card" style="--tone:#2563eb"><div class="dashboard-stat-icon"><i class="fa fa-calculator"></i></div><div class="stat-label">Total budget</div><div class="stat-value tm-money">Tsh <?= bc_money($tBudget) ?></div><div class="dashboard-stat-foot"><?= count($rows) ?> department(s)</div></div>
    <div class="dashboard-stat-card" style="--tone:#f59e0b"><div class="dashboard-stat-icon"><i class="fa fa-shopping-cart"></i></div><div class="stat-label">Amount consumed</div><div class="stat-value tm-money">Tsh <?= bc_money($tUsed) ?></div><div class="dashboard-stat-foot"><?= e($fmtPct($tUsedPct)) ?> of budget</div></div>
    <div class="dashboard-stat-card" style="--tone:#16a34a"><div class="dashboard-stat-icon"><i class="fa fa-balance-scale"></i></div><div class="stat-label">Budget balance</div><div class="stat-value tm-money">Tsh <?= bc_money($tBalance) ?></div><div class="dashboard-stat-foot"><?= e($fmtPct($tRemPct)) ?> remaining</div></div>
    <div class="dashboard-stat-card" style="--tone:#8b5cf6"><div class="dashboard-stat-icon"><i class="fa fa-percent"></i></div><div class="stat-label">Consumed / Remaining</div><div class="stat-value tm-money"><?= e($fmtPct($tUsedPct)) ?> / <?= e($fmtPct($tRemPct)) ?></div><div class="dashboard-stat-foot">All departments</div></div>
  </div>
  <div class="db-ring"><?= dash_ring($tUsedPct, $tUsedPct > 85 ? '#dc2626' : ($tUsedPct > 60 ? '#f59e0b' : '#2563eb'), 'consumed', '#bbf7d0') ?><small>Consumed (blue/amber/red) against remaining (green)</small></div>
</div>
<div class="row g-2 mb-3"><div class="col-md-5"><input class="form-control" id="pmSearch" placeholder="Search department"></div></div>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive">
<table data-export="Department budget utilisation" class="table table-hover align-middle pm-table" id="pmTable">
<thead><tr><th>S/No.</th><th>Department</th><th class="text-end">Budget (Tsh)</th><th class="text-end">Consumed (Tsh)</th><th class="text-end">Balance (Tsh)</th><th class="text-end">% Consumed</th><th class="text-end">% Remaining</th><th>Utilisation</th></tr></thead>
<tbody>
<?php foreach ($rows as $i => $r): $cls = $r['used_pct'] > 85 ? 'hi' : ($r['used_pct'] > 60 ? 'mid' : ''); ?>
<tr class="pm-row"><td><?= $i + 1 ?></td><td><?= $canBreakdown ? '<a href="budget-breakdown.php?department=' . (int)$r['id'] . '" title="Open the budget lines of this department">' . e($r['name']) . ' <i class="fa fa-external-link small"></i></a>' : e($r['name']) ?><?= $r['abbr'] !== '' ? ' <span class="text-muted small">(' . e($r['abbr']) . ')</span>' : '' ?></td>
<td class="pm-num"><?= bc_money($r['budget']) ?></td><td class="pm-num"><?= bc_money($r['used']) ?></td><td class="pm-num"><?= bc_money($r['balance']) ?></td>
<td class="pm-num db-pct u"><?= e($fmtPct($r['used_pct'])) ?></td><td class="pm-num db-pct r"><?= e($fmtPct($r['rem_pct'])) ?></td>
<td><div class="db-split" role="img" aria-label="<?= e($fmtPct($r['used_pct'])) ?> consumed"><span class="u <?= $cls ?>" style="width:<?= number_format(min(100, $r['used_pct']), 2, '.', '') ?>%"></span><span class="r" style="width:<?= number_format($r['budget'] > 0 ? $r['rem_pct'] : 0, 2, '.', '') ?>%"></span></div></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No departmental budgets have been created for this financial year yet.</td></tr>
<?php else: ?><tr class="db-total"><td></td><td>Total</td><td class="pm-num"><?= bc_money($tBudget) ?></td><td class="pm-num"><?= bc_money($tUsed) ?></td><td class="pm-num"><?= bc_money($tBalance) ?></td><td class="pm-num"><?= e($fmtPct($tUsedPct)) ?></td><td class="pm-num"><?= e($fmtPct($tRemPct)) ?></td><td></td></tr><?php endif; ?>
</tbody>
<tfoot><tr><th>S/No.</th><th>Department</th><th class="text-end">Budget (Tsh)</th><th class="text-end">Consumed (Tsh)</th><th class="text-end">Balance (Tsh)</th><th class="text-end">% Consumed</th><th class="text-end">% Remaining</th><th>Utilisation</th></tr></tfoot>
</table></div></div></div>
<?php endif; ?></section>
<?= pm_filter_js('pmSearch', 'pmTable') ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
