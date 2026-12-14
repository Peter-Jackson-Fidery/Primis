<?php
declare(strict_types=1);
/** Attendance configuration: devices, enrolments, schedules, holidays, leave (add / edit / activate-deactivate) + device actions. */
require_once __DIR__ . '/attendance.php';

/**
 * Field types: text, int, ip, time, date, select (opt = list of [value => label]), days, checkbox.
 * 'perm' is the permission suffix: view_/add_/edit_/deactivate_ + perm.
 */
const ATT_DEACTIVATION_REASONS = ['Deceased', 'Transferred out', 'Retired', 'Resigned / terminated', 'Contract ended', 'Study or long leave', 'Exempted from attendance', 'Other'];

const ATC_PROOF_MAX = 5 * 1024 * 1024;
const ATC_PROOF_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
const ATC_PROOF_STORAGE = '/storage/leave-proofs';   // under the project root, never web-accessible

const ATC_TABS = [
    'devices' => ['table' => 'att_devices', 'perm' => 'att_devices', 'label' => 'Device', 'plural' => 'Devices', 'icon' => 'fa-plug', 'intro' => 'Fingerprint terminals on the local network. PRIMIS connects to each device to download punches.',
        'fields' => [
            'name' => ['Device name', 'text', 'req' => 1, 'max' => 100, 'help' => 'e.g. Main Gate MB1000'],
            'ip_address' => ['IP address', 'ip', 'req' => 1, 'help' => 'Shown on the device: Menu > Comm. > Ethernet'],
            'port' => ['Port', 'int', 'req' => 1, 'min' => 1, 'max' => 65535, 'default' => 4370],
            'protocol' => ['Protocol', 'select', 'req' => 1, 'opt' => ['tcp' => 'TCP (recommended)', 'udp' => 'UDP'], 'default' => 'tcp'],
            'comm_key' => ['Comm Key', 'int', 'min' => 0, 'max' => 999999, 'default' => 0, 'help' => '0 unless a communication password is set on the device.'],
            'location' => ['Location', 'text', 'max' => 120],
        ]],
    'enrolments' => ['table' => 'att_enrolments', 'perm' => 'att_enrolments', 'label' => 'Enrolment', 'plural' => 'Enrolments', 'icon' => 'fa-id-card-o', 'intro' => 'Links each employee to the User ID used on the fingerprint terminal. Fingers are enrolled on the terminal itself.',
        'fields' => [
            'employee_id' => ['Employee', 'select', 'req' => 1, 'source' => 'employees', 'lockOnEdit' => 1],
            'pin' => ['Device User ID', 'text', 'req' => 1, 'max' => 24, 'pattern' => '/^[A-Za-z0-9]{1,24}$/', 'help' => 'Letters/numbers only. Usually the check number.'],
            'schedule_id' => ['Work schedule', 'select', 'source' => 'schedules', 'blank' => 'Default schedule'],
        ]],
    'schedules' => ['table' => 'att_schedules', 'perm' => 'att_schedules', 'label' => 'Schedule', 'plural' => 'Schedules', 'icon' => 'fa-clock-o', 'intro' => 'Working hours used to decide who is late, absent or left early.',
        'wide' => 'modal-xl',   // wide form of this size: 'col' places each field in the Bootstrap grid
        'fields' => [
            'name' => ['Schedule name', 'text', 'req' => 1, 'max' => 80, 'col' => 'col-12 col-lg-6'],
            'start_time' => ['Start time', 'time', 'req' => 1, 'default' => '07:30', 'col' => 'col-sm-6 col-lg-3'],
            'end_time' => ['End time', 'time', 'req' => 1, 'default' => '15:30', 'col' => 'col-sm-6 col-lg-3'],
            'grace_minutes' => ['Grace (minutes)', 'int', 'req' => 1, 'min' => 0, 'max' => 180, 'default' => 15, 'col' => 'col-12 col-lg-4', 'help' => 'Arriving within this time after the start is not late.'],
            'working_days' => ['Working days', 'days', 'req' => 1, 'default' => '1,2,3,4,5', 'col' => 'col-12 col-lg-8'],
            'single_punch_cutoff' => ['Single-punch cut-off time', 'time', 'req' => 1, 'default' => '12:00', 'col' => 'col-12', 'help' => 'When an employee has only ONE punch in a day: before this time it is read as the check-in (check-out missing); from this time it is read as the check-out (check-in missing). Either way the day is listed under Exceptions.'],
            'ot_weekday_min' => ['Extra duty: minutes after closing time (working days)', 'int', 'req' => 1, 'min' => 1, 'max' => 600, 'default' => 60, 'col' => 'col-12 col-lg-4', 'help' => 'After-hours work counts as extra duty only when the last punch is at least this many minutes after the end time.'],
            'ot_weekend_min' => ['Extra duty: minimum minutes on a weekend', 'int', 'req' => 1, 'min' => 0, 'max' => 1440, 'default' => 0, 'col' => 'col-12 col-lg-4', 'help' => 'Minutes worked (first to last punch) needed for a Saturday/Sunday to count. 0 = any weekend punch counts.'],
            'ot_holiday_min' => ['Extra duty: minimum minutes on a public holiday', 'int', 'req' => 1, 'min' => 0, 'max' => 1440, 'default' => 0, 'col' => 'col-12 col-lg-4', 'help' => 'Same for public holidays. 0 = any punch counts.'],
            'is_default' => ['Default schedule', 'checkbox', 'help' => 'Used by every employee without a schedule of their own.'],
        ]],
    'holidays' => ['table' => 'att_holidays', 'perm' => 'att_holidays', 'label' => 'Holiday', 'plural' => 'Holidays', 'icon' => 'fa-calendar', 'intro' => 'Public holidays. Nobody is absent on a holiday.',
        'fields' => [
            'holiday_date' => ['Date', 'date', 'req' => 1],
            'name' => ['Holiday name', 'text', 'req' => 1, 'max' => 120],
        ]],
    'leaves' => ['table' => 'att_leaves', 'perm' => 'att_leaves', 'label' => 'Leave / absence', 'plural' => 'Leaves & Absence', 'icon' => 'fa-plane', 'intro' => 'Approved leave or official absence. Employees on leave are not counted absent.',
        'wide' => 'modal-lg',
        'fields' => [
            'employee_id' => ['Employee', 'select', 'req' => 1, 'source' => 'employees', 'lockOnEdit' => 1, 'col' => 'col-12 col-lg-6'],
            'leave_type' => ['Type', 'select', 'req' => 1, 'opt' => 'leave_types', 'col' => 'col-12 col-lg-6', 'help' => 'Sick leave, Excused sick days and Official permission are not entered here: they come from their own pages, once approved.'],
            'from_date' => ['From', 'date', 'req' => 1, 'col' => 'col-sm-6 col-lg-3'],
            'to_date' => ['To', 'date', 'req' => 1, 'col' => 'col-sm-6 col-lg-3'],
            'remarks' => ['Remarks', 'text', 'max' => 255, 'col' => 'col-12 col-lg-6'],
            'proof' => ['Proof document', 'file', 'col' => 'col-12', 'help' => 'Required for every type: approval letter, leave form or other document. PDF, JPG or PNG, up to 5 MB.'],
        ]],
    'leave_types' => ['table' => 'att_absence_types', 'perm' => 'att_leaves', 'label' => 'Leave type', 'plural' => 'Leave Types', 'icon' => 'fa-tags', 'intro' => 'The types offered in Leaves & Absence. Sick leave, Excused sick day and Official permission come only from their own approval, so they are fixed.',
        'fields' => [
            'name' => ['Type name', 'text', 'req' => 1, 'max' => 40],
            'so_reference' => ['Standing Order', 'text', 'max' => 40, 'help' => 'Optional, e.g. SO H.1, H.4, H.5. Shown next to the type in Leaves & Absence.'],
            'sort_order' => ['Order in the list', 'int', 'req' => 1, 'min' => 0, 'max' => 9999, 'default' => 100, 'help' => 'Lower numbers come first.'],
        ]],
];

