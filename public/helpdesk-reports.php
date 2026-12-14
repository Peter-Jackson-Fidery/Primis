<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpdesk_reports.php';
require_login();

if (!user_can_any(['view_reports'])) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canExport = user_can_any(['export_reports']);
$title = 'Help Desk Reports';

$f = hr_filters($_GET);
$opt = hr_options($pdo);
[$rows, $truncated] = hr_rows($pdo, $f);
$sum = hr_summary($rows);
$agentLocked = hr_is_agent_scope();
$ownOnly = hd_requester_scope();
$qs = hr_filter_query($f);
$statusColor = ['Open' => 'primary', 'Assigned' => 'purple', 'In Progress' => 'warning', 'Pending' => 'orange', 'Resolved' => 'success', 'Closed' => 'secondary', 'Cancelled' => 'danger'];
$active = $sum['by_status']['Open'] + $sum['by_status']['Assigned'] + $sum['by_status']['In Progress'] + $sum['by_status']['Pending'];
require __DIR__ . '/../includes/header.php';
?>
<div class="hr-page">
  <div class="hr-head" style="justify-content:flex-end">
    <?php if ($canExport): ?>
    <div class="hr-downloads">
      <a class="btn hr-btn-excel" href="helpdesk-report-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
      <a class="btn hr-btn-pdf" href="helpdesk-report-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a>
    </div>
    <?php endif; ?>
  </div>

  <form method="get" class="hr-filters" autocomplete="off">
    <div class="hr-f"><label>Date from</label><input type="date" class="form-control" name="date_from" value="<?= e($f['date_from']) ?>"></div>
    <div class="hr-f"><label>Date to</label><input type="date" class="form-control" name="date_to" value="<?= e($f['date_to']) ?>"></div>
    <div class="hr-f"><label>Status</label><select class="form-select" name="status"><option value="all">All statuses</option><?php foreach (HR_STATUSES as $s): ?><option <?= $f['status'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Priority</label><select class="form-select" name="priority"><option value="all">All priorities</option><?php foreach (HR_PRIORITIES as $s): ?><option <?= $f['priority'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Category</label><select class="form-select" name="category"><option value="0">All categories</option><?php foreach ($opt['categories'] as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $f['category'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
    <div class="hr-f"><label>Department</label><select class="form-select" name="department"><option value="0">All departments</option><?php foreach ($opt['departments'] as $d): ?><option value="<?= (int)$d['id'] ?>" <?= $f['department'] === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['abbreviation'] ? $d['abbreviation'] . ' - ' . $d['name'] : $d['name']) ?></option><?php endforeach; ?></select></div>
    <?php if (!$ownOnly): ?><div class="hr-f"><label>Assigned agent</label>
      <select class="form-select" name="agent" <?= $agentLocked ? 'disabled' : '' ?>><?php if (!$agentLocked): ?><option value="0">All agents</option><?php endif; ?><?php foreach ($opt['agents'] as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $f['agent'] === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <div class="hr-f hr-f-actions"><button class="btn btn-primary" type="submit"><i class="fa fa-filter"></i> Apply</button><a class="btn btn-light" href="helpdesk-reports.php"><i class="fa fa-undo"></i> Reset</a></div>
  </form>

  <div class="hr-cards">
    <div class="hr-card"><span class="hr-card-ic c1"><i class="fa fa-ticket"></i></span><div><strong><?= (int)$sum['total'] ?></strong><small>Total tickets</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c2"><i class="fa fa-check-circle-o"></i></span><div><strong><?= (int)$sum['resolved'] ?></strong><small>Resolved / Closed</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c3"><i class="fa fa-hourglass-half"></i></span><div><strong><?= (int)$active ?></strong><small>Still active</small></div></div>
    <div class="hr-card"><span class="hr-card-ic c4"><i class="fa fa-clock-o"></i></span><div><strong><?= $sum['avg_hours'] === null ? '—' : e(number_format((float)$sum['avg_hours'], 1)) ?></strong><small>Avg. hours to resolve</small></div></div>
  </div>

  <div class="hr-split">
    <?php foreach ([['By status', $sum['by_status'], true], ['By priority', $sum['by_priority'], false], ['By category', array_slice($sum['by_category'], 0, 6, true), false]] as [$cap, $data, $isStatus]): $max = max(1, max($data ?: [0])); ?>
    <div class="hr-panel"><h3><?= e($cap) ?></h3>
      <?php if (!array_sum($data)): ?><div class="text-muted small">No data for the selected filters.</div><?php endif; ?>
      <?php foreach ($data as $k => $v): if ($v < 1) continue; ?>
        <div class="hr-bar-row"><span class="hr-bar-l"><?= e((string)$k) ?></span><span class="hr-bar-t"><span class="hr-bar-f <?= $isStatus ? 'st-' . e($statusColor[$k] ?? 'primary') : '' ?>" style="width:<?= max(4, (int)round($v * 100 / $max)) ?>%"></span></span><span class="hr-bar-n"><?= (int)$v ?></span></div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="hr-panel hr-table-panel">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h3 class="mb-0">Ticket listing <small class="text-muted">(<?= count($rows) ?>)</small></h3>
      <input type="search" class="form-control form-control-sm hr-search" id="hrSearch" placeholder="Search within results"></div>
    <?php if ($truncated): ?><div class="alert alert-warning py-2 small">Only the first <?= number_format(HR_MAX_ROWS) ?> tickets are shown. Narrow the date range to see the rest.</div><?php endif; ?>
    <div class="table-responsive"><table class="table hr-table" id="hrTable">
      <thead><tr><th>#</th><th>Ticket</th><th>Created</th><th>Subject</th><th>Category</th><th>Priority</th><th>Status</th><th>Requester</th><th>Dept.</th><th>Assigned agent</th><th class="text-end">Hrs</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $i => $r): ?>
        <tr><td><?= $i + 1 ?></td><td class="fw-semibold"><?= e($r['ticket_number']) ?></td><td><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td><td class="hr-subject"><?= e($r['subject']) ?></td>
          <td><?= e((string)$r['category']) ?></td><td><span class="hr-pill pr-<?= e(strtolower($r['priority'])) ?>"><?= e($r['priority']) ?></span></td>
          <td><span class="hr-pill st-<?= e($statusColor[$r['status']] ?? 'primary') ?>"><?= e($r['status']) ?></span></td><td><?= e((string)$r['requester']) ?></td><td><?= e((string)$r['department']) ?></td>
          <td><?= e($r['agent']) ?></td><td class="text-end"><?= $r['hours_to_resolve'] === null ? '—' : e(number_format((float)$r['hours_to_resolve'], 1)) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="11" class="text-center text-muted py-4">No tickets match the selected filters.</td></tr><?php endif; ?>
      </tbody></table></div>
  </div>
</div>
<script>
(function () {
  var s = document.getElementById('hrSearch'), t = document.getElementById('hrTable'); if (!s || !t) return;
  s.addEventListener('input', function () {
    var q = s.value.toLowerCase().trim();
    t.querySelectorAll('tbody tr').forEach(function (tr) { tr.hidden = q !== '' && tr.textContent.toLowerCase().indexOf(q) === -1; });
  });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
