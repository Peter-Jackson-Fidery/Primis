<?php
declare(strict_types=1);
/**
 * Help Desk reports: filters, role-scoped query, summary figures and signer details.
 * One implementation feeds the on-screen page, the Excel export and the PDF export so the figures always agree.
 *
 * Data scope (PRIMIS permission "view_reports" = "within the role data scope"):
 *   - Normal User                    -> only tickets he/she requested
 *   - Helpdesk Agent                 -> only tickets assigned to the signed-in agent (agent filter is locked)
 *   - Help Desk Manager / Admin etc. -> all tickets
 */

const HR_STATUSES   = ['Open', 'Assigned', 'In Progress', 'Pending', 'Resolved', 'Closed', 'Cancelled'];
const HR_PRIORITIES = ['Low', 'Medium', 'High', 'Critical'];
const HR_MAX_ROWS   = 5000;

function hr_is_agent_scope(): bool {
    return hd_ticket_scope() === 'agent';
}

/** Validate and normalise the filter inputs (works on $_GET). */
function hr_filters(array $in): array {
    $date = static function ($v): string {
        $v = trim((string)$v);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false ? $v : '';
    };
    $from = $date($in['date_from'] ?? '');
    $to   = $date($in['date_to'] ?? '');
    if ($from === '' && $to === '' && !isset($in['date_from']) && !isset($in['date_to'])) {
        $from = date('Y-m-01');          // default: current month to date
        $to   = date('Y-m-d');
    }
    if ($from !== '' && $to !== '' && $from > $to) { [$from, $to] = [$to, $from]; }
    $status   = (string)($in['status'] ?? 'all');
    $priority = (string)($in['priority'] ?? 'all');
    $f = [
        'date_from' => $from,
        'date_to'   => $to,
        'status'    => in_array($status, HR_STATUSES, true) ? $status : 'all',
        'priority'  => in_array($priority, HR_PRIORITIES, true) ? $priority : 'all',
        'category'  => max(0, (int)($in['category'] ?? 0)),
        'department'=> max(0, (int)($in['department'] ?? 0)),
        'agent'     => max(0, (int)($in['agent'] ?? 0)),
    ];
    if (hr_is_agent_scope()) $f['agent'] = (int)(auth_user()['id'] ?? 0);   // agents can only ever see their own tickets
    if (hd_requester_scope()) $f['agent'] = 0;                              // Normal Users see tickets they requested (enforced in hr_rows)
    return $f;
}

/** Querystring that re-creates the filters (used by the export links). */
function hr_filter_query(array $f): string {
    $q = [];
    foreach (['date_from', 'date_to', 'status', 'priority', 'category', 'department', 'agent'] as $k) {
        if ($f[$k] !== '' && $f[$k] !== 'all' && $f[$k] !== 0) $q[$k] = $f[$k];
    }
    if ($f['date_from'] === '' ) $q['date_from'] = '';
    if ($f['date_to'] === '') $q['date_to'] = '';
    return http_build_query($q);
}