/** Sick leave and Excused sick day: written only when the HRO accepts proof (sick sheet or emergency document), never typed into Leaves & Absence. */
function atc_is_proof_leave(PDO $pdo, string $type): bool
{
    static $names = null;
    $names ??= $pdo->query('SELECT name FROM att_absence_types WHERE proof_only=1')->fetchAll(PDO::FETCH_COLUMN);
    return in_array($type, $names, true);
}

/** Checks the uploaded proof and stores it outside the web folder. Returns the att_leaves columns. The type is read from the content, not the name. */
function atc_store_proof(array $file): array
{
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The proof document is larger than 5 MB.' : 'The proof document could not be uploaded. Please try again.');
    if ((int)$file['size'] > ATC_PROOF_MAX) throw new RuntimeException('The proof document is larger than 5 MB.');
    if (!is_uploaded_file((string)$file['tmp_name'])) throw new RuntimeException('Invalid upload.');
    $mime = (string)((new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '');
    if (!isset(ATC_PROOF_TYPES[$mime])) throw new RuntimeException('The proof document must be a PDF, JPG or PNG file.');
    $dir = dirname(__DIR__) . ATC_PROOF_STORAGE;
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('File storage could not be prepared.');
    $stored = bin2hex(random_bytes(20)) . '.' . ATC_PROOF_TYPES[$mime];
    if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $stored)) throw new RuntimeException('The proof document could not be saved.');
    return ['proof_name' => mb_substr(basename((string)$file['name']), 0, 250), 'proof_stored' => $stored, 'proof_mime' => $mime, 'proof_size' => (int)$file['size'], 'proof_by' => current_user_id(), 'proof_at' => date('Y-m-d H:i:s')];
}

