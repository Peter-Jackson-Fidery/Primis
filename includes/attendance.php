<?php
declare(strict_types=1);
/**
 * Attendance (ZKTeco terminals): punch download/import and the daily attendance rules.
 * Punches are stored raw (att_punches). Every day's result (present, late, absent ...) is computed from them
 * plus the work schedule, holidays and leave, so changing a schedule or adding a holiday corrects the past instantly.
 */
require_once __DIR__ . '/zk_client.php';

const ATT_MIN_GAP_MINUTES = 30;   // a second punch less than this after the first is treated as a double punch, not a check-out
const ATT_ST_PRESENT = 'Present', ATT_ST_LATE = 'Late', ATT_ST_ABSENT = 'Absent', ATT_ST_LEAVE = 'On Leave', ATT_ST_HOLIDAY = 'Holiday',
    ATT_ST_WEEKEND = 'Weekend', ATT_ST_AWAIT = 'Not yet in', ATT_ST_INCOMPLETE = 'Incomplete';
const ATT_STATUSES = [ATT_ST_PRESENT, ATT_ST_LATE, ATT_ST_INCOMPLETE, ATT_ST_ABSENT, ATT_ST_LEAVE, ATT_ST_HOLIDAY, ATT_ST_WEEKEND, ATT_ST_AWAIT];
const ATT_LEAVE_EXCUSED = 'Excused sick day';   // not written by the doctor: excused by the HRO, or lost waiting for the HRO's signature
const ATT_DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

function att_status_class(string $s): string
{
    return ['Present' => 'success', 'Late' => 'warning', 'Incomplete' => 'orange', 'Absent' => 'danger', 'On Leave' => 'primary', 'Holiday' => 'purple', 'Weekend' => 'secondary', 'Not yet in' => 'orange'][$s] ?? 'secondary';
}

/* ================================================================== punches in */

/** Insert punches in batches, ignoring ones already stored. Returns the number of NEW punches. */
function att_store_punches(PDO $pdo, int $deviceId, array $rows, string $source): int
{
    $new = 0;
    foreach (array_chunk($rows, 400) as $chunk) {
        $ph = []; $vals = [];
        foreach ($chunk as $r) {
            $ph[] = '(?,?,?,?,?,?)';
            array_push($vals, $deviceId, substr((string)$r['pin'], 0, 24), $r['punched_at'], $r['verify'] ?? null, $r['state'] ?? null, $source);
        }
        $st = $pdo->prepare('INSERT IGNORE INTO att_punches (device_id,pin,punched_at,verify_type,punch_state,source) VALUES ' . implode(',', $ph));
        $st->execute($vals);
        $new += $st->rowCount();
    }
    return $new;
}

function att_device_client(array $d, int $timeout = 6): ZkClient
{
    return new ZkClient((string)$d['ip_address'], (int)$d['port'], (string)$d['protocol'], (int)$d['comm_key'], $timeout);
}

/** Download the punch log of one device. Returns ['fetched'=>n, 'new'=>n]. Throws RuntimeException with a readable reason. */
function att_sync_device(PDO $pdo, array $dev): array
{
    $zk = att_device_client($dev, 8);
    try {
        $zk->connect();
        $serial = '';
        try { $serial = trim($zk->getOption('~SerialNumber')); } catch (Throwable $e) { /* optional */ }
        try { $zk->disableDevice(); } catch (Throwable $e) { /* optional */ }
        try { $rows = $zk->getAttendance(); } finally { try { $zk->enableDevice(); } catch (Throwable $e) { /* ignore */ } }
        $new = att_store_punches($pdo, (int)$dev['id'], $rows, 'device');
        $msg = count($rows) . ' punches read, ' . $new . ' new';
        $pdo->prepare("UPDATE att_devices SET last_sync_at=NOW(), last_sync_status='Success', last_sync_message=?, serial_number=COALESCE(NULLIF(?, ''), serial_number) WHERE id=?")->execute([$msg, $serial, $dev['id']]);
        return ['fetched' => count($rows), 'new' => $new];
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE att_devices SET last_sync_at=NOW(), last_sync_status='Failed', last_sync_message=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 250), $dev['id']]);
        throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage());
    } finally { $zk->disconnect(); }
}

