<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

function e(?string $value): string {
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never {
    header('Location: ' . primis_clean_url($url));
    exit;
}

/**
 * "page.php?x=1" -> "page?x=1" when public/.htaccess has turned clean addresses on (it sets PRIMIS_CLEAN_URLS);
 * otherwise the address is returned unchanged, so a server without mod_rewrite keeps working.
 * Only same-folder page links are changed: full URLs, folders (api/...) and index.php are left as they are.
 */
function primis_clean_url(string $url): string {
    static $on = null;
    $on ??= (getenv('PRIMIS_CLEAN_URLS') ?: ($_SERVER['PRIMIS_CLEAN_URLS'] ?? $_SERVER['REDIRECT_PRIMIS_CLEAN_URLS'] ?? '')) === '1';
    if (!$on) return $url;
    return preg_replace('~^(?!index\.php)([A-Za-z0-9_-]+)\.php(?=$|[?#])~', '$1', $url) ?? $url;
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verify_csrf(): void {
    $token = $_POST['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(419);
        exit('Invalid CSRF token.');
    }
}

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function flashes(): array {
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

function auth_user(): ?array {
    return $_SESSION['user'] ?? null;
}

/**
 * Close tickets that have stayed "Resolved" for 24 hours. Returns the number of tickets closed.
 * Times are compared in the application timezone (the same one that wrote resolved_at), not the database server clock,
 * so the 24 hours are exact even when PHP and MySQL run in different timezones.
 */
function auto_close_resolved_tickets(): int {
    global $pdo;
    if (!($pdo instanceof PDO)) return 0;
    try {
        $now = date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', time() - 24 * 3600);
        $sel = $pdo->prepare("SELECT id FROM hd_tickets WHERE status='Resolved' AND COALESCE(resolved_at, updated_at) <= ?");
        $sel->execute([$cutoff]);
        $upd = $pdo->prepare("UPDATE hd_tickets SET status='Closed', closed_at=COALESCE(closed_at, ?), resolved_at=COALESCE(resolved_at, updated_at)
            WHERE id=? AND status='Resolved' AND COALESCE(resolved_at, updated_at) <= ?");
        $n = 0;
        foreach ($sel->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $upd->execute([$now, (int)$tid, $cutoff]);
            if ($upd->rowCount() === 1) { $n++; hd_notify($pdo, (int)$tid, 'closed', ['closed_by' => 'auto']); }   // the requester is told the ticket was closed
        }
        if ($n > 0 && function_exists('write_audit_log')) { try { write_audit_log('ticket.auto_closed', $n . ' resolved ticket(s) closed automatically after 24 hours'); } catch (Throwable $e) {} }
        return $n;
    } catch (Throwable $e) {
        error_log('PRIMIS auto-close failed: ' . $e->getMessage());
        return 0;
    }
}

function primis_invalidate_current_session(string $reason = 'account_changed'): never {
    $now = time();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', $now - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $isApi = primis_is_json_request();
    if ($isApi) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Your session is no longer valid. Please log in again.', 'reason' => $reason]);
        exit;
    }
    redirect('login.php?reason=' . rawurlencode($reason));
}

/**
 * Fingerprint the effective RBAC state for this account. This detects role assignment,
 * role activation, and permission matrix changes even if they were changed outside the UI.
 */
function primis_authorization_fingerprint(int $userId): string {
    global $pdo;
    $roles = $pdo->prepare("SELECT CONCAT(ur.role_id, ':', ur.is_active, ':', r.is_active, ':', r.role) AS item FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? ORDER BY ur.role_id, ur.id");
    $roles->execute([$userId]);
    $roleState = $roles->fetchAll(PDO::FETCH_COLUMN);
    $permissions = $pdo->prepare("SELECT CONCAT(ur.role_id, ':', rp.permission_id, ':', rp.is_active, ':', p.is_active, ':', p.permission_name) AS item FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id JOIN permissions p ON p.id=rp.permission_id WHERE ur.user_id=? ORDER BY ur.role_id, rp.permission_id");
    $permissions->execute([$userId]);
    $permissionState = $permissions->fetchAll(PDO::FETCH_COLUMN);
    return hash('sha256', implode('|', $roleState) . '||' . implode('|', $permissionState));
}

function primis_is_json_request(): bool {
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $requestedWith = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    return str_contains($accept, 'application/json') || str_contains($contentType, 'application/json') || str_contains($script, '/api/') || $requestedWith === 'xmlhttprequest';
}

/**
 * Forced password change. Pages redirect to the change-password page. Background (AJAX/API) calls must NOT be redirected:
 * the session keep-alive check treats a redirect as "session invalid" and sent the user to login, which bounced straight
 * back here and made the screen flash in a loop. The keep-alive is allowed through; other API calls get a JSON 403.
 */
function primis_require_password_change_response(string $currentPage): void {
    if (primis_is_json_request()) {
        if ($currentPage === 'session-keepalive.php') return;
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'ok' => true, 'error' => 'Password change required.', 'reason' => 'password_change_required']);
        exit;
    }
    redirect('change-password.php?required=1');
}

/** True while the signed-in employee has not yet used the one-time update of his/her own details (employees.self_updated_at). */
function primis_self_update_pending(): bool {
    global $pdo;
    static $pending = null;
    if ($pending !== null) return $pending;
    try {
        $q = $pdo->prepare('SELECT e.self_updated_at IS NULL FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?');
        $q->execute([current_user_id()]);
        $pending = (bool)$q->fetchColumn();   // no employee record: nothing to update
    } catch (Throwable $e) { $pending = false; }   // column not installed yet: never block anyone
    return $pending;
}

function primis_require_self_update_response(string $currentPage): void {
    if (primis_is_json_request()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'ok' => true, 'error' => 'Please update your personal information first.', 'reason' => 'profile_update_required']);
        exit;
    }
    redirect('profile.php?required=1');
}

