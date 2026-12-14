<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php'; require_once __DIR__ . '/../includes/password_ui.php'; require_once __DIR__ . '/../includes/settings_employees.php'; require_once __DIR__ . '/../includes/settings_financial_years.php'; require_once __DIR__ . '/../includes/settings_titles.php'; require_once __DIR__ . '/../includes/settings_departments.php'; require_once __DIR__ . '/../includes/settings_offices.php'; require_once __DIR__ . '/../includes/settings_workstations.php'; require_login();

// Super Administrator and System Administrator open Settings; within it each tab and action is decided by permissions.
$isSettingsAdmin = primis_is_admin();
$isSuperAdmin = primis_is_super_admin();
$empAction = in_array((string)($_POST['action'] ?? ''), ['save_employee', 'toggle_employee'], true);
$fyAction = in_array((string)($_POST['action'] ?? ''), ['save_fy', 'toggle_fy'], true);
// Employee management is governed by its own permissions, so it is also open to non-administrators who were granted them.
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
// Non-admins: GET only the employees tab; POST only the two employee actions (every other action stays administrator-only).
$reqTab = (string)($_GET['tab'] ?? '');
$employeeOnly = !$isSettingsAdmin && (
    (user_can_any(EMP_PERMS) && ($isPost ? $empAction : $reqTab === 'employees')) ||
    (user_can_any(FY_PERMS) && ($isPost ? $fyAction : $reqTab === 'financial_years'))
);
if (!$isSettingsAdmin && !$employeeOnly) {
    http_response_code(403);
    require __DIR__ . '/access-denied.php';
    exit;
}
$tab = (string)($_GET['tab'] ?? 'users');
$allowedTabs = ['users','employees','financial_years','titles','departments','offices','workstations','roles','role_permissions','configuration','audit'];
if ($tab === 'user_roles') $tab = 'users';
// only the tabs this user's permissions open (the same rule as the Settings menu): e.g. Roles and the Permission Matrix
// are for the Super Administrator only
$allowedTabs = array_values(array_filter($allowedTabs, static fn(string $t): bool => nav_href_allowed('settings.php?tab=' . $t)
    && ($isSettingsAdmin || in_array($t, ['employees', 'financial_years'], true))));   // 'audit' opens for the Super Administrator only (nav_href_allowed)   // non-administrators: only what their permissions grant there
