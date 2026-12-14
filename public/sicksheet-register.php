<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_reports.php';
require_login();

/* Staff Permissions > Sicksheet > Register: every sick sheet requested between two dates, with summary figures and Excel/PDF downloads. */
if (!user_can('view_sick_sheet_register')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canExport = user_can('export_sick_sheet_register');

$o = ssr_options($_GET); $from = $o['from']; $to = $o['to']; $dept = $o['department']; $status = $o['status'];
$departments = $pdo->query('SELECT id, name, abbreviation FROM departments WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$x = ssr_data($pdo, $o, (int)(current_user_id() ?? 0), 's.id DESC');
$rows = $x['rows']; $c = $x['c']; $byDept = $x['by_dept']; $period = $x['period'];
$qs = http_build_query(['from' => $from, 'to' => $to, 'department' => $dept, 'status' => $status]);

$title = 'Sicksheet — Register';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Sheet No.</th><th>Employee</th><th>Section/Unit</th><th>Health facility</th><th>Requested</th><th>Status</th><th>Authorized</th><th>Excuse duty</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php if ($canExport): ?><div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><div class="hr-downloads">
        <a class="btn hr-btn-excel" href="sicksheet-register-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
        <a class="btn hr-btn-pdf" href="sicksheet-register-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a>
    </div></div><?php endif; ?>
    <form method="get" class="row g-2 mb-3 align-items-end" autocomplete="off">
        <div class="col-lg"><label class="form-label small fw-semibold" for="from">Requested from (date)</label><input class="form-control" type="date" id="from" name="from" value="<?= e($from) ?>" required></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="to">Requested to (date)</label><input class="form-control" type="date" id="to" name="to" value="<?= e($to) ?>" min="<?= e($from) ?>" required></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="department">Section/Unit</label><select class="form-select" id="department" name="department"><option value="0">All sections/units</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>"<?= $dept === (int)$d['id'] ? ' selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach (SSR_STATUSES as $s): ?><option<?= $status === $s ? ' selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg"><button class="btn btn-primary w-100" type="submit"><i class="fa fa-search me-1"></i>Show register</button></div>
    </form>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-medkit me-2" aria-hidden="true"></i>Sick Sheet Register · <?= e($period) ?></div>
        <div class="task-summary-grid ss-cards-row" style="--n:8">
            <div class="task-summary-item"><span class="task-summary-label">Sick sheets</span><strong><?= $c['total'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Staff who requested</span><strong><?= $x['staff'] ?></strong></div>
            <div class="task-summary-item <?= $c['Pending Authorization'] ? 'fund-danger' : '' ?>"><span class="task-summary-label">Waiting for authorisation</span><strong><?= $c['Pending Authorization'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Authorised and valid</span><strong><?= $c['Authorized'] ?></strong></div>
            <div class="task-summary-item <?= $c['Form Returned'] ? 'fund-danger' : '' ?>"><span class="task-summary-label">Returned, excuse duty to record</span><strong><?= $c['Form Returned'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Completed</span><strong><?= $c['Completed'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Excuse duty days granted</span><strong><?= $c['ed_days'] ?></strong></div>
            <div class="task-summary-item" title="Employees who asked to go to a different health facility after their sick sheet was authorised. When a change is approved, the old sick sheet is marked Replaced."><span class="task-summary-label">Changes of facility</span><strong><?= $x['chg']['total'] ?></strong><span class="ss-sub"><?= e(ssr_change_note($x['chg'])) ?></span></div>
        </div>
    </div>

    <?php if (count($byDept) > 1): ?>
    <h2 class="h6 mb-2">Summary per section/unit</h2>
    <div class="table-responsive mb-3"><table class="table table-sm table-hover align-middle mb-0" id="ssDeptTable"><thead><tr><th>Section/Unit</th><th class="text-end">Sick sheets</th><th class="text-end">Staff</th><th class="text-end">Completed</th><th class="text-end">Excuse duty days</th></tr></thead><tbody>
    <?php foreach ($byDept as $abbr => $d): ?><tr><td><span class="fw-semibold"><?= e($abbr) ?></span> <span class="ss-sub"><?= e($d['name']) ?></span></td><td class="text-end"><?= $d['n'] ?></td><td class="text-end"><?= count($d['staff']) ?></td><td class="text-end"><?= $d['completed'] ?></td><td class="text-end"><?= $d['ed_days'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>

    <div class="row g-2 mb-3"><div class="col-12"><input class="form-control" id="ssSearch" placeholder="Search employee, check number, sheet number, facility…"></div></div>
    <div class="table-responsive user-table-responsive">
        <table class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = $r['effective_status']; $items = [];
                if (in_array((int)$r['status_id'], [SS_ST_AUTHORIZED, SS_ST_RETURNED, SS_ST_COMPLETED], true)) $items[] = ['Print sick sheet form', 'fa-print', 'href="sicksheet-print.php?id=' . (int)$r['id'] . '" target="_blank" rel="noopener" data-no-loading'];
                if ($r['att_id']) $items[] = ['Download completed form', 'fa-download', 'href="sicksheet-attachment.php?id=' . (int)$r['att_id'] . '" data-no-loading']; ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(ss_search_text($r)) ?>">
                    <td class="ss-serial"></td>
                    <td><span class="ss-no"><?= e($r['sheet_no']) ?></span></td>
                    <td><div class="fw-semibold"><?= e($r['patient_title'] . ' ' . $r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?></div></td>
                    <td><?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></td>
                    <td><div class="fw-semibold"><?= e($r['facility_name']) ?></div><div class="ss-sub"><?= e($r['facility_type']) ?></div><?= ss_change_note($r) ?></td>
                    <td data-sort-value="<?= e((string)$r['created_at']) ?>"><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td>
                    <td><span class="ss-pill <?= ss_pill_class($st) ?>"><?= e($st) ?></span></td>
                    <td data-sort-value="<?= e((string)$r['authorized_at']) ?>"><?php if ($r['authorized_at']): ?><?= e(date('d M Y', strtotime((string)$r['authorized_at']))) ?><div class="ss-sub"><?= e((string)$r['authorized_by_name']) ?></div><?php else: ?>—<?php endif; ?></td>
                    <td class="small" data-sort-value="<?= (int)$r['ed_days'] ?>"><?= e(ss_ed_text_all($r)) ?></td>
                    <td class="text-center"><?= ss_action_menu($r, $items) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="10" class="primis-empty-state text-center py-5">No sick sheet <?= $status !== '' ? 'with status ' . e($status) . ' ' : '' ?>was requested in this period (<?= e($period) ?>).</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<?= ss_view_modal() ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