function require_login(bool $touchActivity = true): void {
    // Prevent protected pages from being reused from browser caches after logout/expiry.
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    if (!auth_user()) {
        if (primis_is_json_request()) primis_invalidate_current_session('session_invalid');
        redirect('login.php');
    }
    $currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $now = time();
    // Re-check password policy against the database on every protected request. Never rely on a client/session flag alone.
    try {
        global $pdo;
        $policy = $pdo->prepare('SELECT username, password, auth_version, is_active, lock_status, must_change_password, password_changed_at, password_expires_at, created_at, updated_at FROM users WHERE id=? LIMIT 1');
        $policy->execute([current_user_id()]);
        $account = $policy->fetch(PDO::FETCH_ASSOC);
        if (!$account) { primis_invalidate_current_session('account_removed'); }

        // Central session revocation: every protected page, API endpoint and backend operation
        // must revalidate account status and the server-side auth version on every request.
        $sessionUser = $_SESSION['user'] ?? [];
        $sessionVersion = (int)($sessionUser['auth_version'] ?? 0);
        $dbVersion = (int)($account['auth_version'] ?? 1);
        $usernameChanged = !hash_equals((string)($sessionUser['username'] ?? ''), (string)$account['username']);
        $passwordChanged = empty($sessionUser['password_fingerprint']) || !hash_equals((string)$sessionUser['password_fingerprint'], hash('sha256', (string)$account['password']));
        $currentAuthorizationFingerprint = primis_authorization_fingerprint(current_user_id());
        $sessionAuthorizationFingerprint = (string)($sessionUser['authorization_fingerprint'] ?? '');
        $authorizationChanged = $sessionAuthorizationFingerprint === '' || !hash_equals($sessionAuthorizationFingerprint, $currentAuthorizationFingerprint);
        if ((int)$account['is_active'] !== 1 || (int)($account['lock_status'] ?? 1) !== 1 || $sessionVersion !== $dbVersion || $usernameChanged || $passwordChanged || $authorizationChanged) {
            primis_invalidate_current_session($authorizationChanged ? 'permissions_changed' : 'account_changed');
        }
        $base = $account['password_changed_at'] ?: ($account['updated_at'] ?: $account['created_at']);
        $expiry = $account['password_expires_at'] ?: date('Y-m-d H:i:s', strtotime((string)$base . ' +90 days'));
        $mustChange = ((int)$account['must_change_password'] === 1) || (strtotime((string)$expiry) <= $now);
        if ($mustChange && (int)$account['must_change_password'] !== 1) {
            $pdo->prepare('UPDATE users SET must_change_password=1, password_expires_at=? WHERE id=?')->execute([$expiry, current_user_id()]);
        } elseif (empty($account['password_expires_at']) && (int)$account['must_change_password'] !== 1) {
            $pdo->prepare('UPDATE users SET password_changed_at=COALESCE(password_changed_at, updated_at, created_at), password_expires_at=? WHERE id=?')->execute([$expiry, current_user_id()]);
        }
        $_SESSION['user']['must_change_password'] = $mustChange ? 1 : 0;
        $_SESSION['user']['password_expires_at'] = $expiry;
        if ($mustChange && !in_array($currentPage, ['change-password.php', 'logout.php'], true)) {
            primis_require_password_change_response($currentPage);
        }
    } catch (PDOException $e) {
        // Fail closed if the expiry-policy columns are not installed: protected access must not bypass the policy.
        http_response_code(503);
        exit('Password security policy is unavailable. Please apply the PRIMIS password-expiry database migration and try again.');
    }
    if ((int)(auth_user()['must_change_password'] ?? 0) === 1 && !in_array($currentPage, ['change-password.php', 'logout.php'], true)) {
        primis_require_password_change_response($currentPage);
    }
    // Personal information is compulsory: until the employee has checked / corrected it once (Profile > Update my information),
    // every page leads to that form. Comes after the password rule, so a required password change is done first.
    if (!in_array($currentPage, ['profile.php', 'logout.php', 'change-password.php', 'session-keepalive.php', 'employee-photo.php'], true) && primis_self_update_pending()) {
        primis_require_self_update_response($currentPage);
    }
    $lastActivity = (int)($_SESSION['last_activity'] ?? $now);
    if ($now - $lastActivity >= 900) {
        primis_invalidate_current_session('timeout');
    }
    if ($touchActivity) {
        $_SESSION['last_activity'] = $now;
        auto_close_resolved_tickets();
    }
}

function require_role(array $roles): void {
    require_login();
    if (!array_intersect($roles, user_role_names(current_user_id()))) {
        http_response_code(403);
        exit('Access denied.');
    }
}


