<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet.php';
require_login();

/* Staff Permissions > Sicksheet > Section Duty: the head of section sees his/her staff on light duty or excuse duty, with the doctor's
   restriction, and confirms each one before giving out work. The HRO sees every section. Medical details are not shown. */
if (!user_can('view_section_light_duty')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myEmployeeId = (int)($me['id'] ?? 0);
$scope = ss_section_scope($pdo, $userId);   // null = all sections (HRO), id = own section (head), 0 = none
$isHead = $scope !== null && $scope > 0;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['action'] ?? '') !== 'confirm') throw new RuntimeException('Unsupported action.');
        if (!$isHead) throw new RuntimeException('Only the head of section of the employee confirms a duty.');
        $id = (int)($_POST['sicksheet_id'] ?? 0); $fid = (int)($_POST['followup_id'] ?? 0);   // followup_id: light duty granted at a follow-up visit
        $pdo->beginTransaction();
        $q = $pdo->prepare("SELECT s.*, e.department AS employee_department FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id WHERE s.id=? FOR UPDATE"); $q->execute([$id]); $s = $q->fetch(PDO::FETCH_ASSOC);
        $duty = $s;
        if ($s && $fid > 0) { $q = $pdo->prepare('SELECT * FROM sp_sicksheet_followups WHERE id=? AND sicksheet_id=? FOR UPDATE'); $q->execute([$fid, $id]); $duty = $q->fetch(PDO::FETCH_ASSOC); }
        if (!$s || !$duty || !in_array($duty['ed_type'], ['light', 'excuse'], true) || (int)$s['status_id'] !== SS_ST_COMPLETED) throw new RuntimeException('This duty was not found.');
        $dutyName = $duty['ed_type'] === 'light' ? 'light duty' : 'excuse duty';
        if ((int)$s['employee_department'] !== $scope || !ws_same($pdo, $userId, (int)$s['employee_id'])) throw new RuntimeException('This employee is not in your section at your work station.');
        if ((int)$s['employee_id'] === $myEmployeeId) throw new RuntimeException('Your own ' . $dutyName . ' is confirmed by your supervisor, not by you.');
        if ($duty['head_ack_at']) throw new RuntimeException('This ' . $dutyName . ' is already confirmed.');
        if ($fid > 0) $pdo->prepare('UPDATE sp_sicksheet_followups SET head_ack_by=?, head_ack_at=NOW() WHERE id=?')->execute([$userId, $fid]);
        else $pdo->prepare('UPDATE sp_sicksheets SET head_ack_by=?, head_ack_at=NOW() WHERE id=?')->execute([$userId, $id]);
        $endTxt = date('d M Y', strtotime((string)$duty['ed_end']));
        ss_history($pdo, $id, $userId, ucfirst($dutyName) . ' confirmed', $duty['ed_type'] === 'light' ? 'The head of section confirmed the light duty and will give only suitable work until ' . $endTxt . '.' : 'The head of section confirmed the employee is away on excuse duty until ' . $endTxt . '.');
        $pdo->commit();
        write_audit_log('sicksheet.' . ($duty['ed_type'] === 'light' ? 'light' : 'excuse') . '_duty_confirmed', 'Confirmed the ' . $dutyName . ' of sick sheet ' . $s['sheet_no']);
        flash('success', ucfirst($dutyName) . ' of sick sheet ' . $s['sheet_no'] . ' confirmed. ' . ($duty['ed_type'] === 'light' ? 'Give only work that respects the restriction until ' . $endTxt . '.' : 'The employee is away until ' . $endTxt . '.'));
        redirect('sicksheet-section.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The duty could not be confirmed. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS sicksheet-section: ' . $e->getMessage());
    }
}

$rows = ss_section_duty($pdo, $scope, $userId);
$today = date('Y-m-d');
$phase = fn(array $r): string => $r['ed_start'] > $today ? 'Starts later' : ($r['ed_end'] >= $today ? 'Now' : 'Ended');
$c = ['light' => 0, 'excuse' => 0, 'unconfirmed' => 0, 'later' => 0];
foreach ($rows as $r) {
    if ($phase($r) === 'Now') $c[$r['ed_type']]++;
    if ($phase($r) === 'Starts later') $c['later']++;
    if ($phase($r) !== 'Ended' && !$r['head_ack_at'] && (int)$r['employee_id'] !== $myEmployeeId) $c['unconfirmed']++;
}
$sectionName = '';
if ($isHead) { $d = $pdo->prepare('SELECT name FROM departments WHERE id=?'); $d->execute([$scope]); $sectionName = (string)$d->fetchColumn(); }