/** Sync every active device. @return list<array{device:string,ok:bool,message:string}> */
function att_sync_all(PDO $pdo): array
{
    $out = [];
    foreach ($pdo->query('SELECT * FROM att_devices WHERE is_active=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $d) {
        try { $r = att_sync_device($pdo, $d); $out[] = ['device' => (string)$d['name'], 'ok' => true, 'message' => $r['fetched'] . ' punches read, ' . $r['new'] . ' new']; }
        catch (Throwable $e) { $out[] = ['device' => (string)$d['name'], 'ok' => false, 'message' => $e->getMessage()]; }
    }
    return $out;
}

/** Read punches from an exported file (terminal USB export "*.dat"/"*.txt", or CSV): "PIN <tab/comma/space> 2026-10-24 07:31:02 ...". */
function att_parse_punch_file(string $path): array
{
    $fh = @fopen($path, 'rb'); if (!$fh) throw new RuntimeException('The file could not be read.');
    $rows = []; $bad = 0; $n = 0;
    while (($line = fgets($fh)) !== false) {
        if (++$n > 500000) break;
        $line = trim(str_replace("\xEF\xBB\xBF", '', $line)); if ($line === '') continue;
        if (preg_match('/^\W*([A-Za-z0-9_\-]{1,24})\W+(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\W+(\d+))?(?:\W+(\d+))?/', $line, $m)) {
            if (!checkdate((int)$m[3], (int)$m[4], (int)$m[2])) { $bad++; continue; }
            $rows[] = ['pin' => $m[1], 'punched_at' => sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[2], $m[3], $m[4], $m[5], $m[6], $m[7] ?? 0), 'state' => isset($m[8]) && $m[8] !== '' ? (int)$m[8] : null, 'verify' => isset($m[9]) && $m[9] !== '' ? (int)$m[9] : null];
        } elseif (preg_match('/^\W*([A-Za-z0-9_\-]{1,24})\W+(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})[ T]+(\d{1,2}):(\d{2})(?::(\d{2}))?/', $line, $m)) {
            if (!checkdate((int)$m[3], (int)$m[2], (int)$m[4])) { $bad++; continue; }
            $rows[] = ['pin' => $m[1], 'punched_at' => sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[4], $m[3], $m[2], $m[5], $m[6], $m[7] ?? 0), 'state' => null, 'verify' => null];
        } else $bad++;
    }
    fclose($fh);
    return ['rows' => $rows, 'skipped' => $bad];
}

/* ================================================================== rules */

function att_default_schedule(PDO $pdo): array
{
    static $d = null;
    if ($d === null) {
        $d = $pdo->query('SELECT * FROM att_schedules WHERE is_active=1 ORDER BY is_default DESC, id LIMIT 1')->fetch(PDO::FETCH_ASSOC)
            ?: ['id' => 0, 'name' => 'Standard office hours', 'start_time' => '07:30:00', 'end_time' => '15:30:00', 'grace_minutes' => 15, 'working_days' => '1,2,3,4,5'];
    }
    return $d;
}

function att_hm(int $minutes): string { return sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60); }

/**
 * Attendance of enrolled employees for $from..$to (Y-m-d).
 * $opt: department (int), employee_id (int), status (string, daily filter), search (string)
 * @return array{rows:list<array>, days:list<string>, not_enrolled:int}
 */
