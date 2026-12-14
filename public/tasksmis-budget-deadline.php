<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
if (!user_can_any(['view_budget_deadline', 'update_budget_deadline'])) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canUpdate = user_can('update_budget_deadline');
$errors = []; $success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canUpdate) throw new RuntimeException('You do not have permission to update the budget deadline.');
        $action = (string)($_POST['action'] ?? '');
        $fyId = (int)($_POST['financial_year_id'] ?? 0);
        $f = $pdo->prepare('SELECT financial_year FROM financial_years WHERE id=?'); $f->execute([$fyId]);
        $fyLabel = $f->fetchColumn();
        if ($fyLabel === false) throw new RuntimeException('Select a valid financial year.');
        $old = bc_deadline($pdo, $fyId);
        if ($action === 'clear_deadline') {
            $pdo->prepare('DELETE FROM tasksmis_budget_deadline WHERE financial_year_id=?')->execute([$fyId]);
            write_audit_log('budget_deadline_cleared', 'Removed the budget creation deadline of financial year ' . $fyLabel . ($old ? ' (was ' . $old . ')' : ''));
            $_SESSION['bc_deadline_flash'] = 'The budget creation deadline for ' . $fyLabel . ' was removed.';
            redirect('tasksmis-budget-deadline.php');
        }
        if ($action !== 'save_deadline') throw new RuntimeException('Unsupported action.');
        $value = trim((string)($_POST['budget_deadline'] ?? ''));
        $dt = DateTime::createFromFormat('!Y-m-d\TH:i:s', $value) ?: DateTime::createFromFormat('!Y-m-d\TH:i', $value);
        $dateErrors = DateTime::getLastErrors();
        if (!$dt || (is_array($dateErrors) && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) throw new RuntimeException('Enter a valid deadline date and time.');
        $dbValue = $dt->format('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO tasksmis_budget_deadline (financial_year_id, budget_deadline) VALUES (?,?) ON DUPLICATE KEY UPDATE budget_deadline=VALUES(budget_deadline)')->execute([$fyId, $dbValue]);
        write_audit_log('budget_deadline_set', 'Set the budget creation deadline of financial year ' . $fyLabel . ' to ' . $dbValue . ($old ? ' (was ' . $old . ')' : ''));
        $_SESSION['bc_deadline_flash'] = 'The budget creation deadline for ' . $fyLabel . ' was saved.';
        redirect('tasksmis-budget-deadline.php');
    } catch (Throwable $e) { $errors[] = $e->getMessage(); }
}
if (isset($_SESSION['bc_deadline_flash'])) { $success = (string)$_SESSION['bc_deadline_flash']; unset($_SESSION['bc_deadline_flash']); }

$rows = $pdo->query('SELECT fy.id, fy.financial_year, st.status FROM financial_years fy JOIN activity_statuses st ON st.id=fy.is_active ORDER BY fy.id DESC')->fetchAll();
foreach ($rows as &$r) { $r['deadline'] = bc_deadline($pdo, (int)$r['id']); $r['state'] = $r['deadline'] !== null ? task_deadline_status($r['deadline']) : null; }
unset($r);
$title = 'Budget Deadline';
require_once __DIR__ . '/../includes/header.php'; require __DIR__ . '/../includes/tasksmis_config_tabs.php';
?>
<section class="page-content management-frame">
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?><?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table data-export="Budget deadline" class="table table-hover align-middle"><thead><tr><th>S/No.</th><th>Financial year</th><th>Status</th><th>Deadline</th><th>Budget creation</th><?php if ($canUpdate): ?><th class="text-center">Action</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $i => $r): ?>
<tr><td><?= $i + 1 ?></td><td><?= e($r['financial_year']) ?></td><td><span class="badge <?= $r['status'] === 'Active' ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= e($r['status']) ?></span></td>
<td><?= $r['deadline'] !== null ? e(date('Y-m-d H:i:s', strtotime($r['deadline']))) : '<span class="text-muted">Not set</span>' ?></td>
<td><?php if ($r['state'] === null): ?><span class="badge text-bg-secondary">No deadline</span><?php elseif ($r['state']['passed']): ?><span class="badge text-bg-danger"><i class="fa fa-lock me-1"></i>Locked (deadline passed)</span><?php else: ?><span class="badge text-bg-success">Open</span><?php endif; ?></td>
<?php if ($canUpdate): ?><td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#deadlineModal" data-id="<?= (int)$r['id'] ?>" data-fy="<?= e($r['financial_year']) ?>" data-deadline="<?= $r['deadline'] !== null ? e(date('Y-m-d\TH:i:s', strtotime($r['deadline']))) : '' ?>" data-has="<?= $r['deadline'] !== null ? '1' : '0' ?>"><i class="fa fa-pencil me-1"></i><?= $r['deadline'] !== null ? 'Edit' : 'Set' ?></button></td><?php endif; ?></tr>
<?php endforeach; ?><?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">No financial years.</td></tr><?php endif; ?>
</tbody></table></div></div></div></section>
<?php if ($canUpdate): ?>
<div class="modal fade" id="deadlineModal" tabindex="-1" aria-labelledby="deadlineTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="financial_year_id" id="deadlineFy">
<div class="modal-header"><h2 class="modal-title fs-5" id="deadlineTitle">Budget creation deadline</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="mb-3"><label class="form-label fw-semibold">Financial year</label><input type="text" class="form-control" id="deadlineFyName" readonly></div>
<div><label for="deadlineValue" class="form-label fw-semibold">Deadline (date and time) <span class="text-danger">*</span></label><input type="datetime-local" step="1" class="form-control" id="deadlineValue" name="budget_deadline"></div></div>
<div class="modal-footer flex-wrap"><button type="submit" name="action" value="clear_deadline" class="btn btn-outline-danger me-auto d-none" id="deadlineClear" formnovalidate data-confirm="Budget creation will no longer lock automatically." data-confirm-title="Remove the deadline?" data-confirm-yes="Yes, remove it" data-confirm-no="Keep it">Remove deadline</button><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" name="action" value="save_deadline" class="btn btn-primary">Save deadline</button></div></form></div></div></div>
<script>
(function(){const m=document.getElementById('deadlineModal');m.addEventListener('show.bs.modal',e=>{const b=e.relatedTarget;document.getElementById('deadlineFy').value=b.dataset.id;document.getElementById('deadlineFyName').value=b.dataset.fy;const v=document.getElementById('deadlineValue');v.value=b.dataset.deadline||'';v.required=true;document.getElementById('deadlineClear').classList.toggle('d-none',b.dataset.has!=='1')});
 document.getElementById('deadlineClear').addEventListener('click',()=>{document.getElementById('deadlineValue').required=false})})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