function atc_can(string $tab, string $action): bool { return user_can($action . '_' . ATC_TABS[$tab]['perm']); }
function atc_url(string $tab, string $saved = ''): string { return 'attendance-configuration.php?tab=' . $tab . ($saved !== '' ? '&saved=' . $saved : ''); }

/** Select options for a field: [value => label]. */
function atc_options(PDO $pdo, array $f): array
{
    $src = $f['source'] ?? null; $opt = $f['opt'] ?? [];
    if ($opt === 'leave_types') {   // the stored value is the name; the label adds the Standing Order
        $o = []; foreach ($pdo->query('SELECT name, so_reference FROM att_absence_types WHERE is_active=1 AND proof_only=0 ORDER BY sort_order, name')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['name']] = $r['name'] . ($r['so_reference'] ? ' (' . $r['so_reference'] . ')' : '');
        return $o;
    }
    if ($src === 'employees') {
        $o = [];
        foreach ($pdo->query("SELECT id, check_no, TRIM(CONCAT_WS(' ', firstname, NULLIF(middlename,''), surname)) AS name FROM employees WHERE is_active=1 ORDER BY firstname, surname")->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['id']] = $r['name'] . ' (' . $r['check_no'] . ')';
        return $o;
    }
    if ($src === 'schedules') {
        $o = []; foreach ($pdo->query('SELECT id, name FROM att_schedules WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['id']] = $r['name'];
        return $o;
    }
    return $opt;
}

/** Validate and clean one submitted form. Returns column => value. Throws RuntimeException(message). */
function atc_clean(PDO $pdo, string $tab, array $in, int $id): array
{
    $c = ATC_TABS[$tab]; $out = [];
    foreach ($c['fields'] as $k => $f) {
        $label = $f[0]; $type = $f[1]; $v = $in[$k] ?? '';
        if ($type === 'days') {
            $d = array_values(array_unique(array_map('intval', (array)$v))); sort($d);
            $d = array_values(array_filter($d, fn($x) => $x >= 1 && $x <= 7));
            if (!$d && !empty($f['req'])) throw new RuntimeException('Select at least one working day.');
            $out[$k] = implode(',', $d); continue;
        }
        if ($type === 'file') continue;   // handled in atc_handle, once the rest of the form is valid
        if ($type === 'checkbox') { $out[$k] = !empty($in[$k]) ? 1 : 0; continue; }
        $v = is_array($v) ? '' : trim((string)preg_replace('/\s+/u', ' ', (string)$v));
        if ($id > 0 && !empty($f['lockOnEdit'])) continue;   // e.g. the employee of an enrolment never changes
        if ($v === '') {
            if (!empty($f['req'])) throw new RuntimeException($label . ' is required.');
            $out[$k] = ($type === 'int') ? ($f['default'] ?? 0) : null; continue;
        }
        switch ($type) {
            case 'text': if (mb_strlen($v) > ($f['max'] ?? 255)) throw new RuntimeException($label . ' is too long (maximum ' . ($f['max'] ?? 255) . ' characters).');
                if (!empty($f['pattern']) && !preg_match($f['pattern'], $v)) throw new RuntimeException($label . ' contains characters that are not allowed.'); break;
            case 'int': if (!preg_match('/^\d+$/', $v) || (int)$v < ($f['min'] ?? 0) || (int)$v > ($f['max'] ?? 2147483647)) throw new RuntimeException($label . ' must be a number between ' . ($f['min'] ?? 0) . ' and ' . ($f['max'] ?? 2147483647) . '.'); $v = (int)$v; break;
            case 'ip': if (!filter_var($v, FILTER_VALIDATE_IP) && !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]{0,61}[A-Za-z0-9])?$/', $v)) throw new RuntimeException($label . ' is not a valid IP address or host name.'); break;
            case 'time': if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $v)) throw new RuntimeException($label . ' is not a valid time.'); $v = strlen($v) === 5 ? $v . ':00' : $v; break;
            case 'date': $dt = DateTime::createFromFormat('Y-m-d', $v); if (!$dt || $dt->format('Y-m-d') !== $v) throw new RuntimeException($label . ' is not a valid date.'); break;
            case 'select': $opts = atc_options($pdo, $f); if (!isset($opts[$v])) throw new RuntimeException('Select a valid ' . strtolower($label) . '.'); if (($f['source'] ?? '') !== '') $v = (int)$v; break;
        }
        $out[$k] = $v;
    }
    return $out;
}