function att_compute(PDO $pdo, string $from, string $to, array $opt = []): array
{
    $tsFrom = strtotime($from . ' 00:00:00'); $tsTo = strtotime($to . ' 00:00:00');
    if ($tsFrom === false || $tsTo === false || $tsTo < $tsFrom) return ['rows' => [], 'days' => [], 'not_enrolled' => 0];
    if (($tsTo - $tsFrom) / 86400 > 366) $tsTo = $tsFrom + 366 * 86400;
    $days = []; for ($t = $tsFrom; $t <= $tsTo; $t += 86400) $days[] = date('Y-m-d', $t);
    $to = end($days);

    $where = ['e.is_active = 1', 'en.is_active = 1']; $args = [];
    if (!empty($opt['department'])) { $where[] = 'e.department = ?'; $args[] = (int)$opt['department']; }
    if (!empty($opt['employee_id'])) { $where[] = 'e.id = ?'; $args[] = (int)$opt['employee_id']; }
    $st = $pdo->prepare("SELECT e.id, e.check_no, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name, d.name AS department, en.pin, en.schedule_id
        FROM att_enrolments en JOIN employees e ON e.id = en.employee_id LEFT JOIN departments d ON d.id = e.department
        WHERE " . implode(' AND ', $where) . ' ORDER BY e.firstname, e.surname');
    $st->execute($args);
    $emps = $st->fetchAll(PDO::FETCH_ASSOC);
    $notEnrolled = (int)$pdo->query("SELECT COUNT(*) FROM employees e WHERE e.is_active = 1 AND NOT EXISTS (SELECT 1 FROM att_enrolments en WHERE en.employee_id = e.id AND en.is_active = 1)")->fetchColumn();
    if (!$emps) return ['rows' => [], 'days' => $days, 'not_enrolled' => $notEnrolled];

    $sched = []; foreach ($pdo->query('SELECT * FROM att_schedules')->fetchAll(PDO::FETCH_ASSOC) as $s) $sched[(int)$s['id']] = $s;
    $def = att_default_schedule($pdo);
    $hol = [];
    $h = $pdo->prepare('SELECT holiday_date, name FROM att_holidays WHERE is_active=1 AND holiday_date BETWEEN ? AND ?'); $h->execute([$from, $to]);
    foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $r) $hol[$r['holiday_date']] = (string)$r['name'];
    $leave = [];
    $l = $pdo->prepare('SELECT employee_id, from_date, to_date, leave_type, remarks FROM att_leaves WHERE is_active=1 AND from_date <= ? AND to_date >= ?'); $l->execute([$to, $from]);
    foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $r) $leave[(int)$r['employee_id']][] = $r;
    $sheets = []; $light = []; $follow = [];   // sick sheets requested but not yet proven: the day stays absent, with a note saying why
    try {
        $q = $pdo->prepare('SELECT employee_id, DATE(created_at) AS d, sheet_no, status_id FROM sp_sicksheets WHERE status_id IN (1, 2, 3) AND created_at >= ? AND created_at < ?');
        $q->execute([$from . ' 00:00:00', date('Y-m-d', $tsTo + 86400) . ' 00:00:00']);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $sheets[(int)$r['employee_id']][$r['d']] = $r;
        $q = $pdo->prepare("SELECT employee_id, sheet_no, ed_start, ed_end, ed_restriction FROM sp_sicksheets WHERE status_id=4 AND ed_type='light' AND ed_start <= ? AND ed_end >= ?");
        $q->execute([$to, $from]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $light[(int)$r['employee_id']][] = $r;   // light duty: a working day, noted so the reader knows
        $q = $pdo->prepare("SELECT s.employee_id, s.sheet_no, f.ed_start, f.ed_end, f.ed_restriction FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id WHERE f.ed_type='light' AND f.ed_start <= ? AND f.ed_end >= ?");
        $q->execute([$to, $from]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $light[(int)$r['employee_id']][] = $r;   // the same, granted at a follow-up visit
        $q = $pdo->prepare("SELECT s.employee_id, s.sheet_no, COALESCE(f.attended_date, f.visit_date) AS the_day, f.status FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id WHERE f.status<>'Accepted' AND COALESCE(f.attended_date, f.visit_date) BETWEEN ? AND ?");
        $q->execute([$from, $to]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $follow[(int)$r['employee_id']][$r['the_day']] = $r;   // planned or stated visit, no accepted proof: absent, with a note
    } catch (Throwable $e) { /* sick sheets not installed */ }
    $emerg = [];   // emergency treatment reported, hospital document not yet accepted: absent, with a note
    try {
        $q = $pdo->prepare("SELECT employee_id, ref_no, status, from_date, to_date FROM sp_emergencies WHERE status IN ('Waiting for document', 'Document submitted') AND from_date <= ? AND to_date >= ?");
        $q->execute([$to, $from]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $emerg[(int)$r['employee_id']][] = $r;
    } catch (Throwable $e) { /* emergency treatment not installed */ }
    $official = [];   // official permission asked or approved, report not yet accepted: absent, with a note
    try {
        $q = $pdo->prepare("SELECT employee_id, ref_no, status, report_status, COALESCE(ras_start, hos_start, start_date) AS d1, COALESCE(ras_end, hos_end, end_date) AS d2 FROM sp_official_permissions
            WHERE (status IN ('With HoS/HoU', 'With RAS', 'Returned') OR (status='Approved' AND (report_status IS NULL OR report_status IN ('Submitted', 'Returned')))) AND COALESCE(ras_start, hos_start, start_date) <= ? AND COALESCE(ras_end, hos_end, end_date) >= ?");
        $q->execute([$to, $from]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $official[(int)$r['employee_id']][] = $r;
    } catch (Throwable $e) { /* official permission not installed */ }
    $punch = [];
    $p = $pdo->prepare("SELECT en.employee_id, DATE(p.punched_at) AS d, MIN(p.punched_at) AS f, MAX(p.punched_at) AS l, COUNT(*) AS n, SUM(CASE WHEN p.source = 'manual' THEN 1 ELSE 0 END) AS man
        FROM att_punches p JOIN att_enrolments en ON en.pin = p.pin
        WHERE p.punched_at >= ? AND p.punched_at < ? GROUP BY en.employee_id, DATE(p.punched_at)");
    $p->execute([$from . ' 00:00:00', date('Y-m-d', $tsTo + 86400) . ' 00:00:00']);
    foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) $punch[(int)$r['employee_id']][$r['d']] = $r;

    $today = date('Y-m-d'); $nowMin = (int)date('G') * 60 + (int)date('i');
    $rows = [];
    foreach ($emps as $e) {
        $eid = (int)$e['id'];
        $s = $sched[(int)($e['schedule_id'] ?? 0)] ?? $def;
        $startMin = (int)substr($s['start_time'], 0, 2) * 60 + (int)substr($s['start_time'], 3, 2);
        $endMin = (int)substr($s['end_time'], 0, 2) * 60 + (int)substr($s['end_time'], 3, 2);
        $cutMin = (int)substr((string)($s['single_punch_cutoff'] ?? '12:00:00'), 0, 2) * 60 + (int)substr((string)($s['single_punch_cutoff'] ?? '12:00:00'), 3, 2);
        $grace = (int)$s['grace_minutes']; $wd = array_map('intval', explode(',', (string)$s['working_days']));
        $sum = ['working' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'excused' => 0, 'incomplete' => 0, 'minutes' => 0, 'late_minutes' => 0, 'early' => 0, 'extra' => 0];
        $dayRows = [];
        foreach ($days as $date) {
            $isWorking = in_array((int)date('N', strtotime($date)), $wd, true);
            $holiday = $hol[$date] ?? null; $pr = $punch[$eid][$date] ?? null;
            $onLeave = null; $leaveRemark = '';
            foreach ($leave[$eid] ?? [] as $lv) if ($lv['from_date'] <= $date && $lv['to_date'] >= $date) { $onLeave = (string)$lv['leave_type']; $leaveRemark = (string)$lv['remarks']; break; }
            $in = $out = null; $late = 0; $early = 0; $mins = 0; $status = ''; $note = ''; $exception = null; $leftSick = false;
            $normalDay = $isWorking && !$holiday;
            if ($pr) {
                $fT = substr((string)$pr['f'], 11, 5); $lT = substr((string)$pr['l'], 11, 5);
                $gap = (strtotime((string)$pr['l']) - strtotime((string)$pr['f'])) / 60;
                if ($gap >= ATT_MIN_GAP_MINUTES) { $in = $fT; $out = $lT; $mins = (int)round($gap); }
                else {
                    // one punch only (or a double punch): is it the arrival or the departure?
                    $fMin = (int)substr($fT, 0, 2) * 60 + (int)substr($fT, 3, 2);
                    $dayOver = $date < $today || ($date === $today && $nowMin > $endMin);   // today, still at work: the punch is the arrival
                    if ($normalDay && $dayOver && $fMin >= $cutMin) { $out = $lT; $exception = 'No check-in'; }
                    else { $in = $fT; if ($normalDay) $exception = 'No check-out'; }
                }
            }
            if ($pr && $normalDay) {
                if ($in === null) { $status = ATT_ST_INCOMPLETE; $note = 'No check-in'; }
                else {
                    $inMin = (int)substr($in, 0, 2) * 60 + (int)substr($in, 3, 2);
                    if ($inMin > $startMin + $grace) { $status = ATT_ST_LATE; $late = $inMin - $startMin; }
                    else $status = ATT_ST_PRESENT;
                }
                if ($out !== null) {
                    $outMin = (int)substr($out, 0, 2) * 60 + (int)substr($out, 3, 2);
                    if ($outMin < $endMin) { $early = $endMin - $outMin; $note = trim($note . ($note !== '' ? '; ' : '') . 'Left ' . att_hm($early) . ' early'); }
                }
                elseif ($date < $today) { $status = ATT_ST_INCOMPLETE; $note = 'No check-out'; }
                elseif ($date === $today && $nowMin > $endMin) { $status = $status === ATT_ST_LATE ? ATT_ST_LATE : ATT_ST_INCOMPLETE; $note = 'No check-out'; }
                else $exception = null;   // today and still at work
                if ($onLeave === 'Sick leave' && $in !== null && ($out === null || $early > 0)) {
                    // came to work, fell sick and left on an authorised sick sheet: not an early departure or a missing check-out
                    $status = $status === ATT_ST_LATE ? ATT_ST_LATE : ATT_ST_PRESENT; $early = 0; $exception = null; $leftSick = true;
                    $note = 'Left for treatment on sick leave' . (preg_match('/^(Sick sheet|Emergency treatment) (\S+)/', $leaveRemark, $m) ? ' (' . strtolower($m[1]) . ' ' . $m[2] . ')' : '');
                }
            } elseif ($pr) {
                $status = ATT_ST_PRESENT; $note = $holiday ? 'Worked on a holiday' : 'Worked on a non-working day';
            } elseif ($holiday) { $status = ATT_ST_HOLIDAY; $note = $holiday; }
            elseif (!$isWorking) { $status = ATT_ST_WEEKEND; }
            elseif ($onLeave) { $status = ATT_ST_LEAVE; $note = $onLeave . ($onLeave === ATT_LEAVE_EXCUSED && preg_match('/^Sick sheet (\S+)/', $leaveRemark, $m) ? ' (sick sheet ' . $m[1] . ')' : ''); }
            elseif ($date > $today) { $status = ''; }
            elseif ($date === $today) { $status = $nowMin <= $endMin ? ATT_ST_AWAIT : ATT_ST_ABSENT; }
            else $status = ATT_ST_ABSENT;
            if ($pr && $onLeave && $note === '') $note = $onLeave === 'Sick leave' && preg_match('/^(Sick sheet|Emergency treatment) (\S+)/', $leaveRemark, $m) ? 'Worked full day (' . strtolower($m[1]) . ' ' . $m[2] . ')' : 'On ' . strtolower($onLeave) . ' but punched';
            if ($pr && (int)$pr['man'] > 0) $note = trim($note . ($note !== '' ? '; ' : '') . 'Corrected manually');
            $sh = $sheets[$eid][$date] ?? null;
            if ($sh && !$onLeave && (in_array($status, [ATT_ST_ABSENT, ATT_ST_INCOMPLETE], true) || $early > 0)) {
                $note = trim($note . ($note !== '' ? '; ' : '') . 'Sick sheet ' . $sh['sheet_no'] . ' ' . [1 => 'waiting for authorisation', 2 => 'authorised, form not returned', 3 => 'form returned, not yet checked'][(int)$sh['status_id']] . ': no Sick leave until the form is accepted');
            }
            if (($fv = $follow[$eid][$date] ?? null) && !$onLeave && in_array($status, [ATT_ST_ABSENT, ATT_ST_INCOMPLETE], true)) {
                $note = trim($note . ($note !== '' ? '; ' : '') . 'Follow-up visit (sick sheet ' . $fv['sheet_no'] . ') ' . ['Planned' => 'no proof', 'Proof submitted' => 'proof not yet checked', 'Not accepted' => 'proof not accepted'][$fv['status']] . ': no Sick leave until the proof is accepted');
            }
            foreach ($light[$eid] ?? [] as $ld) if ($ld['ed_start'] <= $date && $ld['ed_end'] >= $date && $isWorking && !$holiday) {
                $note = trim($note . ($note !== '' ? '; ' : '') . 'Light duty (sick sheet ' . $ld['sheet_no'] . ')' . ($ld['ed_restriction'] ? ': ' . $ld['ed_restriction'] : '') . ($status === ATT_ST_ABSENT ? ' - light duty is a working day' : ''));
                break;
            }
            foreach ($emerg[$eid] ?? [] as $em) if (!$onLeave && $em['from_date'] <= $date && $em['to_date'] >= $date && in_array($status, [ATT_ST_ABSENT, ATT_ST_INCOMPLETE], true)) {
                $note = trim($note . ($note !== '' ? '; ' : '') . 'Emergency treatment ' . $em['ref_no'] . ' ' . ($em['status'] === 'Document submitted' ? 'document submitted, not yet checked' : 'reported, hospital document not yet submitted') . ': no Sick leave until it is accepted');
                break;
            }
            foreach ($official[$eid] ?? [] as $op) if (!$onLeave && $op['d1'] <= $date && $op['d2'] >= $date && (in_array($status, [ATT_ST_ABSENT, ATT_ST_INCOMPLETE], true) || $early > 0)) {
                $state = $op['status'] === 'Approved' ? ['Submitted' => 'approved, report not yet checked', 'Returned' => 'approved, report returned for corrections'][(string)$op['report_status']] ?? 'approved, report not attached' : ['With HoS/HoU' => 'waiting for HoS/HoU approval', 'With RAS' => 'waiting for RAS approval', 'Returned' => 'returned for corrections'][$op['status']];
                $note = trim($note . ($note !== '' ? '; ' : '') . 'Official permission ' . $op['ref_no'] . ' ' . $state . ': no Official permission until the report is accepted');
                break;
            }

            // summary (only days that have happened and are working days)
            if ($isWorking && !$holiday && $date <= $today) {
                if ($status === ATT_ST_LEAVE) { $sum['leave']++; $sum['working']++; if ($onLeave === ATT_LEAVE_EXCUSED) $sum['excused']++; }
                elseif ($status === ATT_ST_AWAIT) { /* day not finished */ }
                else {
                    $sum['working']++;
                    if ($status === ATT_ST_ABSENT) $sum['absent']++;
                    elseif ($status !== '') {
                        $sum['present']++;
                        if ($status === ATT_ST_LATE) { $sum['late']++; $sum['late_minutes'] += $late; }
                        if ($status === ATT_ST_INCOMPLETE) $sum['incomplete']++;
                        if ($early > 0) $sum['early']++;
                    }
                }
            }
            if ($pr && (!$isWorking || $holiday) && $date <= $today) $sum['extra']++;   // worked on a weekend / holiday
            if ($pr) $sum['minutes'] += $mins;
            $dayRows[$date] = ['date' => $date, 'status' => $status, 'in' => $in, 'out' => $out, 'late' => $late, 'early' => $early, 'minutes' => $mins, 'punches' => $pr ? (int)$pr['n'] : 0, 'note' => $note, 'kind' => $holiday ? 'Holiday' : (!$isWorking ? 'Weekend' : 'Working'), 'holiday' => (string)$holiday, 'exception' => $exception, 'manual' => $pr ? (int)$pr['man'] : 0, 'left_sick' => $leftSick];
        }
        $due = $sum['working'] - $sum['leave'];
        $sum['rate'] = $due > 0 ? round($sum['present'] * 100 / $due, 1) : null;
        $e['cutoff'] = substr((string)($s['single_punch_cutoff'] ?? '12:00:00'), 0, 5); $e['ot_weekday'] = max(1, (int)($s['ot_weekday_min'] ?? 60)); $e['ot_weekend'] = (int)($s['ot_weekend_min'] ?? 0); $e['ot_holiday'] = (int)($s['ot_holiday_min'] ?? 0);
        $e['schedule'] = $s['name']; $e['start'] = substr($s['start_time'], 0, 5); $e['end'] = substr($s['end_time'], 0, 5);
        $e['days'] = $dayRows; $e['sum'] = $sum;
        $rows[] = $e;
    }
    if (!empty($opt['search'])) {
        $q = mb_strtolower(trim((string)$opt['search']));
        $rows = array_values(array_filter($rows, fn($r) => str_contains(mb_strtolower($r['name'] . ' ' . $r['check_no'] . ' ' . $r['pin'] . ' ' . (string)$r['department']), $q)));
    }
    return ['rows' => $rows, 'days' => $days, 'not_enrolled' => $notEnrolled];
}

/** Totals for the cards of one day (use with a single-day att_compute()). */
function att_day_counts(array $rows, string $date): array
{
    $c = array_fill_keys(ATT_STATUSES, 0); $c['total'] = count($rows);
    foreach ($rows as $r) { $s = $r['days'][$date]['status'] ?? ''; if ($s !== '') $c[$s]++; }
    return $c;
}