if (!in_array($tab, $allowedTabs, true)) $tab = $allowedTabs[0] ?? 'users';
if (!$allowedTabs) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$settingsPageTitles = ['users'=>'Users','employees'=>'Employees','financial_years'=>'Financial Years','titles'=>'Titles','departments'=>'Departments','offices'=>'Office Locations','workstations'=>'Work Stations','roles'=>'Roles','role_permissions'=>'Permission Matrix','configuration'=>'System Configuration','audit'=>'Security & Audit'];
$title = $settingsPageTitles[$tab] ?? 'Users';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        // Each action needs its permission: user accounts -> manage_users; roles -> manage_roles; matrix -> manage_role_permissions
        // (the System Administrator no longer has the last two). The reference-data handlers check their own permission.
        $userActions = ['save_user', 'toggle_user', 'toggle_lock', 'reset_password', 'assign_role', 'remove_assignment'];
        $needs = array_fill_keys($userActions, 'manage_users') + ['save_role' => 'manage_roles', 'toggle_role' => 'manage_roles', 'save_matrix' => 'manage_role_permissions'];
        if (isset($needs[$action]) && !user_can($needs[$action])) throw new RuntimeException('You do not have permission to do this.');
        if (in_array($action, ['save_passport', 'save_signature'], true) && !$isSettingsAdmin) throw new RuntimeException('Only an administrator can upload photos and signatures.');
        // Administrator accounts (Super or System Administrator) are managed only by a Super Administrator.
        if (in_array($action, $userActions, true) && !$isSuperAdmin) {
            $targetUser = (int)($_POST['user_id'] ?? 0);
            if ($action === 'remove_assignment') { $q = $pdo->prepare('SELECT user_id FROM user_roles WHERE id=?'); $q->execute([(int)($_POST['assignment_id'] ?? 0)]); $targetUser = (int)$q->fetchColumn(); }
            // a System Administrator never promotes himself/herself (nor changes his/her own roles)
            if ($targetUser > 0 && $targetUser === (int)current_user_id()) {
                write_audit_log('user_role.self_change_blocked', 'Blocked an attempt to change own roles (' . $action . ') by a non-Super Administrator', $targetUser);
                throw new RuntimeException('You cannot change your own roles. Only a Super Administrator can give the Super Administrator role.');
            }
            if ($targetUser > 0 && primis_is_admin($targetUser)) throw new RuntimeException('Only a Super Administrator can manage an administrator account.');
            if ($action === 'assign_role') {
                // every field the assignment below reads: role_ids[] and the older single role_id
                $want = array_values(array_filter(array_map('intval', array_merge((array)($_POST['role_ids'] ?? []), [$_POST['role_id'] ?? 0])), static fn($v) => $v > 0));
                if ($want) { $in = implode(',', array_fill(0, count($want), '?')); $q = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE id IN ($in) AND role IN ('" . implode("','", ADMIN_ROLES) . "')"); $q->execute($want);
                    if ((int)$q->fetchColumn() > 0) throw new RuntimeException('Only a Super Administrator can give the Super Administrator or System Administrator role.'); }
            }
        }
        if (in_array($action, ['save_fy', 'toggle_fy'], true)) {
            redirect(settings_fy_handle($pdo, $action, $_POST));
        } elseif (in_array($action, ['save_title', 'toggle_title'], true)) {
            redirect(settings_title_handle($pdo, $action, $_POST));
        } elseif (in_array($action, ['save_department', 'toggle_department'], true)) {
            redirect(settings_department_handle($pdo, $action, $_POST));
        } elseif (in_array($action, ['save_office', 'toggle_office'], true)) {
            redirect(settings_office_handle($pdo, $action, $_POST));
        } elseif (in_array($action, ['save_workstation', 'toggle_workstation'], true)) {
            redirect(settings_workstation_handle($pdo, $action, $_POST));
        } elseif (in_array($action, ['save_employee', 'toggle_employee'], true)) {
            redirect(settings_employee_handle($pdo, $action, $_POST, (int)(current_user_id() ?? 0)));
        } elseif ($action === 'save_user') {
            // The username is always the employee's check number (unique and required on employees); it is never typed.
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($userId > 0) {   // "Use check number as username" for an account that still has an old username
                $stmt = $pdo->prepare('SELECT u.username, e.check_no FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?'); $stmt->execute([$userId]);
                $acct = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$acct) throw new RuntimeException('Selected user account does not exist.');
                $username = trim((string)$acct['check_no']);
                if ($username === '') throw new RuntimeException('This employee has no check number.');
                if ($acct['username'] !== $username) {
                    $usernameCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=? AND id<>?');
                    $usernameCheck->execute([$username, $userId]);
                    if ((int)$usernameCheck->fetchColumn() > 0) throw new RuntimeException('Another account already uses check number ' . $username . ' as its username.');
                    // a new username signs the account out everywhere (auth_version)
                    $pdo->prepare('UPDATE users SET username=?, auth_version=auth_version+1 WHERE id=?')->execute([$username, $userId]);
                    write_audit_log('user.username_changed', 'Username for user ID '.$userId.' changed from '.$acct['username'].' to check number '.$username, $userId);
                }
                redirect('settings.php?tab=users&saved=1');
            }
            $employeeId = (int)($_POST['employee_id'] ?? 0);
            $password = (string)($_POST['password'] ?? '');
            if ($employeeId < 1) throw new RuntimeException('Select an employee.');
            if ($pwErr = primis_password_policy_error($password)) throw new RuntimeException($pwErr);
            $stmt = $pdo->prepare('SELECT check_no FROM employees WHERE id=?'); $stmt->execute([$employeeId]);
            $username = $stmt->fetchColumn();
            if ($username === false) throw new RuntimeException('Selected employee does not exist.');
            $username = trim((string)$username);
            if ($username === '') throw new RuntimeException('This employee has no check number.');
            $usernameCheck = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=?');
            $usernameCheck->execute([$username]);
            if ((int)$usernameCheck->fetchColumn() > 0) throw new RuntimeException('Another account already uses check number ' . $username . ' as its username.');
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE employee_id=?'); $stmt->execute([$employeeId]);
            if ((int)$stmt->fetchColumn() > 0) throw new RuntimeException('This employee already has a user account.');
            $stmt = $pdo->prepare('INSERT INTO users(employee_id,username,password,must_change_password,is_active) VALUES(?,?,?,?,1)');
            $stmt->execute([$employeeId, $username, primis_hash_password($password), 1]);
            $userId = (int)$pdo->lastInsertId();
            // RBAC: every person holds Normal User (personal self-service); job roles are added on top
            $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_active) SELECT ?, id, 1 FROM roles WHERE role='Normal User' AND is_active=1 ON DUPLICATE KEY UPDATE is_active=1")->execute([$userId]);
            write_audit_log('user.created', 'Created user account '.$username.' with the Normal User role; add the job role(s) from Update User.', $userId);
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'save_passport') {   // only the System Administrator uploads it (blocked above for anyone else)
            redirect(settings_employee_passport($pdo, (int)($_POST['employee_id'] ?? 0), $_FILES['passport'] ?? null));
        } elseif ($action === 'save_signature') {   // the signature printed on official forms: only the System Administrator uploads it (blocked above for anyone else)
            require_once __DIR__ . '/../includes/official_permission.php';
            $stmt = $pdo->prepare('SELECT e.check_no, u.id AS user_id FROM employees e LEFT JOIN users u ON u.employee_id=e.id WHERE e.id=?'); $stmt->execute([(int)($_POST['employee_id'] ?? 0)]); $sigEmp = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sigEmp) throw new RuntimeException('Employee not found.');
            if (!$sigEmp['user_id']) throw new RuntimeException('This employee has no user account yet. Create the account in Users first: the signature belongs to the account that signs.');
            op_store_signature((int)$sigEmp['user_id'], $_FILES['signature'] ?? null);
            write_audit_log('employee.signature_uploaded', 'Uploaded the signature of employee ' . $sigEmp['check_no'], (int)$sigEmp['user_id']);
            redirect('settings.php?tab=employees&saved=signature');
        } elseif ($action === 'toggle_user') {
            $userId=(int)($_POST['user_id'] ?? 0);
            if ($userId === current_user_id()) throw new RuntimeException('You cannot deactivate your own account.');
            $stmt=$pdo->prepare('UPDATE users SET is_active=IF(is_active=1,0,1), auth_version=auth_version+1 WHERE id=?'); $stmt->execute([$userId]);
            write_audit_log('user.status_changed','Changed active status for user ID '.$userId,$userId);
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'toggle_lock') {
            $userId=(int)($_POST['user_id'] ?? 0);
            if ($userId === current_user_id()) throw new RuntimeException('You cannot lock your own account.');
            $stmt=$pdo->prepare('UPDATE users SET lock_status=IF(lock_status=1,2,1), auth_version=auth_version+1 WHERE id=?'); $stmt->execute([$userId]);
            write_audit_log('user.lock_status_changed','Changed lock status for user ID '.$userId,$userId);
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'reset_password') {
            $userId=(int)($_POST['user_id'] ?? 0); $password=(string)($_POST['new_password'] ?? '');
            if ($pwErr = primis_password_policy_error($password)) throw new RuntimeException($pwErr);
            $stmt=$pdo->prepare('UPDATE users SET password=?,must_change_password=1,password_changed_at=NULL,password_expires_at=NULL,auth_version=auth_version+1 WHERE id=?'); $stmt->execute([primis_hash_password($password),$userId]);
            write_audit_log('user.password_reset','Reset password for user ID '.$userId,$userId);
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'assign_role') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $roleIds = $_POST['role_ids'] ?? [];
            if (!is_array($roleIds)) $roleIds = [$roleIds];
            if (!$roleIds && !empty($_POST['role_id'])) $roleIds = [$_POST['role_id']];
            $roleIds = array_values(array_unique(array_filter(array_map('intval', $roleIds), static fn($id) => $id > 0)));
            if ($userId < 1 || !$roleIds) throw new RuntimeException('A user must have at least one role selected.');
            $check=$pdo->prepare('SELECT COUNT(*) FROM users WHERE id=?'); $check->execute([$userId]);
            if (!(int)$check->fetchColumn()) throw new RuntimeException('Selected user does not exist.');
            $placeholders = implode(',', array_fill(0, count($roleIds), '?'));
            $check=$pdo->prepare("SELECT id FROM roles WHERE is_active=1 AND id IN ($placeholders)"); $check->execute($roleIds);
            $validRoleIds = array_map('intval', $check->fetchAll(PDO::FETCH_COLUMN));
            if (count($validRoleIds) !== count($roleIds)) throw new RuntimeException('One or more selected roles are unavailable. Refresh the page and try again.');
            // RBAC: Normal User (personal self-service) is always kept
            $nuId = (int)$pdo->query("SELECT id FROM roles WHERE role='Normal User' AND is_active=1")->fetchColumn();
            if ($nuId > 0 && !in_array($nuId, $validRoleIds, true)) $validRoleIds[] = $nuId;
            // separation of duties: a conflicting pair needs a Super Administrator's explicit confirmation
            $in = implode(',', array_fill(0, count($validRoleIds), '?'));
            $nm = $pdo->prepare("SELECT role FROM roles WHERE id IN ($in)"); $nm->execute($validRoleIds);
            $sod = primis_sod_conflicts($nm->fetchAll(PDO::FETCH_COLUMN));
            if ($sod) {
                if (($_POST['sod_confirm'] ?? '') !== '1') throw new RuntimeException('Separation of duties: one person should not hold ' . implode(', ', $sod) . ' (one prepares or reviews what the other checks, approves or pays). Remove one of the roles, or tick the confirmation box and assign again.');
                if (!$isSuperAdmin) throw new RuntimeException('Only a Super Administrator can give conflicting roles (' . implode(', ', $sod) . ').');
                write_audit_log('user_role.sod_confirmed', 'Conflicting roles confirmed for user ID ' . $userId . ': ' . implode(', ', $sod), $userId);
            }
            $existingStmt=$pdo->prepare('SELECT ur.id,ur.role_id,r.role FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND ur.is_active=1');
            $existingStmt->execute([$userId]); $existingAssignments=$existingStmt->fetchAll(PDO::FETCH_ASSOC);
            $selectedLookup=array_fill_keys($validRoleIds,true);
            $toRemove=array_values(array_filter($existingAssignments, static fn($a)=>!isset($selectedLookup[(int)$a['role_id']])));
            if (!$validRoleIds) throw new RuntimeException('A user must have at least one role.');
            foreach ($toRemove as $assignment) {
                // there is always a Super Administrator: no one removes his/her own
                if ((int)$userId===current_user_id() && $assignment['role']===ROLE_SUPER_ADMIN) throw new RuntimeException('You cannot remove your own Super Administrator role.');
            }
            $pdo->beginTransaction();
            try {
                if ($toRemove) {
                    $remove=$pdo->prepare('UPDATE user_roles SET is_active=0 WHERE id=?');
                    foreach ($toRemove as $assignment) {
                        $remove->execute([(int)$assignment['id']]);
                        write_audit_log('user_role.removed','Removed role ID '.(int)$assignment['role_id'].' from user ID '.$userId,$userId);
                    }
                }
                $stmt = $pdo->prepare('INSERT INTO user_roles(user_id,role_id,is_active) VALUES(?,?,1) ON DUPLICATE KEY UPDATE is_active=1');
                foreach ($validRoleIds as $roleId) {
                    $stmt->execute([$userId, $roleId]);
                    if (!in_array($roleId, array_map(static fn($a)=>(int)$a['role_id'],$existingAssignments), true)) {
                        write_audit_log('user_role.assigned', 'Assigned role ID '.$roleId.' to user ID '.$userId, $userId);
                    }
                }
                $pdo->commit();
                $pdo->prepare('UPDATE users SET auth_version=auth_version+1 WHERE id=?')->execute([$userId]);
            } catch (Throwable $assignmentError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $assignmentError;
            }
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'remove_assignment') {
            $assignmentId = (int)($_POST['assignment_id'] ?? 0);
            $stmt=$pdo->prepare('SELECT ur.user_id,ur.role_id,r.role FROM user_roles ur JOIN roles r ON r.id=ur.role_id JOIN users u ON u.id=ur.user_id WHERE ur.id=? AND ur.is_active=1');
            $stmt->execute([$assignmentId]); $assignment=$stmt->fetch(PDO::FETCH_ASSOC);
            if (!$assignment) throw new RuntimeException('Active role assignment was not found.');
            if ($assignment['role'] === ROLE_SUPER_ADMIN && (int)$assignment['user_id'] === current_user_id()) throw new RuntimeException('You cannot remove your own Super Administrator role.');
            $activeRoleCount = $pdo->prepare('SELECT COUNT(*) FROM user_roles WHERE user_id=? AND is_active=1');
            $activeRoleCount->execute([(int)$assignment['user_id']]);
            if ((int)$activeRoleCount->fetchColumn() <= 1) throw new RuntimeException('Assign another role before removing this user’s last active role.');
            $stmt = $pdo->prepare('UPDATE user_roles SET is_active=0 WHERE id=?');
            $stmt->execute([$assignmentId]);
            $pdo->prepare('UPDATE users SET auth_version=auth_version+1 WHERE id=?')->execute([(int)$assignment['user_id']]);
            write_audit_log('user_role.removed', 'Removed role ID '.$assignment['role_id'].' from user ID '.$assignment['user_id'], (int)$assignment['user_id']);
            redirect('settings.php?tab=users&saved=1');
        } elseif ($action === 'save_role') {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['role'] ?? ''));
            $responsibilities = trim((string)($_POST['responsibilities'] ?? ''));
            if ($name === '') throw new RuntimeException('Role name is required.');
            if ($id > 0) {
                // the administrator roles are recognised by name: they keep it (their description can change)
                $cur = $pdo->prepare('SELECT role FROM roles WHERE id=?'); $cur->execute([$id]); $curName = (string)$cur->fetchColumn();
                if (in_array($curName, ADMIN_ROLES, true) && $name !== $curName) throw new RuntimeException('The ' . $curName . ' role cannot be renamed.');
                $stmt = $pdo->prepare('UPDATE roles SET role=?,responsibilities=? WHERE id=?');
                $stmt->execute([$name, $responsibilities, $id]);
                $pdo->prepare('UPDATE users u JOIN user_roles ur ON ur.user_id=u.id SET u.auth_version=u.auth_version+1 WHERE ur.role_id=?')->execute([$id]);
                write_audit_log('role.updated', 'Updated role: '.$name);
            } else {
                $stmt = $pdo->prepare('INSERT INTO roles(role,responsibilities,is_active) VALUES(?,?,1)');
                $stmt->execute([$name, $responsibilities]);
                write_audit_log('role.created', 'Created role: '.$name);
            }
            redirect('settings.php?tab=roles&saved=1');
        } elseif ($action === 'toggle_role') {
            $id = (int)($_POST['id'] ?? 0);
            $cur = $pdo->prepare('SELECT role FROM roles WHERE id=?'); $cur->execute([$id]); $curName = (string)$cur->fetchColumn();
            if (in_array($curName, ADMIN_ROLES, true)) throw new RuntimeException('The ' . $curName . ' role is protected and cannot be deactivated.');
            $stmt = $pdo->prepare('UPDATE roles SET is_active=IF(is_active=1,0,1) WHERE id=?');
            $stmt->execute([$id]);
            $pdo->prepare('UPDATE users u JOIN user_roles ur ON ur.user_id=u.id SET u.auth_version=u.auth_version+1 WHERE ur.role_id=?')->execute([$id]);
            write_audit_log('role.status_changed', 'Changed active status for role ID '.$id);
            redirect('settings.php?tab=roles&saved=1');
        } elseif ($action === 'save_matrix') {
            $roleId = (int)($_POST['role_id'] ?? 0);
            $roleCheck = $pdo->prepare('SELECT role FROM roles WHERE id=?');
            $roleCheck->execute([$roleId]);
            $roleLabel = (string)$roleCheck->fetchColumn();
            if (!$roleLabel) throw new RuntimeException('Select a valid role.');
            // the Super Administrator always keeps every Settings permission (so someone can always manage PRIMIS)
            $keepsAllSettings = ($roleLabel === ROLE_SUPER_ADMIN);
            $pdo->beginTransaction();
            $permissionIds = array_values(array_unique(array_filter(array_map('intval', $_POST['permission_ids'] ?? []), fn($v) => $v > 0)));
            if ($keepsAllSettings) {
                // Existing Settings permissions are protected from removal, while all other permissions remain editable.
                $protectedStmt = $pdo->prepare("SELECT rp.permission_id FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id JOIN menus m ON m.id=p.menu_id WHERE rp.role_id=? AND rp.is_active=1 AND m.menu='Settings'");
                $protectedStmt->execute([$roleId]);
                $protectedSettingsIds = array_map('intval', $protectedStmt->fetchAll(PDO::FETCH_COLUMN));
                $permissionIds = array_values(array_unique(array_merge($permissionIds, $protectedSettingsIds)));
            }
            $pdo->prepare('UPDATE role_permissions SET is_active=0 WHERE role_id=?'.($keepsAllSettings ? " AND permission_id NOT IN (SELECT id FROM permissions WHERE menu_id IN (SELECT id FROM menus WHERE menu='Settings'))" : ''))->execute([$roleId]);
            if (in_array($roleLabel, ['Help Desk Manager/HICT','HICT','HICT Officer'], true) && $permissionIds) {
                $placeholders = implode(',', array_fill(0, count($permissionIds), '?'));
                $guard = $pdo->prepare("SELECT COUNT(*) FROM permissions p JOIN sub_submenus ss ON ss.id=p.sub_submenu_id WHERE p.id IN ($placeholders) AND p.permission_name='update_ticket' AND ss.sub_submenu='Assigned'");
                $guard->execute($permissionIds);
                if ((int)$guard->fetchColumn() > 0) throw new RuntimeException('HICT may view Assigned tickets but must not be granted permission to update them.');
            }
            $upsert = $pdo->prepare('INSERT INTO role_permissions(role_id,permission_id,is_active) VALUES(?,?,1) ON DUPLICATE KEY UPDATE is_active=1');
            foreach ($permissionIds as $permissionId) $upsert->execute([$roleId, $permissionId]);
            $pdo->commit();
            $pdo->prepare('UPDATE users u JOIN user_roles ur ON ur.user_id=u.id SET u.auth_version=u.auth_version+1 WHERE ur.role_id=?')->execute([$roleId]);
            write_audit_log('role_permissions.updated', 'Updated permission matrix for role: '.$roleLabel);
            redirect('settings.php?tab=role_permissions&role_id='.$roleId.'&saved=1');
        } else {
            throw new RuntimeException('Unsupported operation.');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof PDOException && str_contains(strtolower($e->getMessage()), 'duplicate')
            ? 'A record with that name already exists.' : $e->getMessage();
    }
}
if (isset($_GET['saved'])) $message = 'Changes saved successfully.';