/** A leave cannot cover a day the employee punched: the punch shows he/she came to work. Names the days. */
function atc_refuse_punched_days(PDO $pdo, int $employeeId, string $from, string $to): void
{
    $q = $pdo->prepare('SELECT DISTINCT DATE(p.punched_at) FROM att_punches p JOIN att_enrolments en ON en.pin=p.pin WHERE en.employee_id=? AND p.punched_at >= ? AND p.punched_at < ? + INTERVAL 1 DAY ORDER BY 1');
    $q->execute([$employeeId, $from, $to]);
    $days = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$days) return;
    $txt = implode(', ', array_map(fn($d) => date('d M Y', strtotime((string)$d)), array_slice($days, 0, 5))) . (count($days) > 5 ? ' and ' . (count($days) - 5) . ' more' : '');
    throw new RuntimeException('Cannot save: the employee punched on ' . $txt . '. Leave a punched day out, or use separate records around it.');
}

/** Extra business rules + uniqueness per tab. */
function atc_check(PDO $pdo, string $tab, array $d, int $id): void
{
    $uniq = function (string $sql, array $a, string $msg) use ($pdo): void { $s = $pdo->prepare($sql); $s->execute($a); if ($s->fetchColumn()) throw new RuntimeException($msg); };
    switch ($tab) {
        case 'devices':
            $uniq('SELECT id FROM att_devices WHERE name=? AND id<>?', [$d['name'], $id], '"' . $d['name'] . '" already exists.');
            $uniq('SELECT id FROM att_devices WHERE ip_address=? AND port=? AND id<>?', [$d['ip_address'], $d['port'], $id], 'A device with this IP address and port already exists.'); break;
        case 'enrolments':
            $uniq('SELECT id FROM att_enrolments WHERE pin=? AND id<>?', [$d['pin'], $id], 'Device User ID ' . $d['pin'] . ' is already used by another employee.');
            if ($id === 0) $uniq('SELECT id FROM att_enrolments WHERE employee_id=?', [$d['employee_id']], 'This employee is already enrolled.'); break;
        case 'schedules':
            if ($d['end_time'] <= $d['start_time']) throw new RuntimeException('End time must be after the start time.');
            $uniq('SELECT id FROM att_schedules WHERE name=? AND id<>?', [$d['name'], $id], '"' . $d['name'] . '" already exists.'); break;
        case 'holidays':
            $uniq('SELECT id FROM att_holidays WHERE holiday_date=? AND id<>?', [$d['holiday_date'], $id], 'A holiday is already defined on this date.'); break;
        case 'leave_types':
            $uniq('SELECT id FROM att_absence_types WHERE name=? AND id<>?', [$d['name'], $id], '"' . $d['name'] . '" already exists.'); break;
        case 'leaves':
            if ($d['to_date'] < ($d['from_date'] ?? '')) throw new RuntimeException('"To" date cannot be before "From" date.');
            if (($d['from_date'] ?? '') !== '' && (strtotime($d['to_date']) - strtotime($d['from_date'])) / 86400 > 366) throw new RuntimeException('A leave record cannot be longer than one year.');
            $emp = (int)($d['employee_id'] ?? 0);   // on edit the employee is locked, so read it from the record
            if ($emp === 0 && $id > 0) { $s = $pdo->prepare('SELECT employee_id FROM att_leaves WHERE id=?'); $s->execute([$id]); $emp = (int)$s->fetchColumn(); }
            atc_refuse_punched_days($pdo, $emp, (string)$d['from_date'], (string)$d['to_date']); break;
    }
}

