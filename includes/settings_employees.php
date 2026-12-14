<?php
declare(strict_types=1);
/**
 * Settings > Employees: add, edit, view and deactivate/reactivate employee records.
 * Rules: the check number and the names are set once when the employee is added and can never be edited afterwards.
 * Every operation is checked against its own PRIMIS permission and written to the audit log.
 */

const EMP_PERMS = ['view_employees', 'add_employees', 'edit_employees', 'deactivate_employees'];

const EMP_PHOTO_MAX = 2 * 1024 * 1024;
const EMP_PHOTO_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png'];

function emp_clean(string $v): string { return trim(preg_replace('/\s+/u', ' ', $v) ?? ''); }

/** The stored passport photo of an employee, '' when there is none. Kept outside the web folder: served by employee-photo.php. */
function emp_photo_path(int $employeeId): string
{
    foreach (EMP_PHOTO_TYPES as $ext) { $p = dirname(__DIR__) . '/storage/employee-photos/' . $employeeId . '.' . $ext; if ($employeeId > 0 && is_file($p)) return $p; }
    return '';
}

/**
 * Address of the employee's passport photo for <img>, or '' when there is none (callers then show the initials).
 * The file's modification time is part of the address, so browsers may cache it and still load a replaced photo at once.
 */
function emp_photo_url(int $employeeId): string
{
    $p = emp_photo_path($employeeId);
    return $p === '' ? '' : primis_clean_url('employee-photo.php?id=' . $employeeId . '&v=' . (int)filemtime($p));
}

/** Saves the passport photo (JPG or PNG read from the content, upright, up to 2 MB), replacing the previous one. Returns the redirect URL. */
function settings_employee_passport(PDO $pdo, int $employeeId, ?array $file): string
{
    if (!primis_is_admin()) throw new RuntimeException('Only an administrator can upload a passport photo.');
    $c = $pdo->prepare('SELECT check_no FROM employees WHERE id=?'); $c->execute([$employeeId]); $check = $c->fetchColumn();
    if ($check === false) throw new RuntimeException('Employee not found.');
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose the passport photo.');
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The photo is larger than 2 MB.' : 'The photo could not be uploaded. Please try again.');
    if ((int)$file['size'] > EMP_PHOTO_MAX) throw new RuntimeException('The photo is larger than 2 MB.');
    if (!is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('Invalid upload.');
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '');
    if (!isset(EMP_PHOTO_TYPES[$mime])) throw new RuntimeException('The passport photo must be a JPG or PNG file.');
    $size = @getimagesize((string)$file['tmp_name']);
    if (!$size) throw new RuntimeException('The passport photo could not be read. Save it again and upload it.');
    if ($size[0] < 150 || $size[1] < 150) throw new RuntimeException('The photo is too small: at least 150 x 150 pixels.');
    if ($size[1] < $size[0]) throw new RuntimeException('A passport photo must be upright: its height must not be less than its width.');
    $dir = dirname(__DIR__) . '/storage/employee-photos';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('File storage could not be prepared.');
    $target = $dir . '/' . $employeeId . '.' . EMP_PHOTO_TYPES[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], $target)) throw new RuntimeException('The photo could not be saved.');
    foreach (EMP_PHOTO_TYPES as $ext) { $old = $dir . '/' . $employeeId . '.' . $ext; if ($old !== $target && is_file($old)) @unlink($old); }   // a JPG replaced by a PNG, or the reverse
    write_audit_log('employee.passport_uploaded', 'Uploaded the passport photo of employee ' . $check);
    return 'settings.php?tab=employees&saved=passport';
}