$title = 'Sicksheet — Section Duty';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Employee</th>' . ($scope === null ? '<th>Section/Unit</th>' : '') . '<th>Duty</th><th>From – to</th><th>Restriction</th><th>Status</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if ($scope === 0): ?><div class="alert alert-warning">Section Duty is for heads of section / unit (role HoS/HoU) and the Human Resource Officer. Your account has neither role, or is not linked to a section.</div><?php endif; ?>

    <div class="ss-banner ss-banner-info mb-3"><div class="ss-banner-icon"><i class="fa fa-users"></i></div><div><h3><?= $isHead ? 'Your section: ' . e($sectionName) : 'All sections' ?></h3>
        <ul class="ss-duty-list">
            <li><span class="ss-duty-icon is-light"><i class="fa fa-briefcase" aria-hidden="true"></i></span><span><strong>Light duty:</strong> The employee comes to work but must only be given work that respects the Medical Officer's restriction, until the last day shown.</span></li>
            <li><span class="ss-duty-icon is-excuse"><i class="fa fa-bed" aria-hidden="true"></i></span><span><strong>Excuse duty:</strong> The employee is away and resumes the day after.</span></li>
            <li><span class="ss-duty-icon"><i class="fa fa-check" aria-hidden="true"></i></span><span><?= $isHead ? 'Confirm each duty to show you have seen it.' : 'The head of section confirms each duty.' ?></span></li>
        </ul>
        <p class="ss-duty-note"><i class="fa fa-lock me-1" aria-hidden="true"></i>Medical details are not shown here.</p></div></div>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-users me-2" aria-hidden="true"></i>Section Duty</div>
        <div class="task-summary-grid ss-cards-row" style="--n:4">
            <div class="task-summary-item"><span class="task-summary-label">On light duty now</span><strong><?= $c['light'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">On excuse duty now</span><strong><?= $c['excuse'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Starting later</span><strong><?= $c['later'] ?></strong></div>
            <div class="task-summary-item <?= $c['unconfirmed'] ? 'fund-danger' : 'fund-success' ?>"><span class="task-summary-label">Not yet confirmed</span><strong><?= $c['unconfirmed'] ?></strong></div>
        </div>
    </div>

    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter"><option value="">All (current, later, ended in 30 days)</option><option value="Now" selected>Now</option><option>Starts later</option><option>Ended</option></select></div></div>
    <div class="table-responsive user-table-responsive">
        <table data-export="Section duty" class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $ph = $phase($r); $light = $r['ed_type'] === 'light'; $own = (int)$r['employee_id'] === $myEmployeeId; ?>
                <tr class="ss-row" data-status="<?= e($ph) ?>" data-search="<?= e(strtolower($r['employee_name'] . ' ' . $r['check_no'] . ' ' . $r['sheet_no'] . ' ' . $r['department_name'] . ' ' . ($light ? 'light duty' : 'excuse duty'))) ?>">
                    <td class="ss-serial"></td>
                    <td><div class="fw-semibold"><?= e($r['patient_title'] . ' ' . $r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?> · <?= e($r['sheet_no']) ?></div></td>
                    <?php if ($scope === null): ?><td><?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></td><?php endif; ?>
                    <td><span class="ss-pill <?= $light ? 'ss-pill-returned' : 'ss-pill-authorized' ?>"><?= $light ? 'Light duty' : 'Excuse duty' ?></span><div class="ss-sub"><?= (int)$r['ed_days'] ?> day<?= (int)$r['ed_days'] === 1 ? '' : 's' ?></div></td>
                    <td data-sort-value="<?= e((string)$r['ed_start']) ?>"><?= e(date('d M', strtotime((string)$r['ed_start']))) ?> – <?= e(date('d M Y', strtotime((string)$r['ed_end']))) ?><div class="ss-sub">Full duty from <?= e(date('d M Y', strtotime($r['ed_end'] . ' +1 day'))) ?></div></td>
                    <td class="small"><?= $light ? e((string)$r['ed_restriction'] ?: '—') : '<span class="text-muted">Away from work</span>' ?></td>
                    <td><span class="ss-sub fw-semibold"><?= e($ph) ?></span><?php if ($r['head_ack_at'] || $ph !== 'Ended'): ?><div class="ss-sub <?= $r['head_ack_at'] ? 'text-success' : 'text-danger' ?>"><?= $r['head_ack_at'] ? '<i class="fa fa-check"></i> Confirmed by ' . e((string)$r['head_ack_name']) . ', ' . e(date('d M Y', strtotime((string)$r['head_ack_at']))) : '<i class="fa fa-exclamation-circle"></i> Not yet confirmed' ?></div><?php endif; ?></td>
                    <td class="text-center"><?php if ($isHead && !$r['head_ack_at'] && $ph !== 'Ended' && !$own): ?><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="confirm"><input type="hidden" name="sicksheet_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="followup_id" value="<?= (int)($r['followup_id'] ?? 0) ?>"><button type="submit" class="btn btn-sm btn-success"><i class="fa fa-check me-1"></i>Confirm</button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="<?= $scope === null ? 8 : 7 ?>" class="primis-empty-state text-center py-5">No staff on light duty or excuse duty.</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
