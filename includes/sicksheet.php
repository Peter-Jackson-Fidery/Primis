<?php
declare(strict_types=1);
/**
 * Staff Permissions > Sicksheet - shared rules (database/migration_sicksheet.sql).
 *
 * Sick Sheet Form, APPENDIX K/III (Standing Order K.11):
 *   1 Pending Authorization  employee requests a sick sheet                         -> HRO
 *   2 Authorized             HRO signs it, valid for three months                  -> employee prints it and attends treatment
 *   3 Form Returned          employee uploads the form completed by the Medical Officer in Charge -> HRO
 *   4 Completed              HRO records the medical outcome / light duty granted (excuse duty is written to Attendance as Sick leave)
 *   5 Rejected / 6 Cancelled
 *   7 Replaced               change of facility: an authorised, unused sheet replaced by a new sheet to another facility
 * An Authorized sheet whose three months have passed without the form being returned is shown as Expired.
 * Change of facility: on an Authorized, still valid sheet without a returned form the employee requests a sheet to another
 * facility (replaces_id = the old sheet). The HRO authorises it -> the old sheet becomes Replaced; rejects it -> the old one stays valid.
 * One active sheet at a time: no new request while one is pending, returned, or authorized and still valid.
 */

const SS_ST_PENDING = 1;
const SS_ST_AUTHORIZED = 2;
const SS_ST_RETURNED = 3;
const SS_ST_COMPLETED = 4;
const SS_ST_REJECTED = 5;
const SS_ST_CANCELLED = 6;
const SS_ST_REPLACED = 7;
const SS_VALID_MONTHS = 3;                                   // Instructions (c): the sick sheet form is valid for three months
const SS_TITLES = ['Mr.', 'Mrs.', 'Miss.'];
const SS_OFFICE = 'Pwani Regional Secretariat';              // printed as "Office/Division/Ministry" when the HRO signs
const SS_STATION = 'Kibaha';                                 // printed as "Station" when the employee has no work station (see ss_station)
const SS_MAX_UPLOAD = 5 * 1024 * 1024;
const SS_UPLOAD_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
const SS_STORAGE = '/storage/sicksheet-forms';               // under the project root, never web-accessible

function ss_storage_dir(): string { return dirname(__DIR__) . SS_STORAGE; }

/** The "Station" of the sick sheet: the short station name of the employee's work station (Settings > Employees), else SS_STATION. */
function ss_station(PDO $pdo, int $employeeId): string {
    $q = $pdo->prepare('SELECT w.station_name FROM employees e JOIN work_stations w ON w.id=e.work_station WHERE e.id=?'); $q->execute([$employeeId]);
    return trim((string)$q->fetchColumn()) ?: SS_STATION;
}

/** The sheet's own copy of the authorising officer's signature (uploaded by the System Administrator, as for Official Permission). Returns the stored file name. */
function ss_sign(int $userId): string {
    require_once __DIR__ . '/official_permission.php';
    if (!op_has_signature($userId)) throw new RuntimeException('You have no signature yet, so you cannot authorise a sick sheet. Ask the System Administrator to upload it (Settings, Employees).');
    op_prepare_dir(ss_storage_dir());
    $name = 'sig-' . bin2hex(random_bytes(16)) . '.png';
    if (!copy(op_signature_path($userId), ss_storage_dir() . '/' . $name)) throw new RuntimeException('The signature could not be attached.');
    return $name;
}

