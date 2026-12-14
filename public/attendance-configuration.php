<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_config.php';
require_once __DIR__ . '/../includes/attendance_agent.php';
require_login();
$agentMode = att_agent_mode();   // live server: the devices are read by the office PC agent

$tab = (string)($_GET['tab'] ?? '');
if (!isset(ATC_TABS[$tab])) { $tab = ''; foreach (array_keys(ATC_TABS) as $k) if (atc_can($k, 'view')) { $tab = $k; break; } }
if ($tab === '' || !atc_can($tab, 'view')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$cfg = ATC_TABS[$tab];
$canAdd = atc_can($tab, 'add'); $canEdit = atc_can($tab, 'edit'); $canToggle = atc_can($tab, 'deactivate'); $canSync = user_can('sync_attendance');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        @set_time_limit(180);
        switch ($action) {
            case 'save_item': case 'toggle_item': redirect(atc_handle($pdo, $tab, $action, $_POST));
            case 'test_device':
                if (!($tab === 'devices' && $canEdit)) throw new RuntimeException('You do not have permission to test devices.');
                if ($agentMode) { $dv = atc_device($pdo, (int)($_POST['item_id'] ?? 0)); att_agent_queue($pdo, 'test', (int)$dv['id'], (int)current_user_id()); flash('success', att_agent_queued_text('The connection test of ' . $dv['name'])); redirect(atc_url('devices')); }
                flash('success', atc_test_device($pdo, (int)($_POST['item_id'] ?? 0))); redirect(atc_url('devices'));
            case 'sync_device': case 'sync_all':
                if (!$canSync) throw new RuntimeException('You do not have permission to download punches.');
                if ($agentMode) {   // the office PC downloads them (it also does so by itself every few minutes)
                    $dv = $action === 'sync_device' ? atc_device($pdo, (int)($_POST['item_id'] ?? 0)) : null;
                    att_agent_queue($pdo, 'sync', $dv ? (int)$dv['id'] : null, (int)current_user_id());
                    write_audit_log('attendance.synced', 'Asked the office PC to download punches' . ($dv ? ' from ' . $dv['name'] : ''));
                    flash('success', att_agent_queued_text('Downloading the punches' . ($dv ? ' of ' . $dv['name'] : ''))); redirect(atc_url('devices'));
                }
                if ($action === 'sync_device') { $r = att_sync_device($pdo, atc_device($pdo, (int)($_POST['item_id'] ?? 0))); flash('success', 'Punches downloaded: ' . $r['fetched'] . ' read, ' . $r['new'] . ' new.'); }
                else { $all = att_sync_all($pdo); if (!$all) throw new RuntimeException('There is no active device.'); foreach ($all as $r) flash($r['ok'] ? 'success' : 'danger', $r['device'] . ': ' . $r['message']); }
                write_audit_log('attendance.synced', 'Downloaded punches from the terminal(s)'); redirect(atc_url('devices'));
            case 'auto_enrol':
                if (!($tab === 'enrolments' && $canAdd)) throw new RuntimeException('You do not have permission to add enrolments.');
                $r = atc_auto_enrol($pdo); write_audit_log('attendance_config.auto_enrolled', 'Auto-enrolled ' . $r['made'] . ' employee(s)');
                flash('success', $r['made'] . ' employee(s) enrolled using their check number as the device User ID.' . ($r['skipped'] ? ' ' . $r['skipped'] . ' skipped (no usable check number or already used).' : '')); redirect(atc_url('enrolments'));
            case 'push_users':
                if (!($tab === 'enrolments' && $canEdit)) throw new RuntimeException('You do not have permission to send employees to the devices.');
                if ($agentMode) {
                    $users = att_agent_users($pdo, (int)($_POST['employee_id'] ?? 0));
                    if (!$users) throw new RuntimeException('There are no active enrolments to send.');
                    att_agent_queue($pdo, 'push_users', null, (int)current_user_id(), $users);
                    write_audit_log('attendance_config.pushed', 'Asked the office PC to send ' . count($users) . ' employee(s) to the attendance device(s)');
                    flash('success', att_agent_queued_text('Sending ' . count($users) . ' employee(s) to the device(s)')); redirect(atc_url('enrolments'));
                }
                foreach (atc_push_users($pdo, (int)($_POST['employee_id'] ?? 0)) as $r) flash($r['ok'] ? 'success' : 'danger', $r['device'] . ': ' . $r['message']);
                write_audit_log('attendance_config.pushed', 'Sent employees to the attendance device(s)'); redirect(atc_url('enrolments'));
            default: throw new RuntimeException('Unsupported action.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof RuntimeException ? $e->getMessage() : 'The change could not be saved.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS attendance config: ' . $e->getMessage());
    }
}
$msgs = ['added' => $cfg['label'] . ' added.', 'updated' => $cfg['label'] . ' updated.', 'activated' => $cfg['label'] . ' activated.', 'deactivated' => $cfg['label'] . ' deactivated.'];
$message = $msgs[$_GET['saved'] ?? ''] ?? '';

$rows = [];
try {
    $rows = match ($tab) {
        'devices' => $pdo->query('SELECT * FROM att_devices ORDER BY is_active DESC, name')->fetchAll(PDO::FETCH_ASSOC),
        'enrolments' => $pdo->query("SELECT en.*, e.check_no, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS emp_name, d.name AS department, s.name AS schedule_name
            FROM att_enrolments en JOIN employees e ON e.id=en.employee_id LEFT JOIN departments d ON d.id=e.department LEFT JOIN att_schedules s ON s.id=en.schedule_id ORDER BY en.is_active DESC, e.firstname, e.surname")->fetchAll(PDO::FETCH_ASSOC),
        'schedules' => $pdo->query('SELECT s.*, (SELECT COUNT(*) FROM att_enrolments en WHERE en.schedule_id=s.id) AS used FROM att_schedules s ORDER BY s.is_active DESC, s.name')->fetchAll(PDO::FETCH_ASSOC),
        'holidays' => $pdo->query('SELECT * FROM att_holidays ORDER BY holiday_date DESC')->fetchAll(PDO::FETCH_ASSOC),
        'leaves' => $pdo->query("SELECT l.*, e.check_no, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS emp_name FROM att_leaves l JOIN employees e ON e.id=l.employee_id ORDER BY l.from_date DESC, l.id DESC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC),
        'leave_types' => $pdo->query('SELECT t.*, (SELECT COUNT(*) FROM att_leaves l WHERE l.leave_type=t.name) AS used FROM att_absence_types t ORDER BY t.is_active DESC, t.sort_order, t.name')->fetchAll(PDO::FETCH_ASSOC),
    };
} catch (Throwable $e) { $error = $error ?: 'The configuration data could not be loaded. Has database/migration_attendance.sql been run?'; error_log('PRIMIS attendance config: ' . $e->getMessage()); }

$heads = match ($tab) {
    'devices' => ['Device', 'Address', 'Serial no.', 'Last download', 'Status'],
    'enrolments' => ['Employee', 'Department', 'User ID', 'Schedule', 'Sent to device', 'Status'],
    'schedules' => ['Schedule', 'Hours', 'Grace', 'Single-punch cut-off', 'Working days', 'Extra duty minimum (min)', 'Employees', 'Status'],
    'holidays' => ['Date', 'Holiday', 'Status'],
    'leaves' => ['Employee', 'Type', 'From', 'To', 'Days', 'Remarks', 'Proof', 'Status'],
    'leave_types' => ['Type', 'Standing Order', 'Order', 'Entered', 'Records', 'Status'],
};
$ncols = count($heads) + 2;
$title = 'Attendance ' . $cfg['plural'];
$dayLabel = fn(string $csv) => implode(', ', array_map(fn($n) => ATT_DAY_NAMES[(int)$n] ?? '', explode(',', $csv)));
require __DIR__ . '/../includes/header.php';
?>
<div class="settings-tabs nav nav-pills mb-4" role="tablist">
<?php foreach (ATC_TABS as $k => $c): if (!atc_can($k, 'view')) continue; ?>
  <a class="nav-link <?= $tab === $k ? 'active' : '' ?>" href="attendance-configuration.php?tab=<?= e($k) ?>"><i class="fa <?= e($c['icon']) ?> me-1"></i> <?= e($c['plural']) ?></a>
<?php endforeach; ?>
</div>
<?php if ($message): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($tab === 'devices' && $agentMode): $ag = att_agent_overview($pdo); $st = $ag['status']; ?>
<div class="card border-0 shadow-sm mb-3"><div class="card-body">
  <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h5 class="mb-0"><i class="fa fa-desktop me-1"></i> Office PC</h5>
    <?php if (!$st): ?><span class="badge text-bg-secondary">Never connected</span>
    <?php elseif ($ag['online']): ?><span class="badge text-bg-success"><i class="fa fa-circle me-1"></i>Online</span>
    <?php else: ?><span class="badge text-bg-danger"><i class="fa fa-exclamation-triangle me-1"></i>Offline</span><?php endif; ?>
  </div>
  <p class="small text-muted mb-2">The fingerprint devices are on the office network, so a PC in the office reads them and sends the punches here. It checks in every minute and downloads new punches every few minutes; the buttons below ask it to act at once.</p>
  <?php if ($st): ?><p class="small mb-2"><strong><?= e((string)$st['agent_name']) ?></strong> last checked in <strong><?= $ag['minutes'] < 1 ? 'less than a minute' : e((string)$ag['minutes']) . ' minute' . ($ag['minutes'] === 1 ? '' : 's') ?> ago</strong> (<?= e(date('d M Y, H:i', strtotime((string)$st['last_seen_at']))) ?>)<?= $st['version'] ? ', agent version ' . e((string)$st['version']) : '' ?>.<?php if (!$ag['online']): ?> <span class="text-danger">Check that the office PC is on, connected to the internet, and that its scheduled task is running.</span><?php endif; ?></p><?php endif; ?>
  <?php if ($ag['commands']): ?>
  <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Asked</th><th>Action</th><th>Device</th><th>Status</th><th>Result</th></tr></thead><tbody>
  <?php foreach ($ag['commands'] as $c): $cls = ['Pending' => 'secondary', 'Running' => 'info', 'Done' => 'success', 'Failed' => 'danger'][$c['status']] ?? 'secondary'; ?>
    <tr><td class="text-nowrap small"><?= e(date('d M, H:i', strtotime((string)$c['created_at']))) ?></td><td class="small"><?= e(['sync' => 'Download punches', 'test' => 'Test connection', 'push_users' => 'Send employees'][$c['command']] ?? $c['command']) ?></td>
      <td class="small"><?= e((string)($c['device_name'] ?? 'All devices')) ?></td><td><span class="badge text-bg-<?= $cls ?>"><?= e((string)$c['status']) ?></span></td><td class="small"><?= e((string)($c['result'] ?? ($c['status'] === 'Pending' ? 'Waiting for the office PC' : ''))) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div></div>
<?php endif; ?>
<div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <div class="page-actions d-flex flex-wrap gap-2">
      <?php if ($tab === 'devices' && $canSync): ?><form method="post" class="m-0" data-no-loading><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sync_all"><button class="btn btn-light" type="submit" data-busy-text="Downloading..."><i class="fa fa-refresh me-1"></i> Download punches now</button></form><?php endif; ?>
      <?php if ($tab === 'enrolments' && $canAdd): ?><form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="auto_enrol"><button class="btn btn-light" type="submit"><i class="fa fa-users me-1"></i> Enrol all employees</button></form><?php endif; ?>
      <?php if ($tab === 'enrolments' && $canEdit): ?><form method="post" class="m-0" data-no-loading><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="push_users"><button class="btn btn-light" type="submit" data-busy-text="Sending..."><i class="fa fa-upload me-1"></i> Send all to devices</button></form><?php endif; ?>
      <?php if ($canAdd): ?><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#itemModal"><i class="fa fa-plus me-1"></i> Add <?= e($cfg['label']) ?></button><?php endif; ?>
    </div>
  </div>
  <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="itemSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="itemStatus"><option value="">All statuses</option><option>Active</option><option>Inactive</option></select></div></div>
  <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="itemTable" data-unified-ready="1" data-export="Attendance <?= e($cfg['plural']) ?>">
    <thead><tr><th>S/No</th><?php foreach ($heads as $h): ?><th><?= e($h) ?></th><?php endforeach; ?><th>Action</th></tr></thead><tbody>
    <?php foreach ($rows as $i => $r): $act = (int)$r['is_active'] === 1;
      $label = match ($tab) { 'devices' => $r['name'], 'enrolments' => $r['emp_name'], 'schedules' => $r['name'], 'holidays' => $r['name'], 'leaves' => $r['emp_name'], 'leave_types' => $r['name'] };
      $data = ['id' => (int)$r['id']];
      if (isset($r['emp_name'])) $data['emp_label'] = $r['emp_name'] . ' (' . $r['check_no'] . ')';
      if ($tab === 'leaves') $data['proof_name'] = (string)($r['proof_name'] ?? '');
      foreach ($cfg['fields'] as $fk => $fd) {
          $v = $r[$fk] ?? '';
          if ($fd[1] === 'time') $v = substr((string)$v, 0, 5);
          if ($fd[1] === 'days') $v = array_map('intval', explode(',', (string)$v));
          if ($fd[1] === 'checkbox') $v = (int)$v === 1;
          if ($fk === 'comm_key') $v = (int)$v;
          $data[$fk] = $v;
      } ?>
    <tr data-status="<?= $act ? 'Active' : 'Inactive' ?>"><td class="item-serial"><?= $i + 1 ?></td>
      <?php if ($tab === 'devices'): ?>
        <td><strong><?= e($r['name']) ?></strong><div class="small text-muted"><?= e((string)$r['location']) ?></div></td>
        <td><?= e($r['ip_address']) ?>:<?= (int)$r['port'] ?> <span class="text-muted small">(<?= e(strtoupper($r['protocol'])) ?>)</span></td>
        <td><?= e((string)($r['serial_number'] ?: '—')) ?></td>
        <td><?php if ($r['last_sync_at']): ?><span class="hr-pill st-<?= $r['last_sync_status'] === 'Success' ? 'success' : 'danger' ?>"><?= e((string)$r['last_sync_status']) ?></span> <span class="small"><?= e(date('d M Y H:i', strtotime((string)$r['last_sync_at']))) ?></span><div class="small text-muted"><?= e((string)$r['last_sync_message']) ?></div><?php else: ?><span class="text-muted">Never</span><?php endif; ?></td>
      <?php elseif ($tab === 'enrolments'): ?>
        <td><strong><?= e($r['emp_name']) ?></strong><div class="small text-muted"><?= e((string)$r['check_no']) ?></div></td><td><?= e((string)($r['department'] ?: '—')) ?></td><td><code><?= e($r['pin']) ?></code></td>
        <td><?= e((string)($r['schedule_name'] ?: 'Default')) ?></td><td><?= $r['last_pushed_at'] ? e(date('d M Y H:i', strtotime((string)$r['last_pushed_at']))) : '<span class="text-muted">Not yet</span>' ?></td>
      <?php elseif ($tab === 'schedules'): ?>
        <td><strong><?= e($r['name']) ?></strong> <?php if ((int)$r['is_default'] === 1): ?><span class="badge text-bg-info">Default</span><?php endif; ?></td>
        <td><?= e(substr((string)$r['start_time'], 0, 5)) ?> - <?= e(substr((string)$r['end_time'], 0, 5)) ?></td><td><?= (int)$r['grace_minutes'] ?> min</td><td><?= e(substr((string)$r['single_punch_cutoff'], 0, 5)) ?></td><td><?= e($dayLabel((string)$r['working_days'])) ?></td><td class="small">After hours: <?= (int)$r['ot_weekday_min'] ?><br>Weekend: <?= (int)$r['ot_weekend_min'] ?> &middot; Holiday: <?= (int)$r['ot_holiday_min'] ?></td><td><?= (int)$r['used'] ?></td>
      <?php elseif ($tab === 'holidays'): ?>
        <td><?= e(date('d M Y', strtotime((string)$r['holiday_date']))) ?> <span class="text-muted small"><?= e(date('l', strtotime((string)$r['holiday_date']))) ?></span></td><td><?= e($r['name']) ?></td>
      <?php elseif ($tab === 'leave_types'): ?>
        <td><strong><?= e($r['name']) ?></strong></td><td><?= e((string)($r['so_reference'] ?: '—')) ?></td><td><?= (int)$r['sort_order'] ?></td><td class="small"><?= (int)$r['proof_only'] === 1 ? 'Only from accepted proof' : 'Leaves &amp; Absence form' ?></td><td><?= (int)$r['used'] ?></td>
      <?php else: ?>
        <td><strong><?= e($r['emp_name']) ?></strong><div class="small text-muted"><?= e((string)$r['check_no']) ?></div></td><td><?= e($r['leave_type']) ?></td><td><?= e(date('d M Y', strtotime((string)$r['from_date']))) ?></td><td><?= e(date('d M Y', strtotime((string)$r['to_date']))) ?></td>
        <td><?= (int)((strtotime((string)$r['to_date']) - strtotime((string)$r['from_date'])) / 86400) + 1 ?></td><td><?= e((string)($r['remarks'] ?: '—')) ?></td>
        <td><?php if (!empty($r['proof_stored'])): ?><a href="attendance-leave-proof.php?id=<?= (int)$r['id'] ?>&amp;inline=1" target="_blank" rel="noopener" title="<?= e((string)$r['proof_name']) ?>"><i class="fa fa-paperclip me-1"></i>Open</a><?php else: ?><span class="text-muted">—</span><?php endif; ?></td>
      <?php endif; ?>
      <td><span class="badge <?= $act ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $act ? 'Active' : 'Inactive' ?></span>
        <?php if ($tab === 'enrolments' && !$act && !empty($r['deactivated_reason'])): ?><div class="small text-muted mt-1"><strong><?= e($r['deactivated_reason']) ?></strong><?= !empty($r['deactivated_remarks']) ? ': ' . e($r['deactivated_remarks']) : '' ?><?= !empty($r['deactivated_at']) ? '<br>' . e(date('d M Y', strtotime((string)$r['deactivated_at']))) : '' ?></div><?php endif; ?></td>
      <td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e((string)$label) ?>"><i class="fa fa-ellipsis-v"></i></button>
        <ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e(mb_strimwidth((string)$label, 0, 28, '…')) ?></li>
          <?php $proofLeave = $tab === 'leaves' && atc_is_proof_leave($pdo, (string)$r['leave_type']); $fixedType = $tab === 'leave_types' && (int)$r['proof_only'] === 1; if ($proofLeave): ?><li><span class="dropdown-item-text small text-muted">From its own approval process</span></li><?php elseif ($fixedType): ?><li><span class="dropdown-item-text small text-muted">Fixed: comes from accepted proof</span></li><?php endif; ?>
          <?php if ($canEdit && !$proofLeave && !$fixedType): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#itemModal" data-item='<?= e(json_encode($data)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?>
          <?php if ($tab === 'devices' && $canEdit): ?><li><form method="post" class="m-0" data-no-loading><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="test_device"><input type="hidden" name="item_id" value="<?= (int)$r['id'] ?>"><button class="dropdown-item task-act-view" type="submit"><span class="task-act-icon"><i class="fa fa-plug"></i></span>Test connection</button></form></li><?php endif; ?>
          <?php if ($tab === 'devices' && $canSync): ?><li><form method="post" class="m-0" data-no-loading><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sync_device"><input type="hidden" name="item_id" value="<?= (int)$r['id'] ?>"><button class="dropdown-item task-act-view" type="submit"><span class="task-act-icon"><i class="fa fa-refresh"></i></span>Download punches</button></form></li><?php endif; ?>
          <?php if ($tab === 'enrolments' && $canEdit): ?><li><form method="post" class="m-0" data-no-loading><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="push_users"><input type="hidden" name="employee_id" value="<?= (int)$r['employee_id'] ?>"><button class="dropdown-item task-act-view" type="submit"><span class="task-act-icon"><i class="fa fa-upload"></i></span>Send to device</button></form></li><?php endif; ?>
          <?php if ($canToggle && $tab === 'enrolments' && $act): ?><li><button class="dropdown-item task-act-delete" type="button" data-bs-toggle="modal" data-bs-target="#deactModal" data-item-id="<?= (int)$r['id'] ?>" data-item-name="<?= e((string)$label) ?>"><span class="task-act-icon"><i class="fa fa-ban"></i></span>Deactivate</button></li>
          <?php elseif ($canToggle && !($proofLeave && !$act) && !$fixedType): ?><li><form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_item"><input type="hidden" name="item_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="to" value="<?= $act ? 0 : 1 ?>"><button class="dropdown-item <?= $act ? 'task-act-delete' : 'task-act-submit' ?>" type="submit"><span class="task-act-icon"><i class="fa <?= $act ? 'fa-ban' : 'fa-check-circle' ?>"></i></span><?= $act ? 'Deactivate' : 'Activate' ?></button></form></li><?php endif; ?>
        </ul></div></td></tr>
    <?php endforeach; ?>
    <tr id="itemNoData" <?= $rows ? 'hidden' : '' ?>><td colspan="<?= $ncols ?>" class="primis-empty-state">No data available in table</td></tr>
    </tbody></table></div>
</div>

<?php $wideForm = !empty($cfg['wide']); ?>
<div class="modal fade" id="itemModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable<?= $wideForm ? ' ' . e($cfg['wide']) : '' ?>"><div class="modal-content"><form method="post" data-no-loading autocomplete="off"<?= $tab === 'leaves' ? ' enctype="multipart/form-data"' : '' ?>>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_item"><input type="hidden" name="item_id" id="itemId" value="0">
  <div class="modal-header"><h2 class="modal-title fs-5" id="itemTitle">Add <?= e($cfg['label']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body"><?= $wideForm ? '<div class="row g-3">' : '' ?>
  <?php foreach ($cfg['fields'] as $fk => $fd): [$flabel, $ftype] = $fd; $id = 'f_' . $fk; $req = !empty($fd['req']);
    echo '<div class="' . e($wideForm ? ($fd['col'] ?? 'col-12') : 'mb-3') . '" data-field="' . e($fk) . '">';
    if ($ftype === 'checkbox') {
        echo '<div class="form-check"><input class="form-check-input" type="checkbox" id="' . $id . '" name="' . e($fk) . '" value="1"><label class="form-check-label" for="' . $id . '">' . e($flabel) . '</label></div>';
    } elseif ($ftype === 'file') {
        echo '<label class="form-label" for="' . $id . '">' . e($flabel) . ' <span class="text-danger" id="' . $id . '_star">*</span></label><input class="form-control" type="file" id="' . $id . '" name="' . e($fk) . '" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><div class="form-text" id="' . $id . '_current" hidden></div>';
    } else {
        echo '<label class="form-label" for="' . $id . '">' . e($flabel) . ($req ? ' *' : '') . '</label>';
        if (($fd['source'] ?? '') === 'employees') {   // type to search, like Add New User: the list is too long to scroll
            echo '<div class="search-select" data-search-select data-url="api/search.php?type=active_employees"><input class="form-control search-select-input" type="text" id="' . $id . '_search" name="' . e($fk) . '_label" placeholder="Type name or check number" autocomplete="off"' . ($req ? ' required' : '') . '><input type="hidden" id="' . $id . '" name="' . e($fk) . '"><div class="search-results"></div></div>';
        } elseif ($ftype === 'select') {
            echo '<select class="form-select" id="' . $id . '" name="' . e($fk) . '"' . ($req ? ' required' : '') . '>';
            echo '<option value="">' . e($req ? 'Select…' : ($fd['blank'] ?? 'None')) . '</option>';
            foreach (atc_options($pdo, $fd) as $ov => $ol) echo '<option value="' . e((string)$ov) . '"' . (isset($fd['default']) && (string)$fd['default'] === (string)$ov ? ' selected' : '') . '>' . e((string)$ol) . '</option>';
            echo '</select>';
        } elseif ($ftype === 'days') {
            echo '<div class="d-flex flex-wrap gap-2">';
            foreach (ATT_DAY_NAMES as $n => $dn) echo '<label class="btn btn-outline-secondary btn-sm mb-0"><input class="form-check-input me-1" type="checkbox" name="' . e($fk) . '[]" value="' . $n . '" data-day="' . $n . '"> ' . $dn . '</label>';
            echo '</div>';
        } else {
            $it = ['text' => 'text', 'ip' => 'text', 'int' => 'number', 'time' => 'time', 'date' => 'date'][$ftype];
            echo '<input class="form-control" type="' . $it . '" id="' . $id . '" name="' . e($fk) . '"' . ($req ? ' required' : '') . (isset($fd['max']) && $ftype === 'text' ? ' maxlength="' . (int)$fd['max'] . '"' : '') . ($ftype === 'int' ? ' min="' . (int)($fd['min'] ?? 0) . '" max="' . (int)($fd['max'] ?? 2147483647) . '"' : '') . '>';
        }
    }
    if (!empty($fd['help'])) echo '<div class="form-text">' . e($fd['help']) . '</div>';
    echo '</div>';
  endforeach; ?>
  <?= $wideForm ? '</div>' : '' ?></div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
</form></div></div></div>
<?php if ($tab === 'enrolments' && $canToggle): ?>
<div class="modal fade" id="deactModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_item"><input type="hidden" name="to" value="0"><input type="hidden" name="item_id" id="deactId" value="0">
  <div class="modal-header"><h2 class="modal-title fs-5">Deactivate <span id="deactName"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <p class="small text-muted">The employee will no longer appear in attendance and reports. Their punches and history are kept.</p>
    <div class="mb-3"><label class="form-label" for="deactReason">Reason *</label><select class="form-select" id="deactReason" name="reason" required><option value="">Select reason…</option><?php foreach (ATT_DEACTIVATION_REASONS as $rs): ?><option><?= e($rs) ?></option><?php endforeach; ?></select></div>
    <div class="mb-1"><label class="form-label" for="deactRemarks">Remarks <span id="deactReq" class="text-muted">(optional)</span></label><input class="form-control" id="deactRemarks" name="remarks" maxlength="255" placeholder="e.g. transferred to Kibaha DC office"></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger" type="submit">Deactivate</button></div>
</form></div></div></div>
<script>(function(){var m=document.getElementById('deactModal');if(!m)return;
m.addEventListener('show.bs.modal',function(ev){var t=ev.relatedTarget;document.getElementById('deactId').value=t?t.getAttribute('data-item-id'):0;document.getElementById('deactName').textContent=t?t.getAttribute('data-item-name'):'';document.getElementById('deactReason').value='';document.getElementById('deactRemarks').value='';document.getElementById('deactRemarks').required=false;document.getElementById('deactReq').textContent='(optional)';});
document.getElementById('deactReason').addEventListener('change',function(){var o=this.value==='Other',r=document.getElementById('deactRemarks');r.required=o;document.getElementById('deactReq').textContent=o?'(required)':'(optional)';});})();</script>
<?php endif; ?>
<script>
(function(){
  var $=function(i){return document.getElementById(i)},label=<?= json_encode($cfg['label']) ?>,fields=<?= json_encode(array_map(fn($f) => ['type' => $f[1], 'default' => $f['default'] ?? null, 'lock' => !empty($f['lockOnEdit'])], $cfg['fields'])) ?>;
  var modal=$('itemModal');
  function fill(d,posted){
    Object.keys(fields).forEach(function(k){
      var f=fields[k],v=d?d[k]:(posted&&posted[k]!==undefined?posted[k]:f.default),el=$('f_'+k);
      if(f.type==='days'){var set=(Array.isArray(v)?v:String(v==null?'':v).split(',')).map(String);modal.querySelectorAll('[data-day]').forEach(function(c){c.checked=set.indexOf(c.value)>-1;c.closest('label').classList.toggle('active',c.checked);});return;}
      if(!el)return;
      if(f.type==='file'){var had=d&&d.proof_name;el.value='';el.required=!had;$('f_'+k+'_star').hidden=!!had;var cur=$('f_'+k+'_current');cur.hidden=!had;cur.textContent=had?'Current: '+d.proof_name+'. Choose a file only to replace it.':'';return;}
      if(f.type==='checkbox'){el.checked=!!v;return;}
      el.value=(v==null?'':v);
      if(f.lock){el.disabled=!!d;}
      var search=$('f_'+k+'_search');   // employee search box: shows the name, the hidden field holds the id
      if(search){search.value=d?(d.emp_label||''):(posted&&posted[k+'_label']||'');search.disabled=!!(f.lock&&d);search.setCustomValidity('');}
    });
  }
  modal.querySelectorAll('.search-select-input').forEach(function(s){var h=s.parentNode.querySelector('input[type=hidden]');
    s.form.addEventListener('submit',function(e){if(!s.disabled&&!h.value){e.preventDefault();s.setCustomValidity('Choose the employee from the list.');s.reportValidity();}});
    s.addEventListener('input',function(){s.setCustomValidity('');});s.parentNode.addEventListener('click',function(){s.setCustomValidity('');});});
  modal.addEventListener('change',function(e){if(e.target.matches('[data-day]'))e.target.closest('label').classList.toggle('active',e.target.checked);});
  modal.addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-item'):null,d=null;if(raw){try{d=JSON.parse(raw)}catch(_){}}
    if(ev.relatedTarget===undefined&&window.__attPosted)return;
    $('itemId').value=d?d.id:0;$('itemTitle').textContent=(d?'Edit ':'Add ')+label;fill(d,null);
  });
  var rows=[].slice.call(document.querySelectorAll('#itemTable tbody tr[data-status]'));
  function filt(){var q=$('itemSearch').value.toLowerCase().trim(),s=$('itemStatus').value,n=0;
    rows.forEach(function(r){var ok=r.innerText.toLowerCase().indexOf(q)>-1&&(!s||r.dataset.status===s);r.hidden=!ok;if(ok){n++;r.querySelector('.item-serial').textContent=n;}});
    $('itemNoData').hidden=n>0;}
  $('itemSearch').addEventListener('input',filt);$('itemStatus').addEventListener('change',filt);
  <?php if ($error && ($_POST['action'] ?? '') === 'save_item'): ?>
  document.addEventListener('DOMContentLoaded',function(){window.__attPosted=1;var post=<?= json_encode($_POST) ?>;$('itemId').value=<?= (int)($_POST['item_id'] ?? 0) ?>;$('itemTitle').textContent=($('itemId').value>0?'Edit ':'Add ')+label;fill(null,post);if($('itemId').value>0)Object.keys(fields).forEach(function(k){if(fields[k].lock&&$('f_'+k)){$('f_'+k).disabled=true;if($('f_'+k+'_search'))$('f_'+k+'_search').disabled=true;}});bootstrap.Modal.getOrCreateInstance(modal).show();});
  <?php endif; ?>
  document.querySelectorAll('button[data-busy-text]').forEach(function(b){b.form.addEventListener('submit',function(){b.disabled=true;b.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span> '+b.dataset.busyText;});});
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
