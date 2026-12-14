<?php
declare(strict_types=1);
/**
 * PRIMIS Central Notification Bell - shared counting logic.
 *
 * Every figure is computed live from the database for the signed-in user, so a record that another
 * user has processed (or that no longer meets the criteria) disappears on the next refresh.
 * Visibility is driven by the same RBAC permissions the target pages enforce, plus department scope
 * (Budget Officer and HoS/HoU only ever see their own department; AAS PC, RAS and the Chief
 * Accountant work across departments). Modules are independent: nothing here writes anything.
 *
 * Counting rules
 *   Request : Budget Officer  Draft                          -> each request
 *             HoS/HoU         Under Review / Reviewed.to fwd -> each request
 *             AAS PC          Under Analysis / Analyzed.fwd  -> one per department
 *             RAS             Pending Approval / Approved.fwd-> one per department
 *             Chief Acct.     Under Payment                  -> each request
 *   Report  : Budget Officer  No report yet (task Under Payment/Paid) -> each task
 *             Budget Officer  Draft                          -> each report
 *             HoS/HoU         Under Review / Reviewed.to fwd -> each report
 *             AAS PC          Under Analysis / Analyzed.fwd  -> one per department
 *             RAS             Pending Approval               -> one per department
 *             (a report that is already Approved is final - nothing is left for RAS to do)
 *   Help Desk: Manager counts Open tickets; Agent counts own Assigned / In Progress / Pending / Resolved.
 */

