<?php
declare(strict_types=1);
/**
 * Staff Permissions > Official Permission: permission to travel outside the work station.
 * Channel: staff -> HoS/HoU of the section, whose decision is final. A HoS/HoU -> RAS, whose decision is final.
 * Whoever decides can return a request to the employee for corrections: it then goes through the channel again.
 * After approval the employee attaches a report of being outside the office, and the same approver checks it.
 * Attendance stays absent, with a remark, until the report is accepted.
 * Every signer needs a PNG signature, uploaded by the System Administrator in Settings > Employees
 * (storage/signatures/<user id>.png); a signed request keeps its
 * own copy, so a later change of signature never alters a form already signed.
 */
require_once __DIR__ . '/sicksheet.php';

const OP_ST_DRAFT = 'Draft', OP_ST_HOS = 'With HoS/HoU', OP_ST_RAS = 'With RAS', OP_ST_RETURNED = 'Returned', OP_ST_APPROVED = 'Approved', OP_ST_REFUSED = 'Not approved', OP_ST_CANCELLED = 'Cancelled';
const OP_LEAVE_TYPE = 'Official permission';   // att_absence_types: written only when the report is accepted
const OP_RP_SUBMITTED = 'Submitted', OP_RP_ACCEPTED = 'Accepted', OP_RP_RETURNED = 'Returned', OP_RP_NOT_NEEDED = 'Not needed';   // report_status; NULL = not attached yet
const OP_MAX_DAYS = 60;
// lengths that fit their dotted line of the printed form at full size (measured: purpose about 83, reason 80, place 34, sponsor 44, vehicle 21)
const OP_TEXT_MAX = 75;   // purpose and reasons
const OP_PLACE_MAX = 30, OP_SPONSOR_MAX = 40, OP_CAR_MAX = 15;
const OP_FILE_MAX = 5 * 1024 * 1024;
const OP_SIGNATURE_MAX = 1024 * 1024;
const OP_FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

function op_storage_dir(): string { return dirname(__DIR__) . '/storage/official-permission'; }
function op_signature_path(int $userId): string { return dirname(__DIR__) . '/storage/signatures/' . $userId . '.png'; }
function op_has_signature(int $userId): bool { return $userId > 0 && is_file(op_signature_path($userId)); }

function op_prepare_dir(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('File storage could not be prepared.');
}

/** Saves the user's signature: a real PNG (read from the content) that the form's PDF can print. */
function op_store_signature(int $userId, ?array $file): void {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose your signature in PNG format.');
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The signature is larger than 1 MB.' : 'The signature could not be uploaded. Please try again.');
    if ((int)$file['size'] > OP_SIGNATURE_MAX) throw new RuntimeException('The signature is larger than 1 MB.');
    if (!is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('Invalid upload.');
    if ((string)((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '') !== 'image/png') throw new RuntimeException('The signature must be a PNG file.');
    $path = op_signature_path($userId); op_prepare_dir(dirname($path));
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (!move_uploaded_file((string)$file['tmp_name'], $tmp)) throw new RuntimeException('The signature could not be saved.');
    try {   // some PNG variants (interlaced, 16-bit) cannot be printed: find out now, not when the form is printed
        require_once __DIR__ . '/vendor/fpdf/fpdf.php';
        $probe = new FPDF(); $probe->AddPage(); $probe->Image($tmp, 10, 10, 30, 0, 'PNG');
    } catch (Throwable $e) { @unlink($tmp); throw new RuntimeException('This PNG cannot be printed on the form. Save it again as a normal PNG (not interlaced, 8-bit) and upload it.'); }
    if (!rename($tmp, $path)) { @unlink($tmp); throw new RuntimeException('The signature could not be saved.'); }
}

/** The request's own copy of the signer's current signature. Returns the stored file name. */
function op_sign(int $userId, string $who): string {
    if (!op_has_signature($userId)) throw new RuntimeException($who . ' have no signature yet. Ask the System Administrator to upload it (Settings, Employees).');
    op_prepare_dir(op_storage_dir());
    $name = 'sig-' . bin2hex(random_bytes(16)) . '.png';
    if (!copy(op_signature_path($userId), op_storage_dir() . '/' . $name)) throw new RuntimeException('The signature could not be attached.');
    return $name;
}

/** The invitation letter or other document supporting the request. PDF, JPG or PNG up to 5 MB, read from the content. */
function op_store_attachment(?array $file, string $missing = 'Attach the invitation letter or other supporting document.'): array {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException($missing);
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The attachment is larger than 5 MB.' : 'The attachment could not be uploaded. Please try again.');
    if ((int)$file['size'] > OP_FILE_MAX) throw new RuntimeException('The attachment is larger than 5 MB.');
    if (!is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('Invalid upload.');
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '');
    if (!isset(OP_FILE_TYPES[$mime])) throw new RuntimeException('The attachment must be a PDF, JPG or PNG file.');
    op_prepare_dir(op_storage_dir());
    $stored = bin2hex(random_bytes(20)) . '.' . OP_FILE_TYPES[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], op_storage_dir() . '/' . $stored)) throw new RuntimeException('The attachment could not be saved.');
    return ['file_name' => mb_substr(basename((string)$file['name']), 0, 250), 'file_stored' => $stored, 'file_mime' => $mime, 'file_size' => (int)$file['size']];
}

