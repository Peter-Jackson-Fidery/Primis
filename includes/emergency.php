<?php
declare(strict_types=1);
/**
 * Staff Permissions > Sicksheet > Emergency Treatment: treatment without a sick sheet (accident, sudden serious illness).
 * The employee goes to hospital first and the employer is told afterwards: the employee (or the HRO for him/her) reports it and
 * uploads the hospital document (admission note, discharge summary, medical certificate). The days stay absent until the HRO
 * accepts the document; the dates on it then become Sick leave in Attendance. A sick sheet stays strictly "signed before the visit".
 */
require_once __DIR__ . '/sicksheet.php';

const EM_ST_WAITING = 'Waiting for document', EM_ST_SUBMITTED = 'Document submitted', EM_ST_ACCEPTED = 'Accepted',
      EM_ST_NOT_ACCEPTED = 'Not accepted', EM_ST_SICKSHEET = 'Sick sheet required', EM_ST_CANCELLED = 'Cancelled';
const EM_STATUSES = [EM_ST_WAITING, EM_ST_SUBMITTED, EM_ST_ACCEPTED, EM_ST_NOT_ACCEPTED, EM_ST_SICKSHEET, EM_ST_CANCELLED];
const EM_DOC_DAYS = 7;        // the hospital document is expected within 7 days after the last day away
const EM_MAX_DAYS = 90;       // one report covers at most 90 days away
const EM_FREQUENT = 3;        // from the 3rd emergency in 12 months the HRO gets a warning
// safeguard: only emergency documents; an outpatient visit note or a clinic receipt means planned treatment, which needs a sick sheet
const EM_DOC_TYPES = ['admission' => 'Admission / discharge summary (inpatient)', 'casualty' => 'Casualty / emergency department note', 'accident' => 'Accident report (police or workplace) with the medical note'];

/** The employer must be told by the next working day after the first day away (weekends and holidays skipped). */
function em_notice_deadline(PDO $pdo, string $from): string {
    $d = $from;
    for ($i = 0; $i < 10; $i++) {
        $d = date('Y-m-d', strtotime($d . ' +1 day'));
        if ((int)date('N', strtotime($d)) >= 6) continue;
        try { $h = $pdo->prepare('SELECT 1 FROM att_holidays WHERE is_active=1 AND holiday_date=?'); $h->execute([$d]); if ($h->fetchColumn()) continue; } catch (Throwable $e) { /* no holidays table */ }
        return $d;
    }
    return $d;
}

function em_is_late(PDO $pdo, array $r): bool { return (string)$r['notice_date'] > em_notice_deadline($pdo, (string)$r['from_date']); }

/** Emergencies of the employee whose first day falls in the 12 months up to $day (cancelled ones not counted). */
function em_count_12m(PDO $pdo, int $employeeId, string $day): int {
    $q = $pdo->prepare("SELECT COUNT(*) FROM sp_emergencies WHERE employee_id=? AND status<>'Cancelled' AND from_date > ? AND from_date <= ?");
    $q->execute([$employeeId, date('Y-m-d', strtotime($day . ' -12 months')), $day]);
    return (int)$q->fetchColumn();
}

/** Next reference number EM-<year>-<00001>. */
function em_next_no(PDO $pdo): string {
    $prefix = 'EM-' . date('Y') . '-';
    $q = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(ref_no, ?) AS UNSIGNED)) FROM sp_emergencies WHERE ref_no LIKE ?'); $q->execute([strlen($prefix) + 1, $prefix . '%']);
    return $prefix . str_pad((string)((int)$q->fetchColumn() + 1), 5, '0', STR_PAD_LEFT);
}

function em_history(PDO $pdo, int $id, ?int $userId, string $action, string $comment = ''): void {
    $pdo->prepare('INSERT INTO sp_emergency_history (emergency_id, user_id, action, comment) VALUES (?,?,?,?)')->execute([$id, $userId ?: null, $action, $comment !== '' ? $comment : null]);
}

/** Waiting past the document deadline shows as Overdue (the days stay absent until a document is accepted). */
function em_effective_status(array $r): string {
    return $r['status'] === EM_ST_WAITING && (string)$r['document_due'] < date('Y-m-d') ? 'Overdue' : (string)$r['status'];
}

function em_pill_class(string $status): string {
    return [EM_ST_WAITING => 'ss-pill-pending', 'Overdue' => 'ss-pill-expired', EM_ST_SUBMITTED => 'ss-pill-returned', EM_ST_ACCEPTED => 'ss-pill-completed',
            EM_ST_NOT_ACCEPTED => 'ss-pill-rejected', EM_ST_SICKSHEET => 'ss-pill-rejected', EM_ST_CANCELLED => 'ss-pill-cancelled'][$status] ?? 'ss-pill-cancelled';
}