/** Dropdown options. Agents list only the agents; the list is restricted to the signed-in agent in agent scope. */
function hr_options(PDO $pdo): array {
    $o = ['categories' => [], 'departments' => [], 'agents' => []];
    try { $o['categories'] = $pdo->query('SELECT id, name FROM hd_ticket_categories ORDER BY name')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    try { $o['departments'] = $pdo->query('SELECT id, name, abbreviation FROM departments ORDER BY name')->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) {}
    try {
        $sql = "SELECT DISTINCT u.id, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name
                FROM users u JOIN employees e ON e.id=u.employee_id
                JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.role='Helpdesk Agent'";
        $params = [];
        if (hr_is_agent_scope()) { $sql .= ' WHERE u.id=?'; $params[] = (int)(auth_user()['id'] ?? 0); }
        $sql .= ' ORDER BY name';
        $st = $pdo->prepare($sql); $st->execute($params);
        $o['agents'] = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    return $o;
}

/** Run the report query. Always parameterised; returns [rows, truncated]. */
function hr_rows(PDO $pdo, array $f): array {
    $w = ['1=1']; $p = [];
    if ($f['date_from'] !== '') { $w[] = 't.created_at >= ?'; $p[] = $f['date_from'] . ' 00:00:00'; }
    if ($f['date_to'] !== '')   { $w[] = 't.created_at <= ?'; $p[] = $f['date_to'] . ' 23:59:59'; }
    if ($f['status'] !== 'all')   { $w[] = 't.status = ?';   $p[] = $f['status']; }
    if ($f['priority'] !== 'all') { $w[] = 't.priority = ?'; $p[] = $f['priority']; }
    if ($f['category'] > 0)   { $w[] = 't.category_id = ?'; $p[] = $f['category']; }
    if ($f['department'] > 0) { $w[] = 'e.department = ?';  $p[] = $f['department']; }
    if ($f['agent'] > 0)      { $w[] = 't.assigned_to = ?'; $p[] = $f['agent']; }
    if (hd_requester_scope()) { $w[] = 't.requester_id = ?'; $p[] = hd_my_employee_id(); }   // always, whatever the filters say
    $sql = "SELECT t.id, t.ticket_number, t.subject, t.priority, t.status, t.created_at, t.resolved_at, t.closed_at,
                   c.name AS category,
                   TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS requester,
                   COALESCE(NULLIF(d.abbreviation,''), d.name, '') AS department,
                   TRIM(CONCAT_WS(' ', ae.firstname, NULLIF(ae.middlename,''), ae.surname)) AS agent
            FROM hd_tickets t
            LEFT JOIN hd_ticket_categories c ON c.id=t.category_id
            LEFT JOIN employees e ON e.id=t.requester_id
            LEFT JOIN departments d ON d.id=e.department
            LEFT JOIN users au ON au.id=t.assigned_to
            LEFT JOIN employees ae ON ae.id=au.employee_id
            WHERE " . implode(' AND ', $w) . ' ORDER BY t.created_at DESC, t.id DESC LIMIT ' . (HR_MAX_ROWS + 1);
    $st = $pdo->prepare($sql); $st->execute($p);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $truncated = count($rows) > HR_MAX_ROWS;
    if ($truncated) array_pop($rows);
    foreach ($rows as &$r) {
        $end = $r['resolved_at'] ?: ($r['closed_at'] ?: null);
        $r['hours_to_resolve'] = $end ? round((strtotime((string)$end) - strtotime((string)$r['created_at'])) / 3600, 1) : null;
        $r['agent'] = $r['agent'] !== '' && $r['agent'] !== null ? $r['agent'] : 'Unassigned';
    }
    unset($r);
    return [$rows, $truncated];
}

/** Totals used by the cards, charts and the exports. */
function hr_summary(array $rows): array {
    $s = ['total' => count($rows), 'by_status' => array_fill_keys(HR_STATUSES, 0), 'by_priority' => array_fill_keys(HR_PRIORITIES, 0),
          'by_category' => [], 'by_department' => [], 'by_agent' => [], 'avg_hours' => null, 'resolved' => 0];
    $h = 0.0; $n = 0;
    foreach ($rows as $r) {
        if (isset($s['by_status'][$r['status']])) $s['by_status'][$r['status']]++;
        if (isset($s['by_priority'][$r['priority']])) $s['by_priority'][$r['priority']]++;
        $c = (string)($r['category'] ?: '—'); $s['by_category'][$c] = ($s['by_category'][$c] ?? 0) + 1;
        $d = (string)($r['department'] ?: '—'); $s['by_department'][$d] = ($s['by_department'][$d] ?? 0) + 1;
        $a = (string)$r['agent']; $s['by_agent'][$a] = ($s['by_agent'][$a] ?? 0) + 1;
        if (in_array($r['status'], ['Resolved', 'Closed'], true)) $s['resolved']++;
        if ($r['hours_to_resolve'] !== null) { $h += (float)$r['hours_to_resolve']; $n++; }
    }
    foreach (['by_category', 'by_department', 'by_agent'] as $k) arsort($s[$k]);
    $s['avg_hours'] = $n ? round($h / $n, 1) : null;
    return $s;
}

/** Human description of the active filters, e.g. for the report header. */
function hr_filter_labels(PDO $pdo, array $f, array $opt): array {
    $name = static function (array $list, int $id, string $key = 'name'): string { foreach ($list as $x) if ((int)$x['id'] === $id) return (string)$x[$key]; return '—'; };
    $L = [];
    $L['Period'] = ($f['date_from'] !== '' || $f['date_to'] !== '')
        ? ($f['date_from'] !== '' ? date('d M Y', strtotime($f['date_from'])) : 'Start') . ' – ' . ($f['date_to'] !== '' ? date('d M Y', strtotime($f['date_to'])) : 'Today')
        : 'All dates';
    $L['Status'] = $f['status'] === 'all' ? 'All' : $f['status'];
    $L['Priority'] = $f['priority'] === 'all' ? 'All' : $f['priority'];
    $L['Category'] = $f['category'] > 0 ? $name($opt['categories'], $f['category']) : 'All';
    $L['Department'] = $f['department'] > 0 ? $name($opt['departments'], $f['department']) : 'All';
    $L['Assigned agent'] = $f['agent'] > 0 ? $name($opt['agents'], $f['agent']) : 'All';
    return $L;
}

/** Name, title, department and optional signature image of the user downloading the report. */
function hr_signer(PDO $pdo, int $userId): array {
    $s = ['name' => (string)(auth_user()['full_name'] ?? 'User'), 'title' => '', 'department' => '', 'role' => (string)(auth_user()['role'] ?? ''), 'signature' => null];
    try {
        $st = $pdo->prepare("SELECT TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name, ti.title AS title, d.name AS dept
            FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN titles ti ON ti.id=e.title LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1");
        $st->execute([$userId]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($r['name'])) $s['name'] = (string)$r['name'];
            $s['title'] = (string)($r['title'] ?? '');
            $s['department'] = (string)($r['dept'] ?? '');
        }
    } catch (Throwable $e) {}
    // Optional stored signature: storage/signatures/<userId>.png (or .jpg). Never web-accessible (storage/ is outside public/).
    foreach (['png', 'jpg', 'jpeg'] as $ext) {
        $p = dirname(__DIR__) . '/storage/signatures/' . $userId . '.' . $ext;
        if (is_file($p)) { $s['signature'] = $p; break; }
    }
    return $s;
}

function hr_title(): string { return 'Help Desk Tickets Report'; }