function atc_describe(string $tab, array $d): string { return $d['name'] ?? $d['pin'] ?? $d['holiday_date'] ?? ($d['from_date'] ?? '') . ' - ' . ($d['to_date'] ?? ''); }

/** Handles save_item / toggle_item. Returns the redirect URL; throws RuntimeException for the user. */
function atc_handle(PDO $pdo, string $tab, string $action, array $in): string
{
    $c = ATC_TABS[$tab]; $T = $c['table']; $id = (int)($in['item_id'] ?? 0);
    if ($action === 'toggle_item') {
        if (!atc_can($tab, 'deactivate')) throw new RuntimeException('You do not have permission to activate or deactivate ' . strtolower($c['plural']) . '.');
        $to = (int)($in['to'] ?? -1);
        if ($id < 1 || !in_array($to, [0, 1], true)) throw new RuntimeException('Invalid request.');
        if ($tab === 'schedules' && $to === 0) { $s = $pdo->prepare('SELECT is_default FROM att_schedules WHERE id=?'); $s->execute([$id]); if ((int)$s->fetchColumn() === 1) throw new RuntimeException('The default schedule cannot be deactivated. Make another schedule the default first.'); }
        if ($tab === 'leave_types') { $s = $pdo->prepare('SELECT proof_only FROM att_absence_types WHERE id=?'); $s->execute([$id]); if ((int)$s->fetchColumn() === 1) throw new RuntimeException('This type comes from accepted proof, so it is fixed.'); }
        if ($tab === 'leaves' && $to === 1) {   // activating must pass the same rules as adding
            $s = $pdo->prepare('SELECT employee_id, leave_type, from_date, to_date FROM att_leaves WHERE id=?'); $s->execute([$id]); $l = $s->fetch(PDO::FETCH_ASSOC);
            if (!$l) throw new RuntimeException('Record not found.');
            if (atc_is_proof_leave($pdo, (string)$l['leave_type'])) throw new RuntimeException($l['leave_type'] . ' comes from its own approval process, so it cannot be activated here.');
            $s = $pdo->prepare('SELECT is_active FROM att_absence_types WHERE name=?'); $s->execute([$l['leave_type']]); if ((int)$s->fetchColumn() !== 1) throw new RuntimeException('The type "' . $l['leave_type'] . '" is no longer active. Activate the type first.');
            atc_refuse_punched_days($pdo, (int)$l['employee_id'], (string)$l['from_date'], (string)$l['to_date']);
        }
        $why = '';
        if ($tab === 'enrolments' && $to === 0) {
            $reason = trim((string)($in['reason'] ?? '')); $remarks = trim((string)preg_replace('/\s+/u', ' ', (string)($in['remarks'] ?? '')));
            if (!in_array($reason, ATT_DEACTIVATION_REASONS, true)) throw new RuntimeException('Select the reason for deactivating this employee.');
            if ($reason === 'Other' && mb_strlen($remarks) < 3) throw new RuntimeException('Please explain the reason in the remarks.');
            if (mb_strlen($remarks) > 255) throw new RuntimeException('Remarks are too long (maximum 255 characters).');
            $pdo->prepare('UPDATE att_enrolments SET is_active=0, deactivated_reason=?, deactivated_remarks=?, deactivated_at=NOW(), deactivated_by=? WHERE id=?')->execute([$reason, $remarks !== '' ? $remarks : null, current_user_id(), $id]);
            $why = ' (' . $reason . ($remarks !== '' ? ': ' . $remarks : '') . ')';
        } elseif ($tab === 'enrolments') {
            $pdo->prepare('UPDATE att_enrolments SET is_active=1, deactivated_reason=NULL, deactivated_remarks=NULL, deactivated_at=NULL, deactivated_by=NULL WHERE id=?')->execute([$id]);
        } else {
            $pdo->prepare("UPDATE `$T` SET is_active=? WHERE id=?")->execute([$to, $id]);
        }
        write_audit_log('attendance_config.' . ($to ? 'activated' : 'deactivated'), ($to ? 'Activated ' : 'Deactivated ') . strtolower($c['label']) . ' #' . $id . $why);
        return atc_url($tab, $to ? 'activated' : 'deactivated');
    }
    if ($id > 0 ? !atc_can($tab, 'edit') : !atc_can($tab, 'add')) throw new RuntimeException('You do not have permission to ' . ($id > 0 ? 'edit' : 'add') . ' ' . strtolower($c['plural']) . '.');
    $hadProof = false;
    if ($id > 0 && $tab === 'leaves') {
        $x = $pdo->prepare('SELECT leave_type, proof_stored FROM att_leaves WHERE id=?'); $x->execute([$id]); $was = $x->fetch(PDO::FETCH_ASSOC);
        if (!$was) throw new RuntimeException('Record not found.');
        if (atc_is_proof_leave($pdo, (string)$was['leave_type'])) throw new RuntimeException($was['leave_type'] . ' comes from its own approval process, so it cannot be edited here.');
        $hadProof = !empty($was['proof_stored']);
    }
    if ($id > 0 && $tab === 'leave_types') { $x = $pdo->prepare('SELECT proof_only FROM att_absence_types WHERE id=?'); $x->execute([$id]); if ((int)$x->fetchColumn() === 1) throw new RuntimeException('This type comes from accepted proof, so it is fixed.'); }
    $d = atc_clean($pdo, $tab, $in, $id);
    atc_check($pdo, $tab, $d, $id);
    $newProof = '';
    if ($tab === 'leaves') {   // the proof is a must: on every new record, and on an older record that has none
        $file = $_FILES['proof'] ?? null;
        if ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { $d += atc_store_proof($file); $newProof = dirname(__DIR__) . ATC_PROOF_STORAGE . '/' . $d['proof_stored']; }
        elseif (!$hadProof) throw new RuntimeException('Attach the proof document.');
    }
    $pdo->beginTransaction();
    try {
        if ($tab === 'schedules' && !empty($d['is_default'])) $pdo->exec('UPDATE att_schedules SET is_default=0');
        if ($tab === 'schedules' && $id > 0 && empty($d['is_default'])) { $s = $pdo->prepare('SELECT is_default FROM att_schedules WHERE id=?'); $s->execute([$id]); if ((int)$s->fetchColumn() === 1) $d['is_default'] = 1; }   // keep one default
        if ($id > 0) {
            $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($d)));
            $u = $pdo->prepare("UPDATE `$T` SET $set WHERE id=?"); $u->execute([...array_values($d), $id]);
        } else {
            if ($tab === 'leaves') $d['created_by'] = current_user_id();
            $cols = implode(',', array_map(fn($k) => "`$k`", array_keys($d)));
            $pdo->prepare("INSERT INTO `$T` ($cols) VALUES (" . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d));
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($newProof !== '') @unlink($newProof); throw $e; }
    write_audit_log('attendance_config.' . ($id > 0 ? 'updated' : 'created'), ($id > 0 ? 'Updated ' : 'Added ') . strtolower($c['label']) . ' "' . atc_describe($tab, $d) . '"');
    return atc_url($tab, $id > 0 ? 'updated' : 'added');
}