/** Days text: "03 Nov 2026" or "03 Nov - 05 Nov 2026 (3 days)". */
function em_days(?string $from, ?string $to): string {
    if (!$from) return '-';
    if (!$to || $to === $from) return date('d M Y', strtotime($from));
    $n = (int)round((strtotime($to) - strtotime($from)) / 86400) + 1;
    return date('d M', strtotime($from)) . ' - ' . date('d M Y', strtotime($to)) . ' (' . $n . ' days)';
}

/** Reports with everything the page and the view modal show. $where uses the alias m (sp_emergencies). */
function em_rows(PDO $pdo, string $where = '1=1', array $args = [], string $order = 'm.id DESC'): array {
    $q = $pdo->prepare("SELECT m.*, ft.name AS facility_type, e.check_no, e.firstname, e.middlename, e.surname, e.email_address,
                d.name AS department_name, d.abbreviation AS department_abbr,
                TRIM(CONCAT_WS(' ', rpe.firstname, NULLIF(rpe.middlename,''), rpe.surname)) AS reported_by_name, rpu.employee_id AS reported_by_employee,
                TRIM(CONCAT_WS(' ', dce.firstname, NULLIF(dce.middlename,''), dce.surname)) AS decided_by_name,
                att.id AS att_id, att.original_name AS att_name, att.file_size AS att_size, att.mime_type AS att_mime, att.created_at AS att_at
            FROM sp_emergencies m
            JOIN employees e ON e.id=m.employee_id
            JOIN sp_facility_types ft ON ft.id=m.facility_type_id
            LEFT JOIN departments d ON d.id=m.department_id
            LEFT JOIN users rpu ON rpu.id=m.reported_by LEFT JOIN employees rpe ON rpe.id=rpu.employee_id
            LEFT JOIN users dcu ON dcu.id=m.decided_by LEFT JOIN employees dce ON dce.id=dcu.employee_id
            LEFT JOIN sp_emergency_attachments att ON att.id=(SELECT MAX(a2.id) FROM sp_emergency_attachments a2 WHERE a2.emergency_id=m.id)
            WHERE $where ORDER BY $order");
    $q->execute($args);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $ids = array_column($rows, 'id');
    $h = $pdo->prepare("SELECT h.emergency_id, h.action, h.comment, h.created_at, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS by_name
        FROM sp_emergency_history h LEFT JOIN users u ON u.id=h.user_id LEFT JOIN employees e ON e.id=u.employee_id
        WHERE h.emergency_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY h.id');
    $h->execute($ids);
    $hist = [];
    foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $x) $hist[(int)$x['emergency_id']][] = ['action' => $x['action'], 'comment' => (string)$x['comment'], 'by' => $x['by_name'] ?: '-', 'at' => date('d M Y, H:i', strtotime((string)$x['created_at']))];
    foreach ($rows as &$r) {
        $r['employee_name'] = ss_full_name($r);
        $r['effective_status'] = em_effective_status($r);
        $r['history'] = $hist[(int)$r['id']] ?? [];
        $r['late'] = em_is_late($pdo, $r);
        $r['notice_deadline'] = em_notice_deadline($pdo, (string)$r['from_date']);
        $r['count_12m'] = em_count_12m($pdo, (int)$r['employee_id'], (string)$r['from_date']);
    }
    unset($r);
    return $rows;
}

/** What the modals need (data-json of a row). */
function em_json(array $r): string {
    $fmt = fn($v, $f = 'd M Y, H:i') => $v ? date($f, strtotime((string)$v)) : '';
    return json_encode([
        'id' => (int)$r['id'], 'no' => $r['ref_no'], 'status' => $r['effective_status'], 'pill' => em_pill_class($r['effective_status']),
        'name' => $r['employee_name'], 'who' => $r['employee_name'], 'check_no' => $r['check_no'], 'department' => (string)$r['department_name'],
        'facility' => $r['facility_name'], 'facility_type' => $r['facility_type'], 'facility_full' => $r['facility_name'] . ' ' . $r['facility_type'],
        'days' => em_days($r['from_date'], $r['to_date']), 'from_iso' => $r['from_date'], 'to_iso' => $r['to_date'],
        'description' => (string)$r['description'], 'reported' => $fmt($r['created_at']), 'reported_by' => (string)$r['reported_by_name'],
        'by_hro' => (int)($r['reported_by_employee'] ?? 0) !== (int)$r['employee_id'], 'due' => $fmt($r['document_due'], 'd M Y'),
        'submitted' => $fmt($r['submitted_at']), 'accepted_days' => $r['accepted_from'] ? em_days($r['accepted_from'], $r['accepted_to']) : '',
        'decided_by' => (string)$r['decided_by_name'], 'decided' => $fmt($r['decided_at']),
        'doc_type' => EM_DOC_TYPES[(string)$r['document_type']] ?? '-', 'notice' => $fmt($r['notice_date'], 'd M Y'), 'notice_deadline' => $fmt($r['notice_deadline'], 'd M Y'),
        'late' => (bool)$r['late'], 'count_12m' => (int)$r['count_12m'], 'frequent' => (int)$r['count_12m'] >= EM_FREQUENT, 'late_reason' => (string)($r['late_reason'] ?? ''),
        'attachment' => $r['att_id'] ? ['id' => (int)$r['att_id'], 'name' => $r['att_name'], 'size' => (int)$r['att_size'], 'mime' => $r['att_mime'], 'at' => $fmt($r['att_at']), 'url' => 'sicksheet-attachment.php?em=' . (int)$r['att_id']] : null,
        'history' => $r['history'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function em_search_text(array $r): string {
    return strtolower(implode(' ', [$r['ref_no'], $r['employee_name'], $r['check_no'], $r['department_name'], $r['department_abbr'], $r['facility_name'], $r['facility_type'], $r['effective_status'], $r['description']]));
}

/** Action menu (three dots) of a row: $items = [[label, icon, attributes], ...]. */
function em_action_menu(array $r, array $items): string {
    $j = e(em_json($r));
    $li = '<li class="task-menu-head">' . e($r['ref_no']) . '</li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#emViewModal" data-json="' . $j . '"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>';
    foreach ($items as [$label, $icon, $attr]) $li .= '<li><button class="dropdown-item" type="button" ' . $attr . ' data-json="' . $j . '"><span class="task-act-icon"><i class="fa ' . $icon . '"></i></span>' . e($label) . '</button></li>';
    return '<div class="dropdown task-action-dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for ' . e($r['ref_no']) . '"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu">' . $li . '</ul></div>';
}

/** Store the uploaded hospital document of a report. */
function em_store_document(PDO $pdo, int $id, ?array $file, int $userId): string {
    try { [$stored, $mime, $size, $orig] = ss_store_upload($file); }
    catch (RuntimeException $e) { throw new RuntimeException(str_replace(['completed sick sheet form', 'the completed form'], ['hospital document', 'the hospital document'], $e->getMessage())); }
    $pdo->prepare('INSERT INTO sp_emergency_attachments (emergency_id, original_name, stored_name, mime_type, file_size, uploaded_by) VALUES (?,?,?,?,?,?)')->execute([$id, $orig, $stored, $mime, $size, $userId]);
    return $orig;
}

/** Accepted document: the confirmed days become Sick leave in Attendance. Returns [leave id or null, note for the history]. */
function em_attendance_leave(PDO $pdo, array $m, string $from, string $to, int $userId): array {
    return ss_attendance_leave($pdo, ['sheet_no' => $m['ref_no'], 'employee_id' => $m['employee_id'], 'att_leave_id' => null, 'remark' => 'Emergency treatment ' . $m['ref_no']], $from, $to, $userId, 'hospital document');
}

/** Menu badge: the HRO sees documents to check, an employee his/her reports still waiting for a document. */
function em_sidebar_count(PDO $pdo, int $userId, bool $isRecorder): int {
    try {
        // the HRO: every open report of other staff (a new report needs no document yet, the HRO must still know the employee is away), plus his/her own waiting one
        if ($isRecorder) { $q = $pdo->prepare("SELECT COUNT(*) FROM sp_emergencies m JOIN employees e ON e.id=m.employee_id LEFT JOIN users u ON u.id=? WHERE (m.employee_id<>COALESCE(u.employee_id,0) AND m.status IN ('" . EM_ST_WAITING . "','" . EM_ST_SUBMITTED . "') AND " . ws_scope_sql($pdo, $userId) . ") OR (m.employee_id=u.employee_id AND m.status='" . EM_ST_WAITING . "')"); $q->execute([$userId]); return (int)$q->fetchColumn(); }   // other staff: the HRO's work station only
        $q = $pdo->prepare("SELECT COUNT(*) FROM sp_emergencies m JOIN users u ON u.employee_id=m.employee_id WHERE u.id=? AND m.status='" . EM_ST_WAITING . "'"); $q->execute([$userId]);
        return (int)$q->fetchColumn();
    } catch (Throwable $e) { return 0; }
}
