<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
if (!user_can_any(['view_departmental_ceiling', 'update_departmental_ceiling'])) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canUpdate = user_can('update_departmental_ceiling');
$errors = []; $success = '';
$fy = bc_active_fy($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canUpdate) throw new RuntimeException('You do not have permission to update departmental ceilings.');
        if (!$fy) throw new RuntimeException('No active financial year is configured.');
        $deptId = (int)($_POST['department_id'] ?? 0);
        $raw = str_replace([',', ' '], '', trim((string)($_POST['budget'] ?? '')));
        if (!preg_match('/^\d{1,15}$/', $raw)) throw new RuntimeException('Enter a valid ceiling amount (whole number, no decimals).');
        $d = $pdo->prepare('SELECT d.name FROM departments d WHERE d.id=? AND d.is_active=1'); $d->execute([$deptId]);
        $deptName = $d->fetchColumn();
        if ($deptName === false) throw new RuntimeException('Select a valid department.');
        $pdo->beginTransaction();
        $old = bc_ceiling($pdo, $deptId, (int)$fy['id'], true);
        $created = bc_department_total($pdo, $deptId, (int)$fy['id']);
        if ((float)$raw + 0.0001 < $created) throw new RuntimeException('The ceiling of ' . $deptName . ' cannot be lower than the budget already recorded for ' . $fy['financial_year'] . ' (Tsh ' . bc_money($created) . '). Enter at least Tsh ' . bc_money($created) . '.');
        $pdo->prepare('INSERT INTO tasksmis_departmental_ceiling (department_id, financial_year_id, budget) VALUES (?,?,?) ON DUPLICATE KEY UPDATE budget=VALUES(budget)')->execute([$deptId, (int)$fy['id'], $raw]);
        $pdo->commit();
        write_audit_log('budget_ceiling_set', 'Set the budget ceiling of ' . $deptName . ' (' . $fy['financial_year'] . ') to Tsh ' . bc_money($raw) . ($old !== null ? ' (was Tsh ' . bc_money($old) . ')' : ' (first ceiling)'));
        $_SESSION['bc_ceiling_flash'] = 'Ceiling of ' . $deptName . ' saved.';
        redirect('tasksmis-budget-ceiling.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e->getMessage();
    }
}
if (isset($_SESSION['bc_ceiling_flash'])) { $success = (string)$_SESSION['bc_ceiling_flash']; unset($_SESSION['bc_ceiling_flash']); }

$rows = []; $sumCeiling = $sumCreated = 0.0;
if ($fy) {
    foreach ($pdo->query('SELECT id, name FROM departments WHERE is_active=1 ORDER BY name')->fetchAll() as $d) {
        $c = bc_ceiling($pdo, (int)$d['id'], (int)$fy['id']);
        $t = bc_department_total($pdo, (int)$d['id'], (int)$fy['id']);
        $rows[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'ceiling' => $c, 'created' => $t];
        $sumCeiling += (float)$c; $sumCreated += ($c !== null ? $t : 0.0);
    }
}
$title = 'Budget Ceiling';
require_once __DIR__ . '/../includes/header.php'; require __DIR__ . '/../includes/tasksmis_config_tabs.php';
echo pm_css();
?>
<section class="page-content management-frame">
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?><?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<?php if (!$fy): ?><div class="alert alert-warning">No active financial year is configured.</div><?php else: ?>
<div class="pm-summary"><div class="pm-grid"><div class="pm-card"><span class="pm-lbl">Total ceilings set</span><strong>Tsh <?= bc_money($sumCeiling) ?>/=</strong></div><div class="pm-card"><span class="pm-lbl">Budget created (departments with a ceiling)</span><strong>Tsh <?= bc_money($sumCreated) ?>/=</strong></div></div></div>
<div class="alert alert-info small">A department without a ceiling has no limit: budget creation is not restricted until a ceiling is set.</div>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table data-export="Budget ceiling" class="table table-hover align-middle pm-table"><thead><tr><th>S/No.</th><th>Department</th><th class="text-end">Ceiling</th><th class="text-end">Budget created</th><th class="text-end">Remaining</th><th>Progress</th><?php if ($canUpdate): ?><th class="text-center">Action</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $i => $r): $pct = $r['ceiling'] !== null ? pm_percent($r['created'], $r['ceiling']) : 0.0; ?>
<tr><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td class="pm-num"><?= $r['ceiling'] !== null ? bc_money($r['ceiling']) : '<span class="text-muted">Not set</span>' ?></td><td class="pm-num"><?= bc_money($r['created']) ?></td><td class="pm-num"><?= $r['ceiling'] !== null ? bc_money(max(0, $r['ceiling'] - $r['created'])) : '—' ?></td><td><?= $r['ceiling'] !== null ? pm_bar($pct) : '<span class="text-muted">—</span>' ?></td>
<?php if ($canUpdate): ?><td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#ceilingModal" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-ceiling="<?= $r['ceiling'] !== null ? bc_money($r['ceiling']) : '' ?>" data-created="<?= bc_money($r['created']) ?>"><i class="fa fa-pencil me-1"></i><?= $r['ceiling'] !== null ? 'Edit' : 'Set' ?></button></td><?php endif; ?></tr>
<?php endforeach; ?><?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No active departments.</td></tr><?php endif; ?>
</tbody></table></div></div></div><?php endif; ?></section>

<?php if ($canUpdate && $fy): ?>
<div class="modal fade" id="ceilingModal" tabindex="-1" aria-labelledby="ceilingTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="department_id" id="ceilingDept">
<div class="modal-header"><h2 class="modal-title fs-5" id="ceilingTitle">Departmental ceiling</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="mb-3"><label class="form-label fw-semibold">Department</label><input type="text" class="form-control" id="ceilingName" readonly></div>
<div class="mb-1"><label for="ceilingAmount" class="form-label fw-semibold">Ceiling for <?= e((string)$fy['financial_year']) ?> (Tsh) <span class="text-danger">*</span></label><input type="text" class="form-control text-end" id="ceilingAmount" name="budget" inputmode="numeric" autocomplete="off" required></div>
<div class="form-text" id="ceilingHelp"></div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save ceiling</button></div></form></div></div></div>
<script>
(function(){const m=document.getElementById('ceilingModal'),a=document.getElementById('ceilingAmount');
 m.addEventListener('show.bs.modal',e=>{const b=e.relatedTarget;document.getElementById('ceilingDept').value=b.dataset.id;document.getElementById('ceilingName').value=b.dataset.name;a.value=b.dataset.ceiling||'';document.getElementById('ceilingHelp').textContent='Budget already recorded: Tsh '+b.dataset.created+'. The ceiling cannot be lower than this.'});
 a.addEventListener('input',()=>{const d=a.value.replace(/[^0-9]/g,'');a.value=d?Number(d).toLocaleString('en-US'):''});
 m.querySelector('form').addEventListener('submit',()=>{a.value=a.value.replace(/,/g,'')});
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