function op_next_no(PDO $pdo): string {
    $prefix = 'OP-' . date('Y') . '-';
    $q = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(ref_no, ?) AS UNSIGNED)) FROM sp_official_permissions WHERE ref_no LIKE ?'); $q->execute([strlen($prefix) + 1, $prefix . '%']);
    return $prefix . str_pad((string)((int)$q->fetchColumn() + 1), 5, '0', STR_PAD_LEFT);
}

function op_history(PDO $pdo, int $id, ?int $userId, string $action, string $comment = ''): void {
    $pdo->prepare('INSERT INTO sp_official_permission_history (permission_id, user_id, action, comment) VALUES (?,?,?,?)')->execute([$id, $userId ?: null, $action, $comment !== '' ? $comment : null]);
}

function op_rows(PDO $pdo, string $where = '1=1', array $args = [], string $order = 'p.id DESC'): array {
    $name = fn(string $a) => "TRIM(CONCAT_WS(' ', $a.firstname, NULLIF($a.middlename,''), $a.surname))";
    $q = $pdo->prepare('SELECT p.*, ' . $name('e') . ' AS employee_name, e.check_no, e.department AS employee_department, d.name AS department_name, d.abbreviation AS department_abbr,
            t.title AS title_name, t.abbreviation AS title_abbr, ' . $name('h') . ' AS handover_name, h.check_no AS handover_check_no, ht.abbreviation AS handover_title,
            ' . $name('he') . ' AS hos_name, ' . $name('re') . ' AS ras_name
        FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id LEFT JOIN departments d ON d.id=e.department LEFT JOIN titles t ON t.id=p.title_id
        JOIN employees h ON h.id=p.handover_employee_id LEFT JOIN titles ht ON ht.id=p.handover_title_id
        LEFT JOIN employees he ON he.id=p.hos_employee_id LEFT JOIN employees re ON re.id=p.ras_employee_id
        WHERE ' . $where . ' ORDER BY ' . $order);
    $q->execute($args);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {   // the flow of each request: what happened, by whom, why
        $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows)); $flow = [];
        foreach ($pdo->query("SELECT h.permission_id, h.action, h.comment, h.created_at, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS by_name
            FROM sp_official_permission_history h LEFT JOIN users u ON u.id=h.user_id LEFT JOIN employees e ON e.id=u.employee_id WHERE h.permission_id IN ($ids) ORDER BY h.id")->fetchAll(PDO::FETCH_ASSOC) as $h) $flow[(int)$h['permission_id']][] = $h;
        foreach ($rows as &$r) $r['flow'] = $flow[(int)$r['id']] ?? [];
        unset($r);
    }
    return $rows;
}

/** The section of a head of section / unit (role HoS/HoU); 0 for anyone else. */
function op_head_department(PDO $pdo, int $userId): int {
    if (!in_array('HoS/HoU', user_role_names($userId), true)) return 0;
    $me = ss_employee_of_user($pdo, $userId);
    return (int)($me['department_id'] ?? 0);
}

function op_is_ras(int $userId): bool { return in_array('RAS', user_role_names($userId), true); }

/** Who may read a request and its attachment: the requester, the head of that section, the RAS, and the register viewers (any request that was sent). */
function op_can_view(PDO $pdo, int $userId, array $r): bool {
    $me = ss_employee_of_user($pdo, $userId);
    if ($me && (int)$me['id'] === (int)$r['employee_id']) return true;
    if (!ws_same($pdo, $userId, (int)$r['employee_id'])) return false;   // approvers and register viewers: their own work station only
    if (user_can('view_official_permission_register') && (string)$r['status'] !== OP_ST_DRAFT) return true;
    if (user_can('approve_hos_official_permission_ras') && (string)$r['status'] !== OP_ST_DRAFT && ((int)$r['direct_to_ras'] === 1 || $r['ras_decision'] || (string)$r['status'] === OP_ST_RAS)) return true;
    if (user_can('approve_staff_official_permission_hos')) {
        $dept = op_head_department($pdo, $userId);
        return $dept > 0 && $dept === (int)$r['employee_department'] && (string)$r['status'] !== OP_ST_DRAFT;
    }
    return false;
}

/** Sidebar badges: decisions the employee has not seen, requests waiting for this head or for the RAS. */
function op_sidebar_counts(PDO $pdo, int $userId): array {
    $c = ['my' => 0, 'hos' => 0, 'ras' => 0];
    $me = ss_employee_of_user($pdo, $userId); $myId = (int)($me['id'] ?? 0);
    if ($myId > 0 && user_can('request_official_permission')) { $q = $pdo->prepare("SELECT COUNT(*) FROM sp_official_permissions WHERE employee_id=? AND (employee_seen=0 OR status='" . OP_ST_RETURNED . "' OR (status='" . OP_ST_APPROVED . "' AND (report_status IS NULL OR report_status='" . OP_RP_RETURNED . "') AND COALESCE(ras_start, hos_start, start_date)<=CURDATE()))"); $q->execute([$myId]); $c['my'] = (int)$q->fetchColumn(); }
    $report = "(p.status='" . OP_ST_APPROVED . "' AND p.report_status='" . OP_RP_SUBMITTED . "' AND p.ras_decision IS %s NULL)";
    $dept = op_head_department($pdo, $userId); $ws = ws_scope_sql($pdo, $userId);   // approvers: requests of their own work station only
    if ($dept > 0 && user_can('approve_staff_official_permission_hos')) { $q = $pdo->prepare('SELECT COUNT(*) FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE (p.status=? OR ' . sprintf($report, '') . ') AND e.department=? AND p.employee_id<>? AND ' . $ws); $q->execute([OP_ST_HOS, $dept, $myId]); $c['hos'] = (int)$q->fetchColumn(); }
    if (user_can('approve_hos_official_permission_ras')) { $q = $pdo->prepare('SELECT COUNT(*) FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE (p.status=? OR ' . sprintf($report, 'NOT') . ') AND ' . $ws); $q->execute([OP_ST_RAS]); $c['ras'] = (int)$q->fetchColumn(); }
    if (user_can('view_official_permission_register')) $c['reg'] = (int)$pdo->query("SELECT COUNT(*) FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE p.status<>'" . OP_ST_DRAFT . "' AND $ws")->fetchColumn();   // every request sent at this work station
    return $c;
}

/** The days the decision approved: the attendance days the report covers. */
function op_approved_range(array $r): array {
    return [(string)($r['ras_start'] ?: ($r['hos_start'] ?: $r['start_date'])), (string)($r['ras_end'] ?: ($r['hos_end'] ?: $r['end_date']))];
}

/** Can the employee attach a report now? From the first approved day, until it is accepted. */
function op_can_attach_report(array $r): bool {
    return (string)$r['status'] === OP_ST_APPROVED && in_array($r['report_status'], [null, OP_RP_RETURNED], true) && op_approved_range($r)[0] <= date('Y-m-d');
}

/** The report's state for the Report column: [text, pill class]. Empty until the request is approved. */
function op_report_label(array $r): array {
    if ((string)$r['status'] !== OP_ST_APPROVED) return ['', ''];
    return [OP_RP_SUBMITTED => ['Waiting for check', 'ss-pill-pending'], OP_RP_ACCEPTED => ['Accepted', 'ss-pill-completed'], OP_RP_RETURNED => ['Returned', 'ss-pill-rejected'], OP_RP_NOT_NEEDED => ['Not needed', 'ss-pill-cancelled']][(string)$r['report_status']] ?? ['Not attached', 'ss-pill-returned'];
}

function op_pill(string $status): string {
    return [OP_ST_DRAFT => 'ss-pill-cancelled', OP_ST_HOS => 'ss-pill-pending', OP_ST_RAS => 'ss-pill-returned', OP_ST_RETURNED => 'ss-pill-rejected', OP_ST_APPROVED => 'ss-pill-completed', OP_ST_REFUSED => 'ss-pill-rejected', OP_ST_CANCELLED => 'ss-pill-cancelled'][$status] ?? 'ss-pill-cancelled';
}

/** A decision in English for the screens. The stored value stays in Swahili: the printed form uses it. */
function op_decision_label(?string $decision): string {
    return ['Aruhusiwe' => 'Approved', 'Asiruhusiwe' => 'Not approved', 'Nakubali' => 'Approved', 'Sikubali' => 'Not approved'][(string)$decision] ?? '';
}

/** The head's decision on a request. Requests from before the head's decision became final also went to the RAS: there it was a recommendation. */
function op_hos_label(array $r): string {
    if ($r['ras_decision'] || (string)$r['status'] === OP_ST_RAS) return $r['hos_decision'] === 'Aruhusiwe' ? 'Recommended' : 'Not recommended';
    return op_decision_label($r['hos_decision']);
}

/** The progress line of the View window: Requested, Sent, HoS/HoU, RAS. Same style as the sick sheet (classes of sicksheet.css). */
function op_steps(array $r): array {
    $at = fn(?string $x) => $x ? date('d M Y, H:i', strtotime($x)) : '';
    $st = (string)$r['status']; $direct = (int)$r['direct_to_ras'] === 1;
    $returned = $st === OP_ST_RETURNED; $refused = $st === OP_ST_REFUSED;
    $steps = [['Requested', $at($r['created_at']), 'is-done'], ['Sent', $at($r['sent_at']), $r['sent_at'] ? 'is-done' : '']];
    // only the steps of this request's channel: staff stop at the HoS/HoU, a HoS/HoU goes to the RAS (older requests went through both)
    if (!$direct) {
        $hosBack = $returned && $r['return_stage'] === 'HoS/HoU';
        $steps[] = ['HoS/HoU', $hosBack ? 'Returned for corrections' : ($r['hos_decision'] ? op_hos_label($r) . ', ' . $at($r['hos_at']) : ''), $hosBack || ($refused && !$r['ras_decision']) ? 'is-stopped' : ($r['hos_decision'] || ($returned && $r['return_stage'] === 'RAS') ? 'is-done' : '')];
    }
    if ($direct || $r['ras_decision'] || $st === OP_ST_RAS || ($returned && $r['return_stage'] === 'RAS')) {
        $rasBack = $returned && $r['return_stage'] === 'RAS';
        $steps[] = ['RAS', $rasBack ? 'Returned for corrections' : ($r['ras_decision'] ? op_decision_label($r['ras_decision']) . ', ' . $at($r['ras_at']) : ''), $rasBack || ($refused && $r['ras_decision']) ? 'is-stopped' : ($r['ras_decision'] ? 'is-done' : '')];
    }
    $rp = $r['report_status'] ?? null;
    if ($rp !== OP_RP_NOT_NEEDED && !$refused && $st !== OP_ST_CANCELLED) $steps[] = ['Report', $rp === OP_RP_SUBMITTED ? 'Waiting for check, ' . $at($r['report_at']) : ($rp === OP_RP_ACCEPTED ? 'Accepted, ' . $at($r['report_checked_at']) : ($rp === OP_RP_RETURNED ? 'Returned for corrections' : '')), $rp === OP_RP_ACCEPTED ? 'is-done' : ($rp === OP_RP_RETURNED ? 'is-stopped' : '')];
    foreach ($steps as $i => &$s) {   // the first step not reached: where the request is now, or where it was cancelled
        if ($s[2] !== '') continue;
        if ($st === OP_ST_CANCELLED) { $s[2] = 'is-stopped'; $s[1] = 'Cancelled'; } else { $s[2] = 'is-current'; }
        break;
    }
    unset($s);
    return $steps;
}

/** The fields of the details shown in a window (filled by sicksheet.js from the button's data-json). */
function op_json(array $r): string {
    $d = fn(?string $x) => $x ? date('d M Y', strtotime($x)) : '';
    $range = fn(?string $a, ?string $b, $n) => $a ? (int)$n . ' day' . ((int)$n === 1 ? '' : 's') . ', ' . $d($a) . ' to ' . $d($b) : '';
    return (string)json_encode([
        'id' => (int)$r['id'], 'ref' => $r['ref_no'], 'employee' => $r['employee_name'] . ' (' . $r['check_no'] . ')', 'position' => (string)($r['title_abbr'] ?: $r['title_name']), 'section' => (string)($r['department_abbr'] ?: $r['department_name']),
        'purpose' => $r['purpose'], 'asked' => $range($r['start_date'], $r['end_date'], $r['days_requested']), 'place' => $r['place_to_go'], 'sponsor' => $r['sponsor'], 'car' => (int)$r['uses_car'] === 1 ? 'Yes, ' . $r['car_number'] : 'No',
        'handover' => $r['handover_name'] . ' (' . $r['handover_title'] . ')', 'file_label' => $r['file_name'], 'status' => $r['status'],
        'hos_line' => $r['hos_decision'] ? op_hos_label($r) . ($r['hos_days'] ? ': ' . $range($r['hos_start'], $r['hos_end'], $r['hos_days']) : '') . '. Reason: ' . $r['hos_reason'] . ' (' . $r['hos_name'] . ')' : ((int)$r['direct_to_ras'] === 1 ? 'Not needed: the request of a head of section / unit goes to the RAS' : 'Not yet decided'),
        'ras_line' => $r['ras_decision'] ? op_decision_label($r['ras_decision']) . ($r['ras_days'] ? ': ' . $range($r['ras_start'], $r['ras_end'], $r['ras_days']) : '') . '. Reason: ' . $r['ras_reason'] . ' (' . $r['ras_name'] . ')' : ((int)$r['direct_to_ras'] === 1 || (string)$r['status'] === OP_ST_RAS ? 'Not yet decided' : 'Not needed: the head of section / unit decides'),
        'days' => (int)($r['hos_days'] ?: $r['days_requested']), 'start' => (string)($r['hos_start'] ?: $r['start_date']), 'file_url' => 'official-permission-file.php?id=' . (int)$r['id'], 'steps' => op_steps($r),
        'flow' => array_map(fn($h) => ['action' => $h['action'], 'by' => trim((string)$h['by_name']) ?: 'System', 'at' => date('d M Y, H:i', strtotime((string)$h['created_at'])), 'comment' => (string)$h['comment']], $r['flow'] ?? []),
        'report_line' => ($r['report_status'] ?? null) === OP_RP_NOT_NEEDED ? 'Not needed: approved before reports were required' : ($r['report_status'] === OP_RP_ACCEPTED ? 'Accepted. Attendance shows these days as Official permission.' : ($r['report_status'] === OP_RP_SUBMITTED ? 'Attached, waiting for the approver to check it. Attendance shows absent until it is accepted.' : ($r['report_status'] === OP_RP_RETURNED ? 'Returned for corrections: ' . $r['report_reason'] . '. Attendance shows absent until it is accepted.' : ($r['status'] === OP_ST_APPROVED ? 'Not attached yet. Attendance shows absent until the report is accepted.' : 'Attach it after approval. Attendance shows absent until the report is accepted.')))),
        'report_label' => (string)($r['report_name'] ?? ''), 'report_url' => !empty($r['report_stored']) ? 'official-permission-file.php?report=1&id=' . (int)$r['id'] : '',
        'return_line' => $r['status'] === OP_ST_RETURNED ? 'Returned by the ' . $r['return_stage'] . ' for corrections: ' . $r['return_reason'] : '',
        'again_line' => $r['status'] !== OP_ST_RETURNED && (int)$r['return_count'] > 0 && !$r['ras_decision'] ? 'Corrected and sent again. Returned by the ' . $r['last_return_stage'] . ' on ' . $d($r['last_return_at']) . ': ' . $r['last_return_reason'] . '.' : '',
    ], JSON_UNESCAPED_UNICODE);
}

/** The saved values for the Edit window of the employee. */
function op_edit_json(array $r): string {
    return (string)json_encode(['id' => (int)$r['id'], 'ref' => $r['ref_no'], 'purpose' => $r['purpose'], 'days' => (int)$r['days_requested'], 'start' => $r['start_date'], 'place' => $r['place_to_go'], 'sponsor' => $r['sponsor'], 'uses_car' => (int)$r['uses_car'], 'car_number' => (string)$r['car_number'], 'handover_id' => (int)$r['handover_employee_id'], 'handover_label' => $r['handover_name'] . ' (' . $r['handover_check_no'] . ')', 'file_name' => $r['file_name']], JSON_UNESCAPED_UNICODE);
}

/** Shared read-only details inside a window. */
function op_details_html(): string {
    $row = fn(string $label, string $key) => '<div class="ss-fact"><span>' . $label . '</span><strong data-ss-field="' . $key . '"></strong></div>';
    return '<div class="small fw-semibold text-danger mb-2" data-ss-field="return_line"></div><div class="small fw-semibold text-primary mb-2" data-ss-field="again_line"></div><div class="ss-facts">' . $row('Reference', 'ref') . $row('Employee', 'employee') . $row('Position', 'position') . $row('Section / unit', 'section') . $row('Dates asked', 'asked') . $row('Going to', 'place') . $row('Sponsor', 'sponsor') . $row('Office vehicle', 'car') . $row('Handed over to', 'handover') . $row('Status', 'status') . '</div>'
        . '<div class="mt-2 small"><strong>Purpose:</strong> <span data-ss-field="purpose"></span></div>'
        . '<div class="small"><strong>HoS/HoU:</strong> <span data-ss-field="hos_line"></span></div><div class="small"><strong>RAS:</strong> <span data-ss-field="ras_line"></span></div>'
        . '<div class="ss-file mt-2"><i class="fa fa-paperclip"></i><div class="flex-grow-1"><div class="fw-semibold" data-ss-field="file_label"></div><div class="ss-sub">Attachment</div></div><a class="btn btn-sm btn-outline-primary op-file-view" target="_blank" rel="noopener" href="#"><i class="fa fa-eye me-1"></i>View</a><a class="btn btn-sm btn-outline-secondary op-file-download" href="#" data-no-loading><i class="fa fa-download me-1"></i>Download</a></div>'
        . '<div class="small mt-2"><strong>Report:</strong> <span data-ss-field="report_line"></span></div>'
        . '<div class="ss-file mt-2 op-report-file" hidden><i class="fa fa-paperclip"></i><div class="flex-grow-1"><div class="fw-semibold" data-ss-field="report_label"></div><div class="ss-sub">Report of being outside the office</div></div><a class="btn btn-sm btn-outline-primary op-report-view" target="_blank" rel="noopener" href="#"><i class="fa fa-eye me-1"></i>View</a><a class="btn btn-sm btn-outline-secondary op-report-download" href="#" data-no-loading><i class="fa fa-download me-1"></i>Download</a></div>'
        . '<div class="ss-section-title">Status flow</div><ul class="ss-history op-flow"></ul>';
}

/** Small script for a page's windows: the request id and the attachment link come from the clicked button. */
function op_modal_script(): string {
    return "<script>document.addEventListener('show.bs.modal',function(ev){var b=ev.relatedTarget;if(!b||!b.dataset.json)return;var d;try{d=JSON.parse(b.dataset.json)}catch(_){return}ev.target.querySelectorAll('input[name=\"permission_id\"]').forEach(function(i){i.value=d.id});ev.target.querySelectorAll('.op-file-view').forEach(function(a){a.href=d.file_url+'&inline=1'});ev.target.querySelectorAll('.op-file-download').forEach(function(a){a.href=d.file_url});ev.target.querySelectorAll('.op-report-file').forEach(function(x){x.hidden=!d.report_url});ev.target.querySelectorAll('.op-report-view').forEach(function(a){a.href=d.report_url+'&inline=1'});ev.target.querySelectorAll('.op-report-download').forEach(function(a){a.href=d.report_url});ev.target.querySelectorAll('.op-steps').forEach(function(box){box.textContent='';box.style.gridTemplateColumns=window.innerWidth>=576&&d.steps?'repeat('+d.steps.length+',minmax(0,1fr))':'';(d.steps||[]).forEach(function(s){var el=document.createElement('div'),t=document.createElement('strong'),u=document.createElement('small');el.className='ss-step '+s[2];t.textContent=s[0];u.textContent=s[1];el.append(t,u);box.appendChild(el);});});ev.target.querySelectorAll('.op-flow').forEach(function(ul){ul.textContent='';(d.flow||[]).forEach(function(h){var li=document.createElement('li'),add=function(c,x){if(!x)return;var el=document.createElement('div');el.className=c;el.textContent=x;li.appendChild(el);};add('ss-h-action',h.action);add('ss-h-meta',h.by+' · '+h.at);add('ss-h-comment',h.comment);ul.appendChild(li);});});});</script>";
}