/** Health facility types (sp_facility_types): [id => name]; $activeOnly for the request form. */
function ss_facility_types(PDO $pdo, bool $activeOnly = true): array {
    $q = $pdo->query('SELECT id, name FROM sp_facility_types' . ($activeOnly ? ' WHERE is_active=1' : '') . ' ORDER BY sort_order, name');
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Employee record of the signed-in user (name, check number, designation, department), or null. */
function ss_employee_of_user(PDO $pdo, int $userId): ?array {
    $q = $pdo->prepare("SELECT e.id, e.check_no, e.firstname, e.middlename, e.surname, e.title AS title_id, e.department AS department_id,
            t.title AS title_name, t.abbreviation AS title_abbr, d.name AS department_name, d.abbreviation AS department_abbr
        FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN titles t ON t.id=e.title LEFT JOIN departments d ON d.id=e.department
        WHERE u.id=? LIMIT 1");
    $q->execute([$userId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function ss_full_name(array $r, string $p = ''): string {
    return trim(preg_replace('/\s+/', ' ', ($r[$p . 'firstname'] ?? '') . ' ' . ($r[$p . 'middlename'] ?? '') . ' ' . ($r[$p . 'surname'] ?? '')));
}

/** He / She from the title the employee chose (employees have no gender field). */
function ss_pronoun(string $title): string { return $title === 'Mr.' ? 'He' : 'She'; }

/** Status shown to people: an authorized sheet past its validity is Expired. */
function ss_effective_status(array $r): string {
    if ((int)$r['status_id'] === SS_ST_AUTHORIZED && !empty($r['valid_until']) && strtotime((string)$r['valid_until']) < time()) return 'Expired';
    return (string)$r['status'];
}
function ss_pill_class(string $status): string {
    return ['Pending Authorization' => 'ss-pill-pending', 'Authorized' => 'ss-pill-authorized', 'Form Returned' => 'ss-pill-returned', 'Completed' => 'ss-pill-completed',
            'Rejected' => 'ss-pill-rejected', 'Cancelled' => 'ss-pill-cancelled', 'Expired' => 'ss-pill-expired', 'Replaced' => 'ss-pill-replaced'][$status] ?? 'ss-pill-cancelled';
}

/** Change of facility is possible on an authorised, still valid sheet whose form was not returned and without a pending change. */
function ss_can_change(array $r): bool {
    return (int)$r['status_id'] === SS_ST_AUTHORIZED && $r['effective_status'] === 'Authorized' && empty($r['change_pending_no']);
}

/** The employee's sheet that blocks a new request, with the reason, or null when a new request is allowed. */
function ss_blocking_sheet(PDO $pdo, int $employeeId): ?array {
    $q = $pdo->prepare("SELECT s.id, s.sheet_no, s.status_id, s.facility_name, ft.name AS facility_type, s.created_at, s.valid_until FROM sp_sicksheets s JOIN sp_facility_types ft ON ft.id=s.facility_type_id
        WHERE s.employee_id=? AND (s.status_id=? OR (s.status_id=? AND s.valid_until >= NOW())) ORDER BY s.id DESC LIMIT 1");
    // a returned form no longer blocks a new request; the new one cannot be authorised until that form is checked (ss_waiting_on)
    $q->execute([$employeeId, SS_ST_PENDING, SS_ST_AUTHORIZED]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    $at = $r['facility_name'] . ' ' . $r['facility_type'];
    $r['reason'] = match ((int)$r['status_id']) {
        SS_ST_PENDING => 'Your sick sheet ' . $r['sheet_no'] . ' of ' . date('d M Y', strtotime((string)$r['created_at'])) . ' to attend treatment at ' . $at . ' is still waiting for the Human Resource Officer.',
        SS_ST_RETURNED => 'Your sick sheet ' . $r['sheet_no'] . ' (' . $at . ') was returned and the Human Resource Officer is recording the medical outcome.',
        default => 'Your signed sick sheet ' . $r['sheet_no'] . ' to attend treatment at ' . $at . ' is still valid until ' . date('d M Y', strtotime((string)$r['valid_until'])) . '.',
    };
    return $r;
}

/** Next sheet number of the year in the ticket number format (HD-2026-00001): SS-2026-00001. Call inside the transaction that inserts the sheet. */
function ss_next_no(PDO $pdo): string {
    $prefix = 'SS-' . date('Y') . '-';
    $q = $pdo->prepare("SELECT MAX(CAST(SUBSTRING(sheet_no, ?) AS UNSIGNED)) FROM sp_sicksheets WHERE sheet_no LIKE ? FOR UPDATE");
    $q->execute([strlen($prefix) + 1, $prefix . '%']);
    return $prefix . str_pad((string)((int)$q->fetchColumn() + 1), 5, '0', STR_PAD_LEFT);
}

function ss_history(PDO $pdo, int $sheetId, ?int $userId, string $action, string $comment = ''): void {
    $pdo->prepare('INSERT INTO sp_sicksheet_history (sicksheet_id, user_id, action, comment) VALUES (?,?,?,?)')->execute([$sheetId, $userId ?: null, $action, $comment !== '' ? $comment : null]);
}

/** Last day of the excuse duty: N calendar days from the start date, the start date included. */
function ss_ed_end(string $start, int $days): string { return date('Y-m-d', strtotime($start . ' +' . max(0, $days - 1) . ' days')); }

/** Sheets with everything the pages and the view modal show. $where uses the alias s (sp_sicksheets). */
function ss_rows(PDO $pdo, string $where = '1=1', array $args = [], string $order = 's.id DESC'): array {
    $sql = "SELECT s.*, ft.name AS facility_type, st.status, e.check_no, e.firstname, e.middlename, e.surname, e.department AS employee_department,
                (SELECT TRIM(CONCAT_WS(' ', he.firstname, NULLIF(he.middlename,''), he.surname)) FROM users hu JOIN employees he ON he.id=hu.employee_id WHERE hu.id=s.head_ack_by) AS head_ack_name,
                d.name AS department_name, d.abbreviation AS department_abbr, t.title AS title_name, t.abbreviation AS title_abbr,
                TRIM(CONCAT_WS(' ', ae.firstname, NULLIF(ae.middlename,''), ae.surname)) AS authorized_by_name, aet.title AS authorized_by_title,
                TRIM(CONCAT_WS(' ', re.firstname, NULLIF(re.middlename,''), re.surname)) AS ed_recorded_by_name,
                att.id AS att_id, att.original_name AS att_name, att.file_size AS att_size, att.mime_type AS att_mime, att.created_at AS att_at,
                rp.sheet_no AS replaces_no, rp.facility_name AS replaces_facility, rpt.name AS replaces_facility_type,                (SELECT nx.sheet_no FROM sp_sicksheets nx WHERE nx.replaces_id=s.id AND nx.status_id IN (2,3,4,7) ORDER BY nx.id DESC LIMIT 1) AS replaced_by_no,
                (SELECT px.sheet_no FROM sp_sicksheets px WHERE px.replaces_id=s.id AND px.status_id=1 ORDER BY px.id DESC LIMIT 1) AS change_pending_no
            FROM sp_sicksheets s
            LEFT JOIN sp_sicksheets rp ON rp.id=s.replaces_id LEFT JOIN sp_facility_types rpt ON rpt.id=rp.facility_type_id
            JOIN sp_sicksheet_statuses st ON st.id=s.status_id
            JOIN sp_facility_types ft ON ft.id=s.facility_type_id
            JOIN employees e ON e.id=s.employee_id
            LEFT JOIN departments d ON d.id=s.department_id
            LEFT JOIN titles t ON t.id=s.title_id
            LEFT JOIN users au ON au.id=s.authorized_by LEFT JOIN employees ae ON ae.id=au.employee_id LEFT JOIN titles aet ON aet.id=ae.title
            LEFT JOIN users ru ON ru.id=s.ed_recorded_by LEFT JOIN employees re ON re.id=ru.employee_id
            LEFT JOIN sp_sicksheet_attachments att ON att.id=(SELECT MAX(a2.id) FROM sp_sicksheet_attachments a2 WHERE a2.sicksheet_id=s.id)
            WHERE $where ORDER BY $order";
    $q = $pdo->prepare($sql); $q->execute($args);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $ids = array_column($rows, 'id');
    $h = $pdo->prepare('SELECT h.sicksheet_id, h.action, h.comment, h.created_at, TRIM(CONCAT_WS(\' \', e.firstname, NULLIF(e.middlename,\'\'), e.surname)) AS by_name
        FROM sp_sicksheet_history h LEFT JOIN users u ON u.id=h.user_id LEFT JOIN employees e ON e.id=u.employee_id
        WHERE h.sicksheet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY h.id');
    $h->execute($ids);
    $hist = [];
    foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $x) $hist[(int)$x['sicksheet_id']][] = ['action' => $x['action'], 'comment' => (string)$x['comment'], 'by' => $x['by_name'] ?: '-', 'at' => date('d M Y, H:i', strtotime((string)$x['created_at']))];
    $fu = $pdo->prepare('SELECT * FROM sp_sicksheet_followups WHERE sicksheet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY visit_date');
    $fu->execute($ids);
    $visits = [];
    foreach ($fu->fetchAll(PDO::FETCH_ASSOC) as $x) $visits[(int)$x['sicksheet_id']][] = $x;
    foreach ($rows as &$r) {
        $r['employee_name'] = ss_full_name($r);
        $r['effective_status'] = ss_effective_status($r);
        $r['history'] = $hist[(int)$r['id']] ?? [];
        $r['followups'] = $visits[(int)$r['id']] ?? [];
        $r['days_left'] = !empty($r['valid_until']) ? (int)floor((strtotime((string)$r['valid_until']) - time()) / 86400) : null;
    }
    unset($r);
    return $rows;
}

/** What the view modal needs (data-json of a row). */
function ss_json(array $r): string {
    $fmt = fn($v, $f = 'd M Y, H:i') => $v ? date($f, strtotime((string)$v)) : '';
    return json_encode([
        'id' => (int)$r['id'], 'no' => $r['sheet_no'], 'status' => $r['effective_status'], 'pill' => ss_pill_class($r['effective_status']), 'sid' => (int)$r['status_id'],
        'name' => $r['employee_name'], 'check_no' => $r['check_no'], 'patient_title' => $r['patient_title'], 'designation' => (string)$r['title_name'], 'department' => (string)$r['department_name'],
        'facility' => $r['facility_name'], 'facility_type' => $r['facility_type'], 'note' => (string)$r['request_note'], 'requested' => $fmt($r['created_at']), 'requested_day' => date('d M Y', strtotime((string)$r['created_at'])), 'requested_iso' => date('Y-m-d', strtotime((string)$r['created_at'])),
        'authorized' => $fmt($r['authorized_at']), 'authorized_by' => (string)$r['authorized_by_name'], 'valid_until' => $fmt($r['valid_until'], 'd M Y'), 'days_left' => $r['days_left'],
        'returned' => $fmt($r['form_returned_at']), 'returned_iso' => $r['form_returned_at'] ? date('Y-m-d', strtotime((string)$r['form_returned_at'])) : '', 'ed_type' => (string)$r['ed_type'], 'ed_days' => $r['ed_days'] !== null ? (int)$r['ed_days'] : null,
        'ed_start' => $fmt($r['ed_start'], 'd M Y'), 'ed_end' => $fmt($r['ed_end'], 'd M Y'), 'ed_resume' => $r['ed_end'] ? date('d M Y', strtotime($r['ed_end'] . ' +1 day')) : '',
        'ed_by' => (string)$r['ed_recorded_by_name'], 'ed_at' => $fmt($r['ed_recorded_at']),
        'ed_restriction' => (string)($r['ed_restriction'] ?? ''), 'head_ack' => $r['head_ack_at'] ? $r['head_ack_name'] . ' · ' . $fmt($r['head_ack_at']) : '',
        'authorized_iso' => $r['authorized_at'] ? date('Y-m-d', strtotime((string)$r['authorized_at'])) : '',
        'seen_iso' => (string)($r['seen_date'] ?? '') ?: ($r['authorized_at'] ? date('Y-m-d', strtotime((string)$r['authorized_at'])) : ''),
        'seen' => $fmt($r['seen_date'] ?? null, 'd M Y'), 'seen_stated' => $r['seen_date'] ? $fmt($r['seen_date'], 'd M Y') : 'not stated (form uploaded earlier)',
        'attachment' => $r['att_id'] ? ['id' => (int)$r['att_id'], 'name' => $r['att_name'], 'size' => (int)$r['att_size'], 'mime' => $r['att_mime'], 'at' => $fmt($r['att_at'])] : null,
        'history' => $r['history'],
        'replaces_no' => (string)$r['replaces_no'], 'replaces_facility' => $r['replaces_no'] ? $r['replaces_facility'] . ' ' . $r['replaces_facility_type'] : '',
        'followups' => array_map(fn($v) => ['id' => (int)$v['id'], 'day' => date('d M Y', strtotime((string)$v['visit_date'])), 'attended' => $v['attended_date'] ? date('d M Y', strtotime((string)$v['attended_date'])) : '', 'status' => ss_followup_status($v), 'outcome' => ss_followup_outcome($v), 'restriction' => (string)($v['ed_restriction'] ?? ''), 'note' => (string)$v['decision_note'], 'file' => $v['stored_name'] ? (string)$v['original_name'] : ''], $r['followups'] ?? []),
        'waiting' => (string)($r['waiting_reason'] ?? ''), 'wait_days' => $r['wait_days'] ?? [], 'wait_explanation' => (string)($r['wait_explanation'] ?? ''), 'wait_claimed' => !empty($r['wait_claimed']) ? explode(',', (string)$r['wait_claimed']) : [],
        'replaced_by_no' => (string)$r['replaced_by_no'], 'change_pending_no' => (string)$r['change_pending_no'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Excuse duty text for tables: "7 days excuse duty, 03 Nov - 09 Nov 2026". */
function ss_ed_text(array $r): string {
    if (($r['ed_type'] ?? '') === '' || $r['ed_type'] === null) return '-';
    if ($r['ed_type'] === 'none') return 'Fit to resume (no excuse duty)';
    $label = $r['ed_type'] === 'light' ? 'light duty' : 'excuse duty';
    return (int)$r['ed_days'] . ' day' . ((int)$r['ed_days'] === 1 ? '' : 's') . ' ' . $label . ', ' . date('d M', strtotime((string)$r['ed_start'])) . ' - ' . date('d M Y', strtotime((string)$r['ed_end']));
}

/** What the Medical Officer granted at a follow-up visit, for tables and e-mails ('' before the proof is accepted). */
function ss_followup_outcome(array $v): string {
    return empty($v['ed_type']) ? '' : ss_ed_text($v);
}

/** The first visit's outcome plus each follow-up visit's, for tables and reports. */
function ss_ed_text_all(array $r): string {
    $parts = [ss_ed_text($r)];
    foreach ($r['followups'] ?? [] as $v) if (!empty($v['ed_type'])) $parts[] = 'Follow-up ' . date('d M', strtotime((string)($v['attended_date'] ?: $v['visit_date']))) . ': ' . ss_followup_outcome($v);
    return implode('; ', $parts);
}

/**
 * Validate and store an uploaded completed form. Returns [stored_name, mime, size, original_name].
 * Accepts PDF, JPG and PNG up to 5 MB; the file type is read from the content, not the name.
 */
function ss_store_upload(?array $file): array {
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose the completed sick sheet form to upload.');
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The file is larger than 5 MB.' : 'The file could not be uploaded. Please try again.');
    if ((int)$file['size'] > SS_MAX_UPLOAD) throw new RuntimeException('The file is larger than 5 MB.');
    if (!is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('Invalid upload.');
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '');
    if (!isset(SS_UPLOAD_TYPES[$mime])) throw new RuntimeException('Upload a PDF, JPG or PNG file of the completed form.');
    $dir = ss_storage_dir();
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('File storage could not be prepared.');
    $stored = bin2hex(random_bytes(20)) . '.' . SS_UPLOAD_TYPES[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $stored)) throw new RuntimeException('The file could not be saved.');
    return [$stored, $mime, (int)$file['size'], mb_substr(basename((string)$file['name']), 0, 250)];
}

/** Stylesheet and script of the module (after header.php). */
function ss_assets(): string {
    return '<link rel="stylesheet" href="assets/css/sicksheet.css?v=20261130-6"><script src="assets/js/sicksheet.js?v=20261130-14" defer></script>';
}

/** The read-only view modal shared by every Sicksheet page (filled by sicksheet.js from a row's data-json). */
function ss_view_modal(): string {
    return '<div class="modal fade" id="ssViewModal" tabindex="-1" aria-labelledby="ssViewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><div><h2 class="modal-title fs-5 mb-1" id="ssViewTitle"><i class="fa fa-medkit me-2 text-primary"></i>Sick sheet <span id="ssViewNo"></span></h2><span class="ss-pill" id="ssViewPill"></span></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="ss-steps" id="ssViewSteps"></div><div class="ss-facts" id="ssViewFacts"></div><div id="ssViewNote"></div><div id="ssViewEd"></div><div id="ssViewFile"></div>
<div class="ss-section-title">History</div><div id="ssViewHistory"></div></div>
<div class="modal-footer"><a class="btn btn-outline-primary" id="ssViewPrint" target="_blank" rel="noopener" data-no-loading hidden><i class="fa fa-print me-1"></i>Print sick sheet form</a><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
</div></div></div>';
}

/** Action menu (three dots) of a row: $items = [[label, icon, attributes], ...]. */
function ss_action_menu(array $r, array $items): string {
    $j = e(ss_json($r));
    $li = '<li class="task-menu-head">' . e($r['sheet_no']) . '</li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#ssViewModal" data-json="' . $j . '"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>';
    foreach ($items as [$label, $icon, $attr]) {
        $li .= str_starts_with($attr, 'href=')
            ? '<li><a class="dropdown-item" ' . $attr . '><span class="task-act-icon"><i class="fa ' . $icon . '"></i></span>' . e($label) . '</a></li>'
            : '<li><button class="dropdown-item" type="button" ' . $attr . ' data-json="' . $j . '"><span class="task-act-icon"><i class="fa ' . $icon . '"></i></span>' . e($label) . '</button></li>';
    }
    return '<div class="dropdown task-action-dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for ' . e($r['sheet_no']) . '"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu">' . $li . '</ul></div>';
}

/** Change-of-facility note under the facility in tables. */
function ss_change_note(array $r): string {
    if ($r['replaces_no']) return '<div class="ss-change"><i class="fa fa-exchange"></i> Change of facility, replaces ' . e($r['replaces_no']) . ' <span>(' . e((string)$r['replaces_facility']) . ' ' . e((string)$r['replaces_facility_type']) . ')</span></div>';
    if ($r['change_pending_no']) return '<div class="ss-change is-pending"><i class="fa fa-exchange"></i> Change requested: ' . e($r['change_pending_no']) . ' waiting for the HRO</div>';
    if ($r['replaced_by_no'] && (int)$r['status_id'] === SS_ST_REPLACED) return '<div class="ss-change is-replaced"><i class="fa fa-exchange"></i> Replaced by ' . e($r['replaced_by_no']) . '</div>';
    return '';
}

/** One table row's data-search text. */
function ss_search_text(array $r): string {
    return strtolower(implode(' ', [$r['sheet_no'], $r['employee_name'], $r['check_no'], $r['department_name'], $r['department_abbr'], $r['facility_name'], $r['facility_type'], $r['effective_status'],
        $r['replaces_no'] ? 'change of facility ' . $r['replaces_no'] : '', (string)$r['replaced_by_no']]));
}

/** Count of sheets by effective status for summary cards. */
/** Sidebar badges (like the Help Desk ticket counts): my sheets, sheets waiting for authorisation and forms waiting for excuse duty
 *  (as listed on those pages, your own included), all sheets. */
function ss_sidebar_counts(PDO $pdo, int $userId): array {
    $me = (int)(ss_employee_of_user($pdo, $userId)['id'] ?? 0);
    // Excuse Duty: returned forms to record plus follow-up proofs to check; the staff counts only cover the user's work station
    $ws = ws_scope_sql($pdo, $userId);
    $q = $pdo->prepare("SELECT SUM(s.employee_id=?) AS my, SUM(s.status_id=? AND $ws) AS auth,
            SUM(s.status_id=? AND $ws) + (SELECT COUNT(*) FROM sp_sicksheet_followups f JOIN sp_sicksheets fs ON fs.id=f.sicksheet_id JOIN employees e ON e.id=fs.employee_id WHERE f.status='Proof submitted' AND $ws) AS ed,
            SUM($ws) AS total
        FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id");
    $q->execute([$me, SS_ST_PENDING, SS_ST_RETURNED]);
    return array_map('intval', $q->fetch(PDO::FETCH_ASSOC) ?: []) + ['my' => 0, 'auth' => 0, 'ed' => 0, 'total' => 0];
}

/**
 * Sick leave in Attendance for a sick sheet, written only when its returned form is accepted (the employee is not counted absent).
 * Excuse duty that starts on or right after the day of treatment extends the same leave.
 * Days already covered by another active leave are not written again. $what names the days in the remarks
 * (day of treatment, excuse duty, follow-up visit). Returns [leave id or null, note for the history].
 */
function ss_attendance_leave(PDO $pdo, array $s, string $from, string $to, int $userId, string $what = 'excuse duty', string $leaveType = 'Sick leave'): array {
    $remark = $s['remark'] ?? 'Sick sheet ' . $s['sheet_no'];   // emergency treatment passes its own
    if (!empty($s['att_leave_id']) && $what !== 'follow-up visit') {   // the sheet's leave (day of treatment) already exists: extend it when the new days follow on
        $q = $pdo->prepare('SELECT * FROM att_leaves WHERE id=? AND is_active=1 FOR UPDATE'); $q->execute([(int)$s['att_leave_id']]); $l = $q->fetch(PDO::FETCH_ASSOC);
        if ($l && $from >= $l['from_date'] && $from <= date('Y-m-d', strtotime($l['to_date'] . ' +1 day'))) {
            $newTo = max($to, (string)$l['to_date']);
            $pdo->prepare('UPDATE att_leaves SET to_date=?, remarks=? WHERE id=?')->execute([$newTo, $remark . ' - treatment and excuse duty', (int)$l['id']]);
            return [(int)$l['id'], 'Attendance Sick leave extended to ' . date('d M Y', strtotime($newTo)) . ' (' . date('d M', strtotime($l['from_date'])) . ' - ' . date('d M Y', strtotime($newTo)) . ').'];
        }
    }
    $o = $pdo->prepare('SELECT leave_type, from_date, to_date FROM att_leaves WHERE employee_id=? AND is_active=1 AND from_date<=? AND to_date>=? LIMIT 1');
    $o->execute([(int)$s['employee_id'], $to, $from]);
    if ($ov = $o->fetch(PDO::FETCH_ASSOC)) {
        if ($ov['from_date'] <= $from && $ov['to_date'] >= $to) return [$s['att_leave_id'] ?: null, 'Not added to Attendance: already on ' . $ov['leave_type'] . ' ' . date('d M', strtotime($ov['from_date'])) . ' - ' . date('d M Y', strtotime($ov['to_date'])) . '.'];
        $warn = ' It overlaps ' . $ov['leave_type'] . ' ' . date('d M', strtotime($ov['from_date'])) . ' - ' . date('d M Y', strtotime($ov['to_date'])) . ' already in Attendance.';
    }
    $pdo->prepare('INSERT INTO att_leaves (employee_id, from_date, to_date, leave_type, remarks, created_by) VALUES (?,?,?,?,?,?)')
        ->execute([(int)$s['employee_id'], $from, $to, $leaveType, $remark . ' - ' . $what, $userId]);
    return [(int)$pdo->lastInsertId(), 'Added to Attendance as ' . $leaveType . ' (' . $what . ') ' . ($from === $to ? date('d M Y', strtotime($from)) : date('d M', strtotime($from)) . ' - ' . date('d M Y', strtotime($to))) . '.' . ($warn ?? '')];
}

/** "23 Oct 2026" or "23 Oct - 27 Oct 2026". */
function ss_range_text(string $from, string $to): string {
    return $from === $to ? date('d M Y', strtotime($from)) : date('d M', strtotime($from)) . ' - ' . date('d M Y', strtotime($to));
}

/** The sentences of an attendance note that need the HRO's attention: a day not added, an overlap, or a full day worked. */
function ss_note_problems(string $note): array {
    preg_match_all('/(?:Not added|It overlaps|Worked the full day)[^.]*\./', $note, $m);
    return $m[0];
}

/** A planned follow-up visit whose day has passed with no proof shows as "No proof": the employee may not have gone. */
function ss_followup_status(array $v): string {
    return $v['status'] === 'Planned' && (string)$v['visit_date'] <= date('Y-m-d') ? 'No proof' : (string)$v['status'];
}

/** Why a date cannot be the day attended for this follow-up ('' when it can): after the first visit, not in the future, while the sheet is valid, not used twice. */
function ss_followup_date_error(PDO $pdo, array $s, int $followupId, string $date): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) return 'Enter the date the employee actually went, as shown on the proof.';
    if (!empty($s['seen_date']) && $date <= $s['seen_date']) return 'The follow-up visit must be after the first visit (' . date('d M Y', strtotime((string)$s['seen_date'])) . ').';
    if ($date > date('Y-m-d')) return 'The date attended cannot be in the future.';
    if ($date > date('Y-m-d', strtotime((string)$s['valid_until']))) return 'The date attended must be while the sick sheet is valid (until ' . date('d M Y', strtotime((string)$s['valid_until'])) . '). For a later visit the employee requests a new sick sheet.';
    $q = $pdo->prepare("SELECT COUNT(*) FROM sp_sicksheet_followups WHERE sicksheet_id=? AND id<>? AND attended_date=? AND status IN ('Proof submitted','Accepted')");
    $q->execute([(int)$s['id'], $followupId, $date]);
    return $q->fetchColumn() ? date('d M Y', strtotime($date)) . ' is already used by another follow-up visit of this sick sheet.' : '';
}

/** Follow-up proofs waiting for the HRO, with the sheet and the employee: only employees of the HRO's work station. */
function ss_followups_to_check(PDO $pdo, int $userId): array {
    return $pdo->query("SELECT f.*, s.sheet_no, s.employee_id, s.facility_name, s.seen_date, s.valid_until, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS employee_name, e.check_no
        FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id JOIN employees e ON e.id=s.employee_id
        WHERE f.status='Proof submitted' AND " . ws_scope_sql($pdo, $userId) . " ORDER BY f.uploaded_at")->fetchAll(PDO::FETCH_ASSOC);
}

/** Proof accepted: the visit day becomes Sick leave, unless the employee worked that whole day. Returns [leave id or null, note]. */
function ss_followup_leave(PDO $pdo, array $s, string $day, int $userId): array {
    require_once __DIR__ . '/attendance.php';
    $d = att_compute($pdo, $day, $day, ['employee_id' => (int)$s['employee_id']])['rows'][0]['days'][$day] ?? null;
    if ($d && $d['in'] !== null && $d['out'] !== null && (int)$d['early'] === 0 && in_array($d['status'], [ATT_ST_PRESENT, ATT_ST_LATE], true))
        return [null, 'Worked the full day of ' . date('d M Y', strtotime($day)) . ' (in ' . $d['in'] . ', out ' . $d['out'] . '), so it is not Sick leave.'];
    $s['att_leave_id'] = null;
    return ss_attendance_leave($pdo, $s, $day, $day, $userId, 'follow-up visit');
}

/**
 * Sick leave for the day of treatment, only once the returned form is accepted: the date seen at the health facility becomes
 * Sick leave, unless the employee worked that whole day (punched in and out, did not leave early): Sick leave only covers time
 * actually lost. Until then the employee is absent. Returns [leave id or null, note for the history].
 */
function ss_treatment_day_leave(PDO $pdo, array $s, string $seen, int $userId, array $accepted = [], bool $onlySeen = false): array {   // $onlySeen: fit to resume, nothing but the hospital day
    require_once __DIR__ . '/attendance.php';
    $seenTxt = date('d M Y', strtotime($seen));
    $day = att_compute($pdo, $seen, $seen, ['employee_id' => (int)$s['employee_id']])['rows'][0]['days'][$seen] ?? null;
    $worked = $day && $day['in'] !== null && $day['out'] !== null && (int)$day['early'] === 0 && in_array($day['status'], [ATT_ST_PRESENT, ATT_ST_LATE], true);
    $s['att_leave_id'] = null;
    $excused = $onlySeen ? [] : array_values(array_intersect(ss_excusable_days($pdo, $s, $seen), $accepted));   // only days the HRO may excuse, and did
    sort($excused);
    // only the day seen is Sick leave (the doctor's form proves it). Days the HRO excused are Excused sick days, one leave per run of days;
    // weekends and holidays between two days do not break a run
    $runs = []; $i = -1;
    foreach ($excused as $d) {
        $joined = $i >= 0;
        if ($joined) for ($x = date('Y-m-d', strtotime($runs[$i][1] . ' +1 day')); $x < $d; $x = date('Y-m-d', strtotime($x . ' +1 day'))) if (ss_is_working_day($pdo, $x)) { $joined = false; break; }
        if ($joined) $runs[$i][1] = $d; else $runs[++$i] = [$d, $d];
    }
    $notes = [];
    foreach ($runs as [$from, $to]) $notes[] = ss_attendance_leave($pdo, $s, $from, $to, $userId, 'excused before treatment', ATT_LEAVE_EXCUSED)[1];
    if ($worked) return [null, implode(' ', [...$notes, 'Worked the full day of ' . $seenTxt . ' (in ' . $day['in'] . ', out ' . $day['out'] . '), so it is not Sick leave.'])];
    [$id, $n] = ss_attendance_leave($pdo, $s, $seen, $seen, $userId, 'day of treatment');
    $notes[] = $n;
    return [$id, implode(' ', $notes)];
}

// only the HRO signs sick sheets (when there is none, the office appoints an acting officer and gives him/her the HRO role)
const SS_REMIND_MINUTES = 120;     // a request unsigned for 2 working hours: reminder to the HROs
const SS_ESCALATE_MINUTES = 240;   // 4 working hours: second, urgent reminder to the HROs
const SS_WAIT_MAX_DAYS = 3;        // waiting days covered by the accepted form: at most 3 working days

/** Working day by the office schedule (working days, not a holiday). */
function ss_is_working_day(PDO $pdo, string $day): bool {
    require_once __DIR__ . '/attendance.php';
    static $hol = [];
    $wd = array_map('intval', explode(',', (string)att_default_schedule($pdo)['working_days']));
    if (!in_array((int)date('N', strtotime($day)), $wd, true)) return false;
    if (!array_key_exists($day, $hol)) {
        try { $h = $pdo->prepare('SELECT 1 FROM att_holidays WHERE is_active=1 AND holiday_date=?'); $h->execute([$day]); $hol[$day] = (bool)$h->fetchColumn(); }
        catch (Throwable $e) { $hol[$day] = false; }
    }
    return !$hol[$day];
}

function ss_next_working_day(PDO $pdo, string $day): string {
    for ($i = 0; $i < 15; $i++) { $day = date('Y-m-d', strtotime($day . ' +1 day')); if (ss_is_working_day($pdo, $day)) return $day; }
    return $day;
}

/** Office minutes between two moments (schedule hours on working days only): how long a request has really waited. */
function ss_working_minutes(PDO $pdo, string $from, ?string $to = null): int {
    require_once __DIR__ . '/attendance.php';
    $s = att_default_schedule($pdo); $tsFrom = strtotime($from); $tsTo = $to ? strtotime($to) : time();
    $min = 0;
    for ($d = date('Y-m-d', $tsFrom); $d <= date('Y-m-d', $tsTo); $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        if (!ss_is_working_day($pdo, $d)) continue;
        $a = max($tsFrom, strtotime($d . ' ' . $s['start_time'])); $b = min($tsTo, strtotime($d . ' ' . $s['end_time']));
        if ($b > $a) $min += intdiv($b - $a, 60);
    }
    return $min;
}

/** "45 min", "3 h 10 min", "2 days 1 h" (working time). */
function ss_wait_text(int $minutes, PDO $pdo): string {
    require_once __DIR__ . '/attendance.php';
    $s = att_default_schedule($pdo); $day = max(60, (int)((strtotime($s['end_time']) - strtotime($s['start_time'])) / 60));
    if ($minutes < 60) return $minutes . ' min';
    if ($minutes < $day) return intdiv($minutes, 60) . ' h' . ($minutes % 60 ? ' ' . $minutes % 60 . ' min' : '');
    $d = intdiv($minutes, $day); $h = intdiv($minutes % $day, 60);
    return $d . ' working day' . ($d === 1 ? '' : 's') . ($h ? ' ' . $h . ' h' : '');
}

/**
 * Reminders for requests waiting to be signed: after 2 working hours to the HROs, after 4 an urgent second reminder.
 * Each e-mail is sent once (dedupe). Called by the scheduled task and, at most every 10 minutes, on page loads.
 */
function ss_remind_pending(PDO $pdo): int {
    if (!function_exists('ss_notify')) require_once __DIR__ . '/sicksheet_mail.php';
    $n = 0;
    foreach ($pdo->query('SELECT id, created_at FROM sp_sicksheets WHERE status_id=' . SS_ST_PENDING)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $w = ss_working_minutes($pdo, (string)$r['created_at']);
        if ($w >= SS_REMIND_MINUTES) { ss_notify($pdo, (int)$r['id'], 'reminder', ['wait' => $w]); $n++; }
        if ($w >= SS_ESCALATE_MINUTES) ss_notify($pdo, (int)$r['id'], 'escalated', ['wait' => $w]);
    }
    return $n;
}

/** Page-load trigger for ss_remind_pending, throttled to once every 10 minutes for the whole system. */
function ss_remind_tick(PDO $pdo): void {
    $stamp = ss_storage_dir() . '/.reminder-check';
    if (is_file($stamp) && filemtime($stamp) > time() - 600) return;
    if (!is_dir(ss_storage_dir())) @mkdir(ss_storage_dir(), 0700, true);
    @touch($stamp);
    try { ss_remind_pending($pdo); } catch (Throwable $e) { error_log('PRIMIS sicksheet reminders: ' . $e->getMessage()); }
}

/**
 * Excused sick days the HRO may grant: the (at most 3) working days just before the visit, which may be before the request. The
 * doctor's form does not prove them, so nothing is automatic: they stay absent unless the employee talks to the HRO and the HRO
 * ticks the day and gives a reason. A day with a punch is a worked day and is never included.
 */
function ss_excusable_days(PDO $pdo, array $s, string $seen): array {
    require_once __DIR__ . '/attendance.php';
    $window = []; $d = $seen;
    for ($i = 0; $i < 30 && count($window) < SS_WAIT_MAX_DAYS; $i++) { $d = date('Y-m-d', strtotime($d . ' -1 day')); if (ss_is_working_day($pdo, $d)) array_unshift($window, $d); }
    if (!$window) return [];
    $days = att_compute($pdo, $window[0], date('Y-m-d', strtotime($seen . ' -1 day')), ['employee_id' => (int)$s['employee_id']])['rows'][0]['days'] ?? [];
    return array_values(array_filter($window, fn($x) => ($days[$x]['punches'] ?? 0) === 0));
}

/** For the Record medical outcome window: every working day that could be excused for any date seen, with its punches. */
function ss_wait_candidates(PDO $pdo, array $r): array {
    require_once __DIR__ . '/attendance.php';
    $req = date('Y-m-d', strtotime((string)$r['created_at'])); $ret = date('Y-m-d', strtotime((string)($r['form_returned_at'] ?: 'now')));
    $from = $req;
    for ($n = 0, $i = 0; $i < 30 && $n < SS_WAIT_MAX_DAYS; $i++) { $from = date('Y-m-d', strtotime($from . ' -1 day')); if (ss_is_working_day($pdo, $from)) $n++; }
    if ((strtotime($ret) - strtotime($from)) / 86400 > 120) $from = date('Y-m-d', strtotime($ret . ' -120 days'));
    $days = att_compute($pdo, $from, $ret, ['employee_id' => (int)$r['employee_id']])['rows'][0]['days'] ?? [];
    $list = [];
    for ($d = $from; $d < $ret; $d = date('Y-m-d', strtotime($d . ' +1 day'))) if (ss_is_working_day($pdo, $d)) $list[] = ['d' => $d, 'label' => date('D d M Y', strtotime($d)), 'punched' => ($days[$d]['punches'] ?? 0) > 0];
    return $list;
}

/**
 * Section Duty: which staff the signed-in user sees. The HRO sees every section (null); a head of section / unit (HoS/HoU)
 * sees the staff of his/her own department; anyone else nothing (0).
 */
function ss_section_scope(PDO $pdo, int $userId): ?int {
    $roles = user_role_names($userId);
    if (in_array('HRO', $roles, true)) return null;
    if (!in_array('HoS/HoU', $roles, true)) return 0;
    $q = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?'); $q->execute([$userId]);
    return (int)$q->fetchColumn();
}

/** Light duty or excuse duty that is current, starts later, or ended in the last 30 days, of one department (null = all), at the user's work station. */
function ss_section_duty(PDO $pdo, ?int $dept, int $userId): array {
    if ($dept === 0) return [];
    $from = date('Y-m-d', strtotime('-30 days'));
    $sheets = ss_rows($pdo, "s.status_id=4 AND ((s.ed_type IN ('light','excuse') AND s.ed_end >= '$from') OR EXISTS (SELECT 1 FROM sp_sicksheet_followups fx WHERE fx.sicksheet_id=s.id AND fx.ed_type IN ('light','excuse') AND fx.ed_end >= '$from'))" . ($dept !== null ? ' AND e.department=?' : '') . ' AND ' . ws_scope_sql($pdo, $userId), $dept !== null ? [$dept] : [], 's.id');
    $out = [];
    foreach ($sheets as $r) {
        if (in_array($r['ed_type'], ['light', 'excuse'], true) && (string)$r['ed_end'] >= $from) $out[] = $r;
        foreach ($r['followups'] as $v) if (in_array($v['ed_type'], ['light', 'excuse'], true) && (string)$v['ed_end'] >= $from) {   // duty granted at a follow-up visit: its own line
            $who = null;
            if ($v['head_ack_by']) { $h = $pdo->prepare("SELECT TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?"); $h->execute([(int)$v['head_ack_by']]); $who = (string)$h->fetchColumn(); }
            $out[] = ['followup_id' => (int)$v['id'], 'ed_type' => $v['ed_type'], 'ed_days' => $v['ed_days'], 'ed_start' => $v['ed_start'], 'ed_end' => $v['ed_end'], 'ed_restriction' => $v['ed_restriction'], 'head_ack_at' => $v['head_ack_at'], 'head_ack_name' => $who] + $r;
        }
    }
    usort($out, fn($a, $b) => strcmp((string)$a['ed_start'], (string)$b['ed_start']));
    return $out;
}

/** Light or excuse duty (now or later) the head of section has not confirmed yet: he/she must know before giving out work. */
function ss_duty_unconfirmed(PDO $pdo, int $dept, int $exceptEmployeeId, int $userId): int {
    if ($dept <= 0) return 0;
    $ws = ws_scope_sql($pdo, $userId);   // the head's own work station
    $q = $pdo->prepare("SELECT COUNT(*) FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id WHERE s.status_id=4 AND s.ed_type IN ('light','excuse') AND s.ed_end >= CURDATE() AND s.head_ack_at IS NULL AND e.department=? AND s.employee_id<>? AND $ws");
    $q->execute([$dept, $exceptEmployeeId]);
    $n = (int)$q->fetchColumn();
    $q = $pdo->prepare("SELECT COUNT(*) FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id JOIN employees e ON e.id=s.employee_id WHERE f.ed_type IN ('light','excuse') AND f.ed_end >= CURDATE() AND f.head_ack_at IS NULL AND e.department=? AND s.employee_id<>? AND $ws");
    $q->execute([$dept, $exceptEmployeeId]);
    return $n + (int)$q->fetchColumn();
}

/** Heads of section / unit of a department (active users with the HoS/HoU role) at the same work station as the employee, except the employee himself/herself. */
function ss_section_heads(PDO $pdo, int $dept, int $exceptEmployeeId = 0): array {
    $q = $pdo->prepare("SELECT DISTINCT u.id AS user_id, e.id, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email
        FROM users u JOIN employees e ON e.id=u.employee_id JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1 AND r.role='HoS/HoU'
        WHERE u.is_active=1 AND e.department=? AND e.id<>? AND e.work_station <=> (SELECT x.work_station FROM employees x WHERE x.id=?)");
    $q->execute([$dept, $exceptEmployeeId, $exceptEmployeeId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * The employee's earlier sheet a pending request waits for: its returned form must be checked and recorded by the HRO (Form Returned),
 * or a form not accepted must be uploaded again (Authorized, still valid). The sheet a change of facility replaces does not count.
 */
function ss_waiting_on(PDO $pdo, array $s): ?array {
    $q = $pdo->prepare('SELECT id, sheet_no, status_id, facility_name FROM sp_sicksheets WHERE employee_id=? AND id<>? AND id<>? AND id<?
        AND (status_id=? OR (status_id=? AND valid_until >= NOW())) ORDER BY id LIMIT 1');
    $q->execute([(int)$s['employee_id'], (int)$s['id'], (int)($s['replaces_id'] ?? 0), (int)$s['id'], SS_ST_RETURNED, SS_ST_AUTHORIZED]);
    $w = $q->fetch(PDO::FETCH_ASSOC);
    if (!$w) return null;
    $w['reason'] = (int)$w['status_id'] === SS_ST_RETURNED
        ? 'Record the medical outcome of ' . $w['sheet_no'] . ' (' . $w['facility_name'] . ') first: its returned form must be checked before a new sick sheet is authorised.'
        : 'The form of ' . $w['sheet_no'] . ' (' . $w['facility_name'] . ') was not accepted: the employee must upload the correct form and you must record it before a new sick sheet is authorised.';
    return $w;
}

function ss_counts(array $rows): array {
    $c = ['total' => count($rows), 'Pending Authorization' => 0, 'Authorized' => 0, 'Expired' => 0, 'Form Returned' => 0, 'Completed' => 0, 'Rejected' => 0, 'Cancelled' => 0, 'Replaced' => 0, 'changes' => 0, 'ed_days' => 0, 'on_ed_today' => 0];
    $today = date('Y-m-d');
    foreach ($rows as $r) {
        $c[$r['effective_status']] = ($c[$r['effective_status']] ?? 0) + 1;
        if (!empty($r['replaces_id'])) $c['changes']++;
        if ($r['ed_type'] === 'excuse') { $c['ed_days'] += (int)$r['ed_days']; if ($r['ed_start'] <= $today && $r['ed_end'] >= $today) $c['on_ed_today']++; }
        foreach ($r['followups'] ?? [] as $v) if ($v['ed_type'] === 'excuse') { $c['ed_days'] += (int)$v['ed_days']; if ($v['ed_start'] <= $today && $v['ed_end'] >= $today) $c['on_ed_today']++; }
    }
    return $c;
}
