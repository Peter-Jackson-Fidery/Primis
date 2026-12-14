<?php
declare(strict_types=1);
/**
 * Staff Permissions (SPMS) dashboard: the same layout as the Tasks Management, Help Desk and Attendance dashboards.
 *  - hero card with quick links the user's role allows
 *  - "Needs your attention": the same pending counts as the sidebar badges, each card opening its page
 *  - "This month at your work station" (holders of a register): sick sheets, official permissions, emergencies, staff away today
 *  - the user's own latest sick sheets and official permissions
 * Everything is limited to the user's work station, like the Staff Permissions pages themselves.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet.php';
require_once __DIR__ . '/../includes/official_permission.php';
require_once __DIR__ . '/../includes/emergency.php';
require_login();
if (!nav_href_allowed('#staffPermissionsMenu')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$firstName = explode(' ', trim((string)(auth_user()['full_name'] ?? 'User')))[0] ?: 'User';
$me = ss_employee_of_user($pdo, $userId); $myId = (int)($me['id'] ?? 0);
$ws = ws_scope_sql($pdo, $userId);
$station = ''; try { $q = $pdo->prepare('SELECT w.name FROM users u JOIN employees e ON e.id=u.employee_id JOIN work_stations w ON w.id=e.work_station WHERE u.id=?'); $q->execute([$userId]); $station = (string)$q->fetchColumn(); } catch (Throwable $e) {}

/* ---- pending work: the same numbers as the sidebar badges ---- */
$ss = ['my' => 0, 'auth' => 0, 'ed' => 0, 'total' => 0]; $em = 0; $sec = 0; $op = ['my' => 0, 'hos' => 0, 'ras' => 0];
try { if (nav_href_allowed('#sicksheetMenu')) $ss = ss_sidebar_counts($pdo, $userId); } catch (Throwable $e) { error_log('PRIMIS SPMS dashboard sick sheet counts: ' . $e->getMessage()); }
try { if (nav_href_allowed('sicksheet-emergency.php')) $em = em_sidebar_count($pdo, $userId, user_can('record_emergency_treatment')); } catch (Throwable $e) {}
try { if (nav_href_allowed('sicksheet-section.php')) { $sc = ss_section_scope($pdo, $userId); $sec = $sc ? ss_duty_unconfirmed($pdo, $sc, $myId, $userId) : count(array_filter(ss_section_duty($pdo, $sc, $userId), fn($r) => $r['ed_start'] <= date('Y-m-d') && $r['ed_end'] >= date('Y-m-d'))); } } catch (Throwable $e) {}
try { if (nav_href_allowed('#officialPermissionMenu')) $op = op_sidebar_counts($pdo, $userId) + $op; } catch (Throwable $e) { error_log('PRIMIS SPMS dashboard official permission counts: ' . $e->getMessage()); }

// [page, icon, colour, label, count, foot]; only pages the user's role opens
$attention = [];
foreach ([
    ['sicksheet-my.php', 'fa-user-md', '#2563eb', 'My sick sheets', $ss['my'], 'Your requests'],
    ['sicksheet-authorization.php', 'fa-pencil-square-o', '#f59e0b', 'Sick sheets to authorize', $ss['auth'], 'Pending authorization'],
    ['sicksheet-excuse-duty.php', 'fa-bed', '#8b5cf6', 'Excuse duty to record', $ss['ed'], 'Returned forms and proofs'],
    ['sicksheet-emergency.php', 'fa-ambulance', '#dc2626', 'Emergency treatment', $em, 'Open reports'],
    ['sicksheet-section.php', 'fa-users', '#0ea5e9', 'Section duty', $sec, 'Light / excuse duty to note'],
    ['official-permission-my.php', 'fa-car', '#14b8a6', 'My official permissions', $op['my'], 'Need your attention'],
    ['official-permission-recommend.php', 'fa-thumbs-up', '#f97316', 'HoS/HoU approval', $op['hos'], 'Waiting for you'],
    ['official-permission-approve.php', 'fa-check-square-o', '#16a34a', 'RAS approval', $op['ras'], 'Waiting for you'],
] as $a) if (nav_href_allowed($a[0])) $attention[] = $a;

