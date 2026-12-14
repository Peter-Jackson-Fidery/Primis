<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/attendance_agent.php';
require_login();

$canView = user_can('view_attendance_punches'); $canSync = user_can('sync_attendance');
if (!$canView && !$canSync) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$title = 'Punch Log'; $error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (!$canSync) throw new RuntimeException('You do not have permission to download or import punches.');
        @set_time_limit(180);
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'sync_all' && att_agent_mode()) {   // live server: the office PC downloads them
            att_agent_queue($pdo, 'sync', null, (int)current_user_id());
            write_audit_log('attendance.synced', 'Asked the office PC to download punches');
            flash('success', att_agent_queued_text('Downloading the punches'));
        } elseif ($action === 'sync_all') {
            $res = att_sync_all($pdo); if (!$res) throw new RuntimeException('There is no active device. Add one under Configuration → Devices.');
            foreach ($res as $r) flash($r['ok'] ? 'success' : 'danger', $r['device'] . ': ' . $r['message']);
            write_audit_log('attendance.synced', 'Downloaded punches from the terminal(s)');
        } elseif ($action === 'import') {
            $dev = (int)($_POST['device_id'] ?? 0);
            $chk = $pdo->prepare('SELECT COUNT(*) FROM att_devices WHERE id=?'); $chk->execute([$dev]);
            if (!$chk->fetchColumn()) throw new RuntimeException('Choose the device the file came from.');
            $f = $_FILES['punch_file'] ?? null;
            if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK || $f['size'] > 20 * 1024 * 1024) throw new RuntimeException('Choose a punch file (.dat, .txt or .csv, up to 20 MB).');
            $parsed = att_parse_punch_file($f['tmp_name']);
            if (!$parsed['rows']) throw new RuntimeException('No punches were found in that file. Expected lines like: 12  2026-10-24 07:31:02');
            $new = att_store_punches($pdo, $dev, $parsed['rows'], 'import');
            write_audit_log('attendance.imported', 'Imported ' . count($parsed['rows']) . ' punches from file (' . $new . ' new)');
            flash('success', count($parsed['rows']) . ' punches read, ' . $new . ' new.' . ($parsed['skipped'] ? ' ' . $parsed['skipped'] . ' line(s) skipped.' : ''));
        }
        redirect('attendance-punches.php');
    } catch (Throwable $e) { $error = $e instanceof RuntimeException ? $e->getMessage() : 'The action failed.'; if (!($e instanceof RuntimeException)) error_log('PRIMIS punches: ' . $e->getMessage()); }
}

