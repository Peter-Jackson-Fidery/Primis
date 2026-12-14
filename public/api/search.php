<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';
require_login();
header('Content-Type: application/json; charset=utf-8');
try {
    if (!auth_user()) { http_response_code(401); echo json_encode(['error'=>'Authentication required']); exit; }
    $type = $_GET['type'] ?? '';
    $q = trim((string)($_GET['q'] ?? ''));
    $like = '%' . $q . '%';
    if ($type === 'employees' && hd_requester_scope()) { echo json_encode([]); exit; }   // Normal Users cannot browse the staff directory
    // "Add New User" lookup follows the User Management rule (settings.php), not the help desk ticket scope
    if ($type === 'available_employees' && !primis_is_admin()) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }
    if ($type === 'attendance_employees' && !user_can('view_attendance_exceptions') && !user_can('correct_attendance') && !user_can('view_attendance_reports')) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }
    if ($type === 'active_employees' && !user_can_any(['record_emergency_treatment', 'add_att_leaves', 'add_att_enrolments', 'request_official_permission'])) { http_response_code(403); echo json_encode(['error'=>'Access denied']); exit; }
    switch ($type) {
        case 'active_employees':   // Emergency Treatment, Leaves & Absence, Enrolments, Official Permission: any active employee
            // same_station: only employees of the user's work station (Emergency Treatment: the HRO reports for staff of his/her station)
            $station = !empty($_GET['same_station']) ? ' AND ' . ws_scope_sql($pdo, (int)(current_user_id() ?? 0)) : '';
            $s=$pdo->prepare("SELECT e.id, e.check_no, CONCAT(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname),' (',e.check_no,')') AS label FROM employees e WHERE e.is_active=1 AND e.id<>? AND (CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname) LIKE ? OR e.check_no LIKE ?)$station ORDER BY e.firstname,e.surname LIMIT 50");
            $exclude = 0;   // exclude_self: the person choosing cannot be the answer (e.g. who handles your work while you are away)
            if (!empty($_GET['exclude_self'])) { $me = $pdo->prepare('SELECT employee_id FROM users WHERE id=?'); $me->execute([(int)(current_user_id() ?? 0)]); $exclude = (int)$me->fetchColumn(); }
            $s->execute([$exclude,$like,$like]); break;
        case 'attendance_employees':   // attendance filters: staff enrolled on the attendance terminals
            $s=$pdo->prepare("SELECT e.id, e.check_no, CONCAT(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname),' (',e.check_no,')') AS label FROM att_enrolments en JOIN employees e ON e.id=en.employee_id WHERE en.is_active=1 AND (CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname) LIKE ? OR e.check_no LIKE ?) ORDER BY e.firstname,e.surname LIMIT 50");
            $s->execute([$like,$like]); break;
        case 'employees':
            $s=$pdo->prepare("SELECT id,phone_number,CONCAT(CONCAT_WS(' ',firstname,NULLIF(middlename,''),surname),' (',COALESCE(NULLIF(phone_number,''),'No phone number'),')') label FROM employees WHERE is_active=1 AND (firstname LIKE ? OR middlename LIKE ? OR surname LIKE ? OR check_no LIKE ? OR phone_number LIKE ?) ORDER BY firstname,surname LIMIT 50");
            $s->execute([$like,$like,$like,$like,$like]); break;
        case 'available_employees':
            $s=$pdo->prepare("SELECT e.id, CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname) AS full_name, e.check_no, CONCAT(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname),' (',e.check_no,')') AS label FROM employees e WHERE e.is_active=1 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.id) AND (e.firstname LIKE ? OR e.middlename LIKE ? OR e.surname LIKE ? OR e.check_no LIKE ?) ORDER BY e.firstname,e.surname LIMIT 50");
            $s->execute([$like,$like,$like,$like]); break;
        case 'categories':
            $s=$pdo->prepare("SELECT id,name label FROM hd_ticket_categories WHERE is_active=1 AND name LIKE ? ORDER BY name LIMIT 50"); $s->execute([$like]); break;
        case 'priorities':
            $s=$pdo->prepare("SELECT id,priority label FROM priorities WHERE is_active=1 AND priority LIKE ? ORDER BY id LIMIT 50"); $s->execute([$like]); break;
        case 'contacts':
            $s=$pdo->prepare("SELECT id,preferred_contact label FROM hd_preferred_contact_methods WHERE is_active=1 AND preferred_contact LIKE ? ORDER BY id LIMIT 50"); $s->execute([$like]); break;
        default:
            http_response_code(400); echo json_encode(['error'=>'Invalid search type']); exit;
    }
    echo json_encode($s->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error'=>'Search service unavailable']);
}
