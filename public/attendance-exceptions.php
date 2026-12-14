<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_corrections.php';
require_login();

$canFix = user_can('correct_attendance');
if (!user_can('view_attendance_exceptions') && !$canFix) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$title = 'Attendance Exceptions'; $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canFix) throw new RuntimeException('You do not have permission to correct attendance.');
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'add_correction') {
            $emp = (int)($_POST['employee_id'] ?? 0); $date = (string)($_POST['date'] ?? '');
            $n = attc_add($pdo, $emp, $date, trim((string)($_POST['in'] ?? '')), trim((string)($_POST['out'] ?? '')), (string)($_POST['reason'] ?? ''));
            write_audit_log('attendance.corrected', 'Manual attendance correction for employee #' . $emp . ' on ' . $date . ' (' . $n . ' punch(es)): ' . mb_substr((string)($_POST['reason'] ?? ''), 0, 200));
            flash('success', $n > 0 ? 'The correction was saved. The original punches are untouched.' : 'Nothing was added: those punches already exist.');
        } elseif ($action === 'remove_manual') {
            attc_remove($pdo, (int)($_POST['punch_id'] ?? 0));
            write_audit_log('attendance.correction_removed', 'Removed manual punch #' . (int)($_POST['punch_id'] ?? 0));
            flash('success', 'The manual correction was removed.');
        } else throw new RuntimeException('Unsupported action.');
        redirect('attendance-exceptions.php?' . http_build_query(array_intersect_key($_GET, array_flip(['from', 'to', 'department', 'employee', 'type']))));
    } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'The correction could not be saved.'; if (!($e instanceof RuntimeException)) error_log('PRIMIS correction: ' . $e->getMessage()); }
}

$okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01')); if (!$okDate($from)) $from = date('Y-m-01');
$to = (string)($_GET['to'] ?? date('Y-m-d')); if (!$okDate($to) || $to < $from) $to = date('Y-m-d');
if ((strtotime($to) - strtotime($from)) / 86400 > 92) $to = date('Y-m-d', strtotime($from) + 92 * 86400);
$dept = (int)($_GET['department'] ?? 0); $emp = (int)($_GET['employee'] ?? 0);
$type = (string)($_GET['type'] ?? ''); if (!in_array($type, ['No check-in', 'No check-out'], true)) $type = '';
$pm = date('Y-m', strtotime($from));
$presets = ['This month' => [date('Y-m-01'), date('Y-m-d')], '1st - 15th' => [$pm . '-01', min($pm . '-15', date('Y-m-d'))], '16th - end of month' => [$pm . '-16', min(date('Y-m-t', strtotime($pm . '-01')), date('Y-m-d'))]];
$rows = $manual = $departments = []; $empLabel = '';
try {
    $departments = $pdo->query('SELECT id, name FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    if ($emp > 0) { $q = $pdo->prepare("SELECT CONCAT(CONCAT_WS(' ', firstname, NULLIF(middlename,''), surname), ' (', check_no, ')') FROM employees WHERE id=?"); $q->execute([$emp]); $empLabel = (string)$q->fetchColumn(); }   // the employee chosen in the filter
    $rows = attc_exceptions($pdo, $from, $to, ['department' => $dept, 'employee_id' => $emp]);
    if ($type !== '') $rows = array_values(array_filter($rows, fn($r) => $r['type'] === $type));
    $m = $pdo->prepare("SELECT p.id, p.punched_at, p.note, p.created_at, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS emp, e.check_no, TRIM(CONCAT_WS(' ', ue.firstname, NULLIF(ue.middlename,''), ue.surname)) AS by_name
        FROM att_punches p LEFT JOIN att_enrolments en ON en.pin=p.pin LEFT JOIN employees e ON e.id=en.employee_id LEFT JOIN users u ON u.id=p.created_by LEFT JOIN employees ue ON ue.id=u.employee_id
        WHERE p.source='manual' AND p.punched_at >= ? AND p.punched_at < ? ORDER BY p.punched_at DESC LIMIT 200");
    $m->execute([$from . ' 00:00:00', date('Y-m-d', strtotime($to) + 86400) . ' 00:00:00']); $manual = $m->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error = $error ?: 'The exceptions could not be loaded. Has database/migration_attendance_update3.sql been run?'; error_log('PRIMIS exceptions: ' . $e->getMessage()); }
$nIn = count(array_filter($rows, fn($r) => $r['type'] === 'No check-in')); $nOut = count($rows) - $nIn;
$flt = ['from' => $from, 'to' => $to, 'department' => $dept, 'employee' => $emp, 'type' => $type];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($canFix): ?><div class="hr-downloads"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#fixModal" data-emp="" data-date="<?= e(date('Y-m-d')) ?>" data-name="" data-info=""><i class="fa fa-plus"></i> Add correction</button></div><?php endif; ?></div>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
  <div class="alert alert-info py-2 small mb-3"><i class="fa fa-info-circle"></i> A day with one punch is read using each schedule's <strong>single-punch cut-off</strong> (Configuration → Schedules): before it the punch is the check-in, from it the punch is the check-out. This is only a best guess, so confirm with the employee or supervisor and correct below. Corrections are added as separate "manual" punches with a reason; the terminal's original punches are never changed.</div>
  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>" required></div>
    <div class="hr-f"><label>To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>" required></div>
    <div class="hr-f"><label>Problem</label><select class="form-select" name="type"><option value="">All</option><option <?= $type === 'No check-in' ? 'selected' : '' ?>>No check-in</option><option <?= $type === 'No check-out' ? 'selected' : '' ?>>No check-out</option></select></div>
    <div class="hr-f"><label>Department</label><select class="form-select" name="department"><option value="0">All departments</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $dept === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label for="fltEmpSearch">Employee</label><div class="search-select" data-search-select data-url="api/search.php?type=attendance_employees"><input class="form-control search-select-input" type="text" id="fltEmpSearch" placeholder="All employees: type to search" value="<?= e($empLabel) ?>" autocomplete="off"><input type="hidden" name="employee" value="<?= $emp > 0 ? $emp : '' ?>"><div class="search-results"></div></div></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-exceptions.php"><i class="fa fa-undo"></i> Reset</a></div>
  </form>
  <div class="d-flex flex-wrap gap-2 mb-3 align-items-center"><span class="small text-muted">Quick range:</span>
    <?php foreach ($presets as $lab => [$pf, $pt]): ?><a class="btn btn-sm <?= $from === $pf && $to === $pt ? 'btn-primary' : 'btn-outline-secondary' ?>" href="attendance-exceptions.php?<?= e(http_build_query(['from' => $pf, 'to' => $pt, 'department' => $dept, 'employee' => $emp, 'type' => $type])) ?>"><?= e($lab) ?></a><?php endforeach; ?></div>
  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-exclamation-triangle"></i></span><div><strong><?= count($rows) ?></strong><small>Days to review</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-sign-in"></i></span><div><strong><?= (int)$nIn ?></strong><small>No check-in</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-sign-out"></i></span><div><strong><?= (int)$nOut ?></strong><small>No check-out</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-wrench"></i></span><div><strong><?= count($manual) ?></strong><small>Manual corrections</small></div></div>
  </div>
  <div class="hr-panel hr-table-panel"><h3>Days to review <small class="text-muted">(<?= count($rows) ?>)</small></h3>
    <div class="table-responsive"><table data-export="Attendance exceptions - days to review" class="table hr-table"><thead><tr><th>#</th><th>Employee</th><th>Check no.</th><th>Department</th><th>Date</th><th>Punches</th><th>Problem</th><th>Read as</th><?php if ($canFix): ?><th></th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($rows as $i => $r): ?>
      <tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($r['name']) ?></td><td><?= e((string)$r['check_no']) ?></td><td><?= e((string)($r['department'] ?: '—')) ?></td>
        <td><?= e(date('d M Y', strtotime($r['date']))) ?> <span class="text-muted small"><?= e($r['day']) ?></span></td><td><?= e($r['punches']) ?></td>
        <td><span class="hr-pill st-<?= $r['type'] === 'No check-in' ? 'orange' : 'warning' ?>"><?= e($r['type']) ?></span></td>
        <td class="small text-muted"><?= $r['type'] === 'No check-in' ? 'Check-out ' . e((string)$r['out']) . ' (punch is after the ' . e($r['cutoff']) . ' cut-off)' : 'Check-in ' . e((string)$r['in']) . ' (punch is before the ' . e($r['cutoff']) . ' cut-off)' ?></td>
        <?php if ($canFix): ?><td class="text-end"><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#fixModal" data-emp="<?= (int)$r['employee_id'] ?>" data-date="<?= e($r['date']) ?>" data-name="<?= e($r['name']) ?>" data-info="<?= e('Existing punches: ' . $r['punches'] . '. Add the missing ' . ($r['type'] === 'No check-in' ? 'check-in' : 'check-out') . '.') ?>" data-focus="<?= $r['type'] === 'No check-in' ? 'in' : 'out' ?>"><i class="fa fa-wrench"></i> Correct</button></td><?php endif; ?></tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="9" class="text-center text-muted py-4">No exceptions in the selected period.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="hr-panel hr-table-panel"><h3>Manual corrections in this period <small class="text-muted">(<?= count($manual) ?>)</small></h3>
    <div class="table-responsive"><table data-export="Attendance manual corrections" class="table hr-table"><thead><tr><th>Employee</th><th>Check no.</th><th>Date &amp; time added</th><th>Reason</th><th>Corrected by</th><th>On</th><?php if ($canFix): ?><th></th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($manual as $r): ?><tr><td class="fw-semibold"><?= e((string)($r['emp'] ?: '—')) ?></td><td><?= e((string)($r['check_no'] ?? '—')) ?></td><td><?= e(date('d M Y H:i', strtotime((string)$r['punched_at']))) ?></td><td><?= e((string)$r['note']) ?></td><td><?= e((string)($r['by_name'] ?: '—')) ?></td><td class="small text-muted"><?= e(date('d M Y H:i', strtotime((string)$r['created_at']))) ?></td>
      <?php if ($canFix): ?><td class="text-end"><form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_manual"><input type="hidden" name="punch_id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit" aria-label="Remove this manual punch" data-confirm="The original punches from the terminal are not affected." data-confirm-title="Remove this manual punch?" data-confirm-yes="Yes, remove it" data-confirm-no="Keep it"><i class="fa fa-trash"></i></button></form></td><?php endif; ?></tr><?php endforeach; ?>
    <?php if (!$manual): ?><tr><td colspan="7" class="text-center text-muted py-4">No manual corrections in this period.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>
<?php if ($canFix): ?>
<div class="modal fade" id="fixModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading autocomplete="off">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="add_correction">
  <div class="modal-header"><h2 class="modal-title fs-5">Add attendance correction</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <div id="fixInfo" class="alert alert-light py-2 small" hidden></div>
    <div class="mb-3"><label class="form-label" for="fixEmpSearch">Employee *</label><div class="search-select" data-search-select data-url="api/search.php?type=attendance_employees"><input class="form-control search-select-input" type="text" id="fixEmpSearch" placeholder="Type to search employee" autocomplete="off" required><input type="hidden" id="fixEmp" name="employee_id"><div class="search-results"></div></div></div>
    <div class="mb-3"><label class="form-label" for="fixDate">Date *</label><input class="form-control" type="date" id="fixDate" name="date" max="<?= e(date('Y-m-d')) ?>" required></div>
    <div class="row g-3 mb-3"><div class="col"><label class="form-label" for="fixIn">Check-in time</label><input class="form-control" type="time" id="fixIn" name="in"></div><div class="col"><label class="form-label" for="fixOut">Check-out time</label><input class="form-control" type="time" id="fixOut" name="out"></div></div>
    <div class="form-text mb-3">Enter only the time that is missing (or both if there were no punches). Check-in and check-out must be at least <?= (int)ATT_MIN_GAP_MINUTES ?> minutes apart.</div>
    <div class="mb-1"><label class="form-label" for="fixReason">Reason *</label><input class="form-control" id="fixReason" name="reason" maxlength="255" required minlength="5" placeholder="e.g. Forgot to punch in; confirmed by Head of Department"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Save correction</button></div>
</form></div></div></div>
<script>(function(){var m=document.getElementById('fixModal'),h=document.getElementById('fixEmp'),s=document.getElementById('fixEmpSearch');
m.querySelector('form').addEventListener('submit',function(e){if(!h.value){e.preventDefault();s.setCustomValidity('Choose an employee from the list.');s.reportValidity();}});
s.addEventListener('input',function(){s.setCustomValidity('');});s.parentNode.addEventListener('click',function(){s.setCustomValidity('');});
m.addEventListener('show.bs.modal',function(ev){var t=ev.relatedTarget,g=function(k){return t?(t.getAttribute('data-'+k)||''):''};
h.value=g('emp');s.value=g('name');s.setCustomValidity('');document.getElementById('fixDate').value=g('date');document.getElementById('fixIn').value='';document.getElementById('fixOut').value='';document.getElementById('fixReason').value='';
var i=document.getElementById('fixInfo');i.hidden=!g('info');i.textContent=g('info');var f=g('focus');m.dataset.focus=f;});
m.addEventListener('shown.bs.modal',function(){var f=m.dataset.focus;(f==='in'?document.getElementById('fixIn'):f==='out'?document.getElementById('fixOut'):s).focus();});})();</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
