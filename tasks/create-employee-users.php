<?php
declare(strict_types=1);
/**
 * Create a PRIMIS user account for every active employee who does not have one yet.
 *
 *   username : the check number (users sign in with it)
 *   password : Surname@CheckNumber, e.g. Mchome@111833506 (the surname exactly as stored on the employee)
 *   role     : Normal User (an account with no role cannot sign in); give other roles in Settings > Users
 *   the user must change the password at the first sign-in (must_change_password = 1)
 *
 * Existing accounts are NOT touched (their username and password stay as they are).
 *
 * Usage (command line only):
 *   php tasks/create-employee-users.php            dry run: lists what would be created, changes nothing
 *   php tasks/create-employee-users.php --commit   creates the accounts (one transaction: on any error nothing is kept)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
error_reporting(E_ALL & ~E_WARNING);   // config.php's session settings warn harmlessly on the command line
require __DIR__ . '/../includes/functions.php';
error_reporting(E_ALL);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$commit = in_array('--commit', $argv, true);

$roleId = (int)$pdo->query("SELECT id FROM roles WHERE role='Normal User' AND is_active=1")->fetchColumn();
if ($roleId < 1) { fwrite(STDERR, "The active role 'Normal User' was not found.\n"); exit(1); }

$emps = $pdo->query("SELECT e.id, TRIM(e.check_no) check_no, TRIM(e.surname) surname, CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname) full_name
    FROM employees e WHERE e.is_active=1 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.employee_id=e.id) ORDER BY e.firstname, e.surname")->fetchAll(PDO::FETCH_ASSOC);
$taken = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=?');

$plan = []; $skipped = [];
foreach ($emps as $e) {
    $pw = $e['surname'] . '@' . $e['check_no'];
    if ($e['check_no'] === '' || $e['surname'] === '') { $skipped[] = "{$e['full_name']}: no check number or surname"; continue; }
    $taken->execute([$e['check_no']]);
    if ((int)$taken->fetchColumn() > 0) { $skipped[] = "{$e['full_name']}: check number {$e['check_no']} is already another account's username"; continue; }
    if ($f = primis_password_rule_failures($pw)) { $skipped[] = "{$e['full_name']}: password would lack " . implode(', ', $f); continue; }
    $plan[] = $e + ['password' => $pw];
}

printf("Active employees without an account: %d\nWill create: %d\nSkipped: %d\n", count($emps), count($plan), count($skipped));
foreach ($skipped as $s) echo "  SKIP  $s\n";
foreach (array_slice($plan, 0, 5) as $p) echo "  e.g.  {$p['full_name']}  ->  username {$p['check_no']}\n";
if (!$commit) { echo "\nDry run: nothing changed. Add --commit to create the accounts.\n"; exit(0); }

$expires = date('Y-m-d H:i:s', strtotime('+90 days'));
$insUser = $pdo->prepare('INSERT INTO users (employee_id, username, password, must_change_password, password_expires_at, is_active, lock_status) VALUES (?,?,?,1,?,1,1)');
$insRole = $pdo->prepare('INSERT INTO user_roles (user_id, role_id, is_active) VALUES (?,?,1)');
$audit   = $pdo->prepare("INSERT INTO audit_logs (user_id, target_user_id, event_type, description) VALUES (NULL,?,'user.created',?)");
$pdo->beginTransaction();
try {
    foreach ($plan as $i => $p) {
        $insUser->execute([(int)$p['id'], $p['check_no'], primis_hash_password($p['password']), $expires]);
        $uid = (int)$pdo->lastInsertId();
        $insRole->execute([$uid, $roleId]);
        $audit->execute([$uid, 'Created user account ' . $p['check_no'] . ' (bulk: every employee becomes a user) with role Normal User; must change the initial password at first sign-in.']);
        if (($i + 1) % 25 === 0) echo '  ', $i + 1, " created...\n";
    }
    $pdo->commit();
} catch (Throwable $ex) {
    $pdo->rollBack();
    fwrite(STDERR, 'FAILED, nothing was kept: ' . $ex->getMessage() . "\n"); exit(1);
}
echo "\nCreated " . count($plan) . " accounts.\n";
