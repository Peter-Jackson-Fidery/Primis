<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
$canView = user_can('view_budget_progress');
$canLock = user_can('lock_unlock_budget');
if (!$canView && !$canLock) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$userId = (int)(current_user_id() ?? 0);
$fy = bc_active_fy($pdo);
$errors = [];

/* ---- lock / unlock a department's budget creation (server side permission, audited) ---- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canLock) throw new RuntimeException('You do not have permission to lock or unlock budget creation.');
        if (!$fy) throw new RuntimeException('No active financial year is configured.');
        $action = (string)($_POST['action'] ?? '');
        if (!in_array($action, ['lock_department', 'unlock_department', 'reopen_department', 'end_reopen'], true)) throw new RuntimeException('Unsupported action.');
        $deptId = (int)($_POST['department_id'] ?? 0);
        $d = $pdo->prepare('SELECT name FROM departments WHERE id=? AND is_active=1'); $d->execute([$deptId]);
        $deptName = $d->fetchColumn();
        if ($deptName === false) throw new RuntimeException('Select a valid department.');
        $reason = trim((string)($_POST['reason'] ?? ''));
        if (mb_strlen($reason) > 255) throw new RuntimeException('The reason cannot exceed 255 characters.');
        $cur = bc_lock_row($pdo, $deptId, (int)$fy['id']);
        $isLocked = $cur !== null && (int)$cur['is_locked'] === 1;
        $stNow = bc_status($pdo, $deptId, (int)$fy['id']);
        if ($action === 'reopen_department') {
            // Exception after the deadline: this one department may change its budget until the chosen time.
            if (!$stNow['deadline_passed']) throw new RuntimeException('The budget deadline has not passed: ' . $deptName . ' is still open to everyone. Reopening is only for after the deadline.');
            if ($isLocked) throw new RuntimeException($deptName . ' is locked. Unlock it first, then reopen it.');
            if ($reason === '') throw new RuntimeException('Give the reason for reopening ' . $deptName . ' (it is recorded in the audit trail).');
            $raw = trim((string)($_POST['reopen_until'] ?? ''));
            $ts = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $raw) ? strtotime(str_replace('T', ' ', $raw) . ':00') : false;
            if ($ts === false) throw new RuntimeException('Choose until when ' . $deptName . ' stays reopened (date and time).');
            if ($ts <= time() + 300) throw new RuntimeException('The reopening must end at least a few minutes from now.');
            if ($ts > time() + 31 * 86400) throw new RuntimeException('A department can be reopened for at most 31 days at a time. For longer, extend the budget deadline for everyone instead.');
            $until = date('Y-m-d H:i:s', $ts);
            $pdo->prepare('INSERT INTO tasksmis_budget_locks (department_id, financial_year_id, is_locked, reason, locked_by, locked_at, unlocked_by, unlocked_at, reopen_until) VALUES (?,?,0,?,NULL,NULL,?,NOW(),?) ON DUPLICATE KEY UPDATE is_locked=0, reason=VALUES(reason), unlocked_by=VALUES(unlocked_by), unlocked_at=NOW(), reopen_until=VALUES(reopen_until)')->execute([$deptId, (int)$fy['id'], $reason, $userId ?: null, $until]);
            write_audit_log('budget_reopened', 'Reopened budget creation for ' . $deptName . ' (' . $fy['financial_year'] . ') after the deadline, until ' . bc_when($until) . '. Reason: ' . $reason);
            $_SESSION['pm_flash'] = $deptName . ' is reopened until ' . bc_when($until) . '. Its Budget Officers can create, edit and delete budgets until then; every other department stays closed.';
            redirect('progress-budget-creation.php');
        }
        if ($action === 'end_reopen') {
            if (!$stNow['reopened']) throw new RuntimeException($deptName . ' is not reopened.');
            $pdo->prepare('UPDATE tasksmis_budget_locks SET reopen_until=NULL WHERE department_id=? AND financial_year_id=?')->execute([$deptId, (int)$fy['id']]);
            write_audit_log('budget_reopen_ended', 'Ended the reopening of budget creation for ' . $deptName . ' (' . $fy['financial_year'] . ') before ' . bc_when((string)$stNow['reopen_until']) . ($reason !== '' ? '. Note: ' . $reason : ''));
            $_SESSION['pm_flash'] = 'The reopening of ' . $deptName . ' has ended: it is closed again like every other department.';
            redirect('progress-budget-creation.php');
        }
        if ($action === 'lock_department') {
            if ($isLocked) throw new RuntimeException('Budget creation for ' . $deptName . ' is already locked.');
            $pdo->prepare('INSERT INTO tasksmis_budget_locks (department_id, financial_year_id, is_locked, reason, locked_by, locked_at, unlocked_by, unlocked_at, reopen_until) VALUES (?,?,1,?,?,NOW(),NULL,NULL,NULL) ON DUPLICATE KEY UPDATE is_locked=1, reason=VALUES(reason), locked_by=VALUES(locked_by), locked_at=NOW(), unlocked_by=NULL, unlocked_at=NULL, reopen_until=NULL')->execute([$deptId, (int)$fy['id'], $reason !== '' ? $reason : null, $userId ?: null]);
            write_audit_log('budget_locked', 'Locked budget creation for ' . $deptName . ' (' . $fy['financial_year'] . ')' . ($reason !== '' ? '. Reason: ' . $reason : ''));
            $_SESSION['pm_flash'] = 'Budget creation for ' . $deptName . ' is now locked.';
        } else {
            if (!$isLocked) throw new RuntimeException('Budget creation for ' . $deptName . ' is not locked.');
            $pdo->prepare('UPDATE tasksmis_budget_locks SET is_locked=0, unlocked_by=?, unlocked_at=NOW() WHERE department_id=? AND financial_year_id=?')->execute([$userId ?: null, $deptId, (int)$fy['id']]);
            write_audit_log('budget_unlocked', 'Unlocked budget creation for ' . $deptName . ' (' . $fy['financial_year'] . ')' . ($reason !== '' ? '. Note: ' . $reason : ''));
            $_SESSION['pm_flash'] = 'Budget creation for ' . $deptName . ' is now unlocked.';
        }
        redirect('progress-budget-creation.php');
    } catch (Throwable $e) { $errors[] = $e instanceof PDOException ? 'The lock could not be saved. Make sure the database migration for budget control has been run.' : $e->getMessage(); }
}
$success = ''; if (isset($_SESSION['pm_flash'])) { $success = (string)$_SESSION['pm_flash']; unset($_SESSION['pm_flash']); }

$deadlineValue = $fy ? bc_deadline($pdo, (int)$fy['id']) : null;
$dl = $deadlineValue !== null ? task_deadline_status($deadlineValue) : null;
$rows = []; $sumCeiling = $sumCreated = 0.0; $lockedCount = 0;
if ($fy) {
    foreach ($pdo->query('SELECT id, name FROM departments WHERE is_active=1 ORDER BY name')->fetchAll() as $d) {
        $st = bc_status($pdo, (int)$d['id'], (int)$fy['id']);
        $rows[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'st' => $st];
        if ($st['ceiling'] !== null) { $sumCeiling += $st['ceiling']; $sumCreated += $st['total']; }
        if (!$st['open']) $lockedCount++;
    }
}
$overall = pm_percent($sumCreated, $sumCeiling);
$title = 'Budget Creation Progress';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<section class="page-content management-frame">
<?php if ($success): ?><div class="alert alert-success"><?= e($success) ?></div><?php endif; ?><?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<?php if (!$fy): ?><div class="alert alert-warning">No active financial year is configured.</div><?php else: ?>
<?= bc_deadline_alert_html($dl, (string)$fy['financial_year']) ?>
<div class="pm-summary"><div class="pm-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i>Budget Creation Summary · <?= e((string)$fy['financial_year']) ?></div><div class="pm-grid">
<div class="pm-card"><span class="pm-lbl">Total ceiling</span><strong>Tsh <?= bc_money($sumCeiling) ?>/=</strong></div>
<div class="pm-card"><span class="pm-lbl">Total budget created</span><strong>Tsh <?= bc_money($sumCreated) ?>/=</strong></div>
<div class="pm-card"><span class="pm-lbl">Overall progress</span><?= pm_bar($overall) ?></div>
<div class="pm-card"><span class="pm-lbl">Departments locked</span><strong><?= (int)$lockedCount ?> of <?= count($rows) ?></strong></div></div></div>
<?= pm_legend() ?>
<div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="pmSearch" placeholder="Search department"></div></div>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table data-export="Budget creation progress" class="table table-hover align-middle pm-table" id="pmTable"><thead><tr><th>S/No.</th><th>Department</th><th class="text-end">Ceiling</th><th class="text-end">Budget created</th><th class="text-end">Remaining</th><th>Progress</th><th>Budget creation</th><?php if ($canLock): ?><th class="text-center">Lock</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $i => $r): $st = $r['st']; $pct = $st['ceiling'] !== null ? pm_percent($st['total'], $st['ceiling']) : 0.0; ?>
<tr class="pm-row"><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td>
<td class="pm-num"><?= $st['ceiling'] !== null ? bc_money($st['ceiling']) : '<span class="text-muted">Not set</span>' ?></td><td class="pm-num"><?= bc_money($st['total']) ?></td><td class="pm-num"><?= $st['ceiling'] !== null ? bc_money(max(0, $st['ceiling'] - $st['total'])) : '—' ?></td>
<td><?= $st['ceiling'] !== null ? pm_bar($pct) : '<span class="text-muted small">No ceiling set</span>' ?></td>
<td><?php if ($st['reopened']): ?><span class="badge text-bg-warning" title="<?= e(trim((string)($st['lock']['reason'] ?? ''))) ?>"><i class="fa fa-unlock me-1"></i>Reopened until <?= e(bc_when((string)$st['reopen_until'])) ?></span><?php elseif ($st['locked']): ?><span class="badge text-bg-danger" title="<?= e(trim((string)($st['lock']['reason'] ?? ''))) ?>"><i class="fa fa-lock me-1"></i>Locked</span><?php elseif ($st['deadline_passed']): ?><span class="badge text-bg-danger"><i class="fa fa-lock me-1"></i>Locked — deadline passed</span><?php else: ?><span class="badge text-bg-success"><i class="fa fa-unlock me-1"></i>Open</span><?php endif; ?></td>
<?php if ($canLock): ?><td class="text-center text-nowrap"><?php if ($st['reopened']): ?><button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#lockModal" data-mode="endreopen" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-until="<?= e(bc_when((string)$st['reopen_until'])) ?>"><i class="fa fa-lock me-1"></i>End reopening</button><?php elseif ($st['deadline_passed'] && !$st['locked']): ?><button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#lockModal" data-mode="reopen" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>"><i class="fa fa-unlock me-1"></i>Reopen</button><?php elseif ($st['locked']): ?><button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#lockModal" data-mode="unlock" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>"><i class="fa fa-unlock me-1"></i>Unlock</button><?php else: ?><button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#lockModal" data-mode="lock" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>"><i class="fa fa-lock me-1"></i>Lock</button><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?><?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No active departments.</td></tr><?php endif; ?>
</tbody></table></div></div></div><?php endif; ?></section>

<?php if ($canLock && $fy): ?>
<div class="modal fade" id="lockModal" tabindex="-1" aria-labelledby="lockTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="department_id" id="lockDept"><input type="hidden" name="action" id="lockAction" value="lock_department">
<div class="modal-header"><h2 class="modal-title fs-5" id="lockTitle">Lock budget creation</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p id="lockText" class="mb-3"></p>
<div class="mb-3 d-none" id="reopenUntilBox"><label for="reopenUntil" class="form-label fw-semibold">Reopened until <span class="text-danger">*</span></label><input type="datetime-local" class="form-control" id="reopenUntil" name="reopen_until" min="<?= e(date('Y-m-d\TH:i', time() + 600)) ?>" max="<?= e(date('Y-m-d\TH:i', time() + 31 * 86400)) ?>"><div class="form-text">At this date and time the department locks again automatically (at most 31 days).</div></div>
<label for="lockReason" class="form-label fw-semibold">Reason <span class="text-muted fw-normal" id="lockReasonHint">(recorded in the audit trail)</span></label><textarea class="form-control" id="lockReason" name="reason" rows="3" maxlength="255" placeholder="Add a reason"></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger" id="lockSubmit">Lock</button></div></form></div></div></div>
<script>
(function(){const m=document.getElementById('lockModal'),$=id=>document.getElementById(id);
 const modes={
  lock:{action:'lock_department',title:'Lock budget creation',btn:'Lock',cls:'btn-danger',text:n=>'Budget Officers of '+n+' will not be able to create, edit or delete budgets until it is unlocked.'},
  unlock:{action:'unlock_department',title:'Unlock budget creation',btn:'Unlock',cls:'btn-success',text:n=>'Budget Officers of '+n+' will be able to create and edit budgets again (unless the creation deadline has passed - then use Reopen).'},
  reopen:{action:'reopen_department',title:'Reopen after the deadline',btn:'Reopen',cls:'btn-success',until:true,need:true,text:n=>'The budget deadline has passed. Reopen '+n+' only: its Budget Officers may create, edit and delete budgets until the time you choose. Every other department stays closed.'},
  endreopen:{action:'end_reopen',title:'End the reopening',btn:'End reopening',cls:'btn-danger',text:(n,b)=>n+' is reopened until '+b.dataset.until+'. End it now? The department closes again like every other department.'}};
 m.addEventListener('show.bs.modal',e=>{const b=e.relatedTarget,md=modes[b.dataset.mode]||modes.lock;
  $('lockDept').value=b.dataset.id;$('lockAction').value=md.action;$('lockTitle').textContent=md.title;$('lockText').textContent=md.text(b.dataset.name,b);
  $('reopenUntilBox').classList.toggle('d-none',!md.until);$('reopenUntil').required=!!md.until;$('reopenUntil').value='';
  $('lockReason').required=!!md.need;$('lockReasonHint').textContent=md.need?'(required - recorded in the audit trail)':'(recorded in the audit trail)';
  const s=$('lockSubmit');s.textContent=md.btn;s.className='btn '+md.cls;$('lockReason').value='';});})();
</script>
<?php endif; ?>
<?= pm_filter_js('pmSearch', 'pmTable') ?><?= pm_countdown_js() ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
