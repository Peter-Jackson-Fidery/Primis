<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_dashboard.php';
require_login();
$title = 'Dashboard';
$user = auth_user();
$firstName = explode(' ', trim((string)($user['full_name'] ?? 'User')))[0] ?? 'User';

// Portal-level summary. These counts are sourced from systems already present in PRIMIS.
$ticketCounts = ['Open'=>0, 'Assigned'=>0, 'In Progress'=>0, 'Pending'=>0, 'Resolved'=>0, 'Closed'=>0, 'Cancelled'=>0];
try {
    global $pdo;
    $where = '';
    $params = [];
    if (hd_ticket_scope() === 'agent') {   // assigned to the agent, plus the tickets he/she raised
        $where = ' WHERE (assigned_to = ? OR requester_id = ?)';
        $params[] = (int)$user['id']; $params[] = hd_my_employee_id();
    } elseif (hd_requester_scope()) {
        $where = ' WHERE requester_id = ?';
        $params[] = hd_my_employee_id();
    }
    $stmt = $pdo->prepare("SELECT status, COUNT(*) AS total FROM hd_tickets{$where} GROUP BY status");
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['status'], $ticketCounts)) $ticketCounts[$row['status']] = (int)$row['total'];
    }
} catch (Throwable $e) { /* Keep the portal dashboard available if the Help Desk tables are not installed yet. */ }
$ticketTotal = array_sum($ticketCounts);

require __DIR__ . '/../includes/header.php';
?>
<div class="primis-portal-dashboard">
    <section class="portal-hero">
        <div class="portal-hero-copy">
            <div class="portal-eyebrow"><i class="fa fa-th-large" aria-hidden="true"></i> Pwani Regional Integrated Management Information System</div>
            <h1>Welcome, <?= e($firstName) ?>.</h1>
            <p>One central place to access PRIMIS digital services, monitor key activities and move between integrated management systems.</p>
            <div class="portal-motto">Simplifying Management, Improving Service Delivery.</div>
        </div>
        <div class="portal-hero-mark" aria-hidden="true"><i class="fa fa-sitemap"></i><span>PRIMIS</span></div>
    </section>

    <div id="integrated-systems" class="portal-section-heading"><div><h2>Integrated Systems</h2><p>Choose a system to access its tools and services.</p></div><span class="portal-system-count"><i class="fa fa-th-large"></i> 5 systems</span></div>
    <div class="portal-system-grid">
        <?php $hdOk = user_can_any(['view_helpdesk_dashboard', 'view_ticket', 'create_ticket']); ?>
        <<?= $hdOk ? 'a href="helpdesk-dashboard.php"' : 'div' ?> class="portal-system-card portal-system-ready">
            <div class="portal-card-top"><span class="portal-system-icon"><i class="fa fa-ticket"></i></span><span class="portal-system-status ready">Available</span></div>
            <h3>Help Desk</h3><p>Submit ICT support requests, assign tickets, monitor progress and review service performance.</p>
            <?php if ($hdOk): ?><div class="portal-card-metrics"><span><strong><?= $ticketCounts['Open'] ?></strong> Open</span><span><strong><?= $ticketCounts['Assigned'] ?></strong> Assigned</span><span><strong><?= $ticketTotal ?></strong> Total tickets</span></div><?php endif; ?>
            <div class="portal-card-link"><?= $hdOk ? 'Open Help Desk <i class="fa fa-arrow-right"></i>' : 'Not part of your role <i class="fa fa-lock"></i>' ?></div>
        </<?= $hdOk ? 'a' : 'div' ?>>
        <?php $tkOk = user_can_any(['view_tasks_dashboard', 'manage_tasks']); ?>
        <<?= $tkOk ? 'a href="task-dashboard.php"' : 'div' ?> class="portal-system-card portal-system-ready">
            <div class="portal-card-top"><span class="portal-system-icon"><i class="fa fa-tasks"></i></span><span class="portal-system-status ready">Available</span></div>
            <h3>Tasks MIS</h3><p>Manage task creation, planning, implementation, analysis and related management activities.</p>
            <div class="portal-card-link"><?= $tkOk ? 'Open Tasks MIS <i class="fa fa-arrow-right"></i>' : 'Not part of your role <i class="fa fa-lock"></i>' ?></div>
        </<?= $tkOk ? 'a' : 'div' ?>>
        <div class="portal-system-card portal-system-planned">
            <div class="portal-card-top"><span class="portal-system-icon"><i class="fa fa-calendar"></i></span><span class="portal-system-status planned">Planned integration</span></div>
            <h3>EMP — Events Management Portal</h3><p>Manage event contributors and their financial or in-kind support.</p>
            <div class="portal-card-link muted">Integration planned <i class="fa fa-hourglass-half"></i></div>
        </div>
        <?php $amisOk = nav_href_allowed('attendance-dashboard.php'); ?>
        <<?= $amisOk ? 'a href="attendance-dashboard.php?view=' . (user_can('view_my_attendance_dashboard') ? 'me' : 'org') . '"' : 'div' ?> class="portal-system-card portal-system-ready">
            <div class="portal-card-top"><span class="portal-system-icon"><i class="fa fa-clock-o"></i></span><span class="portal-system-status ready">Available</span></div>
            <h3>AMIS — Attendance Management Information System</h3><p>Fingerprint attendance: view your own attendance, late arrivals, leave and reports; HR monitors daily attendance and extra duty.</p>
            <div class="portal-card-link"><?= $amisOk ? 'Open AMIS <i class="fa fa-arrow-right"></i>' : 'Ask the administrator for access <i class="fa fa-lock"></i>' ?></div>
        </<?= $amisOk ? 'a' : 'div' ?>>
        <?php // SPMS opens its dashboard (or, failing that, the first Staff Permissions page the user's role allows).
        $spmsHref = nav_href_allowed('staff-permissions-dashboard.php') ? 'staff-permissions-dashboard.php' : '';
        if ($spmsHref === '') foreach (['sicksheet-my.php', 'official-permission-my.php', 'sicksheet-authorization.php', 'official-permission-recommend.php', 'official-permission-approve.php', 'sicksheet-excuse-duty.php', 'sicksheet-emergency.php', 'sicksheet-section.php', 'sicksheet-register.php', 'official-permission-register.php'] as $spmsPage) {
            if (nav_href_allowed($spmsPage)) { $spmsHref = $spmsPage; break; }
        } ?>
        <<?= $spmsHref !== '' ? 'a href="' . e($spmsHref) . '"' : 'div' ?> class="portal-system-card portal-system-ready">
            <div class="portal-card-top"><span class="portal-system-icon"><i class="fa fa-shield"></i></span><span class="portal-system-status ready">Available</span></div>
            <h3>SPMS — Staff Permission Management System</h3><p>Request and approve sick sheets, emergency treatment and official permissions, and keep the staff permission registers.</p>
            <div class="portal-card-link"><?= $spmsHref !== '' ? 'Open SPMS <i class="fa fa-arrow-right"></i>' : 'Ask the administrator for access <i class="fa fa-lock"></i>' ?></div>
        </<?= $spmsHref !== '' ? 'a' : 'div' ?>>
    </div>
    <section class="portal-overview-panel">
        <div><span class="portal-overview-icon"><i class="fa fa-link"></i></span><div><h3>One platform. Connected services.</h3><p>PRIMIS is being organized as a central platform for the Secretariat's management systems. Systems marked “Planned integration” are menu entries and overview information only; their application functions must be connected when those systems are ready.</p></div></div>
    </section>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