/* ---- this month at the user's work station (register holders only) ---- */
$canStats = nav_href_allowed('sicksheet-register.php') || nav_href_allowed('official-permission-register.php');
$m0 = date('Y-m-01'); $m1 = date('Y-m-t'); $today = date('Y-m-d');
$st = ['ss' => [], 'ss_total' => 0, 'op' => [], 'op_total' => 0, 'em' => 0, 'duty' => 0, 'away' => 0];
if ($canStats) {
    try {
        $q = $pdo->prepare("SELECT st.status, COUNT(*) n FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id JOIN sp_sicksheet_statuses st ON st.id=s.status_id WHERE DATE(s.created_at) BETWEEN ? AND ? AND $ws GROUP BY st.status");
        $q->execute([$m0, $m1]); $st['ss'] = $q->fetchAll(PDO::FETCH_KEY_PAIR); $st['ss_total'] = array_sum($st['ss']);
        $q = $pdo->prepare("SELECT p.status, COUNT(*) n FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE p.status<>? AND DATE(COALESCE(p.sent_at,p.created_at)) BETWEEN ? AND ? AND $ws GROUP BY p.status");
        $q->execute([OP_ST_DRAFT, $m0, $m1]); $st['op'] = $q->fetchAll(PDO::FETCH_KEY_PAIR); $st['op_total'] = array_sum($st['op']);
        $q = $pdo->prepare("SELECT COUNT(*) FROM sp_emergencies m JOIN employees e ON e.id=m.employee_id WHERE m.from_date BETWEEN ? AND ? AND $ws"); $q->execute([$m0, $m1]); $st['em'] = (int)$q->fetchColumn();
        // staff on light or excuse duty today (the sheet itself or a follow-up visit)
        $q = $pdo->prepare("SELECT COUNT(DISTINCT s.employee_id) FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id LEFT JOIN sp_sicksheet_followups f ON f.sicksheet_id=s.id AND f.ed_type IN ('light','excuse') AND ? BETWEEN f.ed_start AND f.ed_end
            WHERE s.status_id=? AND ((s.ed_type IN ('light','excuse') AND ? BETWEEN s.ed_start AND s.ed_end) OR f.id IS NOT NULL) AND $ws");
        $q->execute([$today, SS_ST_COMPLETED, $today]); $st['duty'] = (int)$q->fetchColumn();
        // staff away on approved official permission today
        $q = $pdo->prepare("SELECT COUNT(DISTINCT p.employee_id) FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE p.status=? AND ? BETWEEN COALESCE(p.ras_start,p.hos_start,p.start_date) AND COALESCE(p.ras_end,p.hos_end,p.end_date) AND $ws");
        $q->execute([OP_ST_APPROVED, $today]); $st['away'] = (int)$q->fetchColumn();
    } catch (Throwable $e) { error_log('PRIMIS SPMS dashboard statistics: ' . $e->getMessage()); }
}

/* ---- the user's own latest requests ---- */
$mySheets = $myPerms = [];
if ($myId > 0) {
    try { if (nav_href_allowed('sicksheet-my.php')) { $q = $pdo->prepare('SELECT s.sheet_no, s.facility_name, s.created_at, s.status_id, s.valid_until, st.status FROM sp_sicksheets s JOIN sp_sicksheet_statuses st ON st.id=s.status_id WHERE s.employee_id=? ORDER BY s.id DESC LIMIT 5'); $q->execute([$myId]); $mySheets = $q->fetchAll(PDO::FETCH_ASSOC); } } catch (Throwable $e) {}
    try { if (nav_href_allowed('official-permission-my.php')) { $q = $pdo->prepare("SELECT ref_no, purpose, place_to_go, start_date, end_date, status, created_at FROM sp_official_permissions WHERE employee_id=? AND status<>? ORDER BY id DESC LIMIT 5"); $q->execute([$myId, OP_ST_DRAFT]); $myPerms = $q->fetchAll(PDO::FETCH_ASSOC); } } catch (Throwable $e) {}
}
$opPill = static fn(string $s): string => ['Approved' => 'st-success', 'Not approved' => 'st-danger', 'Cancelled' => 'st-secondary', 'Returned' => 'st-orange', 'With HoS/HoU' => 'st-warning', 'With RAS' => 'st-primary'][$s] ?? 'st-secondary';

/* ---- hero quick links (at most three) ---- */
$heroLinks = [];
foreach ([['sicksheet-my.php', 'fa-user-md', 'Sick sheet'], ['official-permission-my.php', 'fa-car', 'Official permission'], ['sicksheet-authorization.php', 'fa-pencil-square-o', 'Authorization'],
          ['official-permission-recommend.php', 'fa-thumbs-up', 'HoS/HoU approval'], ['official-permission-approve.php', 'fa-check-square-o', 'RAS approval'], ['sicksheet-register.php', 'fa-list-alt', 'Register']] as $l)
    if (nav_href_allowed($l[0])) $heroLinks[] = $l;
$heroLinks = array_slice($heroLinks, 0, 3);

$title = 'Staff Permissions Dashboard';
require __DIR__ . '/../includes/header.php';
echo ss_assets();
?>
<style>
.sp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px}
.sp-grid .dashboard-stat-card{height:100%;min-width:0;padding:15px 13px;display:block}
.sp-grid .stat-label{font-size:11px;white-space:normal;line-height:1.25;min-height:2.5em}
.sp-list{list-style:none;margin:0;padding:0}.sp-list li{display:flex;justify-content:space-between;align-items:center;gap:.75rem;padding:.5rem 0;border-bottom:1px solid #edf1f6;font-size:.88rem}.sp-list li:last-child{border-bottom:0}
.sp-list small{color:#6b7c93}
.sp-zero{opacity:.62}
</style>
<div class="dashboard-modern">
    <section class="dashboard-hero dashboard-hero-modern">
        <div class="dashboard-hero-content">
            <div class="dashboard-eyebrow"><i class="fa fa-shield" aria-hidden="true"></i> STAFF PERMISSIONS OVERVIEW</div>
            <h2>Good day, <?= e($firstName) ?>.</h2>
            <p><?= e((string)($me['department_name'] ?? 'Your section/unit')) ?><?= $station !== '' ? ' · ' . e($station) : '' ?> · <?= e(date('l, d F Y')) ?></p>
            <div class="dashboard-hero-actions"><?php foreach ($heroLinks as $i => $l): ?><a class="btn <?= $i === 0 ? 'btn-primary' : 'dashboard-hero-secondary' ?>" href="<?= e($l[0]) ?>"><i class="fa <?= e($l[1]) ?> me-1" aria-hidden="true"></i> <?= e($l[2]) ?></a><?php endforeach; ?></div>
        </div>
        <div class="dashboard-hero-art" aria-hidden="true"><span><i class="fa fa-medkit"></i></span><span><i class="fa fa-car"></i></span><span><i class="fa fa-shield"></i></span></div>
    </section>

    <?php if ($attention): $pending = array_sum(array_column($attention, 4)); ?>
    <div class="section-heading dashboard-section-title mt-4"><div><h2>Needs your attention</h2><p>Requests and records waiting for you<?= $station !== '' ? ' at ' . e($station) : '' ?>. Open a card to act on it.</p></div><span class="dashboard-total-pill"><i class="fa fa-bell-o"></i> <?= (int)$pending ?> pending</span></div>
    <div class="sp-grid">
        <?php foreach ($attention as [$href, $icon, $tone, $label, $n, $foot]): ?>
        <a class="dashboard-stat-card dashboard-stat-card-link<?= (int)$n === 0 ? ' sp-zero' : '' ?>" style="--tone:<?= e($tone) ?>" href="<?= e($href) ?>">
            <div class="dashboard-stat-icon"><i class="fa <?= e($icon) ?>" aria-hidden="true"></i></div>
            <div class="stat-label"><?= e($label) ?></div>
            <div class="stat-value"><?= (int)$n ?></div>
            <div class="dashboard-stat-foot"><?= e($foot) ?></div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($canStats): ?>
    <div class="section-heading dashboard-section-title mt-4"><div><h2>This month at your work station</h2><p><?= e(date('F Y')) ?><?= $station !== '' ? ' · ' . e($station) : '' ?>.</p></div></div>
    <div class="sp-grid">
        <div class="dashboard-stat-card" style="--tone:#2563eb"><div class="dashboard-stat-icon"><i class="fa fa-medkit"></i></div><div class="stat-label">Sick sheets requested</div><div class="stat-value"><?= (int)$st['ss_total'] ?></div><div class="dashboard-stat-foot"><?= (int)($st['ss']['Completed'] ?? 0) ?> completed · <?= (int)($st['ss']['Pending Authorization'] ?? 0) ?> pending</div></div>
        <div class="dashboard-stat-card" style="--tone:#14b8a6"><div class="dashboard-stat-icon"><i class="fa fa-car"></i></div><div class="stat-label">Official permissions sent</div><div class="stat-value"><?= (int)$st['op_total'] ?></div><div class="dashboard-stat-foot"><?= (int)($st['op'][OP_ST_APPROVED] ?? 0) ?> approved · <?= (int)(($st['op'][OP_ST_HOS] ?? 0) + ($st['op'][OP_ST_RAS] ?? 0)) ?> waiting</div></div>
        <div class="dashboard-stat-card" style="--tone:#dc2626"><div class="dashboard-stat-icon"><i class="fa fa-ambulance"></i></div><div class="stat-label">Emergency treatment</div><div class="stat-value"><?= (int)$st['em'] ?></div><div class="dashboard-stat-foot">Reported this month</div></div>
        <div class="dashboard-stat-card" style="--tone:#8b5cf6"><div class="dashboard-stat-icon"><i class="fa fa-bed"></i></div><div class="stat-label">On light / excuse duty today</div><div class="stat-value"><?= (int)$st['duty'] ?></div><div class="dashboard-stat-foot">Staff</div></div>
        <div class="dashboard-stat-card" style="--tone:#f97316"><div class="dashboard-stat-icon"><i class="fa fa-plane"></i></div><div class="stat-label">Away on official permission today</div><div class="stat-value"><?= (int)$st['away'] ?></div><div class="dashboard-stat-foot">Staff</div></div>
    </div>
    <?php endif; ?>

    <?php if (nav_href_allowed('sicksheet-my.php') || nav_href_allowed('official-permission-my.php')): ?>
    <div class="row g-4 mt-1 align-items-stretch">
        <?php if (nav_href_allowed('sicksheet-my.php')): ?>
        <div class="col-lg-6"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-medkit"></i> SICK SHEETS</div><h3>My latest sick sheets</h3></div><a class="btn btn-sm btn-outline-primary" href="sicksheet-my.php"><i class="fa fa-external-link"></i> All</a></div>
            <?php if (!$mySheets): ?><p class="text-muted small mb-0">You have not requested a sick sheet yet.</p><?php else: ?>
            <ul class="sp-list"><?php foreach ($mySheets as $s): $status = ss_effective_status($s); ?>
                <li><span><strong><?= e((string)$s['sheet_no']) ?></strong> <small>· <?= e((string)($s['facility_name'] ?: '-')) ?> · <?= e(date('d M Y', strtotime((string)$s['created_at']))) ?></small></span><span class="ss-pill <?= e(ss_pill_class($status)) ?>"><?= e($status) ?></span></li>
            <?php endforeach; ?></ul><?php endif; ?>
        </div></div>
        <?php endif; ?>
        <?php if (nav_href_allowed('official-permission-my.php')): ?>
        <div class="col-lg-6"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-car"></i> OFFICIAL PERMISSION</div><h3>My latest official permissions</h3></div><a class="btn btn-sm btn-outline-primary" href="official-permission-my.php"><i class="fa fa-external-link"></i> All</a></div>
            <?php if (!$myPerms): ?><p class="text-muted small mb-0">You have not sent an official permission request yet.</p><?php else: ?>
            <ul class="sp-list"><?php foreach ($myPerms as $p): ?>
                <li><span><strong><?= e((string)$p['ref_no']) ?></strong> <small>· <?= e((string)$p['place_to_go']) ?> · <?= e(date('d M', strtotime((string)$p['start_date']))) ?>–<?= e(date('d M Y', strtotime((string)$p['end_date']))) ?></small></span><span class="hr-pill <?= e($opPill((string)$p['status'])) ?>"><?= e((string)$p['status']) ?></span></li>
            <?php endforeach; ?></ul><?php endif; ?>
        </div></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
