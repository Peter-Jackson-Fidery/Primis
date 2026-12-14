<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/official_permission_reports.php';
require_login();

/* Staff Permissions > Official Permission > Register: every request whose days fall between two dates, with summary figures and Excel/PDF downloads. */
if (!user_can('view_official_permission_register')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$canExport = user_can('export_official_permission_register');

$o = opr_options($_GET); $from = $o['from']; $to = $o['to']; $dept = $o['department']; $status = $o['status']; $report = $o['report'];
$departments = $pdo->query('SELECT id, name, abbreviation FROM departments WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$x = opr_data($pdo, $o, (int)(current_user_id() ?? 0), 'p.start_date DESC, p.id DESC');
$rows = $x['rows']; $c = $x['c']; $byDept = $x['by_dept']; $period = $x['period'];
$qs = http_build_query(['from' => $from, 'to' => $to, 'department' => $dept, 'status' => $status, 'report' => $report]);

$title = 'Official Permission — Register';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Ref. No.</th><th>Employee</th><th>Section/Unit</th><th>Purpose</th><th>Going to</th><th>Days</th><th>Status</th><th>Decided by</th><th>Report</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php if ($canExport): ?><div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><div class="hr-downloads">
        <a class="btn hr-btn-excel" href="official-permission-register-export.php?format=xlsx&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-excel-o"></i> Download Excel</a>
        <a class="btn hr-btn-pdf" href="official-permission-register-export.php?format=pdf&amp;<?= e($qs) ?>" data-no-loading><i class="fa fa-file-pdf-o"></i> Download PDF</a>
    </div></div><?php endif; ?>
    <form method="get" class="row g-2 mb-3 align-items-end" autocomplete="off">
        <div class="col-lg"><label class="form-label small fw-semibold" for="from">Out of office from (date)</label><input class="form-control" type="date" id="from" name="from" value="<?= e($from) ?>" required></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="to">Out of office to (date)</label><input class="form-control" type="date" id="to" name="to" value="<?= e($to) ?>" min="<?= e($from) ?>" required></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="department">Section/Unit</label><select class="form-select" id="department" name="department"><option value="0">All sections/units</option><?php foreach ($departments as $d): ?><option value="<?= (int)$d['id'] ?>"<?= $dept === (int)$d['id'] ? ' selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="status">Status</label><select class="form-select" id="status" name="status"><option value="">All statuses</option><?php foreach (OPR_STATUSES as $s): ?><option<?= $status === $s ? ' selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg"><label class="form-label small fw-semibold" for="report">Trip report</label><select class="form-select" id="report" name="report"><option value="">All</option><?php foreach (OPR_REPORTS as $s): ?><option<?= $report === $s ? ' selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg"><button class="btn btn-primary w-100" type="submit"><i class="fa fa-search me-1"></i>Show register</button></div>
    </form>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-car me-2" aria-hidden="true"></i>Official Permission Register · <?= e($period) ?></div>
        <div class="task-summary-grid ss-cards-row" style="--n:6">
            <div class="task-summary-item"><span class="task-summary-label">Requests</span><strong><?= $c['total'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Staff who requested</span><strong><?= $x['staff'] ?></strong></div>
            <div class="task-summary-item <?= $c['waiting'] ? 'fund-danger' : '' ?>"><span class="task-summary-label">Waiting for a decision</span><strong><?= $c['waiting'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Approved</span><strong><?= $c['approved'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Not approved</span><strong><?= $c['refused'] ?></strong></div>
            <div class="task-summary-item <?= $c['owed'] ? 'fund-danger' : '' ?>" title="Approved requests whose report of the trip is not attached, waiting for check or returned. Attendance shows those days as absent until the report is accepted."><span class="task-summary-label">Reports not yet accepted</span><strong><?= $c['owed'] ?></strong></div>        </div>
    </div>

    <?php if (count($byDept) > 1): ?>
    <h2 class="h6 mb-2">Summary per section/unit</h2>
    <div class="table-responsive mb-3"><table class="table table-sm table-hover align-middle mb-0" id="opDeptTable"><thead><tr><th>Section/Unit</th><th class="text-end">Requests</th><th class="text-end">Staff</th><th class="text-end">Approved</th><th class="text-end">Days approved</th><th class="text-end">Reports not yet accepted</th></tr></thead><tbody>
    <?php foreach ($byDept as $abbr => $d): ?><tr><td><span class="fw-semibold"><?= e($abbr) ?></span> <span class="ss-sub"><?= e($d['name']) ?></span></td><td class="text-end"><?= $d['n'] ?></td><td class="text-end"><?= count($d['staff']) ?></td><td class="text-end"><?= $d['approved'] ?></td><td class="text-end"><?= $d['days'] ?></td><td class="text-end"><?= $d['owed'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>

    <div class="row g-2 mb-3"><div class="col-12"><input class="form-control" id="ssSearch" placeholder="Search employee, check number, reference, purpose, place…"></div></div>
    <div class="table-responsive user-table-responsive">
        <table class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = (string)$r['status']; [$n, $a, $b] = opr_days($r); [$by, $at] = opr_decider($r); [$rpText, $rpPill] = op_report_label($r); ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(mb_strtolower($r['ref_no'] . ' ' . $r['employee_name'] . ' ' . $r['check_no'] . ' ' . $r['purpose'] . ' ' . $r['place_to_go'] . ' ' . $st . ' ' . $rpText)) ?>">
                    <td class="ss-serial"></td>
                    <td class="fw-semibold"><?= e($r['ref_no']) ?></td>
                    <td><div class="fw-semibold"><?= e($r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?></div></td>
                    <td><?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></td>
                    <td><?= e($r['purpose']) ?></td>
                    <td><?= e($r['place_to_go']) ?><?php if ((int)$r['uses_car'] === 1): ?><div class="ss-sub"><i class="fa fa-car"></i> <?= e((string)$r['car_number']) ?></div><?php endif; ?></td>
                    <td data-sort-value="<?= e($a) ?>"><?= e(opr_range($a, $b)) ?><div class="ss-sub"><?= $n ?> day<?= $n === 1 ? '' : 's' ?><?= $st === OP_ST_APPROVED ? ' approved' : ' asked' ?></div></td>
                    <td><span class="ss-pill <?= e(op_pill($st)) ?>"><?= e($st) ?></span></td>
                    <td data-sort-value="<?= e($at) ?>"><?php if ($by !== ''): ?><?= e($by) ?><div class="ss-sub"><?= e(opr_date($at)) ?></div><?php else: ?>—<?php endif; ?></td>
                    <td><?php if ($rpText !== ''): ?><span class="ss-pill <?= e($rpPill) ?>"><?= e($rpText) ?></span><?php else: ?>—<?php endif; ?></td>
                    <td class="text-center"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['ref_no']) ?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['ref_no']) ?></li>
                        <li><button class="dropdown-item task-act-view" type="button" data-bs-toggle="modal" data-bs-target="#opViewModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                        <?php if (in_array($st, [OP_ST_APPROVED, OP_ST_REFUSED], true)): ?><li><a class="dropdown-item task-act-view" href="official-permission-print.php?id=<?= (int)$r['id'] ?>" target="_blank" rel="noopener" data-no-loading><span class="task-act-icon"><i class="fa fa-print"></i></span>Print form</a></li><?php endif; ?>
                        <li><a class="dropdown-item task-act-view" href="official-permission-file.php?id=<?= (int)$r['id'] ?>" data-no-loading><span class="task-act-icon"><i class="fa fa-download"></i></span>Download attachment</a></li>
                        <?php if (!empty($r['report_stored'])): ?><li><a class="dropdown-item task-act-view" href="official-permission-file.php?report=1&amp;id=<?= (int)$r['id'] ?>" data-no-loading><span class="task-act-icon"><i class="fa fa-download"></i></span>Download report</a></li><?php endif; ?>
                    </ul></div></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="11" class="primis-empty-state text-center py-5">No official permission <?= $status !== '' ? 'with status ' . e($status) . ' ' : '' ?>falls in this period (<?= e($period) ?>).</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="opViewModal" tabindex="-1" aria-labelledby="opViewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opViewTitle"><i class="fa fa-eye me-2 text-primary"></i>Official permission request</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="ss-steps op-steps"></div><?= op_details_html() ?></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>
<?= op_modal_script() ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