$roles = $pdo->query('SELECT id,role,responsibilities,is_active FROM roles ORDER BY role')->fetchAll();
$departments = $pdo->query('SELECT id,name FROM departments WHERE is_active=1 ORDER BY name')->fetchAll();
$offices = $pdo->query('SELECT id,office_no FROM office_locations WHERE is_active=1 ORDER BY office_no')->fetchAll();
$selectedRoleId = (int)($_GET['role_id'] ?? ($roles[0]['id'] ?? 0));
$selectedRole = null;
foreach ($roles as $r) if ((int)$r['id'] === $selectedRoleId) $selectedRole = $r;
$permissions = [];
$activePermissionIds = [];
$users = [];
$assignments = [];
$menus = [];
$submenus = [];
$logs = [];
try {
    $permissions = $pdo->query("SELECT p.id,p.permission_name,p.description,m.menu,s.submenu,ss.sub_submenu FROM permissions p JOIN menus m ON m.id=p.menu_id LEFT JOIN submenus s ON s.id=p.submenu_id LEFT JOIN sub_submenus ss ON ss.id=p.sub_submenu_id WHERE p.is_active=1 ORDER BY m.sort_order,s.sort_order,ss.sort_order,p.permission_name")->fetchAll();
    $stmt = $pdo->prepare('SELECT permission_id FROM role_permissions WHERE role_id=? AND is_active=1'); $stmt->execute([$selectedRoleId]);
    $activePermissionIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $users = $pdo->query("SELECT u.id,u.employee_id,u.username,u.is_active,u.lock_status,e.check_no,e.firstname,e.middlename,e.surname,CONCAT_WS(' ',e.firstname,e.middlename,e.surname) full_name,e.phone_number,e.email_address,e.department,e.office_location,d.name department_name,ol.office_no,(SELECT GROUP_CONCAT(r.role ORDER BY r.role SEPARATOR ', ') FROM user_roles ur JOIN roles r ON r.id=ur.role_id AND r.is_active=1 WHERE ur.user_id=u.id AND ur.is_active=1) AS assigned_roles FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department LEFT JOIN office_locations ol ON ol.id=e.office_location ORDER BY e.firstname,e.surname")->fetchAll();
    $availableEmployees = $pdo->query("SELECT e.id,e.check_no,CONCAT_WS(' ',e.firstname,e.middlename,e.surname) full_name FROM employees e WHERE e.is_active=1 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.id) ORDER BY e.firstname,e.surname")->fetchAll();
    $assignments = $pdo->query("SELECT ur.id,ur.user_id,ur.role_id,ur.is_active,u.username,r.role,CONCAT_WS(' ',e.firstname,e.middlename,e.surname) full_name,e.check_no FROM user_roles ur JOIN users u ON u.id=ur.user_id JOIN employees e ON e.id=u.employee_id JOIN roles r ON r.id=ur.role_id ORDER BY e.firstname,e.surname,r.role")->fetchAll();
    $menus = $pdo->query('SELECT m.menu,m.is_active,COUNT(DISTINCT s.id) submenu_count FROM menus m LEFT JOIN submenus s ON s.menu_id=m.id GROUP BY m.id ORDER BY m.sort_order')->fetchAll();
    $submenus = $pdo->query('SELECT m.menu,s.submenu,s.is_active FROM submenus s JOIN menus m ON m.id=s.menu_id ORDER BY m.sort_order,s.sort_order')->fetchAll();
    $logs = $pdo->query("SELECT a.*,COALESCE((SELECT CONCAT(CONCAT_WS(' ',ue.firstname,ue.surname),' (',u.username,')') FROM employees ue WHERE ue.id=u.employee_id),u.username) username FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 200")->fetchAll();
} catch (Throwable $e) {
    $error = $error ?: 'The complete primis database is not installed or its schema does not match this version. Back up your data and import database/primis.sql for a fresh installation.';
}
require __DIR__ . '/../includes/header.php';
?>
<?php if ($message): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-warning"><?= e($error) ?></div><?php endif; ?>
<div class="settings-tabs nav nav-pills mb-4" role="tablist">
<?php $tabIcons = ['users'=>'fa-users','employees'=>'fa-id-card','financial_years'=>'fa-calendar','titles'=>'fa-briefcase','departments'=>'fa-sitemap','offices'=>'fa-building-o','workstations'=>'fa-map-marker','roles'=>'fa-shield','role_permissions'=>'fa-th-list','configuration'=>'fa-sliders','audit'=>'fa-clipboard-list'];
foreach ($allowedTabs as $t): ?>
  <a class="nav-link <?= $tab===$t?'active':'' ?>" href="settings.php?tab=<?= e($t) ?>"><i class="fa <?= e($tabIcons[$t] ?? 'fa-cog') ?> me-1"></i> <?= e($settingsPageTitles[$t] ?? $t) ?></a>