/** Department id of the signed-in user (0 when the account is not linked to an employee department). */
function notif_user_department(PDO $pdo, int $userId): int {
    try {
        $s = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
        $s->execute([$userId]);
        return (int)$s->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/** In-clause helper: returns [placeholders, values]. */
function notif_in(array $ids): array {
    $ids = array_values(array_map('intval', $ids));
    return [implode(',', array_fill(0, count($ids), '?')), $ids];
}

/** Build one notification entry. */
function notif_item(string $label, int $count, string $href, string $icon, string $hint = '', string $tone = 'primary', array $rows = []): array {
    return ['label' => $label, 'count' => $count, 'href' => $href, 'icon' => $icon, 'hint' => $hint, 'tone' => $tone, 'rows' => $rows];
}

/** Request notifications that count every request (grouped by task_code). */
function notif_requests_each(PDO $pdo, array $statuses, ?int $dept, int $limit = 6): array {
    [$in, $vals] = notif_in($statuses);
    $sql = "SELECT t.task_code, MAX(t.task) AS task, MAX(d.abbreviation) AS dep_abbr, MAX(d.name) AS dep_name
            FROM tasksmis_tasks t LEFT JOIN departments d ON d.id=t.department
            WHERE t.request_status IN ($in)" . ($dept !== null ? ' AND t.department=?' : '') . '
            GROUP BY t.task_code ORDER BY MAX(t.id) DESC';
    $st = $pdo->prepare($sql);
    $st->execute($dept !== null ? array_merge($vals, [$dept]) : $vals);
    $all = $st->fetchAll();
    $rows = [];
    foreach (array_slice($all, 0, $limit) as $r) {
        $rows[] = ['code' => (string)$r['task_code'], 'text' => (string)$r['task_code'], 'sub' => (string)($r['task'] ?? ''), 'dept' => (string)($r['dep_abbr'] ?: $r['dep_name'] ?: '')];
    }
    return [count($all), $rows];
}

/** Request notifications that count one per department. */
function notif_requests_by_dept(PDO $pdo, array $statuses, int $limit = 6): array {
    [$in, $vals] = notif_in($statuses);
    $st = $pdo->prepare("SELECT t.department, COALESCE(NULLIF(MAX(d.abbreviation),''), MAX(d.name), '—') AS dep, MAX(d.name) AS dep_name, COUNT(DISTINCT t.task_code) AS n
        FROM tasksmis_tasks t LEFT JOIN departments d ON d.id=t.department
        WHERE t.request_status IN ($in) GROUP BY t.department ORDER BY dep");
    $st->execute($vals);
    $all = $st->fetchAll();
    $rows = [];
    foreach (array_slice($all, 0, $limit) as $r) {
        $rows[] = ['code' => '', 'dept_id' => (int)$r['department'], 'text' => (string)$r['dep_name'] ?: (string)$r['dep'], 'sub' => (int)$r['n'] . ' request' . ((int)$r['n'] === 1 ? '' : 's'), 'dept' => (string)$r['dep']];
    }
    return [count($all), $rows];
}

/** Report notifications that count every report. */
function notif_reports_each(PDO $pdo, array $statuses, ?int $dept, int $limit = 6): array {
    [$in, $vals] = notif_in($statuses);
    $sql = "SELECT r.id, r.task_code, MAX(d.abbreviation) AS dep_abbr, MAX(d.name) AS dep_name, MAX(t.task) AS task
            FROM tasksmis_implementation_reports r
            JOIN tasksmis_tasks t ON t.task_code=r.task_code
            LEFT JOIN departments d ON d.id=t.department
            WHERE r.status_id IN ($in)" . ($dept !== null ? ' AND t.department=?' : '') . '
            GROUP BY r.id, r.task_code ORDER BY r.id DESC';
    $st = $pdo->prepare($sql);
    $st->execute($dept !== null ? array_merge($vals, [$dept]) : $vals);
    $all = $st->fetchAll();
    $rows = [];
    foreach (array_slice($all, 0, $limit) as $r) {
        $rows[] = ['code' => (string)$r['task_code'], 'text' => (string)$r['task_code'], 'sub' => (string)($r['task'] ?? ''), 'dept' => (string)($r['dep_abbr'] ?: $r['dep_name'] ?: '')];
    }
    return [count($all), $rows];
}

/** Tasks that reached payment (Under Payment or Paid) of the active financial year and have no implementation report yet: Budget Officer must start reporting. */
function notif_tasks_to_report(PDO $pdo, int $dept, int $limit = 6): array {
    $st = $pdo->prepare("SELECT t.task_code, MAX(t.task) AS task, MAX(d.abbreviation) AS dep_abbr, MAX(d.name) AS dep_name
        FROM tasksmis_tasks t
        JOIN financial_years fy ON fy.id=t.financial_year JOIN activity_statuses fs ON fs.id=fy.is_active AND fs.status='Active'
        LEFT JOIN departments d ON d.id=t.department
        WHERE t.department=? AND t.request_status>=8
          AND NOT EXISTS (SELECT 1 FROM tasksmis_implementation_reports r WHERE r.task_code=t.task_code)
        GROUP BY t.task_code ORDER BY MAX(t.id) DESC");
    $st->execute([$dept]);
    $all = $st->fetchAll(); $rows = [];
    foreach (array_slice($all, 0, $limit) as $r) {
        $rows[] = ['code' => (string)$r['task_code'], 'text' => (string)$r['task_code'], 'sub' => (string)($r['task'] ?? ''), 'dept' => (string)($r['dep_abbr'] ?: $r['dep_name'] ?: '')];
    }
    return [count($all), $rows];
}

/** Report notifications that count one per department. */
function notif_reports_by_dept(PDO $pdo, array $statuses, int $limit = 6): array {
    [$in, $vals] = notif_in($statuses);
    $st = $pdo->prepare("SELECT t.department, COALESCE(NULLIF(MAX(d.abbreviation),''), MAX(d.name), '—') AS dep, MAX(d.name) AS dep_name, COUNT(DISTINCT r.id) AS n
        FROM tasksmis_implementation_reports r
        JOIN tasksmis_tasks t ON t.task_code=r.task_code
        LEFT JOIN departments d ON d.id=t.department
        WHERE r.status_id IN ($in) GROUP BY t.department ORDER BY dep");
    $st->execute($vals);
    $all = $st->fetchAll();
    $rows = [];
    foreach (array_slice($all, 0, $limit) as $r) {
        $rows[] = ['code' => '', 'dept_id' => (int)$r['department'], 'text' => (string)$r['dep_name'] ?: (string)$r['dep'], 'sub' => (int)$r['n'] . ' report' . ((int)$r['n'] === 1 ? '' : 's'), 'dept' => (string)$r['dep']];
    }
    return [count($all), $rows];
}

/** Attach a deep link (?q=<code>) to every row of an item; department rows search by department abbreviation. */
function notif_link_rows(array $rows, string $page): array {
    foreach ($rows as &$r) {
        $q = $r['code'] !== '' ? $r['code'] : (string)($r['dept'] ?? '');
        $r['href'] = $page . ($q !== '' ? '?q=' . rawurlencode($q) : '');
    }
    unset($r);
    return $rows;
}

/**
 * Build the whole notification payload for the signed-in user.
 * @return array{total:int, modules:array<int,array>, generated:string}
 */
function notifications_for_user(PDO $pdo, int $userId): array {
    $modules = [];
    $dept = notif_user_department($pdo, $userId);

    /* ---------- TasksMIS ---------- */
    $tasks = [];

    $add = function (array &$bucket, string $label, string $page, string $icon, string $hint, string $tone, callable $counter) {
        try {
            [$n, $rows] = $counter();
            if ($n > 0) $bucket[] = notif_item($label, (int)$n, $page, $icon, $hint, $tone, notif_link_rows($rows, $page));
        } catch (Throwable $e) { error_log("NOTIF ERR: ".$e->getMessage()); }
    };

    // Requests
    if ($dept > 0 && user_can_any(['submit_fund_requests_to_hos'])) {
        $add($tasks, 'Draft fund requests', 'task-creation.php', 'fa-pencil-square-o', 'Request - Draft: submit to HoS/HoU', 'secondary',
            fn() => notif_requests_each($pdo, [TASK_ST_DRAFT], $dept));
    }
    if ($dept > 0 && user_can_any(['review_fund_requests', 'return_fund_requests_to_budget_officer', 'forward_reviewed_fund_request_to_aas_pc'])) {
        $add($tasks, 'Fund requests to review', 'task-review.php', 'fa-eye', 'Request - Under Review / Reviewed, to forward', 'warning',
            fn() => notif_requests_each($pdo, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], $dept));
    }
    if (user_can_any(['analyze_fund_requests', 'return_fund_requests_to_hos', 'forward_analyzed_fund_requests_to_ras'])) {
        $add($tasks, 'Departments awaiting analysis', 'task-analysis.php', 'fa-line-chart', 'Request - Under Analysis / Analyzed, to forward', 'info',
            fn() => notif_requests_by_dept($pdo, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]));
    }
    if (user_can_any(['approve_fund_requests', 'return_fund_requests_to_aas_pc', 'forward_approved_fund_requests_to_ca'])) {
        $add($tasks, 'Departments awaiting approval', 'task-approval.php', 'fa-check-square-o', 'Request - Pending Approval / Approved, to forward', 'success',
            fn() => notif_requests_by_dept($pdo, [TASK_ST_PENDING_APPROVAL, TASK_ST_APPROVED]));
    }
    if (user_can_any(['update_payment_details', 'complete_fund_request_process'])) {
        $add($tasks, 'Requests awaiting payment', 'task-payment.php', 'fa-money', 'Request - Under Payment', 'danger',
            fn() => notif_requests_each($pdo, [TASK_ST_UNDER_PAYMENT], null));
    }

    // Implementation reports
    if ($dept > 0 && user_can_any(['create_implementation_report', 'submit_implementation_report_to_hos'])) {
        $add($tasks, 'Tasks to report on', 'implementation-creation.php', 'fa-flag-o', 'Report - fund approved and forwarded to the Chief Accountant: start the implementation report', 'danger',
            fn() => notif_tasks_to_report($pdo, $dept));
    }
    if ($dept > 0 && user_can_any(['submit_implementation_report_to_hos'])) {
        $add($tasks, 'Draft implementation reports', 'implementation-creation.php', 'fa-file-text-o', 'Report - Draft: submit to HoS/HoU', 'secondary',
            fn() => notif_reports_each($pdo, [IMP_ST_DRAFT], $dept));
    }
    if ($dept > 0 && user_can_any(['review_implementation_report', 'return_implementation_report_to_budget_officer', 'forward_reviewed_implementation_report_to_aas_pc'])) {
        $add($tasks, 'Reports to review', 'implementation-review.php', 'fa-eye', 'Report - Under Review / Reviewed, to forward', 'warning',
            fn() => notif_reports_each($pdo, [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED], $dept));
    }
    if (user_can_any(['analyze_implementation_report', 'return_implementation_report_to_hos', 'forward_analyzed_implementation_report_to_ras'])) {
        $add($tasks, 'Departments with reports to analyse', 'implementation-analysis.php', 'fa-line-chart', 'Report - Under Analysis / Analyzed, to forward', 'info',
            fn() => notif_reports_by_dept($pdo, [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED]));
    }
    if (user_can_any(['approve_implementation_report', 'return_implementation_report_to_aas_pc'])) {
        $add($tasks, 'Departments with reports to approve', 'implementation-approval.php', 'fa-check-square-o', 'Report - Pending Approval', 'success',
            fn() => notif_reports_by_dept($pdo, [IMP_ST_PENDING_APPROVAL]));
    }

    $modules[] = ['key' => 'tasksmis', 'name' => 'TasksMIS', 'icon' => 'fa-tasks', 'items' => $tasks];

    /* ---------- Help Desk ---------- */
    $help = [];
    try {
        if (user_can_any(['view_ticket'])) {
            $roles = user_role_names($userId);
            if (in_array('Help Desk Manager/HICT', $roles, true)) {
                $n = (int)$pdo->query("SELECT COUNT(*) FROM hd_tickets WHERE status='Open'")->fetchColumn();
                if ($n > 0) {
                    $rows = [];
                    foreach ($pdo->query("SELECT id, ticket_number, subject FROM hd_tickets WHERE status='Open' ORDER BY id DESC LIMIT 6")->fetchAll() as $r) {
                        $rows[] = ['code' => (string)$r['ticket_number'], 'text' => (string)$r['ticket_number'], 'sub' => (string)$r['subject'], 'dept' => '', 'href' => 'tickets.php?status=Open&q=' . rawurlencode((string)$r['ticket_number'])];
                    }
                    $help[] = notif_item('Open tickets to assign', $n, 'tickets.php?status=Open', 'fa-ticket', 'Help Desk - Open', 'danger', $rows);
                }
            } elseif (hd_requester_scope()) {
                $st = $pdo->prepare("SELECT id, ticket_number, subject, status FROM hd_tickets WHERE requester_id=? AND status IN ('Resolved') ORDER BY id DESC");
                $st->execute([hd_my_employee_id()]);
                $all = $st->fetchAll();
                if ($all) {
                    $rows = [];
                    foreach (array_slice($all, 0, 6) as $r) {
                        $rows[] = ['code' => (string)$r['ticket_number'], 'text' => (string)$r['ticket_number'], 'sub' => (string)$r['subject'], 'dept' => (string)$r['status'], 'href' => 'tickets.php?status=Resolved&q=' . rawurlencode((string)$r['ticket_number'])];
                    }
                    $help[] = notif_item('My resolved tickets (closing in 24h)', count($all), 'tickets.php?status=Resolved', 'fa-check-circle', 'Help Desk - Resolved', 'success', $rows);
                }
                // tickets cancelled by the agent or the manager in the last 7 days
                try {   // not opened yet, and cancelled within the last 7 days
                    $cs = $pdo->prepare("SELECT id, ticket_number, subject, status FROM hd_tickets WHERE requester_id=? AND status='Cancelled' AND cancel_seen_at IS NULL AND updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY id DESC");
                    $cs->execute([hd_my_employee_id()]);
                    $canc = $cs->fetchAll();
                } catch (Throwable $e) { $canc = []; }
                if ($canc) {
                    $rows = [];
                    foreach (array_slice($canc, 0, 6) as $r) {
                        $rows[] = ['code' => (string)$r['ticket_number'], 'text' => (string)$r['ticket_number'], 'sub' => (string)$r['subject'], 'dept' => 'Cancelled', 'href' => 'tickets.php?status=Cancelled&q=' . rawurlencode((string)$r['ticket_number'])];
                    }
                    $help[] = notif_item('My cancelled tickets (not yet opened)', count($canc), 'tickets.php?status=Cancelled', 'fa-times-circle', 'Help Desk - Cancelled', 'danger', $rows);
                }
            } elseif (in_array('Helpdesk Agent', $roles, true)) {
                $st = $pdo->prepare("SELECT id, ticket_number, subject, status FROM hd_tickets WHERE assigned_to=? AND status IN ('Assigned','In Progress','Pending','Resolved') ORDER BY id DESC");
                $st->execute([$userId]);
                $all = $st->fetchAll();
                if ($all) {
                    $rows = [];
                    foreach (array_slice($all, 0, 6) as $r) {
                        $rows[] = ['code' => (string)$r['ticket_number'], 'text' => (string)$r['ticket_number'], 'sub' => (string)$r['subject'], 'dept' => (string)$r['status'], 'href' => 'tickets.php?q=' . rawurlencode((string)$r['ticket_number'])];
                    }
                    $help[] = notif_item('My assigned tickets', count($all), 'tickets.php', 'fa-ticket', 'Help Desk - Assigned / In Progress / Pending / Resolved', 'warning', $rows);
                }
            }
        }
    } catch (Throwable $e) { /* ignore */ }
    $modules[] = ['key' => 'helpdesk', 'name' => 'Help Desk', 'icon' => 'fa-life-ring', 'items' => $help];

    /* ---------- Staff Permissions: Sicksheet (includes/sicksheet.php) ---------- */
    $staff = [];
    try {
        $myEmp = (int)($pdo->query('SELECT employee_id FROM users WHERE id=' . (int)$userId)->fetchColumn() ?: 0);
        $ws = ws_scope_sql($pdo, (int)$userId);   // staff alerts: only employees of the user's work station
        $ssList = function (string $where, array $args, string $href) use ($pdo): array {
            $q = $pdo->prepare("SELECT s.sheet_no, s.status_id, s.valid_until, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name, d.abbreviation AS dep
                FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id LEFT JOIN departments d ON d.id=s.department_id WHERE $where ORDER BY s.id");
            $q->execute($args); $all = $q->fetchAll(PDO::FETCH_ASSOC); $rows = [];
            foreach (array_slice($all, 0, 6) as $r) $rows[] = ['code' => (string)$r['sheet_no'], 'text' => (string)$r['sheet_no'], 'sub' => (string)$r['name'], 'dept' => (string)($r['dep'] ?? ''), 'href' => $href . '?q=' . rawurlencode((string)$r['sheet_no'])];
            return [count($all), $rows];
        };
        if (user_can_any(['authorize_sick_sheet', 'reject_sick_sheet'])) {
            [$n, $rows] = $ssList("s.status_id=1 AND s.employee_id<>? AND $ws", [$myEmp], 'sicksheet-authorization.php');
            if ($n) $staff[] = notif_item('Sick sheets to authorize', $n, 'sicksheet-authorization.php', 'fa-pencil-square-o', 'Sicksheet - Pending Authorization', 'danger', $rows);
        }
        if (user_can('record_excuse_duty')) {
            [$n, $rows] = $ssList("s.status_id=3 AND s.employee_id<>? AND $ws", [$myEmp], 'sicksheet-excuse-duty.php');
            if ($n) $staff[] = notif_item('Returned forms: record medical outcome', $n, 'sicksheet-excuse-duty.php', 'fa-bed', 'Sicksheet - Form Returned', 'warning', $rows);
        }
        if (user_can('record_excuse_duty')) {
            [$n, $rows] = $ssList("s.employee_id<>? AND $ws AND EXISTS (SELECT 1 FROM sp_sicksheet_followups f WHERE f.sicksheet_id=s.id AND f.status='Proof submitted')", [$myEmp], 'sicksheet-excuse-duty.php');
            if ($n) $staff[] = notif_item('Follow-up proofs to check', $n, 'sicksheet-excuse-duty.php', 'fa-repeat', 'Sicksheet - Follow-up visit proof submitted', 'warning', $rows);
        }
        if ($myEmp > 0 && user_can('upload_sick_sheet_form')) {
            [$n, $rows] = $ssList("s.employee_id=? AND EXISTS (SELECT 1 FROM sp_sicksheet_followups f WHERE f.sicksheet_id=s.id AND f.status IN ('Planned','Not accepted') AND f.visit_date <= CURDATE() AND f.visit_date >= CURDATE() - INTERVAL 30 DAY)", [$myEmp], 'sicksheet-my.php');
            if ($n) $staff[] = notif_item('Follow-up visit: upload proof', $n, 'sicksheet-my.php', 'fa-repeat', 'Sicksheet - No proof of the follow-up visit yet', 'warning', $rows);
        }
        if ($myEmp > 0 && user_can('view_own_sick_sheets')) {
            [$n, $rows] = $ssList('s.employee_id=? AND s.employee_seen=0 AND s.status_id IN (2,4,5)', [$myEmp], 'sicksheet-my.php');
            if ($n) $staff[] = notif_item('Updates on my sick sheets', $n, 'sicksheet-my.php', 'fa-medkit', 'Sicksheet - Authorized / Rejected / Outcome recorded', 'success', $rows);
            [$n, $rows] = $ssList('s.employee_id=? AND s.employee_seen=1 AND s.status_id=2 AND s.valid_until >= NOW() AND s.valid_until < NOW() + INTERVAL 14 DAY', [$myEmp], 'sicksheet-my.php');
            if ($n) $staff[] = notif_item('Sick sheet expiring: upload the completed form', $n, 'sicksheet-my.php', 'fa-clock-o', 'Sicksheet - Authorized, valid less than 14 days', 'warning', $rows);
        }
        if (user_can('view_section_light_duty')) {   // head of section: light or excuse duty of his/her staff not yet confirmed
            require_once __DIR__ . '/sicksheet.php';
            $sc = ss_section_scope($pdo, $userId);
            if ($sc) {
                [$n, $rows] = $ssList("s.status_id=4 AND ((s.ed_type IN ('light','excuse') AND s.ed_end >= CURDATE() AND s.head_ack_at IS NULL) OR EXISTS (SELECT 1 FROM sp_sicksheet_followups fh WHERE fh.sicksheet_id=s.id AND fh.ed_type IN ('light','excuse') AND fh.ed_end >= CURDATE() AND fh.head_ack_at IS NULL)) AND s.employee_id<>? AND e.department=? AND $ws", [$myEmp, $sc], 'sicksheet-section.php');
                if ($n) $staff[] = notif_item('Staff on light or excuse duty: confirm', $n, 'sicksheet-section.php', 'fa-users', 'Sicksheet - Section Duty', 'warning', $rows);
            }
        }
        /* Official permission (includes/official_permission.php): waiting for the head of section, the RAS, or a decision the employee has not seen */
        $opList = function (string $where, array $args, string $href) use ($pdo): array {
            $q = $pdo->prepare("SELECT p.ref_no, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name, d.abbreviation AS dep
                FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id LEFT JOIN departments d ON d.id=e.department WHERE $where ORDER BY p.id");
            $q->execute($args); $all = $q->fetchAll(PDO::FETCH_ASSOC); $rows = [];
            foreach (array_slice($all, 0, 6) as $r) $rows[] = ['code' => (string)$r['ref_no'], 'text' => (string)$r['ref_no'], 'sub' => (string)$r['name'], 'dept' => (string)($r['dep'] ?? ''), 'href' => $href . '?q=' . rawurlencode((string)$r['ref_no'])];
            return [count($all), $rows];
        };
        if (user_can('approve_staff_official_permission_hos')) {
            require_once __DIR__ . '/official_permission.php';
            $opDept = op_head_department($pdo, $userId);
            if ($opDept > 0) {
                [$n, $rows] = $opList("p.status='With HoS/HoU' AND e.department=? AND p.employee_id<>? AND $ws", [$opDept, $myEmp], 'official-permission-recommend.php');
                if ($n) $staff[] = notif_item('Official permissions to approve', $n, 'official-permission-recommend.php', 'fa-car', 'Official Permission - With HoS/HoU', 'warning', $rows);
                // reports of trips this head approved, waiting to be checked
                [$n, $rows] = $opList("p.status='Approved' AND p.report_status='Submitted' AND p.ras_decision IS NULL AND e.department=? AND p.employee_id<>? AND $ws", [$opDept, $myEmp], 'official-permission-recommend.php');
                if ($n) $staff[] = notif_item('Official permission reports to check', $n, 'official-permission-recommend.php', 'fa-file-text-o', 'Official Permission - Report attached', 'warning', $rows);
            }
        }
        if (user_can('approve_hos_official_permission_ras')) {
            [$n, $rows] = $opList("p.status='With RAS' AND $ws", [], 'official-permission-approve.php');
            if ($n) $staff[] = notif_item('Official permissions to approve', $n, 'official-permission-approve.php', 'fa-car', 'Official Permission - With RAS', 'danger', $rows);
            [$n, $rows] = $opList("p.status='Approved' AND p.report_status='Submitted' AND p.ras_decision IS NOT NULL AND $ws", [], 'official-permission-approve.php');
            if ($n) $staff[] = notif_item('Official permission reports to check', $n, 'official-permission-approve.php', 'fa-file-text-o', 'Official Permission - Report attached', 'danger', $rows);
        }
        if ($myEmp > 0 && user_can('request_official_permission')) {
            // a decision not seen yet (once a report has been checked, that is shown below instead)
            [$n, $rows] = $opList("p.employee_id=? AND p.employee_seen=0 AND p.status IN ('Approved','Not approved') AND (p.report_status IS NULL OR p.report_status='Submitted')", [$myEmp], 'official-permission-my.php');
            if ($n) $staff[] = notif_item('Official permission decided: print the form', $n, 'official-permission-my.php', 'fa-car', 'Official Permission - Approved / Not approved', 'success', $rows);
            [$n, $rows] = $opList("p.employee_id=? AND p.status='Returned'", [$myEmp], 'official-permission-my.php');
            if ($n) $staff[] = notif_item('Official permission returned: correct and send again', $n, 'official-permission-my.php', 'fa-car', 'Official Permission - Returned for corrections', 'danger', $rows);
            // approved and the trip has started: the report is still to be attached
            [$n, $rows] = $opList("p.employee_id=? AND p.status='Approved' AND p.report_status IS NULL AND COALESCE(p.ras_start, p.hos_start, p.start_date) <= CURDATE()", [$myEmp], 'official-permission-my.php');
            if ($n) $staff[] = notif_item('Approved: attach your report', $n, 'official-permission-my.php', 'fa-paperclip', 'Official Permission - Report of being outside the office still to attach', 'warning', $rows);
            [$n, $rows] = $opList("p.employee_id=? AND p.status='Approved' AND p.report_status='Returned'", [$myEmp], 'official-permission-my.php');
            if ($n) $staff[] = notif_item('Report returned: correct and attach again', $n, 'official-permission-my.php', 'fa-paperclip', 'Official Permission - Report returned for corrections', 'danger', $rows);
            [$n, $rows] = $opList("p.employee_id=? AND p.employee_seen=0 AND p.report_status='Accepted'", [$myEmp], 'official-permission-my.php');
            if ($n) $staff[] = notif_item('Official permission report accepted', $n, 'official-permission-my.php', 'fa-check-circle', 'Official Permission - Report accepted', 'success', $rows);
        }
        /* Emergency treatment (includes/emergency.php): the HRO checks documents and knows who reported; the employee uploads the document */
        $emList = function (string $where, array $args) use ($pdo): array {
            $q = $pdo->prepare("SELECT m.ref_no, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name, d.abbreviation AS dep
                FROM sp_emergencies m JOIN employees e ON e.id=m.employee_id LEFT JOIN departments d ON d.id=e.department WHERE $where ORDER BY m.id");
            $q->execute($args); $all = $q->fetchAll(PDO::FETCH_ASSOC); $rows = [];
            foreach (array_slice($all, 0, 6) as $r) $rows[] = ['code' => (string)$r['ref_no'], 'text' => (string)$r['ref_no'], 'sub' => (string)$r['name'], 'dept' => (string)($r['dep'] ?? ''), 'href' => 'sicksheet-emergency.php?q=' . rawurlencode((string)$r['ref_no'])];
            return [count($all), $rows];
        };
        if (user_can('record_emergency_treatment')) {
            [$n, $rows] = $emList("m.status='Document submitted' AND m.employee_id<>? AND $ws", [$myEmp]);
            if ($n) $staff[] = notif_item('Emergency documents to check', $n, 'sicksheet-emergency.php', 'fa-ambulance', 'Emergency Treatment - Document submitted', 'danger', $rows);
            [$n, $rows] = $emList("m.status='Waiting for document' AND m.employee_id<>? AND $ws", [$myEmp]);
            if ($n) $staff[] = notif_item('Emergency reported: document not yet submitted', $n, 'sicksheet-emergency.php', 'fa-ambulance', 'Emergency Treatment - Absent until a document is accepted', 'warning', $rows);
        }
        if ($myEmp > 0) {
            [$n, $rows] = $emList("m.status='Waiting for document' AND m.employee_id=?", [$myEmp]);
            if ($n) $staff[] = notif_item('Emergency: upload the hospital document', $n, 'sicksheet-emergency.php', 'fa-ambulance', 'Emergency Treatment - Absent until a document is accepted', 'warning', $rows);
        }
    } catch (Throwable $e) { /* tables not installed yet: run database/migration_sicksheet.sql */ }
    $modules[] = ['key' => 'staff', 'name' => 'Staff Permissions', 'icon' => 'fa-shield', 'items' => $staff];

    /* ---------- Events Management (module not installed yet - reserved section) ---------- */
    $modules[] = ['key' => 'events', 'name' => 'Events Management', 'icon' => 'fa-calendar', 'items' => []];

    $total = 0;
    foreach ($modules as &$m) {
        $m['count'] = 0;
        foreach ($m['items'] as $it) $m['count'] += (int)$it['count'];
        $total += $m['count'];
    }
    unset($m);

    return ['total' => $total, 'modules' => $modules, 'generated' => date('c')];
}