/* ---------------------------------------------------------------- device / enrolment actions */

function atc_device(PDO $pdo, int $id): array
{
    $s = $pdo->prepare('SELECT * FROM att_devices WHERE id=?'); $s->execute([$id]); $d = $s->fetch(PDO::FETCH_ASSOC);
    if (!$d) throw new RuntimeException('Device not found.');
    return $d;
}

/** Test connection: returns a readable summary. */
function atc_test_device(PDO $pdo, int $id): string
{
    $d = atc_device($pdo, $id); $zk = att_device_client($d, 6);
    try {
        $zk->connect(); $serial = ''; try { $serial = trim($zk->getOption('~SerialNumber')); } catch (Throwable $e) {}
        $time = $zk->getTime(); $sz = $zk->getSizes();
        $pdo->prepare('UPDATE att_devices SET serial_number=COALESCE(NULLIF(?, \'\'), serial_number) WHERE id=?')->execute([$serial, $id]);
        return $d['name'] . ' is reachable. ' . ($serial !== '' ? 'Serial ' . $serial . '. ' : '') . 'Device clock: ' . $time . '. Users: ' . $sz['users'] . ', punches stored: ' . $sz['records'] . '.';
    } finally { $zk->disconnect(); }
}

/** Create an enrolment for every active employee without one, using the check number as the device User ID. */
function atc_auto_enrol(PDO $pdo): array
{
    $made = 0; $skipped = 0;
    $emps = $pdo->query("SELECT e.id, e.check_no FROM employees e WHERE e.is_active=1 AND NOT EXISTS (SELECT 1 FROM att_enrolments en WHERE en.employee_id=e.id) ORDER BY e.id")->fetchAll(PDO::FETCH_ASSOC);
    $ins = $pdo->prepare('INSERT IGNORE INTO att_enrolments (employee_id, pin) VALUES (?, ?)');
    foreach ($emps as $e) {
        $pin = preg_replace('/[^A-Za-z0-9]/', '', (string)$e['check_no']) ?? '';
        if ($pin === '' || strlen($pin) > 24) { $skipped++; continue; }
        $ins->execute([$e['id'], $pin]);
        if ($ins->rowCount() === 1) $made++; else $skipped++;
    }
    return ['made' => $made, 'skipped' => $skipped];
}