<?php endforeach; ?>
</div>
<?php if ($tab==='users'): ?>
  <?php
    $rolesByUser=[];
    foreach ($users as $ux) $rolesByUser[(int)$ux['id']]=[];
    foreach ($assignments as $ax) if ((int)$ax['is_active']===1 && isset($rolesByUser[(int)$ax['user_id']])) $rolesByUser[(int)$ax['user_id']][]=['id'=>(int)$ax['id'],'role_id'=>(int)$ax['role_id'],'role'=>$ax['role']];
    $userModalData=[];
    foreach($users as $ux){$userModalData[(int)$ux['id']]=['id'=>(int)$ux['id'],'employee_id'=>(int)$ux['employee_id'],'full_name'=>$ux['full_name'],'check_no'=>$ux['check_no'],'username'=>$ux['username'],'phone_number'=>$ux['phone_number']??'','roles'=>$rolesByUser[(int)$ux['id']]??[]];}
  ?>
  <div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <div class="page-actions"><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#userModal" onclick="primisPrepareUserModal(null)"><i class="fa fa-plus me-1"></i> Add New User</button></div>
  </div>
    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisUserExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisUserExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisUserExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisUserExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisUserExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="userSearch" placeholder="Search" data-table-search="userTable"></div><div class="col-md-3"><select class="form-select" id="userStatusFilter"><option value="">All account statuses</option><option>Active</option><option>Inactive</option></select></div><div class="col-md-3"><select class="form-select" id="userLockFilter"><option value="">All lock statuses</option><option>Unlocked</option><option>Locked</option></select></div></div>
    <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="userTable"><thead><tr><th>S/No</th><th>Check Number</th><th>Full Name</th><th>Username</th><th>Roles Assigned</th><th>Active/Inactive</th><th>Locked/Unlocked</th><th>Action</th></tr></thead><tbody>
    <?php foreach($users as $index=>$u): $isActive=(int)$u['is_active']===1; $isUnlocked=(int)($u['lock_status']??1)===1;
      $lockedAcct = !$isSuperAdmin && (bool)array_intersect(ADMIN_ROLES, array_map('trim', explode(',', (string)($u['assigned_roles'] ?? '')))); /* administrator accounts: Super Administrator only */ ?><tr data-status="<?= $isActive?'Active':'Inactive' ?>" data-lock="<?= $isUnlocked?'Unlocked':'Locked' ?>"><td class="user-serial"><?= $index+1 ?></td><td><?= e($u['check_no']) ?></td><td><?= e($u['full_name']) ?></td><td><?= e($u['username']) ?></td><td class="user-assigned-roles"><?php $assignedRoleNames = array_values(array_filter(array_map('trim', explode(',', (string)($u['assigned_roles'] ?? ''))))); if ($assignedRoleNames): foreach ($assignedRoleNames as $assignedRoleName): ?><span class="badge bg-secondary user-role-badge"><?= e($assignedRoleName) ?></span><?php endforeach; else: ?><span class="badge bg-secondary user-role-badge">No roles assigned</span><?php endif; ?></td><td><span class="badge <?= $isActive?'bg-success':'bg-secondary' ?>"><?= $isActive?'Active':'Inactive' ?></span></td><td><span class="badge <?= $isUnlocked?'bg-success':'bg-warning text-dark' ?>"><?= $isUnlocked?'Unlocked':'Locked' ?></span></td><td class="user-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger user-action-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false" aria-label="Actions for <?= e($u['full_name']) ?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($u['check_no']) ?></li><?php if ($lockedAcct): ?><li><span class="dropdown-item-text small text-muted" style="max-width:240px;white-space:normal"><i class="fa fa-lock me-1"></i>Administrator account: managed by a Super Administrator</span></li><?php else: ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#userModal" onclick='primisPrepareUserModal(<?= json_encode($userModalData[(int)$u['id']], JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>)'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit User</button></li><li><button class="dropdown-item task-act-view reset-user-password-trigger" type="button" data-bs-toggle="modal" data-bs-target="#resetPasswordModal" data-user-id="<?= (int)$u['id'] ?>" data-user-name="<?= e($u['full_name'].' ('.$u['username'].')') ?>"><span class="task-act-icon"><i class="fa fa-key"></i></span>Reset Password</button></li><li><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_user"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="dropdown-item <?= $isActive?'task-act-delete':'task-act-submit' ?>" type="submit" <?= (int)$u['id']===current_user_id()?'disabled':'' ?>><span class="task-act-icon"><i class="fa <?= $isActive?'fa-ban':'fa-check-circle' ?>"></i></span><?= $isActive?'Deactivate User':'Activate User' ?></button></form></li><li><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_lock"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><button class="dropdown-item task-act-edit" type="submit" <?= (int)$u['id']===current_user_id()?'disabled':'' ?>><span class="task-act-icon"><i class="fa <?= $isUnlocked?'fa-lock':'fa-unlock' ?>"></i></span><?= $isUnlocked?'Lock User':'Unlock User' ?></button></form></li><?php endif; ?></ul></div></td></tr><?php endforeach; ?>
    <tr class="user-no-data" hidden><td colspan="8" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Check Number</th><th>Full Name</th><th>Username</th><th>Roles Assigned</th><th>Active/Inactive</th><th>Locked/Unlocked</th><th>Action</th></tr></tfoot></table></div><div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="userTableInfo"></small><div class="btn-group" id="userTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="userTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
  </div>
  <div class="modal fade" id="userModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-scrollable user-modal-dialog"><div class="modal-content"><form method="post" data-no-loading><div class="modal-header"><div><h2 class="modal-title fs-5" id="userModalTitle">Add New User</h2><p class="text-muted mb-0">Create a PRIMIS account for an existing employee.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_user"><input type="hidden" name="user_id" id="formUserId" value="0">
  <div id="userSaveFeedback" class="alert alert-danger d-none" role="alert"></div>
  <div id="newUserFields" class="form-grid">
    <div class="field field-full"><label class="form-label" for="formEmployeeSearch">Full Name (Check Number) *</label><div class="search-select" data-search-select data-url="api/search.php?type=available_employees" data-value-mode="id"><input class="form-control search-select-input" type="text" id="formEmployeeSearch" placeholder="Select or type to search employee..." autocomplete="off" aria-describedby="employeeSearchHelp"><input type="hidden" name="employee_id" id="formEmployeeId"><div class="search-results"></div></div><div class="form-text" id="employeeSearchHelp">Type an employee name or check number. Employees who already have accounts are excluded.</div></div>
    <div class="field field-half"><label class="form-label" for="formUsername">Username</label><input class="form-control" id="formUsername" readonly placeholder="The employee's check number"><div class="form-text">Set automatically: users sign in with their check number.</div></div>
    <div class="field field-half pw-wide"><?= pw_field('password', 'formPassword', 'Initial Password *', ['new' => true]) ?><?= pw_meter() ?><div class="form-text">The user must change this password at first login. Passwords expire after 90 days.</div></div>
  </div>
  <div id="updateUserFields" class="d-none"><div class="alert alert-light border small">Account details are read-only here. Use the role controls below to change access.</div><div class="row g-3"><div class="col-md-6"><label class="form-label">Check Number</label><input class="form-control" id="viewCheckNo" readonly></div><div class="col-md-6"><label class="form-label">Full Name</label><input class="form-control" id="viewFullName" readonly></div><div class="col-md-6"><label class="form-label" for="updateUsername">Username</label><input class="form-control" id="updateUsername" readonly></div><div class="col-md-6"><label class="form-label">Mobile Phone</label><input class="form-control" id="viewPhone" readonly></div></div><hr><h6 class="mb-1">Manage Role Assignments</h6><p class="text-muted small mb-3">Your current roles are already shown under Selected Roles. Double-click a role or use the arrow buttons to move it. Changes are saved when you click Assign Selected Roles.</p><div id="assignRoleForm"><input type="hidden" id="roleUserId"><div class="role-transfer-grid"><section class="role-transfer-panel" aria-labelledby="availableRolesHeading"><div class="role-transfer-heading"><span id="availableRolesHeading">Available Roles</span><span class="badge bg-secondary" id="availableRoleCount">0</span></div><input type="search" class="form-control form-control-sm role-transfer-search" id="availableRoleSearch" placeholder="Search available roles..." aria-label="Search available roles"><div class="role-transfer-list" id="availableRolesList" role="listbox" aria-label="Available roles" aria-multiselectable="true"></div></section><div class="role-transfer-controls"><button class="btn btn-outline-primary" type="button" id="moveRoleRight" aria-label="Move selected roles to Selected Roles" title="Move to Selected Roles"><i class="fa fa-chevron-right"></i></button><button class="btn btn-outline-secondary" type="button" id="moveRoleLeft" aria-label="Return selected roles to Available Roles" title="Return to Available Roles"><i class="fa fa-chevron-left"></i></button></div><section class="role-transfer-panel" aria-labelledby="selectedRolesHeading"><div class="role-transfer-heading"><span id="selectedRolesHeading">Selected Roles</span><span class="badge bg-primary" id="selectedRoleCount">0</span></div><input type="search" class="form-control form-control-sm role-transfer-search" id="selectedRoleSearch" placeholder="Search selected roles..." aria-label="Search selected roles"><div class="role-transfer-list" id="selectedRolesList" role="listbox" aria-label="Selected roles" aria-multiselectable="true"></div><div class="small text-muted mt-2">These roles will be assigned when you submit.</div></section></div><div class="alert alert-warning small mt-3 mb-0 d-none" id="sodWarning" role="alert"><i class="fa fa-balance-scale me-1"></i><strong>Separation of duties:</strong> <span id="sodPairs"></span>. One person should not hold both: one prepares or reviews what the other checks, approves or pays.<?php if ($isSuperAdmin): ?><label class="d-flex align-items-center gap-2 mt-2 mb-0"><input class="form-check-input mt-0" type="checkbox" id="sodConfirm"> I confirm this person must hold these roles (recorded in the audit log).</label><?php else: ?><div class="mt-1">Only a Super Administrator can give conflicting roles.</div><?php endif; ?></div>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3"><small class="text-muted" id="usernameSyncNote">This account still has an old username. Using the check number signs the user out; they sign in again with their check number.</small><button class="btn btn-outline-primary" type="button" id="usernameSyncBtn" onclick="primisSaveUsername()"><i class="fa fa-id-badge me-1"></i> Use check number as username</button><button class="btn btn-primary" type="button" onclick="primisSubmitRoleAssignment()"><i class="fa fa-user-plus me-1"></i> Assign Selected Roles</button></div><div class="form-text mt-2" id="editRoleHelp">Tip: double-click a role to move it. Use Tab and Enter/Space for keyboard access.</div></div></div></div><div class="modal-footer"><button class="btn btn-light" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="saveUserButton" type="submit">Save User</button></div></form></div></div></div>
  <script>
  const primisUserRecords = <?= json_encode($userModalData, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
  const primisRoleCatalog = <?= json_encode(array_values(array_map(static fn($r) => ['id'=>(int)$r['id'],'role'=>(string)$r['role']], array_filter($roles, static fn($r) => (int)$r['is_active'] === 1 && ($isSuperAdmin || !in_array($r['role'], ADMIN_ROLES, true)))))   /* only a Super Administrator gives the administrator roles */, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
  let primisRoleUser = null;
  /* Add New User: show the chosen employee's check number (from "Name (check number)") as the username it will get */
  (function(){ const m=document.getElementById('userModal'); if(!m) return;
    const sync=()=>{ const s=document.getElementById('formEmployeeSearch'), id=document.getElementById('formEmployeeId'), c=(s.value||'').match(/\(([^()]+)\)\s*$/);
      document.getElementById('formUsername').value=id.value&&c?c[1].trim():''; };
    m.addEventListener('click',()=>setTimeout(sync,0)); m.addEventListener('input',sync); m.addEventListener('keyup',()=>setTimeout(sync,0)); })();
  function primisPrepareUserModal(u){
    const g=id=>document.getElementById(id), isEdit=!!u, form=g('userModal').querySelector('form');
    g('formUserId').value=isEdit?u.id:0;
    g('userModalTitle').textContent=isEdit?'Update User':'Add New User';
    g('newUserFields').classList.toggle('d-none',isEdit);
    g('updateUserFields').classList.toggle('d-none',!isEdit);
    g('saveUserButton').classList.toggle('d-none',isEdit);
    g('formEmployeeSearch').required=false;
    g('formPassword').required=!isEdit;   /* hidden required fields block form submission ("not focusable") */
    g('userSaveFeedback').classList.add('d-none');
    g('userSaveFeedback').textContent='';
    if(!isEdit){
      g('formEmployeeId').value=''; g('formEmployeeSearch').value='';
      g('formUsername').value=''; g('formPassword').value='';
      g('saveUserButton').disabled=false; g('saveUserButton').innerHTML='Save User';
      return;
    }
    g('viewCheckNo').value=u.check_no||''; g('viewFullName').value=u.full_name||'';
    g('updateUsername').value=u.username||''; g('viewPhone').value=u.phone_number||'—';
    const oldName=(u.username||'')!==(u.check_no||''); g('usernameSyncBtn').hidden=!oldName; g('usernameSyncNote').hidden=!oldName;
    g('roleUserId').value=u.id; primisRoleUser=u;
    const assigned=(u.roles||[]);
    const assignedIds=new Set(assigned.map(r=>Number(r.role_id)));
    const selected=primisRoleCatalog.filter(r=>assignedIds.has(Number(r.id)));
    const available=primisRoleCatalog.filter(r=>!assignedIds.has(Number(r.id)));
    primisRenderRoleTransfer(available, selected);
  }
  function primisSaveUsername(){
    const g=id=>document.getElementById(id), form=g('userModal').querySelector('form');
    form.querySelector('input[name="action"]').value='save_user';
    form.submit();
  }
  function primisRenderRoleTransfer(available, selected){
    const g=id=>document.getElementById(id), a=g('availableRolesList'), b=g('selectedRolesList');
    a.replaceChildren(); b.replaceChildren();
    const makeItem=(role,list)=>{const item=document.createElement('button');item.type='button';item.className='role-transfer-item';item.dataset.roleId=String(role.id);item.dataset.roleName=role.role;item.setAttribute('role','option');item.setAttribute('aria-selected','false');item.innerHTML='<span class="role-transfer-check"><i class="fa fa-check"></i></span><span class="role-transfer-name"></span>';item.querySelector('.role-transfer-name').textContent=role.role;item.addEventListener('click',()=>{item.classList.toggle('is-selected');item.setAttribute('aria-selected',item.classList.contains('is-selected')?'true':'false');primisUpdateRoleTransferButtons();});item.addEventListener('dblclick',()=>{primisMoveRoleItem(item,item.parentElement===a?b:a);});list.appendChild(item);};   /* the list it is in NOW, not the one it started in */
    available.forEach(r=>makeItem(r,a)); selected.forEach(r=>makeItem(r,b));
    g('availableRoleCount').textContent=String(available.length);g('selectedRoleCount').textContent=String(selected.length);primisSodCheck();
    ['availableRoleSearch','selectedRoleSearch'].forEach(id=>{const input=g(id);input.value='';input.oninput=()=>{const list=g(id==='availableRoleSearch'?'availableRolesList':'selectedRolesList'),q=input.value.toLowerCase().trim();[...list.children].forEach(item=>{item.hidden=!item.dataset.roleName.toLowerCase().includes(q);});};});
    primisUpdateRoleTransferButtons();
  }
  function primisMoveRoleItem(item,target){if(!item||!target)return;item.classList.remove('is-selected');item.setAttribute('aria-selected','false');item.hidden=false;target.appendChild(item);const search=target.id==='availableRolesList'?document.getElementById('availableRoleSearch'):document.getElementById('selectedRoleSearch');const q=(search?.value||'').toLowerCase().trim();item.hidden=!item.dataset.roleName.toLowerCase().includes(q);primisRefreshRoleTransferCounts();primisUpdateRoleTransferButtons();}
  function primisMoveRoleSelection(fromId,toId){const from=document.getElementById(fromId),to=document.getElementById(toId);[...from.querySelectorAll('.role-transfer-item.is-selected')].forEach(item=>primisMoveRoleItem(item,to));}
  function primisRefreshRoleTransferCounts(){document.getElementById('availableRoleCount').textContent=String(document.querySelectorAll('#availableRolesList .role-transfer-item').length);document.getElementById('selectedRoleCount').textContent=String(document.querySelectorAll('#selectedRolesList .role-transfer-item').length);primisSodCheck();}
  /* separation of duties: warn as soon as the selected roles form a conflicting pair (the server checks it again) */
  const primisSodRules = <?= json_encode(ROLE_SOD_CONFLICTS) ?>;
  function primisSodCheck(){const names=[...document.querySelectorAll('#selectedRolesList .role-transfer-item')].map(i=>i.dataset.roleName),pairs=[];
    Object.entries(primisSodRules).forEach(([a,others])=>{if(names.includes(a))others.forEach(b=>{if(names.includes(b))pairs.push(a+' + '+b);});});
    const w=document.getElementById('sodWarning');if(!w)return;w.classList.toggle('d-none',!pairs.length);document.getElementById('sodPairs').textContent=pairs.join(', ');
    const c=document.getElementById('sodConfirm');if(c&&!pairs.length)c.checked=false;}
  function primisUpdateRoleTransferButtons(){const a=document.querySelector('#availableRolesList .role-transfer-item.is-selected'),b=document.querySelector('#selectedRolesList .role-transfer-item.is-selected');document.getElementById('moveRoleRight').disabled=!a;document.getElementById('moveRoleLeft').disabled=!b;}
  document.getElementById('moveRoleRight')?.addEventListener('click',()=>primisMoveRoleSelection('availableRolesList','selectedRolesList'));
  document.getElementById('moveRoleLeft')?.addEventListener('click',()=>primisMoveRoleSelection('selectedRolesList','availableRolesList'));
  function primisSubmitRoleAssignment(){
    const userId=document.getElementById('roleUserId')?.value;
    const roleIds=[...document.querySelectorAll('#selectedRolesList .role-transfer-item')].map(item=>item.dataset.roleId).filter(Boolean);
    const postForm=document.getElementById('assignRolePostForm');
    if(!userId){primisAlert('Select a user before assigning roles.');return;}
    if(!roleIds.length){primisAlert('A user must have at least one role. Move at least one role into Selected Roles before saving.');return;}
    if(!postForm){primisAlert('Role assignment form is unavailable. Please refresh the page.');return;}
    postForm.querySelector('[name="user_id"]').value=userId;
    postForm.querySelectorAll('[name="role_id"], [name="role_ids[]"]').forEach(el=>el.remove());
    roleIds.forEach(id=>{const input=document.createElement('input');input.type='hidden';input.name='role_ids[]';input.value=id;postForm.appendChild(input);});
    postForm.querySelectorAll('[name="sod_confirm"]').forEach(el=>el.remove());
    if(document.getElementById('sodConfirm')?.checked){const c=document.createElement('input');c.type='hidden';c.name='sod_confirm';c.value='1';postForm.appendChild(c);}
    const button=document.querySelector('#assignRoleForm button[onclick]');
    if(button){button.disabled=true;button.innerHTML='<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Assigning...';}
    postForm.submit();
  }
  window.primisSubmitRoleAssignment=primisSubmitRoleAssignment;

  (function(){
    const form=document.querySelector('#userModal form'), employeeSearch=document.getElementById('formEmployeeSearch'), employeeId=document.getElementById('formEmployeeId'), feedback=document.getElementById('userSaveFeedback'), save=document.getElementById('saveUserButton');
    if(!form)return;
    employeeSearch.addEventListener('input',()=>{employeeId.value='';});
    form.addEventListener('submit',function(e){
      if(Number(document.getElementById('formUserId').value)!==0)return;
      feedback.classList.add('d-none'); feedback.textContent='';
      if(!employeeId.value){e.preventDefault();feedback.textContent='Please search for and select an employee from the suggestion list.';feedback.classList.remove('d-none');employeeSearch.focus();return;}
      if(!form.reportValidity()){e.preventDefault();return;}
      save.disabled=true; save.innerHTML='<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Saving...';
      // Keep normal POST navigation: PHP validates, inserts, then redirects back to User Management.

    });
  })();
  <?php if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'save_user') && $error): ?>
  document.addEventListener('DOMContentLoaded',()=>{const modal=document.getElementById('userModal'),feedback=document.getElementById('userSaveFeedback');if(modal&&feedback){feedback.textContent=<?= json_encode($error, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>;feedback.classList.remove('d-none');bootstrap.Modal.getOrCreateInstance(modal).show();}});
  <?php endif; ?>
  function primisUserExport(kind){const t=document.getElementById('userTable');if(!t)return;const rows=[...t.querySelectorAll('tr')].filter(r=>!r.hidden&&!r.classList.contains('user-no-data'));const clean=rows.map(r=>[...r.querySelectorAll('th,td')].slice(0,6).map(c=>c.innerText.trim()));if(kind==='copy'){navigator.clipboard?.writeText(clean.map(r=>r.join('\t')).join('\n'));return;}if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>PRIMIS User Management</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>PRIMIS User Management</h2><table>'+clean.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+c.replaceAll('&','&amp;').replaceAll('<','&lt;')+'</th>':'<td>'+c.replaceAll('&','&amp;').replaceAll('<','&lt;')+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return;}const csv=clean.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?'<html><head><meta charset="UTF-8"></head><body><table>'+clean.map(r=>'<tr>'+r.map(c=>'<td>'+c.replaceAll('&','&amp;').replaceAll('<','&lt;')+'</td>').join('')+'</tr>').join('')+'</table></body></html>':csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'primis-users.xls':'primis-users.csv';a.click();URL.revokeObjectURL(a.href);}
  (function(){const table=document.getElementById('userTable');if(!table)return;let page=1,size=10;const search=document.getElementById('userSearch'),filter=document.getElementById('userStatusFilter'),lock=document.getElementById('userLockFilter'),sizeSel=document.getElementById('userTableSize');const all=[...table.tBodies[0].rows].filter(r=>!r.classList.contains('user-no-data'));function render(){const q=search.value.toLowerCase().trim(),f=filter.value,l=lock.value;const visible=all.filter(r=>r.innerText.toLowerCase().includes(q)&&(!f||r.dataset.status===f)&&(!l||r.dataset.lock===l));all.forEach(r=>r.hidden=true);const emptyRow=table.querySelector('.user-no-data');if(emptyRow)emptyRow.hidden=visible.length!==0;size=Number(sizeSel.value)||10;const pages=Math.max(1,Math.ceil(visible.length/size));page=Math.min(page,pages);visible.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.user-serial').textContent=String((page-1)*size+i+1)});document.getElementById('userTableInfo').textContent=visible.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,visible.length)} of ${visible.length} users`:'No matching users';const nav=document.getElementById('userTablePages');nav.innerHTML='';const add=(label,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(active?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=disabled;b.onclick=fn;nav.appendChild(b)};add('Previous',page===1,false,()=>{page--;render()});for(let n=1;n<=pages;n++)add(String(n),false,n===page,()=>{page=n;render()});add('Next',page===pages,false,()=>{page++;render()});} [search,filter,lock].forEach(x=>x.addEventListener('input',()=>{page=1;render()}));sizeSel.addEventListener('change',()=>{page=1;render()});render();table.addEventListener('primis:table-sorted',()=>{all.sort((a,b)=>a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1);page=1;render()});})();
  // Keep action menus compact and dismiss them when the user clicks elsewhere or scrolls.
  document.querySelectorAll('.user-action-dropdown').forEach(dd=>{
    const btn=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');
    if(!btn||!menu)return;
    const hide=()=>{const instance=window.bootstrap?.Dropdown.getInstance(btn);if(instance)instance.hide();};
    const positionMenu=()=>{
      if(!menu.classList.contains('user-dropdown-floating'))return;
      const r=btn.getBoundingClientRect();
      menu.style.position='fixed';menu.style.zIndex='1085';menu.style.display='block';
      menu.style.width='max-content';menu.style.minWidth='190px';menu.style.maxWidth='min(240px, calc(100vw - 16px))';
      menu.style.left='0px';menu.style.top='0px';
      const width=Math.min(Math.max(menu.scrollWidth,190),Math.max(150,window.innerWidth-16));
      const height=menu.offsetHeight||160;
      const left=Math.max(8,Math.min(window.innerWidth-width-8,r.right-width));
      const below=window.innerHeight-r.bottom-8, above=r.top-8;
      const top=(height+8<=below||below>=above)?Math.min(window.innerHeight-height-8,r.bottom+4):Math.max(8,r.top-height-4);
      menu.style.width=width+'px';menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(top)+'px';
    };
    dd.addEventListener('show.bs.dropdown',()=>{
      document.querySelectorAll('.user-action-menu.user-dropdown-floating').forEach(other=>{if(other!==menu){const owner=document.querySelector(`[aria-controls="${other.id}"]`);if(owner)window.bootstrap?.Dropdown.getInstance(owner)?.hide();else other.remove();}});
      document.body.appendChild(menu);menu.classList.add('user-dropdown-floating');positionMenu();
    });
    dd.addEventListener('shown.bs.dropdown',positionMenu);
    dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('user-dropdown-floating');menu.style.cssText='';dd.appendChild(menu);});
    document.addEventListener('pointerdown',e=>{
      const root=document.documentElement;
      const clickedScrollbar=e.clientX>=root.clientWidth||e.clientY>=root.clientHeight;
      if(clickedScrollbar||(!menu.contains(e.target)&&!btn.contains(e.target)))hide();
    },true);
    document.addEventListener('scroll',hide,true);
    window.addEventListener('resize',hide);
  });
  </script>
  <form id="assignRolePostForm" method="post" class="d-none"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="assign_role"><input type="hidden" name="user_id"><input type="hidden" name="role_id"></form><form id="removeRolePostForm" method="post" class="d-none"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="remove_assignment"><input type="hidden" name="assignment_id"></form>
  <div class="modal fade" id="resetPasswordModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" data-no-loading><div class="modal-header"><h5 class="modal-title" id="resetPasswordModalTitle">Reset Password</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="user_id" id="resetUserId"><p>Reset password for <strong id="resetUserName"></strong>.</p><?= pw_field('new_password', 'resetNewPassword', 'Temporary password', ['new' => true]) ?><?= pw_meter() ?></div><div class="modal-footer"><button class="btn btn-light" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" data-pw-submit disabled>Reset Password</button></div></form></div></div></div>

<?php elseif ($tab==='employees'): ?>
<?php require __DIR__ . '/../includes/settings_employees_view.php'; ?>
<?php elseif ($tab==='financial_years'): ?>
<?php require __DIR__ . '/../includes/settings_financial_years_view.php'; ?>
<?php elseif ($tab==='titles'): ?>
<?php require __DIR__ . '/../includes/settings_titles_view.php'; ?>
<?php elseif ($tab==='departments'): ?>
<?php require __DIR__ . '/../includes/settings_departments_view.php'; ?>
<?php elseif ($tab==='offices'): ?>
<?php require __DIR__ . '/../includes/settings_offices_view.php'; ?>
<?php elseif ($tab==='workstations'): ?>
<?php require __DIR__ . '/../includes/settings_workstations_view.php'; ?>
<?php elseif ($tab==='roles'): ?>
  <div class="settings-table-frame">
  <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <div class="page-actions"><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#roleModal"><i class="fa fa-plus me-1"></i> Add New Role</button></div>
  </div>
    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisRoleExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisRoleExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisRoleExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisRoleExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisRoleExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="roleSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="roleStatusFilter"><option value="">All statuses</option><option value="Active">Active</option><option value="Inactive">Inactive</option></select></div></div>
    <div class="table-responsive user-table-responsive"><table class="table align-middle table-hover primis-data-table" id="roleTable"><thead><tr><th>S/No</th><th>Roles</th><th>Description</th><th>Status</th><th>Action</th></tr></thead><tbody>
    <?php foreach($roles as $r): ?><tr data-status="<?= (int)$r['is_active']?'Active':'Inactive' ?>"><td class="role-serial"></td><td><?= e($r['role']) ?></td><td><?= e($r['responsibilities']) ?></td><td><span class="badge <?= (int)$r['is_active']?'bg-success':'bg-secondary' ?>"><?= (int)$r['is_active']?'Active':'Inactive' ?></span></td><td class="role-action-cell"><div class="dropdown"><button class="btn btn-sm task-action-trigger role-action-toggle" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-expanded="false" aria-label="Actions for <?= e($r['role']) ?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['role']) ?></li><li><button type="button" class="dropdown-item task-act-edit" data-bs-toggle="modal" data-bs-target="#roleModal" data-role='<?= e(json_encode(['id'=>(int)$r['id'],'role'=>(string)$r['role'],'description'=>(string)$r['responsibilities']], JSON_UNESCAPED_UNICODE)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit Role</button></li><?php if(!in_array($r['role'], ADMIN_ROLES, true)): ?><li><form method="post" class="m-0"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_role"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="dropdown-item <?= (int)$r['is_active']?'task-act-delete':'task-act-submit' ?>" type="submit"><span class="task-act-icon"><i class="fa <?= (int)$r['is_active']?'fa-ban':'fa-check-circle' ?>"></i></span><?= (int)$r['is_active']?'Deactivate Role':'Activate Role' ?></button></form></li><?php else: ?><li><span class="dropdown-item-text small text-muted d-flex align-items-center gap-2"><span class="task-act-icon" style="background:#eef1f6;color:#6f7f96"><i class="fa fa-lock"></i></span>Protected role</span></li><?php endif; ?></ul></div></td></tr><?php endforeach; ?>
    <tr class="role-no-data" hidden><td colspan="5" class="primis-empty-state">No data available in table</td></tr>
    </tbody><tfoot><tr><th>S/No</th><th>Roles</th><th>Description</th><th>Status</th><th>Action</th></tr></tfoot></table></div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2"><small class="text-muted" id="roleTableInfo"></small><div class="btn-group" id="roleTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="roleTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
  </div>
  <div class="modal fade" id="roleModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable user-modal-dialog"><div class="modal-content"><form method="post" data-no-loading><div class="modal-header"><div><h2 class="modal-title fs-5" id="roleModalTitle">Add New Role</h2><p class="text-muted mb-0">Define a role and its responsibilities.</p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_role"><input type="hidden" name="id" id="roleFormId" value="0"><div class="alert alert-danger d-none" id="roleSaveFeedback" role="alert"></div><div class="mb-3"><label class="form-label" for="roleFormName">Role Name *</label><input class="form-control" id="roleFormName" name="role" maxlength="100" required></div><div class="mb-1"><label class="form-label" for="roleFormDescription">Description / Responsibilities</label><textarea class="form-control" id="roleFormDescription" name="responsibilities" rows="3" maxlength="1000" placeholder="Describe the responsibilities of this role..."></textarea></div></div><div class="modal-footer"><button class="btn btn-light" type="button" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" type="submit" id="saveRoleButton">Save Role</button></div></form></div></div></div>
  <script>
  // Roles datatable follows the User Management table's search, filter, pagination and export pattern.
  function primisPrepareRoleModal(role){
    const g=id=>document.getElementById(id), form=g('roleModal')?.querySelector('form');
    if(!form)return;
    g('roleFormId').value=role?role.id:0;
    g('roleModalTitle').textContent=role?'Edit Role':'Add New Role';
    g('roleFormName').value=role?role.role:'';
    g('roleFormDescription').value=role?role.description:'';
    g('saveRoleButton').textContent=role?'Save Changes':'Save Role';
    g('roleSaveFeedback').classList.add('d-none');g('roleSaveFeedback').textContent='';
  }
  window.primisPrepareRoleModal=primisPrepareRoleModal;
  /* Edit vs Add is decided from the button that opened the dialog (relatedTarget), so the two can never get mixed up. */
  document.getElementById('roleModal').addEventListener('show.bs.modal',function(ev){
    var t=ev.relatedTarget,raw=t&&t.getAttribute?t.getAttribute('data-role'):null,data=null;
    if(raw){try{data=JSON.parse(raw);}catch(_){data=null;}}
    primisPrepareRoleModal(data);
  });
  function primisRoleExport(kind){
    const t=document.getElementById('roleTable');if(!t)return;
    const rows=[...t.querySelectorAll('thead tr,tbody tr')].filter(r=>r.closest('thead')||(!r.hidden&&!r.classList.contains('role-no-data')));
    const clean=rows.map(r=>[...r.querySelectorAll('th,td')].slice(0,4).map(c=>c.innerText.trim()));
    if(kind==='copy'){navigator.clipboard?.writeText(clean.map(r=>r.join('\t')).join('\n'));return;}
    const esc=v=>v.replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
    if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><meta charset="utf-8"><title>PRIMIS Roles</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:7px;text-align:left}th{background:#f7f9fc;text-transform:uppercase}</style></head><body><h2>PRIMIS Roles</h2><table>'+clean.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),250);return;}
    const csv=clean.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');const payload=kind==='excel'?'<html><head><meta charset="UTF-8"></head><body><table>'+clean.map((r,i)=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>':csv;const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([payload],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'primis-roles.xls':'primis-roles.csv';a.click();URL.revokeObjectURL(a.href);
  }
  (function(){
    const table=document.getElementById('roleTable');if(!table)return;
    let page=1;const search=document.getElementById('roleSearch'),filter=document.getElementById('roleStatusFilter'),sizeSel=document.getElementById('roleTableSize'),all=[...table.tBodies[0].rows].filter(r=>!r.classList.contains('role-no-data')),emptyRow=table.querySelector('.role-no-data');
    function render(){const q=search.value.toLowerCase().trim(),f=filter.value,size=Number(sizeSel.value)||10,visible=all.filter(r=>r.innerText.toLowerCase().includes(q)&&(!f||r.dataset.status===f));all.forEach(r=>r.hidden=true);if(emptyRow)emptyRow.hidden=visible.length!==0;const pages=Math.max(1,Math.ceil(visible.length/size));page=Math.min(page,pages);visible.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.role-serial').textContent=String((page-1)*size+i+1)});document.getElementById('roleTableInfo').textContent=visible.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,visible.length)} of ${visible.length} roles`:'No matching roles';const nav=document.getElementById('roleTablePages');nav.innerHTML='';const add=(label,disabled,active,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(active?'btn-primary':'btn-outline-secondary');b.textContent=label;b.disabled=disabled;b.onclick=fn;nav.appendChild(b)};add('Previous',page===1,false,()=>{page--;render()});for(let n=1;n<=pages;n++)add(String(n),false,n===page,()=>{page=n;render()});add('Next',page===pages,false,()=>{page++;render()});}
    [search,filter].forEach(x=>x.addEventListener('input',()=>{page=1;render()}));sizeSel.addEventListener('change',()=>{page=1;render()});render();
    table.addEventListener('primis:table-sorted',()=>{all.sort((a,b)=>a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1);page=1;render()});
  })();
  </script>
<?php elseif ($tab==='role_permissions'): ?>
  <div class="settings-table-frame">
  <form method="get" class="mb-3"><input type="hidden" name="tab" value="role_permissions"><label class="form-label">Select role</label><select class="form-select" name="role_id" onchange="this.form.submit()"><?php foreach($roles as $r): ?><option value="<?= (int)$r['id'] ?>" <?= (int)$r['id']===$selectedRoleId?'selected':'' ?>><?= e($r['role']) ?></option><?php endforeach; ?></select></form><?php if($selectedRole && $selectedRole['role']===ROLE_SUPER_ADMIN): ?><div class="alert alert-warning">The Super Administrator's Settings permissions cannot be removed here, so PRIMIS can always be administered.</div><?php elseif($selectedRole && $selectedRole['role']===ROLE_SYSTEM_ADMIN): ?><div class="alert alert-info">The System Administrator does day-to-day administration. Roles, Permission Matrix, System Configuration and security policies are kept for the Super Administrator.</div><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_matrix"><input type="hidden" name="role_id" value="<?= $selectedRoleId ?>"><div class="table-responsive"><table class="table table-sm align-middle primis-data-table"><thead><tr><th>Menu / Page</th><th>Permission</th><th>Description</th><th>Grant</th></tr></thead><tbody><?php foreach($permissions as $p): $isProtectedSettingPermission = $selectedRole && $selectedRole['role']===ROLE_SUPER_ADMIN && $p['menu']==='Settings' && in_array((int)$p['id'],$activePermissionIds,true); ?><tr><td><?= e($p['menu'].($p['submenu']?' / '.$p['submenu']:'').($p['sub_submenu']?' / '.$p['sub_submenu']:'')) ?></td><td><code><?= e($p['permission_name']) ?></code></td><td><?= e($p['description']) ?></td><td><input class="form-check-input" type="checkbox" name="permission_ids[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'],$activePermissionIds,true)?'checked':'' ?> <?= $isProtectedSettingPermission?'disabled title="Protected Settings permission"':'' ?>></td></tr><?php endforeach; ?><?php if(!$permissions): ?><tr><td colspan="4" class="primis-empty-state">No data available in table</td></tr><?php endif; ?></tbody></table></div><button class="btn btn-primary" type="submit">Save Permission Matrix</button></form></div>
<?php elseif ($tab==='configuration'): ?>
  <div class="settings-table-frame">
    <h5 class="settings-inner-heading">System Modules</h5>
    <div class="table-responsive"><table class="table primis-data-table"><thead><tr><th>Main menu</th><th>Submenus</th><th>Status</th></tr></thead><tbody><?php foreach($menus as $m): ?><tr><td><?= e($m['menu']) ?></td><td><?= (int)$m['submenu_count'] ?></td><td><?= (int)$m['is_active']?'Active':'Inactive' ?></td></tr><?php endforeach; ?><?php if(!$menus): ?><tr><td colspan="3" class="primis-empty-state">No data available in table</td></tr><?php endif; ?></tbody></table></div>
    <h5 class="settings-inner-heading mt-4">Menus &amp; Navigation</h5>
    <div class="table-responsive"><table class="table primis-data-table"><thead><tr><th>Main menu</th><th>Submenu</th><th>Status</th></tr></thead><tbody><?php foreach($submenus as $s): ?><tr><td><?= e($s['menu']) ?></td><td><?= e($s['submenu']) ?></td><td><?= (int)$s['is_active']?'Active':'Inactive' ?></td></tr><?php endforeach; ?><?php if(!$submenus): ?><tr><td colspan="3" class="primis-empty-state">No data available in table</td></tr><?php endif; ?></tbody></table></div>
    <div class="alert alert-info mt-3 mb-0">Menu records are available for configuration. Editable general settings are not added in this baseline to avoid changing existing session/security behavior unexpectedly.</div>
  </div>
<?php else: ?>
  <div class="settings-table-frame">
  <h5 class="settings-inner-heading">Audit Logs</h5><p class="text-muted small">Read-only view. Audit records cannot be edited or deleted here.</p><div class="table-responsive"><table class="table table-sm align-middle primis-data-table"><thead><tr><th>Date</th><th>User</th><th>Event</th><th>Description</th><th>IP address</th></tr></thead><tbody><?php foreach($logs as $log): ?><tr><td><?= e($log['created_at']) ?></td><td><?= e($log['username']??'System') ?></td><td><?= e($log['event_type']) ?></td><td><?= e($log['description']) ?></td><td><?= e($log['ip_address']??'') ?></td></tr><?php endforeach; ?><?php if(!$logs): ?><tr><td colspan="5" class="primis-empty-state">No data available in table</td></tr><?php endif; ?></tbody></table></div>
    <div class="settings-policy-note mt-3"><h5>Session &amp; Password Policies</h5><p class="text-muted mb-0">The current 15-minute inactivity timeout and existing password behavior remain unchanged. Policy editing is intentionally not exposed until its values can be validated against the existing session-security implementation.</p></div>
  </div>
<?php endif; ?>
<script>
(function () {
  const modal = document.getElementById('resetPasswordModal');
  if (!modal) return;
  modal.addEventListener('show.bs.modal', function (event) {
    const trigger = event.relatedTarget;
    if (!trigger || !trigger.classList.contains('reset-user-password-trigger')) return;
    const userId = trigger.getAttribute('data-user-id') || '';
    const userName = trigger.getAttribute('data-user-name') || '';
    const idField = document.getElementById('resetUserId');
    const title = document.getElementById('resetPasswordModalTitle');
    const name = document.getElementById('resetUserName');
    if (idField) idField.value = userId;
    if (name) name.textContent = userName || 'Unknown user';
    if (title) title.textContent = 'Reset Password for ' + (userName || 'Unknown user');
    const password = document.getElementById('resetNewPassword');
    if (password) { password.value = ''; password.type = 'password'; const f = password.closest('form'); if (f && window.PrimisPassword) window.PrimisPassword.evaluate(f); }
  });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