/** Resolve active roles for a user from the additive RBAC tables. */
function user_role_names(?int $userId = null): array {
    global $pdo;
    $userId = $userId ?? current_user_id();
    if (!$userId) return [];
    try {
        $stmt = $pdo->prepare("SELECT r.role FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND ur.is_active=1 AND r.is_active=1");
        $stmt->execute([$userId]);
        $names = array_values(array_filter(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
        if ($names) return $names;
    } catch (Throwable $e) {
        // Fail closed when role assignments cannot be read.
        return [];
    }
    return [];
}

/*
 * Administrator roles. The Super Administrator does every setting (roles, permission matrix, system configuration,
 * security policies, administrator accounts); the System Administrator does day-to-day administration. Both open
 * Settings; what each may do there is decided by its permissions. Both roles are protected: they cannot be renamed
 * or deactivated, and only a Super Administrator gives, removes or manages an administrator account.
 */
const ROLE_SUPER_ADMIN = 'Super Administrator';
const ROLE_SYSTEM_ADMIN = 'System Administrator';
const ADMIN_ROLES = [ROLE_SUPER_ADMIN, ROLE_SYSTEM_ADMIN];

/**
 * Separation of duties: role pairs one person should not hold together (one does a step, the other checks or pays it).
 * Giving such a pair needs a Super Administrator's explicit confirmation, and is written to the audit log.
 */
const ROLE_SOD_CONFLICTS = [
    'Budget Officer'   => ['HoS/HoU', 'Planning Officer', 'AAS PC', 'RAS', 'Chief Accountant'],   // prepares requests / checks or pays them
    'HoS/HoU'          => ['Planning Officer', 'AAS PC', 'RAS', 'Chief Accountant'],              // reviews own section / analyses, approves or pays
    'Planning Officer' => ['RAS'],
    'AAS PC'           => ['RAS'],                                                                 // analyses / approves
    'RAS'              => ['Chief Accountant'],                                                    // approves / pays
    // the auditor must be independent of the work he/she audits
    'Internal Auditor' => ['Budget Officer', 'HoS/HoU', 'Planning Officer', 'AAS PC', 'RAS', 'Chief Accountant', 'HRO', 'Help Desk Manager/HICT', 'Helpdesk Agent', 'System Administrator', 'Super Administrator'],
];

/** The conflicting pairs in a set of role names, e.g. ['Budget Officer + AAS PC']. */
function primis_sod_conflicts(array $roleNames): array
{
    $out = [];
    foreach (ROLE_SOD_CONFLICTS as $a => $others) {
        if (!in_array($a, $roleNames, true)) continue;
        foreach ($others as $b) if (in_array($b, $roleNames, true)) $out[] = $a . ' + ' . $b;
    }
    return $out;
}

/** Holds the Super Administrator role (the signed-in user by default). */
function primis_is_super_admin(?int $userId = null): bool { return in_array(ROLE_SUPER_ADMIN, user_role_names($userId), true); }
/** Holds an administrator role (Super or System Administrator): may open Settings and upload photos and signatures. */
function primis_is_admin(?int $userId = null): bool { return (bool)array_intersect(ADMIN_ROLES, user_role_names($userId)); }

/** Server-side permission check. Fails closed if RBAC tables exist but the permission is absent. */
function user_can(string $permissionName, ?int $menuId = null, ?int $submenuId = null, ?int $subSubmenuId = null): bool {
    global $pdo;
    $userId = current_user_id();
    if (!$userId) return false;
    // All roles, including System Administrator, are governed by explicit active role permissions.
    // The administrator's Settings permissions are protected separately by the Permission Matrix save handler.
    try {
        $sql = "SELECT COUNT(*) FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id JOIN permissions p ON p.id=rp.permission_id WHERE ur.user_id=? AND ur.is_active=1 AND rp.is_active=1 AND p.is_active=1 AND p.permission_name=?";
        $params = [$userId, $permissionName];
        if ($menuId !== null) { $sql .= ' AND p.menu_id=?'; $params[] = $menuId; }
        if ($submenuId !== null) { $sql .= ' AND (p.submenu_id=? OR p.submenu_id IS NULL)'; $params[] = $submenuId; }
        if ($subSubmenuId !== null) { $sql .= ' AND (p.sub_submenu_id=? OR p.sub_submenu_id IS NULL)'; $params[] = $subSubmenuId; }
        $stmt = $pdo->prepare($sql); $stmt->execute($params);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        // Fail closed if role-permission data cannot be checked.
        return false;
    }
}


/** Return true when the signed-in user has at least one of the listed active permissions. */
function user_can_any(array $permissionNames): bool {
    foreach ($permissionNames as $permissionName) {
        if (is_string($permissionName) && $permissionName !== '' && user_can($permissionName)) return true;
    }
    return false;
}

/* Work stations: help desk tickets come from every work station, but sick sheets, emergency treatment and official permissions
   are handled (listed, counted, decided, alerted) only by staff of the requester's own work station. */

/** The work station of a user's employee record; 0 when the account has no employee or the employee no station. */
function user_work_station(PDO $pdo, int $userId): int {
    static $cache = [];
    if (!isset($cache[$userId])) { $q = $pdo->prepare('SELECT e.work_station FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?'); $q->execute([$userId]); $cache[$userId] = (int)$q->fetchColumn(); }
    return $cache[$userId];
}

/** SQL condition: the employee table alias $emp is at the user's work station (nothing matches for a user with no station). */
function ws_scope_sql(PDO $pdo, int $userId, string $emp = 'e'): string {
    $ws = user_work_station($pdo, $userId);
    return $ws > 0 ? $emp . '.work_station=' . $ws : '1=0';
}

/** Is this employee at the user's work station? */
function ws_same(PDO $pdo, int $userId, int $employeeId): bool {
    $ws = user_work_station($pdo, $userId);
    if ($ws < 1) return false;
    $q = $pdo->prepare('SELECT work_station FROM employees WHERE id=?'); $q->execute([$employeeId]);
    return (int)$q->fetchColumn() === $ws;
}

/** RBAC map for sidebar destinations. Unknown destinations fail closed. */
function nav_href_allowed(string $href): bool {
    global $pdo;
    $path = parse_url($href, PHP_URL_PATH) ?: '';
    $query = []; parse_str((string)(parse_url($href, PHP_URL_QUERY) ?? ''), $query);
    $fragment = (string)(parse_url($href, PHP_URL_FRAGMENT) ?? '');
    $map = [
        'dashboard.php' => ['view_dashboard'],
        // the same rule as the page itself: everyone who can raise or view tickets; the page shows each person only their scope
        // (manager: all tickets, agent: assigned to him/her, everyone else: the tickets he/she raised)
        'helpdesk-dashboard.php' => $fragment === 'statistics' ? ['view_reports'] : ['view_helpdesk_dashboard', 'view_ticket', 'create_ticket'],
        'helpdesk-reports.php' => ['view_reports'],
        'helpdesk-configuration.php' => match ($query['tab'] ?? '') {
            'categories' => ['view_hd_categories','add_hd_categories','edit_hd_categories','deactivate_hd_categories'],
            'contacts' => ['view_hd_contacts','add_hd_contacts','edit_hd_contacts','deactivate_hd_contacts'],
            default => ['view_hd_categories','add_hd_categories','edit_hd_categories','deactivate_hd_categories','view_hd_contacts','add_hd_contacts','edit_hd_contacts','deactivate_hd_contacts']
        },
        'attendance-dashboard.php' => ['view_attendance_dashboard','view_my_attendance_dashboard'],
        'attendance-my-report.php' => ['view_my_attendance_report'],
        'attendance-daily.php' => ['view_attendance','view_my_attendance'],
        'attendance-punches.php' => ['view_attendance_punches','sync_attendance'],
        'attendance-reports.php' => ['view_attendance_reports'],
        'attendance-exceptions.php' => ['view_attendance_exceptions','correct_attendance'],
        'attendance-report-export.php' => ['export_attendance_reports'],
        'attendance-extra-duty.php' => ['view_attendance_reports'],
        'attendance-extra-export.php' => ['export_attendance_reports'],
        'attendance-configuration.php' => match ($query['tab'] ?? '') {
            'devices' => ['view_att_devices','add_att_devices','edit_att_devices','deactivate_att_devices'], 'enrolments' => ['view_att_enrolments','add_att_enrolments','edit_att_enrolments','deactivate_att_enrolments'], 'schedules' => ['view_att_schedules','add_att_schedules','edit_att_schedules','deactivate_att_schedules'], 'holidays' => ['view_att_holidays','add_att_holidays','edit_att_holidays','deactivate_att_holidays'], 'leaves', 'leave_types' => ['view_att_leaves','add_att_leaves','edit_att_leaves','deactivate_att_leaves'],
            default => ['view_att_devices','add_att_devices','edit_att_devices','deactivate_att_devices','view_att_enrolments','add_att_enrolments','edit_att_enrolments','deactivate_att_enrolments','view_att_schedules','add_att_schedules','edit_att_schedules','deactivate_att_schedules','view_att_holidays','add_att_holidays','edit_att_holidays','deactivate_att_holidays','view_att_leaves','add_att_leaves','edit_att_leaves','deactivate_att_leaves']
        },
        'helpdesk-report-export.php' => ['export_reports'],
        'tickets.php' => ['view_ticket'],
        'submit-ticket.php' => ['create_ticket'],
        'ticket-view.php' => ['view_ticket'],
        'settings.php' => match ($query['tab'] ?? '') {
            'users' => ['manage_users'], 'roles' => ['manage_roles'],
            'employees' => ['view_employees','add_employees','edit_employees','deactivate_employees'],
            'financial_years' => ['view_financial_years','add_financial_years','edit_financial_years','activate_financial_years'],
            'role_permissions' => ['manage_role_permissions'], 'titles' => ['manage_organization'], 'departments' => ['manage_organization'], 'offices' => ['manage_organization'], 'workstations' => ['manage_organization'],
            'configuration' => ['manage_system_configuration'],
            // Security & Audit: the Super Administrator only, whatever the permission matrix says
            'audit' => primis_is_super_admin() ? ['view_audit_logs','manage_security_policies'] : [],
            default => ['manage_users','manage_roles','manage_role_permissions','manage_organization','manage_system_configuration','view_audit_logs','manage_security_policies']
        },
        'task-dashboard.php' => ['view_tasks_dashboard','manage_tasks'],
        'task-review.php' => ['view_fund_requests_awaiting_review','review_fund_requests','return_fund_requests_to_budget_officer','forward_reviewed_fund_request_to_aas_pc'],
        'implementation-analysis.php' => ['view_implementation_report_awaiting_analysis','analyze_implementation_report','return_implementation_report_to_hos','forward_analyzed_implementation_report_to_ras'],
        'targets.php' => ['view_targets','manage_targets','View Target','create_target','update_target','delete_target'], 'activities.php' => ['view_activity','create_activity','update_activity','delete_activity','view_activities','manage_activities'],
        'budget-tasks.php' => ['view_budget','view_budget_tasks','manage_budget_tasks'], 'task-creation.php' => ['create_fund_requests','view_fund_requests','edit_fund_request','delete_fund_requests','submit_fund_requests_to_hos'],
        'task-analysis.php' => ['view_fund_requests_awaiting_analysis','analyze_fund_requests','return_fund_requests_to_hos','forward_analyzed_fund_requests_to_ras'],
        'task-approval.php' => ['view_fund_requests_pending_approval','approve_fund_requests','return_fund_requests_to_aas_pc','forward_approved_fund_requests_to_ca'],
        'task-payment.php' => ['view_approved_fund_requests_for_payment','update_payment_details','complete_fund_request_process'],
        'implementation-creation.php' => ['create_implementation_report','view_implementation_report','edit_implementation_report','submit_implementation_report_to_hos'],
        'implementation-review.php' => ['view_implementation_report_awaiting_review','review_implementation_report','return_implementation_report_to_budget_officer','forward_reviewed_implementation_report_to_aas_pc'],
        'implementation-approval.php' => ['view_implementation_report_pending_approval','approve_implementation_report','return_implementation_report_to_aas_pc'], 'financial-year.php' => ['manage_financial_year'],
        'task-month.php' => ['manage_task_months'], 'cashflow-month.php' => ['manage_cashflow'], 'cashflow-amount.php' => ['manage_cashflow'],
        'tasksmis-tasks-month.php' => ['view_tasks_month'], 'progress-budget-creation.php' => ['view_budget_progress','lock_unlock_budget'], 'progress-task-creation.php' => ['view_task_creation_progress'], 'progress-task-reporting.php' => ['view_task_reporting_progress'], 'progress-department-budget.php' => ['view_departmental_budget_utilisation'], 'budget-breakdown.php' => ['view_all_departmental_budgets'],'tasksmis-budget-ceiling.php' => ['view_departmental_ceiling','update_departmental_ceiling'], 'tasksmis-budget-deadline.php' => ['view_budget_deadline','update_budget_deadline'], 'tasksmis-cashflow-month.php' => ['view_cashflow_month'], 'tasksmis-cashflow.php' => ['view_cashflow'], 'task-reports.php' => ['view_task_reports'], 'task-report-export.php' => ['download_own_departmental_report','download_all_departmental_report'],
        'sicksheet-my.php' => ['request_sick_sheet','view_own_sick_sheets','upload_sick_sheet_form','cancel_sick_sheet_request'],
        'sicksheet-authorization.php' => ['view_sick_sheet_requests','authorize_sick_sheet','reject_sick_sheet'],
        'sicksheet-excuse-duty.php' => ['view_returned_sick_sheet_forms','record_excuse_duty'],
        'sicksheet-register.php' => ['view_sick_sheet_register'],
        'sicksheet-emergency.php' => ['report_emergency_treatment','record_emergency_treatment','view_section_light_duty'],
        'sicksheet-section.php' => ['view_section_light_duty'],
        'official-permission-my.php' => ['request_official_permission'],
        'official-permission-recommend.php' => ['approve_staff_official_permission_hos'],
        'official-permission-approve.php' => ['approve_hos_official_permission_ras'],
        'official-permission-register.php' => ['view_official_permission_register'],
        'oc-requested.php' => ['view_oc_requests'], 'oc-analysed.php' => ['analyse_oc_requests'], 'oc-approved.php' => ['approve_oc_requests'], 'oc-paid.php' => ['manage_oc_payments']
    ];
    if (str_starts_with($href, '#')) {
        $group = substr($href, 1);
        $groups = [
            'helpDeskMenu' => ['view_helpdesk_dashboard','view_ticket','create_ticket','view_reports','view_hd_categories','add_hd_categories','edit_hd_categories','deactivate_hd_categories','view_hd_contacts','add_hd_contacts','edit_hd_contacts','deactivate_hd_contacts'],
            'helpDeskConfigMenu' => ['view_hd_categories','add_hd_categories','edit_hd_categories','deactivate_hd_categories','view_hd_contacts','add_hd_contacts','edit_hd_contacts','deactivate_hd_contacts'],
            'attendanceMenu' => ['view_attendance_dashboard','view_my_attendance_dashboard','view_my_attendance_report','view_attendance','view_my_attendance','view_attendance_exceptions','correct_attendance','view_attendance_punches','sync_attendance','view_attendance_reports','export_attendance_reports','view_att_devices','add_att_devices','edit_att_devices','deactivate_att_devices','view_att_enrolments','add_att_enrolments','edit_att_enrolments','deactivate_att_enrolments','view_att_schedules','add_att_schedules','edit_att_schedules','deactivate_att_schedules','view_att_holidays','add_att_holidays','edit_att_holidays','deactivate_att_holidays','view_att_leaves','add_att_leaves','edit_att_leaves','deactivate_att_leaves'],
            'attendanceConfigMenu' => ['view_att_devices','add_att_devices','edit_att_devices','deactivate_att_devices','view_att_enrolments','add_att_enrolments','edit_att_enrolments','deactivate_att_enrolments','view_att_schedules','add_att_schedules','edit_att_schedules','deactivate_att_schedules','view_att_holidays','add_att_holidays','edit_att_holidays','deactivate_att_holidays','view_att_leaves','add_att_leaves','edit_att_leaves','deactivate_att_leaves'],
            'helpDeskTicketsMenu' => ['view_ticket','create_ticket'],
            'taskManagementMenu' => [
                'view_task_reports','download_own_departmental_report','download_all_departmental_report','view_budget_progress','lock_unlock_budget','view_task_creation_progress','view_task_reporting_progress','view_departmental_ceiling','update_departmental_ceiling','view_budget_deadline','update_budget_deadline','view_tasks_dashboard','manage_tasks','view_targets','manage_targets','view_activities','manage_activities','view_activity','create_activity','update_activity','delete_activity','view_budget','view_budget_tasks','manage_budget_tasks','manage_financial_year','manage_cashflow','view_tasks_month','update_tasks_month','view_cashflow_month','update_cashflow_month','view_cashflow','update_cashflow',
                'create_fund_requests','view_fund_requests','edit_fund_request','delete_fund_requests','submit_fund_requests_to_hos','view_fund_requests_awaiting_review','review_fund_requests','return_fund_requests_to_budget_officer','forward_reviewed_fund_request_to_aas_pc','view_fund_requests_awaiting_analysis','analyze_fund_requests','return_fund_requests_to_hos','forward_analyzed_fund_requests_to_ras','view_fund_requests_pending_approval','approve_fund_requests','return_fund_requests_to_aas_pc','forward_approved_fund_requests_to_ca','view_approved_fund_requests_for_payment','update_payment_details','complete_fund_request_process',
                'create_implementation_report','view_implementation_report','edit_implementation_report','submit_implementation_report_to_hos','view_implementation_report_awaiting_review','review_implementation_report','return_implementation_report_to_budget_officer','forward_reviewed_implementation_report_to_aas_pc','view_implementation_report_awaiting_analysis','analyze_implementation_report','return_implementation_report_to_hos','forward_analyzed_implementation_report_to_ras','view_implementation_report_pending_approval','approve_implementation_report','return_implementation_report_to_aas_pc'
            ],
            'tasksCreationMenu' => ['create_fund_requests','view_fund_requests','edit_fund_request','delete_fund_requests','submit_fund_requests_to_hos','view_fund_requests_awaiting_review','review_fund_requests','return_fund_requests_to_budget_officer','forward_reviewed_fund_request_to_aas_pc','view_fund_requests_awaiting_analysis','analyze_fund_requests','return_fund_requests_to_hos','forward_analyzed_fund_requests_to_ras','view_fund_requests_pending_approval','approve_fund_requests','return_fund_requests_to_aas_pc','forward_approved_fund_requests_to_ca','view_approved_fund_requests_for_payment','update_payment_details','complete_fund_request_process'],
            'implementationReportsMenu' => ['create_implementation_report','view_implementation_report','edit_implementation_report','submit_implementation_report_to_hos','view_implementation_report_awaiting_review','review_implementation_report','return_implementation_report_to_budget_officer','forward_reviewed_implementation_report_to_aas_pc','view_implementation_report_awaiting_analysis','analyze_implementation_report','return_implementation_report_to_hos','forward_analyzed_implementation_report_to_ras','view_implementation_report_pending_approval','approve_implementation_report','return_implementation_report_to_aas_pc'],
            'planningBudgetingMenu' => ['view_targets','manage_targets','create_target','update_target','delete_target','view_activity','create_activity','update_activity','delete_activity','view_activities','manage_activities','view_budget','view_budget_tasks','manage_budget_tasks'],
            'progressMonitoringMenu' => ['view_budget_progress','lock_unlock_budget','view_task_creation_progress','view_task_reporting_progress','view_departmental_budget_utilisation','view_all_departmental_budgets'],
            'tasksmisConfigurationsMenu' => ['view_departmental_ceiling','update_departmental_ceiling','view_budget_deadline','update_budget_deadline','view_tasks_month','update_tasks_month','view_cashflow_month','update_cashflow_month','view_cashflow','update_cashflow'],
            'staffPermissionsMenu' => ['request_sick_sheet','view_own_sick_sheets','upload_sick_sheet_form','cancel_sick_sheet_request','view_sick_sheet_requests','authorize_sick_sheet','reject_sick_sheet','view_returned_sick_sheet_forms','record_excuse_duty','view_sick_sheet_register','export_sick_sheet_register','report_emergency_treatment','record_emergency_treatment','view_section_light_duty','request_official_permission','approve_staff_official_permission_hos','approve_hos_official_permission_ras','view_official_permission_register','export_official_permission_register'],
            'officialPermissionMenu' => ['request_official_permission','approve_staff_official_permission_hos','approve_hos_official_permission_ras','view_official_permission_register','export_official_permission_register'],
            'sicksheetMenu' => ['request_sick_sheet','view_own_sick_sheets','upload_sick_sheet_form','cancel_sick_sheet_request','view_sick_sheet_requests','authorize_sick_sheet','reject_sick_sheet','view_returned_sick_sheet_forms','record_excuse_duty','view_sick_sheet_register','export_sick_sheet_register','report_emergency_treatment','record_emergency_treatment','view_section_light_duty'],
            'settingsMenu' => ['view_financial_years','add_financial_years','edit_financial_years','activate_financial_years','view_employees','add_employees','edit_employees','deactivate_employees','manage_users','manage_roles','manage_role_permissions','manage_organization','manage_system_configuration','view_audit_logs','manage_security_policies']
        ];
        return user_can_any($groups[$group] ?? []);
    }
    $basename = basename($path);
    // The Staff Permissions dashboard opens for anyone who sees any Staff Permissions page.
    if ($basename === 'staff-permissions-dashboard.php') return nav_href_allowed('#staffPermissionsMenu');
    // Ticket status sub-submenus require the permission for that exact status, not merely any ticket permission.
    if ($basename === 'tickets.php') {
        $status = (string)($query['status'] ?? 'All Tickets');
        try {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id AND rp.is_active=1 JOIN permissions p ON p.id=rp.permission_id AND p.is_active=1 JOIN menus m ON m.id=p.menu_id JOIN submenus sm ON sm.id=p.submenu_id LEFT JOIN sub_submenus ss ON ss.id=p.sub_submenu_id WHERE ur.user_id=? AND ur.is_active=1 AND m.menu='Helpdesk' AND sm.submenu='Tickets' AND p.permission_name='view_ticket' AND (ss.sub_submenu=? OR (?='All Tickets' AND ss.sub_submenu='All Tickets'))");
            $stmt->execute([current_user_id(), $status, $status]);
            return (int)$stmt->fetchColumn() > 0;
        } catch (Throwable $e) { return false; }
    }
    if (!isset($map[$basename])) return false;
    return user_can_any($map[$basename]);
}

function require_permission(string $permissionName, ?int $menuId = null, ?int $submenuId = null, ?int $subSubmenuId = null): void {
    require_login();
    if (!user_can($permissionName, $menuId, $submenuId, $subSubmenuId)) {
        http_response_code(403);
        redirect('access-denied.php');
    }
}

function write_audit_log(string $eventType, string $description, ?int $targetUserId = null): void {
    global $pdo;
    try {
        $stmt = $pdo->prepare('INSERT INTO audit_logs(user_id,target_user_id,event_type,description,ip_address,user_agent) VALUES(?,?,?,?,?,?)');
        $stmt->execute([current_user_id(), $targetUserId, mb_substr($eventType, 0, 100), mb_substr($description, 0, 1000), mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    } catch (Throwable $e) { /* Audit logging must not interrupt the primary action during migration. */ }
}

/**
 * "Normal User" scope: a signed-in user whose ONLY help-desk standing is the Normal User role (no manager / agent / admin role).
 * Such a user sees, reports on and downloads from his/her OWN tickets only (tickets.requester_id = users.employee_id).
 */
function hd_ticket_scope(): string {
    static $cache = [];
    $uid = (int)(current_user_id() ?? 0);
    if ($uid < 1) return 'own';
    if (!isset($cache[$uid])) {
        $roles = array_merge([(string)(auth_user()['role'] ?? '')], user_role_names($uid));
        // Only the Help Desk Manager/HICT sees every ticket (and the Internal Auditor, read-only: no update permission).
        // A Helpdesk Agent sees the tickets assigned to him/her plus the ones he/she raised.
        // Everyone else (Normal User, System Administrator without a help desk role, ...) sees only the tickets he/she requested.
        $cache[$uid] = array_intersect($roles, ['Help Desk Manager/HICT', 'HICT', 'HICT Officer', 'Internal Auditor']) ? 'all'
            : (in_array('Helpdesk Agent', $roles, true) ? 'agent' : 'own');
    }
    return $cache[$uid];
}

function hd_requester_scope(): bool {
    return hd_ticket_scope() === 'own';
}

/** employees.id of the signed-in user (0 when unknown). */
function hd_my_employee_id(): int {
    global $pdo;
    static $cache = [];
    $uid = (int)(current_user_id() ?? 0);
    if ($uid < 1) return 0;
    if (!isset($cache[$uid])) {
        try { $st = $pdo->prepare('SELECT employee_id FROM users WHERE id=?'); $st->execute([$uid]); $cache[$uid] = (int)$st->fetchColumn(); }
        catch (Throwable $e) { $cache[$uid] = 0; }
    }
    return $cache[$uid];
}

function ticket_number(PDO $pdo): string {
    $year = date('Y');
    $prefix = "HD-{$year}-";
    $stmt = $pdo->prepare("SELECT ticket_number FROM hd_tickets WHERE ticket_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$prefix . '%']);
    $last = $stmt->fetchColumn();
    $next = $last ? ((int)substr((string)$last, -5) + 1) : 1;
    return $prefix . str_pad((string)$next, 5, '0', STR_PAD_LEFT);
}

function current_user_id(): ?int {
    return isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
}


/* ---------- Tasks Month deadline (tasksmis_month.task_deadline) ---------- */
if (!function_exists('task_deadline_status')) {
    /** Compare "now" (app timezone) with a deadline datetime string. */
    function task_deadline_status(?string $deadlineValue): array {
        if ($deadlineValue === null || trim($deadlineValue) === '') return ['configured' => false, 'passed' => true, 'deadline' => null, 'seconds_left' => 0, 'label' => ''];
        $deadline = new DateTimeImmutable($deadlineValue);
        $now = new DateTimeImmutable('now');
        $left = $deadline->getTimestamp() - $now->getTimestamp();
        return ['configured' => true, 'passed' => $left <= 0, 'deadline' => $deadline, 'seconds_left' => max(0, $left), 'label' => $deadline->format('l, d F Y \a\t H:i:s')];
    }
    /**
     * Server-side guard used by every code path that creates, edits or submits a fund request.
     * Throws once the deadline configured for that task month/year is reached (or when none is configured).
     */
    function task_deadline_assert_open(PDO $pdo, int $month, int $year): void {
        $q = $pdo->prepare('SELECT task_deadline FROM tasksmis_month WHERE `month`=? AND `year`=? ORDER BY id DESC LIMIT 1');
        $q->execute([$month, $year]);
        $value = $q->fetchColumn();
        $monthLabel = date('F', mktime(0, 0, 0, max(1, min(12, $month)), 1)) . ', ' . $year;
        if ($value === false) throw new RuntimeException('No task deadline is configured for ' . $monthLabel . '. Fund requests cannot be created or submitted for this task month.');
        $status = task_deadline_status((string)$value);
        if ($status['passed']) throw new RuntimeException('The deadline for creating and submitting tasks for ' . $monthLabel . ' passed on ' . $status['label'] . '. No new tasks can be created, edited or submitted for this task month and year.');
    }
}

/* ---------- Request workflow statuses (tasksmis_request_statuses) ----------
 * Draft -> Under Review -> Reviewed . to forward -> Under Analysis -> Analyzed . to forward
 *       -> Pending Approval -> Approved . to forward -> Under Payment -> Paid
 * The "· to forward" statuses are the SAVED decisions (Save Review / Save Analysis / Save Approval).
 * Stage reached: HoS/HoU >= 2, AAS PC >= 4, RAS >= 6, Chief Accountant / implementation >= 8.
 */
if (!defined('TASK_ST_DRAFT')) {
    define('TASK_ST_DRAFT', 1);              // Budget Officer
    define('TASK_ST_UNDER_REVIEW', 2);       // HoS/HoU
    define('TASK_ST_REVIEWED', 3);           // HoS/HoU  - review saved, not yet forwarded to AAS PC
    define('TASK_ST_UNDER_ANALYSIS', 4);     // AAS PC
    define('TASK_ST_ANALYSED', 5);           // AAS PC   - analysis saved, not yet forwarded to RAS
    define('TASK_ST_PENDING_APPROVAL', 6);   // RAS
    define('TASK_ST_APPROVED', 7);           // RAS      - approval saved, not yet forwarded to the Chief Accountant
    define('TASK_ST_UNDER_PAYMENT', 8);      // Chief Accountant, Budget Officer (implementation reporting starts here)
    define('TASK_ST_PAID', 9);               // Budget Officer
}

/* ---------- Implementation report statuses (tasksmis_imp_statuses) ----------
 * Draft -> Under Review -> Reviewed . to forward -> Under Analysis -> Analyzed . to forward -> Pending Approval -> Approved
 * The ids follow the workflow order (database/migration_imp_status_order.sql), like tasksmis_request_statuses.
 * Still use imp_stage_rank() to compare positions, so the code never depends on the numbers themselves.
 */
if (!defined('IMP_ST_DRAFT')) {
    define('IMP_ST_DRAFT', 1);             // Budget Officer
    define('IMP_ST_UNDER_REVIEW', 2);      // HoS/HoU
    define('IMP_ST_REVIEWED', 3);          // HoS/HoU - review saved, not yet forwarded to AAS PC
    define('IMP_ST_UNDER_ANALYSIS', 4);    // AAS PC
    define('IMP_ST_ANALYSED', 5);          // AAS PC  - analysis saved, not yet forwarded to RAS
    define('IMP_ST_PENDING_APPROVAL', 6);  // RAS
    define('IMP_ST_APPROVED', 7);          // RAS (final)
}
/** Position of an implementation status in the workflow: 0 Draft ... 6 Approved. */
function imp_stage_rank(int $statusId): int {
    return [IMP_ST_DRAFT => 0, IMP_ST_UNDER_REVIEW => 1, IMP_ST_REVIEWED => 2, IMP_ST_UNDER_ANALYSIS => 3, IMP_ST_ANALYSED => 4, IMP_ST_PENDING_APPROVAL => 5, IMP_ST_APPROVED => 6][$statusId] ?? 0;
}

/* ---------- Summary-card alert colours ---------- */
if (!function_exists('fund_card_state')) {
    /** none (nothing to do) / danger (nothing done yet) / warning (partly done) / success (all done). */
    function fund_card_state(float $done, float $total, array $labels): array {
        if ($total <= 0.0001) return ['class' => 'fund-muted', 'icon' => 'minus-circle', 'label' => (string)($labels['none'] ?? '')];
        if ($done <= 0.0001) return ['class' => 'fund-danger', 'icon' => 'exclamation-circle', 'label' => (string)($labels['danger'] ?? '')];
        if ($done + 0.0001 < $total) return ['class' => 'fund-warning', 'icon' => 'exclamation-triangle', 'label' => (string)($labels['warning'] ?? '')];
        return ['class' => 'fund-success', 'icon' => 'check-circle', 'label' => (string)($labels['success'] ?? '')];
    }
    function fund_state_badge(array $state): string {
        return '<em class="fund-state"><i class="fa fa-' . $state['icon'] . '" aria-hidden="true"></i>' . htmlspecialchars((string)$state['label'], ENT_QUOTES, 'UTF-8') . '</em>';
    }
}

/* ---------- Implementation reports that have not yet reached the RAS level ---------- */
if (!function_exists('implementation_pending_reports')) {
    /**
     * Approved tasks (forwarded to the Chief Accountant) of a department whose implementation report has not yet reached RAS.
     * Reached RAS = Pending Approval or Approved. Earlier stages (not started, Draft, Under Review, Reviewed . to forward,
     * Under Analysis, Analyzed . to forward) still block task creation.
     */
    function implementation_pending_reports(PDO $pdo, int $departmentId): array {
        if ($departmentId < 1) return [];
        $stages = [0 => ['Not started', 'Budget Officer'], IMP_ST_DRAFT => ['Draft', 'Budget Officer'], IMP_ST_UNDER_REVIEW => ['Under Review', 'HoS/HoU'], IMP_ST_REVIEWED => ['Reviewed . to forward', 'HoS/HoU'], IMP_ST_UNDER_ANALYSIS => ['Under Analysis', 'AAS PC'], IMP_ST_ANALYSED => ['Analyzed . to forward', 'AAS PC']];
        try {
            $q = $pdo->prepare('SELECT t.task_code, MIN(t.task) AS task, MIN(t.month) AS m, MIN(t.year) AS y, rep.id AS report_id, rep.status_id FROM tasksmis_tasks t LEFT JOIN tasksmis_implementation_reports rep ON rep.task_code=t.task_code WHERE t.department=? AND t.request_status>=8 GROUP BY t.task_code, rep.id, rep.status_id ORDER BY MIN(t.weekstart), t.task_code');
            $q->execute([$departmentId]);
            $out = [];
            foreach ($q->fetchAll() as $r) {
                $stage = !empty($r['report_id']) ? (int)$r['status_id'] : 0;
                if (in_array($stage, [IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED], true)) continue;   // reached RAS
                $out[] = ['task_code' => (string)$r['task_code'], 'task' => (string)$r['task'], 'month' => (int)$r['m'], 'year' => (int)$r['y'], 'stage' => $stage, 'stage_label' => $stages[$stage][0] ?? 'Pending', 'owner' => $stages[$stage][1] ?? ''];
            }
            return $out;
        } catch (Throwable $e) { return []; }   // tables not installed yet
    }
    /** Server-side guard for creating tasks. */
    function task_creation_assert_no_pending_implementation(PDO $pdo, int $departmentId): void {
        $pending = implementation_pending_reports($pdo, $departmentId);
        if ($pending) throw new RuntimeException('Task creation is blocked: your department has ' . count($pending) . ' implementation report(s) that have not yet reached the RAS level. Complete and forward them first.');
    }
}


/* ======================================================================
 * Password policy + Argon2id hashing (registration, change, reset, login rehash)
 * ====================================================================== */

/** Argon2id parameters (OWASP-aligned: 64 MiB memory, 4 iterations, 1 lane). */
function primis_argon2_options(): array {
    return ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];
}

/** Hash a password with Argon2id. Never silently falls back to a weaker algorithm. */
function primis_hash_password(string $password): string {
    if (!defined('PASSWORD_ARGON2ID')) {
        throw new RuntimeException('This PHP build does not support Argon2id. Enable Argon2 (PHP 7.3+ with libargon2 or sodium) to continue.');
    }
    $hash = password_hash($password, PASSWORD_ARGON2ID, primis_argon2_options());
    if (!is_string($hash) || $hash === '') throw new RuntimeException('Could not hash the password securely.');
    return $hash;
}

/** True when a stored hash is not Argon2id with the current parameters (e.g. a legacy bcrypt hash). */
function primis_password_needs_rehash(string $hash): bool {
    return defined('PASSWORD_ARGON2ID') && password_needs_rehash($hash, PASSWORD_ARGON2ID, primis_argon2_options());
}

/** Password rules; the same five rules drive the on-screen strength meter. Returns the list of unmet rules. */
function primis_password_rule_failures(string $password): array {
    $f = [];
    if (mb_strlen($password) < 12) $f[] = 'at least 12 characters';
    if (!preg_match('/[A-Z]/', $password)) $f[] = 'one uppercase letter';
    if (!preg_match('/[a-z]/', $password)) $f[] = 'one lowercase letter';
    if (!preg_match('/[0-9]/', $password)) $f[] = 'one number';
    if (!preg_match('/[^A-Za-z0-9]/', $password)) $f[] = 'one special character';
    return $f;
}

/** Error text for a password that breaks the policy, or null when it is acceptable. */
function primis_password_policy_error(string $password): ?string {
    $f = primis_password_rule_failures($password);
    return $f ? 'The password must contain ' . implode(', ', $f) . '.' : null;
}

/**
 * Top-bar module label for a page: the name of the top-level sidebar menu (Help Desk, Attendance,
 * Tasks Management, Settings, ...) that holds a link to the page. It is read from the sidebar's source in
 * includes/header.php, so it does not depend on which links the signed-in user may see, and a page added
 * to the sidebar gets the right label automatically. The Dashboard and pages that are not in the sidebar
 * (Profile, Change Password, Access Denied, ...) show "PRIMIS".
 */
function primis_sidebar_section(string $page): string {
    static $nav = null;
    if ($nav === null) {
        $src = (string)@file_get_contents(__DIR__ . '/header.php');
        $a = strpos($src, 'class="sidebar-nav"'); $b = $a === false ? false : strpos($src, '</nav>', $a);
        $nav = ($a !== false && $b !== false) ? substr($src, $a, $b - $a) : '';
    }
    // the page's own link, else a menu's "keep open on these pages" list that names it (e.g. budget-details.php)
    if ($page === '' || (!preg_match('/href="' . preg_quote($page, '/') . '(?:[?#"])/', $nav, $hit, PREG_OFFSET_CAPTURE)
        && !preg_match("/'" . preg_quote($page, '/') . "'/", $nav, $hit, PREG_OFFSET_CAPTURE))) return 'PRIMIS';
    $label = 'PRIMIS';
    // top-level menu items: class "sidebar-link d-flex ..." (submenus are "sidebar-link sidebar-submenu ...");
    // they follow each other, so the last one before the page's link is the menu that holds it
    preg_match_all('/class="sidebar-link d-flex(?![^"]{0,80}sidebar-submenu)/', $nav, $tops, PREG_OFFSET_CAPTURE);
    foreach ($tops[0] as $t) {
        if ($t[1] > $hit[0][1]) break;
        if (preg_match('/<span>\s*([^<]+?)\s*<\/span>/', $nav, $lm, 0, $t[1])) $label = html_entity_decode($lm[1], ENT_QUOTES, 'UTF-8');
    }
    return $label === 'Dashboard' ? 'PRIMIS' : mb_strtoupper($label);
}

require_once __DIR__ . '/helpdesk_mail.php';
require_once __DIR__ . '/helpdesk_sms.php';