/**
 * Send enrolled employees (name + User ID) to the active devices. $employeeId = 0 for everyone.
 * @return list<array{device:string,ok:bool,message:string}>
 */
function atc_push_users(PDO $pdo, int $employeeId = 0): array
{
    $q = "SELECT en.id, en.pin, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name FROM att_enrolments en JOIN employees e ON e.id=en.employee_id WHERE en.is_active=1 AND e.is_active=1";
    $args = []; if ($employeeId > 0) { $q .= ' AND en.employee_id=?'; $args[] = $employeeId; }
    $st = $pdo->prepare($q . ' ORDER BY en.id'); $st->execute($args); $users = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$users) throw new RuntimeException('There are no active enrolments to send.');
    $res = [];
    foreach ($pdo->query('SELECT * FROM att_devices WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $zk = att_device_client($d, 8);
        try {
            $zk->connect(); $zk->disableDevice();
            $have = []; $maxUid = 0;
            foreach ($zk->getUsers() as $u) { $have[$u['pin']] = $u['uid']; $maxUid = max($maxUid, $u['uid']); }
            $n = 0;
            foreach ($users as $u) { $uid = $have[$u['pin']] ?? ++$maxUid; $zk->setUser((int)$uid, (string)$u['pin'], (string)$u['name']); $n++; }
            try { $zk->enableDevice(); } catch (Throwable $e) {}
            $res[] = ['device' => (string)$d['name'], 'ok' => true, 'message' => $n . ' employee(s) sent. Now enrol each fingerprint on the device (Menu > User Mgt > select the user > Enroll FP).'];
        } catch (Throwable $e) { $res[] = ['device' => (string)$d['name'], 'ok' => false, 'message' => $e->getMessage()]; }
        finally { $zk->disconnect(); }
    }
    if (!$res) throw new RuntimeException('There is no active device to send to.');
    if (array_filter($res, fn($r) => $r['ok'])) { $ids = array_column($users, 'id'); $pdo->exec('UPDATE att_enrolments SET last_pushed_at=NOW() WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'); }
    return $res;
}