$ok = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$from = (string)($_GET['from'] ?? date('Y-m-d')); if (!$ok($from)) $from = date('Y-m-d');
$to = (string)($_GET['to'] ?? date('Y-m-d')); if (!$ok($to) || $to < $from) $to = $from;
$devId = (int)($_GET['device'] ?? 0); $q = trim((string)($_GET['q'] ?? ''));
$rows = []; $devices = []; $total = 0; $limit = 1000;
try {
    $devices = $pdo->query('SELECT id, name FROM att_devices ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $w = ['p.punched_at >= ?', 'p.punched_at < ?']; $a = [$from . ' 00:00:00', date('Y-m-d', strtotime($to) + 86400) . ' 00:00:00'];
    if ($devId) { $w[] = 'p.device_id = ?'; $a[] = $devId; }
    if ($q !== '') { $w[] = "(p.pin = ? OR e.firstname LIKE ? OR e.surname LIKE ? OR e.check_no LIKE ?)"; array_push($a, $q, "%$q%", "%$q%", "%$q%"); }
    $from_sql = 'FROM att_punches p JOIN att_devices d ON d.id=p.device_id LEFT JOIN att_enrolments en ON en.pin=p.pin LEFT JOIN employees e ON e.id=en.employee_id WHERE ' . implode(' AND ', $w);
    $c = $pdo->prepare('SELECT COUNT(*) ' . $from_sql); $c->execute($a); $total = (int)$c->fetchColumn();
    $st = $pdo->prepare("SELECT p.*, d.name AS device, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS emp, e.check_no $from_sql ORDER BY p.punched_at DESC, p.id DESC LIMIT $limit");
    $st->execute($a); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $error = $error ?: 'The punch log could not be loaded. Has database/migration_attendance.sql been run?'; error_log('PRIMIS punches: ' . $e->getMessage()); }
$verify = [0 => 'Password', 1 => 'Fingerprint', 3 => 'Password', 4 => 'Card', 15 => 'Face'];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($canSync): ?><div class="hr-downloads">
      <form method="post" class="m-0 d-inline"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="sync_all"><button class="btn btn-primary" type="submit" id="syncBtn"><i class="fa fa-refresh"></i> Sync now</button></form>
      <button class="btn btn-light" type="button" data-bs-toggle="modal" data-bs-target="#importModal"><i class="fa fa-upload"></i> Import punch file</button></div><?php endif; ?></div>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>From</label><input type="date" class="form-control" name="from" value="<?= e($from) ?>"></div>
    <div class="hr-f"><label>To</label><input type="date" class="form-control" name="to" value="<?= e($to) ?>"></div>
    <div class="hr-f"><label>Device</label><select class="form-select" name="device"><option value="0">All devices</option><?php foreach ($devices as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $devId === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Search</label><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="User ID, name, check no"></div>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="attendance-punches.php"><i class="fa fa-undo"></i> Today</a></div>
  </form>
  <div class="hr-panel hr-table-panel">
    <?php if ($total > $limit): ?><div class="alert alert-warning py-2 small">Only the latest <?= number_format($limit) ?> punches are shown. Narrow the dates to see the rest.</div><?php endif; ?>
    <div class="table-responsive"><table data-export="Punch log" class="table hr-table"><thead><tr><th>#</th><th>Date &amp; time</th><th>User ID</th><th>Employee</th><th>Check no.</th><th>Device</th><th>Verified by</th><th>Source</th></tr></thead><tbody>
    <?php foreach ($rows as $i => $r): ?>
      <tr><td><?= $i + 1 ?></td><td><?= e(date('d M Y H:i:s', strtotime((string)$r['punched_at']))) ?></td><td><code><?= e($r['pin']) ?></code></td>
        <td><?= $r['emp'] ? e($r['emp']) : '<span class="text-danger small">Not linked to an employee</span>' ?></td><td><?= e((string)($r['check_no'] ?? '—')) ?></td><td><?= e($r['device']) ?></td>
        <td><?= e($r['verify_type'] === null ? '—' : ($verify[(int)$r['verify_type']] ?? 'Other')) ?></td><td><?= e($r['source'] === 'import' ? 'File import' : ($r['source'] === 'manual' ? 'Manual correction' : 'Terminal')) ?><?php if ($r['source'] === 'manual' && !empty($r['note'])): ?><div class="small text-muted"><?= e($r['note']) ?></div><?php endif; ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No punches in the selected period.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
</div>
<?php if ($canSync): ?>
<div class="modal fade" id="importModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" enctype="multipart/form-data" data-no-loading>
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="import">
  <div class="modal-header"><h2 class="modal-title fs-5">Import punch file</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
  <div class="modal-body">
    <p class="small text-muted">Use this when the terminal cannot be reached over the network: export the attendance log to a USB flash disk (.dat / .txt / .csv) and upload it here. Punches already stored are ignored.</p>
    <div class="mb-3"><label class="form-label">Device the file came from *</label><select class="form-select" name="device_id" required><option value="">Select…</option><?php foreach ($devices as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
    <div class="mb-1"><label class="form-label">File *</label><input class="form-control" type="file" name="punch_file" accept=".dat,.txt,.csv" required></div>
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit">Import</button></div>
</form></div></div></div>
<script>document.getElementById('syncBtn')?.form.addEventListener('submit',function(){var b=document.getElementById('syncBtn');b.disabled=true;b.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span> Syncing...';});</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
