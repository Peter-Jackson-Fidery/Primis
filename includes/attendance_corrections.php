<?php
declare(strict_types=1);
/** Manual attendance corrections: add a missing check-in / check-out (stored as a punch marked "manual", with a reason) and undo it. */
require_once __DIR__ . '/attendance.php';

/** Hidden pseudo-device that owns manual punches (never contacted: inactive). */
function attc_device_id(PDO $pdo): int
{
    $s = $pdo->prepare("SELECT id FROM att_devices WHERE name = 'Manual corrections (not a terminal)' LIMIT 1"); $s->execute();
    $id = (int)$s->fetchColumn();
    if ($id) return $id;
    $pdo->prepare("INSERT INTO att_devices (name, location, ip_address, port, protocol, comm_key, is_active) VALUES ('Manual corrections (not a terminal)', 'PRIMIS', '0.0.0.0', 0, 'tcp', 0, 0)")->execute();
    return (int)$pdo->lastInsertId();
}

/**
 * Add the missing punch(es) of one employee-day. $in / $out are "HH:MM" or ''.
 * @return int number of punches added
 */
function attc_add(PDO $pdo, int $employeeId, string $date, string $in, string $out, string $reason): int
{
    $reason = trim((string)preg_replace('/\s+/u', ' ', $reason));
    if (mb_strlen($reason) < 5) throw new RuntimeException('Please give the reason for the correction (at least 5 characters).');
    if (mb_strlen($reason) > 255) throw new RuntimeException('The reason is too long (maximum 255 characters).');
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if (!$dt || $dt->format('Y-m-d') !== $date) throw new RuntimeException('Choose a valid date.');
    if ($date > date('Y-m-d')) throw new RuntimeException('A correction cannot be made for a future date.');
    $ok = static fn(string $t): bool => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
    if ($in === '' && $out === '') throw new RuntimeException('Enter the missing check-in time, check-out time, or both.');
    if (($in !== '' && !$ok($in)) || ($out !== '' && !$ok($out))) throw new RuntimeException('Enter valid times (HH:MM).');
    $e = $pdo->prepare('SELECT pin FROM att_enrolments WHERE employee_id=? AND is_active=1'); $e->execute([$employeeId]);
    $pin = (string)$e->fetchColumn();
    if ($pin === '') throw new RuntimeException('This employee has no active attendance enrolment.');

    // The corrected day must end up with a check-in at least 30 minutes before the check-out.
    $ex = $pdo->prepare('SELECT MIN(punched_at) AS f, MAX(punched_at) AS l FROM att_punches WHERE pin=? AND punched_at >= ? AND punched_at < ?');
    $ex->execute([$pin, $date . ' 00:00:00', date('Y-m-d', strtotime($date) + 86400) . ' 00:00:00']); $cur = $ex->fetch(PDO::FETCH_ASSOC);
    $times = array_filter([$cur['f'], $cur['l'], $in !== '' ? "$date $in:00" : null, $out !== '' ? "$date $out:00" : null]);
    sort($times); $first = strtotime((string)reset($times)); $last = strtotime((string)end($times));
    if (($last - $first) / 60 < ATT_MIN_GAP_MINUTES) throw new RuntimeException('Check-in and check-out must be at least ' . ATT_MIN_GAP_MINUTES . ' minutes apart.');
    if ($in !== '' && $out !== '' && $out <= $in) throw new RuntimeException('The check-out must be later than the check-in.');
    if ($in !== '' && $cur['f'] && "$date $in:00" > $cur['f'] && $out === '') throw new RuntimeException('The check-in you add must be earlier than the existing punch (' . substr((string)$cur['f'], 11, 5) . ').');
    if ($out !== '' && $cur['l'] && "$date $out:00" < $cur['l'] && $in === '') throw new RuntimeException('The check-out you add must be later than the existing punch (' . substr((string)$cur['l'], 11, 5) . ').');

    $dev = attc_device_id($pdo); $n = 0;
    $ins = $pdo->prepare("INSERT IGNORE INTO att_punches (device_id, pin, punched_at, verify_type, punch_state, source, note, created_by) VALUES (?,?,?,NULL,NULL,'manual',?,?)");
    foreach (array_filter([$in !== '' ? "$date $in:00" : null, $out !== '' ? "$date $out:00" : null]) as $t) { $ins->execute([$dev, $pin, $t, $reason, current_user_id()]); $n += $ins->rowCount(); }
    return $n;
}

/** Remove one manual punch (device punches can never be removed). */
function attc_remove(PDO $pdo, int $punchId): void
{
    $s = $pdo->prepare("SELECT id FROM att_punches WHERE id=? AND source='manual'"); $s->execute([$punchId]);
    if (!$s->fetchColumn()) throw new RuntimeException('Only manual corrections can be removed.');
    $pdo->prepare("DELETE FROM att_punches WHERE id=? AND source='manual'")->execute([$punchId]);
}

/**
 * Days that need a look: a single punch, or a missing check-in / check-out on a normal working day (days that have ended).
 * @return list<array>
 */
function attc_exceptions(PDO $pdo, string $from, string $to, array $opt = []): array
{
    $att = att_compute($pdo, $from, $to, $opt); $out = [];
    $punches = $pdo->prepare('SELECT punched_at FROM att_punches WHERE pin = ? AND punched_at >= ? AND punched_at < ? ORDER BY punched_at');
    foreach ($att['rows'] as $r) foreach ($r['days'] as $date => $d) {
        if ($d['exception'] === null) continue;
        $punches->execute([$r['pin'], $date . ' 00:00:00', date('Y-m-d', strtotime($date) + 86400) . ' 00:00:00']);
        $out[] = ['employee_id' => (int)$r['id'], 'name' => $r['name'], 'check_no' => $r['check_no'], 'department' => $r['department'], 'pin' => $r['pin'], 'date' => $date, 'day' => date('D', strtotime($date)),
                  'type' => $d['exception'], 'punches' => implode(', ', array_map(fn($t) => substr((string)$t, 11, 5), $punches->fetchAll(PDO::FETCH_COLUMN))), 'in' => $d['in'], 'out' => $d['out'], 'cutoff' => $r['cutoff'], 'manual' => $d['manual']];
    }
    usort($out, fn($a, $b) => [$b['date'], $a['name']] <=> [$a['date'], $b['name']]);
    return $out;
}
