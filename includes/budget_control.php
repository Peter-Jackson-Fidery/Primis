<?php
declare(strict_types=1);
/**
 * Budget control + progress monitoring helpers.
 *   - departmental ceiling  (tasksmis_departmental_ceiling): total of a department's budget lines for the active financial year may not exceed it
 *   - department lock       (tasksmis_budget_locks):         a locked department cannot create / edit / delete budget lines
 *   - creation deadline     (tasksmis_budget_deadline):      when it is reached, budget creation is locked automatically for every department
 *   - reopening (exception) (tasksmis_budget_locks.reopen_until): after the deadline an administrator may reopen ONE department until a
 *                           date and time; it ends by itself then, or earlier when it is ended or the department is locked
 * Every read tolerates missing tables (before the migration is run): the control is then simply "not configured".
 */

function bc_money($v): string { return number_format((float)$v, 0, '.', ','); }

function bc_active_fy(PDO $pdo): ?array {
    $r = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch();
    return $r ?: null;
}
function bc_department_name(PDO $pdo, int $dept): string {
    $q = $pdo->prepare('SELECT name FROM departments WHERE id=?'); $q->execute([$dept]);
    return (string)($q->fetchColumn() ?: 'the department');
}
/** Total of the department's active budget lines for a financial year (optionally leaving one line out - used when that line is being edited). */
function bc_department_total(PDO $pdo, int $dept, int $fyId, int $excludeBudgetId = 0): float {
    $q = $pdo->prepare("SELECT COALESCE(SUM(b.budget),0) FROM tasksmis_budgets b JOIN tasksmis_targets t ON t.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id JOIN activity_statuses bs ON bs.id=b.is_active WHERE t.department_id=? AND o.financial_year=? AND bs.status='Active' AND b.id<>?");
    $q->execute([$dept, $fyId, $excludeBudgetId]);
    return (float)$q->fetchColumn();
}
function bc_ceiling(PDO $pdo, int $dept, int $fyId, bool $forUpdate = false): ?float {
    try {
        $q = $pdo->prepare('SELECT budget FROM tasksmis_departmental_ceiling WHERE department_id=? AND financial_year_id=?' . ($forUpdate ? ' FOR UPDATE' : ''));
        $q->execute([$dept, $fyId]); $v = $q->fetchColumn();
        return $v === false ? null : (float)$v;
    } catch (Throwable $e) { return null; }
}
function bc_deadline(PDO $pdo, int $fyId): ?string {
    try {
        $q = $pdo->prepare('SELECT budget_deadline FROM tasksmis_budget_deadline WHERE financial_year_id=?'); $q->execute([$fyId]); $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
    } catch (Throwable $e) { return null; }
}
/** Lock record of a department, with the name of the user who set it. */
function bc_lock_row(PDO $pdo, int $dept, int $fyId): ?array {
    try {
        $q = $pdo->prepare("SELECT l.*, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_budget_locks l LEFT JOIN users u ON u.id=IF(l.is_locked=1,l.locked_by,l.unlocked_by) LEFT JOIN employees e ON e.id=u.employee_id WHERE l.department_id=? AND l.financial_year_id=?");
        $q->execute([$dept, $fyId]); $r = $q->fetch();
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}
/** Everything a page needs to know about budget creation for one department. */
function bc_status(PDO $pdo, int $dept, int $fyId): array {
    $deadlineValue = bc_deadline($pdo, $fyId);
    $dl = $deadlineValue !== null ? task_deadline_status($deadlineValue) : null;
    $lock = bc_lock_row($pdo, $dept, $fyId);
    $locked = $lock !== null && (int)$lock['is_locked'] === 1;
    $deadlinePassed = $dl !== null && $dl['passed'];
    // Exception after the deadline: this department was reopened until a time that has not come yet (and it is not locked).
    $until = $lock['reopen_until'] ?? null;
    $reopened = $deadlinePassed && !$locked && $until !== null && strtotime((string)$until) > time();
    $ceiling = bc_ceiling($pdo, $dept, $fyId);
    $total = bc_department_total($pdo, $dept, $fyId);
    return ['deadline' => $dl, 'deadline_passed' => $deadlinePassed, 'lock' => $lock, 'locked' => $locked, 'ceiling' => $ceiling, 'total' => $total,
            'reopened' => $reopened, 'reopen_until' => $reopened ? (string)$until : null,
            'open' => !$locked && (!$deadlinePassed || $reopened),
            'reason' => $locked ? 'locked' : ($deadlinePassed && !$reopened ? 'deadline' : null)];
}
/** "20 Nov 2026 17:00" */
function bc_when(string $dt): string { $t = strtotime($dt); return $t ? date('j M Y H:i', $t) : $dt; }
function bc_block_message(array $st, string $deptName, string $fyLabel): string {
    if ($st['locked']) {
        $l = $st['lock']; $by = trim((string)($l['by_name'] ?? '')); $reason = trim((string)($l['reason'] ?? ''));
        return 'Budget creation is locked for ' . $deptName . ' (financial year ' . $fyLabel . ')' . ($by !== '' ? ' by ' . $by : '') . (!empty($l['locked_at']) ? ' on ' . substr((string)$l['locked_at'], 0, 16) : '') . ($reason !== '' ? '. Reason: ' . $reason : '') . '. Budgets cannot be created, edited or deleted until it is unlocked.';
    }
    if ($st['deadline_passed'] && !$st['reopened']) return 'Budget creation is locked automatically: the deadline for creating budgets for financial year ' . $fyLabel . ' was ' . $st['deadline']['label'] . ' and has passed. Budgets can no longer be created, edited or deleted. If ' . $deptName . ' must still change its budget, ask the administrator to reopen the department.';
    return '';
}
/**
 * Server-side guard for every create / edit / delete of a budget line. Call it BEFORE opening a transaction so the audit entry of a
 * blocked attempt is kept.
 */
function bc_assert_open(PDO $pdo, int $dept, array $fy, string $attempt): void {
    $st = bc_status($pdo, $dept, (int)$fy['id']);
    if ($st['open']) return;
    $name = bc_department_name($pdo, $dept);
    $byDeadline = $st['reason'] === 'deadline';
    if (function_exists('write_audit_log')) write_audit_log($byDeadline ? 'budget_blocked_deadline' : 'budget_blocked_locked', 'Blocked attempt to ' . $attempt . ' for ' . $name . ' (' . $fy['financial_year'] . '): ' . ($byDeadline ? 'creation deadline passed' : 'department budget is locked'));
    throw new RuntimeException(bc_block_message($st, $name, (string)$fy['financial_year']));
}
/**
 * Ceiling guard. Must run inside a transaction: it locks the ceiling row so two Budget Officers cannot exceed the ceiling together.
 * $newAmount = amount being added (create) or the new amount of the line (edit, with $excludeBudgetId = that line).
 * No ceiling recorded for the department/year = nothing to enforce.
 */
function bc_assert_ceiling(PDO $pdo, int $dept, array $fy, float $newAmount, int $excludeBudgetId = 0): void {
    $ceiling = bc_ceiling($pdo, $dept, (int)$fy['id'], true);
    if ($ceiling === null) return;
    $others = bc_department_total($pdo, $dept, (int)$fy['id'], $excludeBudgetId);
    $total = $others + $newAmount;
    if ($total > $ceiling + 0.0001) {
        $name = bc_department_name($pdo, $dept);
        throw new RuntimeException('The departmental budget ceiling would be exceeded. Ceiling for ' . $name . ' (' . $fy['financial_year'] . '): Tsh ' . bc_money($ceiling)
            . '. Budget already recorded' . ($excludeBudgetId ? ' (without this line)' : '') . ': Tsh ' . bc_money($others)
            . '. ' . ($excludeBudgetId ? 'This line' : 'This entry') . ': Tsh ' . bc_money($newAmount)
            . '. The total would be Tsh ' . bc_money($total) . ', which is Tsh ' . bc_money($total - $ceiling) . ' above the ceiling. Reduce the amount by at least Tsh ' . bc_money($total - $ceiling) . ' (the most you can enter now is Tsh ' . bc_money(max(0.0, $ceiling - $others)) . ').');
    }
}

/* ---------- Progress monitoring helpers ---------- */
/** 0-25 danger, 26-50 warning, 51-75 primary, 76-100 success (percentage rounded to a whole number first). */
function pm_bar_class(float $pct): string {
    $p = (int)round($pct);
    return $p <= 25 ? 'bg-danger' : ($p <= 50 ? 'bg-warning text-dark' : ($p <= 75 ? 'bg-primary' : 'bg-success'));
}
function pm_percent(float $part, float $whole): float { return $whole > 0 ? $part / $whole * 100 : 0.0; }
function pm_bar(float $pct): string {
    $shown = max(0.0, min(100.0, $pct));
    $label = rtrim(rtrim(number_format($pct, 1), '0'), '.') . '%';
    return '<div class="pm-bar-row"><div class="progress pm-bar" role="progressbar" aria-valuenow="' . (int)round($shown) . '" aria-valuemin="0" aria-valuemax="100" aria-label="Progress ' . $label . '"><div class="progress-bar ' . pm_bar_class($pct) . '" style="width:' . number_format($shown, 2, '.', '') . '%"></div></div><span class="pm-pct">' . $label . '</span></div>';
}
function pm_css(): string {
    return '<style>
.pm-summary{border:1px solid #cfe0f8;background:linear-gradient(135deg,#f4f8ff 0%,#eef7ff 50%,#f5fbff 100%);color:#17345b;border-radius:14px;padding:1.25rem;box-shadow:0 5px 18px rgba(26,69,120,.08);margin-bottom:1rem}
.pm-summary-title{font-size:1.05rem;font-weight:700;margin-bottom:.8rem;text-align:center}
.pm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:.75rem}
.pm-card{background:#fff;border:1px solid #dbe7f5;border-radius:12px;padding:.8rem 1rem;text-align:center}
.pm-card .pm-lbl{display:block;font-size:.8rem;color:#52657f;margin-bottom:.25rem}.pm-card strong{font-size:1.1rem;overflow-wrap:anywhere}
.pm-bar-row{display:flex;align-items:center;gap:.6rem;min-width:170px}.pm-bar{flex:1 1 auto;height:1.1rem;border-radius:999px;background:#e6ecf5}.pm-bar .progress-bar{border-radius:999px}
.pm-pct{font-weight:700;min-width:3.4rem;text-align:right;font-variant-numeric:tabular-nums}
.pm-table th{white-space:nowrap}.pm-table td.pm-num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.pm-legend{display:flex;flex-wrap:wrap;gap:.4rem 1rem;font-size:.8rem;color:#52657f;margin:.25rem 0 .75rem}.pm-legend i{display:inline-block;width:.8rem;height:.8rem;border-radius:3px;margin-right:.3rem;vertical-align:-1px}
@media(max-width:575.98px){.pm-bar-row{min-width:130px}}
</style>';
}
function pm_legend(): string {
    return '<div class="pm-legend" aria-label="Colour legend"><span><i class="bg-danger"></i>0–25%</span><span><i class="bg-warning"></i>26–50%</span><span><i class="bg-primary"></i>51–75%</span><span><i class="bg-success"></i>76–100%</span></div>';
}
/** Deadline countdown script (same behaviour as the task creation page). */
function pm_countdown_js(): string {
    return "<script>(function(){const el=document.getElementById('deadlineCountdown');if(!el)return;const left=Number(el.dataset.secondsLeft||0),t0=performance.now(),pad=n=>String(n).padStart(2,'0');(function tick(){const sec=Math.max(0,Math.floor(left-(performance.now()-t0)/1000)),d=Math.floor(sec/86400),h=Math.floor(sec%86400/3600),m=Math.floor(sec%3600/60);el.textContent=(d>0?d+' day(s) ':'')+pad(h)+':'+pad(m)+':'+pad(sec%60);if(sec<=0){el.textContent='deadline reached';setTimeout(()=>location.reload(),1500);return}setTimeout(tick,1000)})();})();</script>";
}
/** The deadline alert of the budget pages: same look as the one on the task creation page. */
function bc_deadline_alert_html(?array $dl, string $fyLabel): string {
    if ($dl === null) return '<div class="alert alert-secondary task-deadline-alert" role="status"><i class="fa fa-info-circle me-2" aria-hidden="true"></i><strong>No deadline set.</strong> No deadline has been configured for creating budgets for financial year ' . htmlspecialchars($fyLabel, ENT_QUOTES) . '.</div>';
    $label = htmlspecialchars($dl['label'], ENT_QUOTES); $fy = htmlspecialchars($fyLabel, ENT_QUOTES);
    if ($dl['passed']) return '<div class="alert alert-danger task-deadline-alert" role="alert"><i class="fa fa-lock me-2" aria-hidden="true"></i><strong>Deadline passed — budget creation is locked.</strong> The deadline for creating budgets for financial year ' . $fy . ' was <strong>' . $label . '</strong>. The system has locked budget creation automatically: budgets can no longer be created, edited or deleted.</div>';
    $soon = $dl['seconds_left'] <= 86400;
    return '<div class="alert alert-' . ($soon ? 'warning' : 'info') . ' task-deadline-alert" role="status"><i class="fa fa-clock-o me-2" aria-hidden="true"></i><strong>Deadline not yet reached.</strong> Budgets for financial year ' . $fy . ' can be created until <strong>' . $label . '</strong>, when the system locks budget creation automatically. Time remaining: <strong id="deadlineCountdown" data-seconds-left="' . (int)$dl['seconds_left'] . '"></strong></div>';
}
/** The deadline + lock alerts shown identically on the Budget, Target and Activity pages. */
function bc_control_alerts_html(array $st, string $deptName, string $fyLabel): string {
    if (!empty($st['reopened'])) {   // the deadline has passed, but this department was reopened
        $by = trim((string)($st['lock']['by_name'] ?? '')); $why = trim((string)($st['lock']['reason'] ?? ''));
        return '<div class="alert alert-success" role="status"><i class="fa fa-unlock me-2" aria-hidden="true"></i><strong>Reopened for your department until ' . htmlspecialchars(bc_when((string)$st['reopen_until']), ENT_QUOTES) . '.</strong> The deadline for financial year ' . htmlspecialchars($fyLabel, ENT_QUOTES) . ' (' . htmlspecialchars((string)$st['deadline']['label'], ENT_QUOTES) . ') has passed, but ' . htmlspecialchars($deptName, ENT_QUOTES) . ' may still create, edit and delete budgets until then' . ($by !== '' ? ' (reopened by ' . htmlspecialchars($by, ENT_QUOTES) . ')' : '') . ($why !== '' ? '. Reason: ' . htmlspecialchars($why, ENT_QUOTES) : '') . '. After that time it locks again automatically.</div>';
    }
    $h = bc_deadline_alert_html($st['deadline'], $fyLabel);
    if ($st['locked'] && !$st['deadline_passed']) $h .='<div class="alert alert-danger" role="alert"><i class="fa fa-lock me-2" aria-hidden="true"></i><strong>Budget creation is locked for your department.</strong> ' . htmlspecialchars(bc_block_message($st, $deptName, $fyLabel), ENT_QUOTES) . '</div>';
    return $h;
}
/**
 * Department scope of the Departmental Budget Utilisation page.
 * HoS/HoU and Budget Officers see their own department only; AAS PC, RAS, Chief Accountant (the stages after HoS/HoU) and every other
 * oversight role see all departments. Returns 0 for "all departments", otherwise the department id (-1 = own department unknown).
 */
function bc_utilisation_scope(PDO $pdo, int $userId): int {
    $roles = array_map('mb_strtolower', user_role_names($userId));
    $later = array_intersect($roles, ['aas pc', 'ras', 'chief accountant']);
    if ($later || !array_intersect($roles, ['hos/hou', 'budget officer'])) return 0;
    $q = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
    $q->execute([$userId]); $d = (int)($q->fetchColumn() ?: 0);
    return $d > 0 ? $d : -1;
}
/** Live row filter for the progress tables. */
function pm_filter_js(string $inputId, string $tableId): string {
    return "<script>(function(){const i=document.getElementById('" . $inputId . "'),t=document.getElementById('" . $tableId . "');if(!i||!t)return;i.addEventListener('input',()=>{const q=i.value.toLowerCase().trim();t.querySelectorAll('tbody tr.pm-row').forEach(r=>{r.hidden=!!q&&!r.textContent.toLowerCase().includes(q)})})})();</script>";
}