/** Lists for the employee detail selects: [titles, departments, work stations, offices]. $activeOnly: only what can be chosen now. */
function emp_lookups(PDO $pdo, bool $activeOnly = false): array
{
    $w = $activeOnly ? ' WHERE is_active=1' : '';
    return [
        $pdo->query("SELECT id, title FROM titles$w ORDER BY title")->fetchAll(PDO::FETCH_KEY_PAIR),
        $pdo->query("SELECT id, name FROM departments$w ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR),
        $pdo->query("SELECT id, name FROM work_stations$w ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR),
        $pdo->query("SELECT id, office_no FROM office_locations$w ORDER BY office_no")->fetchAll(PDO::FETCH_KEY_PAIR),
    ];
}

/**
 * Profile > Update my information: an employee corrects his/her own details ONCE (middle name, email, phone, title, department,
 * work station, office). Check number, first name and surname stay locked. Afterwards employees.self_updated_at is set and only
 * the administrator (Settings > Employees) can change the details - or allow one more update. Returns a summary of what changed.
 */
function employee_self_update(PDO $pdo, int $userId, array $in): string
{
    $email = emp_clean((string)($in['email_address'] ?? '')); $phone = emp_clean((string)($in['phone_number'] ?? '')); $mid = emp_clean((string)($in['middlename'] ?? ''));
    $title = (int)($in['title'] ?? 0); $dept = (int)($in['department'] ?? 0); $station = (int)($in['work_station'] ?? 0); $office = (int)($in['office_location'] ?? 0);
    // every field of the self-update is compulsory
    if ($mid === '') throw new RuntimeException('Enter your middle name.');
    if (!preg_match("/^[\\p{L}][\\p{L} '.-]{0,99}$/u", $mid)) throw new RuntimeException('Enter a valid middle name (letters, spaces, hyphen, apostrophe).');
    if ($email === '') throw new RuntimeException('Enter your email address.');
    if (mb_strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter a valid email address.');
    if ($phone === '') throw new RuntimeException('Enter your phone number.');
    if (!preg_match('/^\+?[0-9 ()-]{7,20}$/', $phone)) throw new RuntimeException('Enter a valid phone number (digits, spaces, + ( ) - only).');
    $exists = static function (string $sql, array $p) use ($pdo): bool { $s = $pdo->prepare($sql); $s->execute($p); return (bool)$s->fetchColumn(); };
    if (!$exists('SELECT id FROM titles WHERE id=? AND is_active=1', [$title])) throw new RuntimeException('Select your title.');
    if (!$exists('SELECT id FROM departments WHERE id=? AND is_active=1', [$dept])) throw new RuntimeException('Select your department.');
    if (!$exists('SELECT id FROM work_stations WHERE id=? AND is_active=1', [$station])) throw new RuntimeException('Select your work station.');
    if ($office < 1) throw new RuntimeException('Select your office.');
    if (!$exists('SELECT id FROM office_locations WHERE id=? AND is_active=1', [$office])) throw new RuntimeException('Select a valid office.');

    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT e.* FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? FOR UPDATE'); $q->execute([$userId]);
        $old = $q->fetch(PDO::FETCH_ASSOC);
        if (!$old) throw new RuntimeException('Your account is not linked to an employee record. Please contact the administrator.');
        if ($old['self_updated_at'] !== null) throw new RuntimeException('You have already updated your information. Further changes are made by the administrator.');
        $id = (int)$old['id'];
        if ($exists('SELECT id FROM employees WHERE email_address=? AND id<>?', [$email, $id])) throw new RuntimeException('That email address already belongs to another employee.');
        if ($exists('SELECT id FROM employees WHERE phone_number=? AND id<>?', [$phone, $id])) throw new RuntimeException('That phone number already belongs to another employee.');
        $new = ['middlename' => $mid, 'email_address' => $email, 'phone_number' => $phone, 'title' => $title, 'department' => $dept, 'work_station' => $station, 'office_location' => $office];
        $pdo->prepare('UPDATE employees SET middlename=?, email_address=?, phone_number=?, title=?, department=?, work_station=?, office_location=?, self_updated_at=NOW() WHERE id=?')
            ->execute([...array_values($new), $id]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    // audit: what changed, old -> new, with names instead of ids
    [$titles, $depts, $stations, $offices] = emp_lookups($pdo);
    $label = ['middlename' => 'Middle name', 'email_address' => 'Email', 'phone_number' => 'Phone', 'title' => 'Title', 'department' => 'Department', 'work_station' => 'Work station', 'office_location' => 'Office'];
    $show = static function (string $k, $v) use ($titles, $depts, $stations, $offices): string {
        if ($v === null || $v === '') return '-';
        return match ($k) { 'title' => $titles[(int)$v] ?? (string)$v, 'department' => $depts[(int)$v] ?? (string)$v, 'work_station' => $stations[(int)$v] ?? (string)$v, 'office_location' => $offices[(int)$v] ?? (string)$v, default => (string)$v };
    };
    $changes = [];
    foreach ($new as $k => $v) if ((string)($old[$k] ?? '') !== (string)($v ?? '')) $changes[] = $label[$k] . ': ' . $show($k, $old[$k]) . ' -> ' . $show($k, $v);
    $summary = $changes ? implode('; ', $changes) : 'no changes (details confirmed)';
    write_audit_log('employee.self_updated', 'Employee ' . $old['check_no'] . ' updated his/her own details: ' . $summary, $userId);
    return $summary;
}

/** Handles save_employee / toggle_employee. Returns the redirect URL; throws RuntimeException with a user-facing message. */
function settings_employee_handle(PDO $pdo, string $action, array $in, int $actorUserId): string
{
    if ($action === 'toggle_employee') {
        if (!user_can('deactivate_employees')) throw new RuntimeException('You do not have permission to deactivate or reactivate employees.');
        $id = (int)($in['employee_id'] ?? 0); $to = (int)($in['to_status'] ?? 0);   // activity_statuses.id: 1 = Active, 2 = Inactive
        if ($id < 1 || !in_array($to, [1, 2], true)) throw new RuntimeException('Invalid request.');
        $st = $pdo->prepare('SELECT e.id, e.check_no, e.is_active, u.id AS user_id FROM employees e LEFT JOIN users u ON u.employee_id=e.id WHERE e.id=? FOR UPDATE');
        $pdo->beginTransaction();
        try {
            $st->execute([$id]); $emp = $st->fetch(PDO::FETCH_ASSOC);
            if (!$emp) throw new RuntimeException('Employee not found.');
            if ($to === 2 && (int)($emp['user_id'] ?? 0) === $actorUserId) throw new RuntimeException('You cannot deactivate your own employee record.');
            if ((int)$emp['is_active'] === $to) throw new RuntimeException('The employee is already ' . ($to === 1 ? 'active' : 'inactive') . '.');
            $pdo->prepare('UPDATE employees SET is_active=? WHERE id=?')->execute([$to, $id]);
            if ($to === 2 && $emp['user_id']) {   // a deactivated employee can no longer sign in: close the account and revoke sessions
                $pdo->prepare('UPDATE users SET is_active=0, auth_version=auth_version+1 WHERE id=?')->execute([(int)$emp['user_id']]);
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        write_audit_log($to === 1 ? 'employee.reactivated' : 'employee.deactivated', ($to === 1 ? 'Reactivated' : 'Deactivated') . ' employee ' . $emp['check_no'], $emp['user_id'] ? (int)$emp['user_id'] : null);
        return 'settings.php?tab=employees&saved=' . ($to === 1 ? 'activated' : 'deactivated');
    }

    // ---- save_employee (add or edit) ----
    $id = (int)($in['employee_id'] ?? 0);
    if ($id > 0 ? !user_can('edit_employees') : !user_can('add_employees')) throw new RuntimeException('You do not have permission to ' . ($id > 0 ? 'edit' : 'add') . ' employees.');
    $email = emp_clean((string)($in['email_address'] ?? '')); $phone = emp_clean((string)($in['phone_number'] ?? ''));
    $title = (int)($in['title'] ?? 0); $dept = (int)($in['department'] ?? 0); $station = (int)($in['work_station'] ?? 0); $office = (int)($in['office_location'] ?? 0);
    if ($email !== '' && (mb_strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL))) throw new RuntimeException('Enter a valid email address.');
    if ($phone !== '' && !preg_match('/^\+?[0-9 ()-]{7,20}$/', $phone)) throw new RuntimeException('Enter a valid phone number (digits, spaces, + ( ) - only).');
    $exists = static function (string $sql, array $p) use ($pdo): bool { $s = $pdo->prepare($sql); $s->execute($p); return (bool)$s->fetchColumn(); };
    if (!$exists('SELECT id FROM titles WHERE id=?', [$title])) throw new RuntimeException('Select a valid title.');
    if (!$exists('SELECT id FROM departments WHERE id=?', [$dept])) throw new RuntimeException('Select a valid department.');
    if (!$exists('SELECT id FROM work_stations WHERE id=? AND is_active=1', [$station])) throw new RuntimeException('Select a valid work station.');
    if ($office > 0 && !$exists('SELECT id FROM office_locations WHERE id=?', [$office])) throw new RuntimeException('Select a valid office.');
    if ($email !== '' && $exists('SELECT id FROM employees WHERE email_address=? AND id<>?', [$email, $id])) throw new RuntimeException('That email address already belongs to another employee.');
    if ($phone !== '' && $exists('SELECT id FROM employees WHERE phone_number=? AND id<>?', [$phone, $id])) throw new RuntimeException('That phone number already belongs to another employee.');

    if ($id > 0) {
        // Check number and names are intentionally NOT part of this UPDATE - and any posted values are ignored.
        $u = $pdo->prepare('UPDATE employees SET email_address=?, phone_number=?, title=?, department=?, work_station=?, office_location=? WHERE id=?');
        $u->execute([$email !== '' ? $email : null, $phone !== '' ? $phone : null, $title, $dept, $station, $office > 0 ? $office : null, $id]);
        $c = $pdo->prepare('SELECT check_no FROM employees WHERE id=?'); $c->execute([$id]); $chk = $c->fetchColumn();
        if ($chk === false) throw new RuntimeException('Employee not found.');
        // "Allow one more update": the employee may again correct his/her own details once (Profile > Update my information)
        if (!empty($in['allow_self_update'])) {
            $pdo->prepare('UPDATE employees SET self_updated_at=NULL WHERE id=?')->execute([$id]);
            write_audit_log('employee.self_update_unlocked', 'Allowed employee ' . $chk . ' to update his/her own details once more');
        }
        write_audit_log('employee.updated', 'Updated employee ' . $chk);
        return 'settings.php?tab=employees&saved=updated';
    }

    $check = emp_clean((string)($in['check_no'] ?? ''));
    $first = emp_clean((string)($in['firstname'] ?? '')); $mid = emp_clean((string)($in['middlename'] ?? '')); $sur = emp_clean((string)($in['surname'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._\/-]{3,50}$/', $check)) throw new RuntimeException('The check number must be 3-50 characters (letters, digits, . _ / -).');
    $nameOk = static fn(string $n, bool $req): bool => $n === '' ? !$req : (bool)preg_match("/^[\\p{L}][\\p{L} '.-]{0,99}$/u", $n);
    if (!$nameOk($first, true) || !$nameOk($sur, true) || !$nameOk($mid, false)) throw new RuntimeException('Enter valid first name and surname (letters, spaces, hyphen, apostrophe); the middle name is optional.');
    if ($exists('SELECT id FROM employees WHERE check_no=?', [$check])) throw new RuntimeException('An employee with that check number already exists.');
    $pdo->prepare('INSERT INTO employees (check_no, firstname, middlename, surname, email_address, phone_number, title, department, work_station, office_location, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,1)')
        ->execute([$check, $first, $mid !== '' ? $mid : null, $sur, $email !== '' ? $email : null, $phone !== '' ? $phone : null, $title, $dept, $station, $office > 0 ? $office : null]);
    write_audit_log('employee.created', 'Added employee ' . $check);
    return 'settings.php?tab=employees&saved=added';
}
