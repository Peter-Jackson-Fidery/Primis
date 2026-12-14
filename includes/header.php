<?php
require_once __DIR__ . '/functions.php';

$user = auth_user();
$isAuthPage = ($title ?? '') === 'Login';
$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$sidebarTicketCounts = ['Open'=>0, 'Assigned'=>0, 'In Progress'=>0, 'Pending'=>0, 'Resolved'=>0, 'Closed'=>0, 'Cancelled'=>0];
$sidebarAllTicketCount = 0;
if (!$isAuthPage && $user) {
    try {
        global $pdo;
        $countWhere = '';
        $countParams = [];
        if (hd_ticket_scope() === 'agent') {   // assigned to the agent, plus the tickets he/she raised
            $countWhere = ' WHERE (assigned_to = ? OR requester_id = ?)';
            $countParams[] = (int)$user['id']; $countParams[] = hd_my_employee_id();
        } elseif (hd_requester_scope()) {
            $countWhere = ' WHERE requester_id = ?';
            $countParams[] = hd_my_employee_id();
        }
        $allCountStmt = $pdo->prepare("SELECT COUNT(*) FROM hd_tickets" . $countWhere);
        $allCountStmt->execute($countParams);
        $sidebarAllTicketCount = (int)$allCountStmt->fetchColumn();
        $countStmt = $pdo->prepare("SELECT status, COUNT(*) AS total FROM hd_tickets{$countWhere} GROUP BY status");
        $countStmt->execute($countParams);
        foreach ($countStmt->fetchAll(PDO::FETCH_ASSOC) as $countRow) {
            if (array_key_exists($countRow['status'], $sidebarTicketCounts)) $sidebarTicketCounts[$countRow['status']] = (int)$countRow['total'];
        }
    } catch (Throwable $e) { /* Keep navigation usable before ticket tables are installed. */ }
}

/* Sidebar brand: abbreviation of the logged-in user's department (departments.abbreviation) */
$sidebarDept = ['abbr' => '', 'name' => ''];
if (!$isAuthPage && $user) {
    try {
        global $pdo;
        $deptStmt = $pdo->prepare('SELECT d.name, d.abbreviation FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1');
        $deptStmt->execute([(int)$user['id']]);
        $deptRow = $deptStmt->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        try { // abbreviation column not migrated yet
            $deptStmt = $pdo->prepare('SELECT d.name FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1');
            $deptStmt->execute([(int)$user['id']]);
            $deptRow = $deptStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e2) { $deptRow = []; }
    }
    $sidebarDept['name'] = trim((string)($deptRow['name'] ?? ''));
    $sidebarDept['abbr'] = trim((string)($deptRow['abbreviation'] ?? ''));
    if ($sidebarDept['abbr'] === '' && $sidebarDept['name'] !== '') {   // fall back to the initials of the department name
        foreach (preg_split('/\s+/', $sidebarDept['name']) ?: [] as $w) {
            if ($w !== '' && !in_array(strtolower($w), ['and', 'of', 'the', 'for', '&'], true)) $sidebarDept['abbr'] .= mb_strtoupper(mb_substr($w, 0, 1));
        }
    }
}
?>

<!doctype html>
<html lang="en">

<head>

    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1">

    <meta
        name="csrf-token"
        content="<?= e(csrf_token()) ?>">

    <meta
        name="description"
        content="<?= e(APP_NAME) ?> - ICT Support and Ticket Management">

    <link rel="icon" type="image/png" href="assets/img/login-logo/government.png">

    <title>
        <?= e($title ?? APP_NAME) ?> | <?= e(APP_NAME) ?>
    </title>

    <link
        rel="stylesheet"
        href="assets/vendor/bootstrap.min.css">
    <link rel="stylesheet" href="assets/vendor/font-awesome/css/font-awesome.min.css">
    <script src="assets/js/theme.js?v=20261024-theme"></script>

    <link
        rel="stylesheet"
        href="assets/css/app.css?v=20261115-session-ring3">
    <link rel="stylesheet" href="assets/css/theme-dark.css?v=20261025-tasks">

    <script>
    /* Early page-transition feedback; independent from sidebar/menu state. */
    (function () {
        'use strict';
        function overlay() { return document.getElementById('primisPageLoadingOverlay'); }
        function show() {
            var el = overlay();
            if (el) { el.classList.remove('is-hidden'); el.setAttribute('aria-hidden', 'false'); }
        }
        function hide() {
            var el = overlay();
            if (el) { el.classList.add('is-hidden'); el.setAttribute('aria-hidden', 'true'); }
        }
        window.__primisShowPageLoading = show;
        window.__primisHidePageLoading = hide;
        document.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            var link = event.target.closest ? event.target.closest('a[href]') : null;
            if (!link || link.hasAttribute('download') || link.target && link.target.toLowerCase() !== '_self') return;
            if (link.matches('[data-bs-toggle], [data-bs-dismiss], [data-ajax-modal], [data-no-loading], [data-action-menu], [data-sidebar-toggle], #openLogoutModal')) return;
            var rawHref = link.getAttribute('href') || '';
            if (!rawHref || rawHref === '#' || /^(javascript:|mailto:|tel:|blob:)/i.test(rawHref)) return;
            var url;
            try { url = new URL(link.href, window.location.href); } catch (_) { return; }
            if (url.origin !== window.location.origin) return;
            if (url.pathname === window.location.pathname && url.search === window.location.search && url.hash) return;
            show();
        }, true);
        /* Required fields (e.g. the comment of every Bulk Action modal): stop the submit before the page-loading overlay can start,
           also when the field holds only spaces (the browser's own "required" check accepts those), and show the message under the
           field like the Submit Fund Request modal does (Bootstrap .is-invalid + .invalid-feedback). */
        function requiredMessage(form, field) {
            if (field.name === 'comment') return 'A comment is required.';
            var label = field.id ? form.querySelector('label[for="' + field.id + '"]') : null;
            return (label ? label.textContent : (field.getAttribute('placeholder') || 'This field')).replace(/\*/g, '').trim() + ' is required.';
        }
        function flagRequired(form, field) {
            var fb = field.nextElementSibling;
            if (!fb || !fb.classList.contains('invalid-feedback')) {
                fb = document.createElement('div'); fb.className = 'invalid-feedback'; fb.setAttribute('data-required-feedback', '');
                field.insertAdjacentElement('afterend', fb);
            }
            if (fb.hasAttribute('data-required-feedback') || !fb.textContent.trim()) fb.textContent = requiredMessage(form, field);
            field.classList.add('is-invalid'); field.setAttribute('data-required-flagged', '');
        }
        function clearRequired(field) { if (field.hasAttribute('data-required-flagged')) { field.classList.remove('is-invalid'); field.removeAttribute('data-required-flagged'); } }
        document.addEventListener('input', function (event) { if (event.target && event.target.hasAttribute && event.target.hasAttribute('data-required-flagged') && String(event.target.value).trim() !== '') clearRequired(event.target); }, true);
        document.addEventListener('show.bs.modal', function (event) { event.target.querySelectorAll('[data-required-flagged]').forEach(clearRequired); });
        document.addEventListener('click', function (event) {
            var btn = event.target.closest ? event.target.closest('button[type="submit"], button:not([type]), input[type="submit"]') : null;
            var form = btn && btn.form;
            if (!form || form.noValidate || btn.formNoValidate || btn.disabled) return;
            var fields = form.querySelectorAll('textarea[required], input[required]:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"])');
            var field = null;
            for (var i = 0; i < fields.length; i++) { if (!fields[i].disabled && String(fields[i].value || '').trim() === '') { field = fields[i]; break; } }
            if (!field) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            hide();
            field.value = '';
            flagRequired(form, field);
            field.focus();
        }, true);
        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || !form.matches || !form.matches('form') || event.defaultPrevented) return;
            if (!form.noValidate && typeof form.checkValidity === 'function' && !form.checkValidity()) return;   // the browser will not submit: no loader
            var submitter = event.submitter;
            var target = (submitter && submitter.getAttribute('formtarget')) || form.getAttribute('target') || '';
            if (target && target.toLowerCase() !== '_self') return;
            if (form.matches('[data-no-loading], [data-ajax], [data-ajax-modal], [data-modal-form], [data-download-form], #updateTicketForm')) return;
            if (form.method && form.method.toLowerCase() === 'dialog') return;
            // wait until the page's own submit handlers have run: if one cancels the submit (e.g. a missing comment), no loader
            setTimeout(function () { if (!event.defaultPrevented) show(); }, 0);
        }, true);
        window.addEventListener('pagehide', show);
        window.addEventListener('pageshow', hide);
        window.addEventListener('load', hide);
        /* Never leave the page-loading overlay stuck: hide as soon as the DOM is ready and again after a safety timeout
           (a slow/blocked sub-resource delays 'load' indefinitely, which made forced password-change pages look like they load forever). */
        document.addEventListener('DOMContentLoaded', function () { setTimeout(hide, 150); });
        setTimeout(hide, 6000);
        if (document.readyState === 'complete') hide();
    }());
    </script>

</head>


<body class="<?= $isAuthPage ? 'auth-page' : 'app-page' ?> <?= (basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'settings.php' || in_array(($title ?? ''), ['Settings', 'Targets', 'Activity', 'Budget', 'Budget Details', 'Tasks Management', 'Tasks Month', 'Cashflow Month', 'Cashflow', 'Task Requests — Creation', 'Task Requests — Review', 'Task Requests — Analysis', 'Task Requests — Approval', 'Task Requests — Payment', 'Task Implementation', 'Implementation Reports — Review', 'Implementation Reports — Analysis', 'Implementation Reports — Approval'], true)) ? 'management-wide-page' : '' ?>">

<div id="primisPageLoadingOverlay" class="primis-loading-overlay" role="status" aria-live="polite" aria-label="Loading page, please wait" aria-hidden="false">
    <span class="visually-hidden">Loading page, please wait.</span>
    <div class="primis-four-ring-spinner" aria-hidden="true">
        <span class="primis-loader-ring primis-ring-green"></span>
        <span class="primis-loader-ring primis-ring-yellow"></span>
        <span class="primis-loader-ring primis-ring-black"></span>
        <span class="primis-loader-ring primis-ring-blue"></span>
    </div>
</div>


<?php if (!$isAuthPage && $user): ?>


<div class="app-shell">


    <!-- =====================================================
         SIDEBAR
    ====================================================== -->

    <aside
        class="sidebar"
        id="sidebar">


        <!-- =================================================
             SIDEBAR BRAND
        ================================================== -->

        <div class="brand-block">

            <div class="sidebar-logo">

                <img
                    src="assets/img/login-logo/government.png"
                    alt="Government Logo">

            </div>


            <div class="brand-text">

                <strong>
                    Shinyanga Regional Secretariat
                </strong>

                <?php if ($sidebarDept['abbr'] !== ''): ?>
                <span class="brand-dept">
                    <i class="fa fa-building-o" aria-hidden="true"></i><?= e($sidebarDept['abbr']) ?>
                </span>
                <?php else: ?>
                <span class="brand-dept"><i class="fa fa-building-o" aria-hidden="true"></i>PRIMIS</span>
                <?php endif; ?>

            </div>


            <button
                class="sidebar-close btn btn-link"
                type="button"
                data-sidebar-close
                aria-label="Close menu">

                ×

            </button>

        </div>


        <!-- =================================================
             MAIN NAVIGATION
        ================================================== -->

        <nav
            class="sidebar-nav"
            aria-label="Main navigation">


            <!-- PRIMIS PORTAL DASHBOARD -->
            <?php if (nav_href_allowed('dashboard.php')): ?><a class="sidebar-link d-flex align-items-center <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>" href="dashboard.php">
                <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-th-large" aria-hidden="true"></i></span><span>Dashboard</span></span>
            </a><?php endif; ?>

            <!-- =================================================
                 HELP DESK MAIN MENU
            ================================================== -->

            <?php if (nav_href_allowed('#helpDeskMenu')): ?><a
                class="sidebar-link d-flex align-items-center justify-content-between collapsed <?= in_array($currentPage, ['helpdesk-dashboard.php','tickets.php','submit-ticket.php','ticket-view.php','helpdesk-reports.php','helpdesk-configuration.php'], true) ? 'active' : '' ?>"
                data-sidebar-toggle
                href="#helpDeskMenu"
                role="button"
                aria-expanded="false"
                aria-controls="helpDeskMenu">

                <span class="d-flex align-items-center">

                    <span class="nav-icon">
                        <i class="fa fa-ticket" aria-hidden="true"></i>
                    </span>

                    <span>
                        Help Desk
                    </span>

                </span>

                <span class="help-desk-arrow">
                    ⌄
                </span>

            </a><?php endif; ?>


            <!-- =================================================
                 HELP DESK SUBMENU
            ================================================== -->

            <div class="collapse" id="helpDeskMenu">
                <!-- Help Desk dashboard is separate from the PRIMIS portal dashboard. -->
                <?php if (nav_href_allowed('helpdesk-dashboard.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'helpdesk-dashboard.php' ? 'active' : '' ?>" href="helpdesk-dashboard.php">
                    <span class="nav-icon"><i class="fa fa-dashboard" aria-hidden="true"></i></span><span>Dashboard</span>
                </a><?php endif; ?>

                <!-- Tickets is the parent of status-specific ticket views. -->
                <?php if (nav_href_allowed('#helpDeskTicketsMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between collapsed <?= $currentPage === 'tickets.php' ? 'active' : '' ?>"
                   data-sidebar-toggle href="#helpDeskTicketsMenu" role="button" aria-expanded="false" aria-controls="helpDeskTicketsMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-ticket" aria-hidden="true"></i></span><span>Tickets</span></span>
                    <span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse" id="helpDeskTicketsMenu">
                    <?php if (nav_href_allowed('tickets.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && !isset($_GET['status'])) ? 'active' : '' ?>" href="tickets.php"><span class="nav-icon"><i class="fa fa-list" aria-hidden="true"></i></span><span>All Tickets</span><span class="sidebar-count-badge"><?= $sidebarAllTicketCount ?></span></a><?php endif; ?>
                    <?php /* agents too: an agent's Open list shows the tickets he/she raised */ if (nav_href_allowed('tickets.php?status=Open')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Open')) ? 'active' : '' ?>" href="tickets.php?status=Open"><span class="nav-icon"><i class="fa fa-folder-open-o" aria-hidden="true"></i></span><span>Open</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Open'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=Assigned')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Assigned')) ? 'active' : '' ?>" href="tickets.php?status=Assigned"><span class="nav-icon"><i class="fa fa-user-plus" aria-hidden="true"></i></span><span>Assigned</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Assigned'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=In%20Progress')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'In Progress')) ? 'active' : '' ?>" href="tickets.php?status=In%20Progress"><span class="nav-icon"><i class="fa fa-spinner" aria-hidden="true"></i></span><span>In Progress</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['In Progress'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=Pending')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Pending')) ? 'active' : '' ?>" href="tickets.php?status=Pending"><span class="nav-icon"><i class="fa fa-clock-o" aria-hidden="true"></i></span><span>Pending</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Pending'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=Resolved')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Resolved')) ? 'active' : '' ?>" href="tickets.php?status=Resolved"><span class="nav-icon"><i class="fa fa-check-circle-o" aria-hidden="true"></i></span><span>Resolved</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Resolved'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=Closed')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Closed')) ? 'active' : '' ?>" href="tickets.php?status=Closed"><span class="nav-icon"><i class="fa fa-lock" aria-hidden="true"></i></span><span>Closed</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Closed'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tickets.php?status=Cancelled')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'tickets.php' && (($_GET['status'] ?? '') === 'Cancelled')) ? 'active' : '' ?>" href="tickets.php?status=Cancelled"><span class="nav-icon"><i class="fa fa-ban" aria-hidden="true"></i></span><span>Cancelled</span><span class="sidebar-count-badge"><?= $sidebarTicketCounts['Cancelled'] ?></span></a><?php endif; ?>
                </div>

                <!-- Reports is a sibling of Tickets, not nested under Tickets. -->
                <?php if (nav_href_allowed('helpdesk-reports.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'helpdesk-reports.php' ? 'active' : '' ?>" href="helpdesk-reports.php">
                    <span class="nav-icon"><i class="fa fa-bar-chart" aria-hidden="true"></i></span><span>Reports</span>
                </a><?php endif; ?>
                <!-- Configuration: help desk categories and preferred contacts -->
                <?php if (nav_href_allowed('#helpDeskConfigMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between collapsed <?= $currentPage === 'helpdesk-configuration.php' ? 'active' : '' ?>"
                   data-sidebar-toggle href="#helpDeskConfigMenu" role="button" aria-expanded="false" aria-controls="helpDeskConfigMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-cogs" aria-hidden="true"></i></span><span>Configuration</span></span>
                    <span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= $currentPage === 'helpdesk-configuration.php' ? 'show' : '' ?>" id="helpDeskConfigMenu">
                    <?php if (nav_href_allowed('helpdesk-configuration.php?tab=categories')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'helpdesk-configuration.php' && (($_GET['tab'] ?? 'categories') === 'categories')) ? 'active' : '' ?>" href="helpdesk-configuration.php?tab=categories"><span class="nav-icon"><i class="fa fa-tags" aria-hidden="true"></i></span><span>Categories</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('helpdesk-configuration.php?tab=contacts')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'helpdesk-configuration.php' && (($_GET['tab'] ?? '') === 'contacts')) ? 'active' : '' ?>" href="helpdesk-configuration.php?tab=contacts"><span class="nav-icon"><i class="fa fa-phone" aria-hidden="true"></i></span><span>Preferred Contacts</span></a><?php endif; ?>
                </div>
            </div>


            <!-- =================================================
                 ATTENDANCE MAIN MENU
            ================================================== -->
            <?php if (nav_href_allowed('#attendanceMenu')): ?><a
                class="sidebar-link d-flex align-items-center justify-content-between collapsed <?= in_array($currentPage, ['attendance-dashboard.php','attendance-my-report.php','attendance-daily.php','attendance-punches.php','attendance-exceptions.php','attendance-reports.php','attendance-extra-duty.php','attendance-configuration.php'], true) ? 'active' : '' ?>"
                data-sidebar-toggle href="#attendanceMenu" role="button" aria-expanded="false" aria-controls="attendanceMenu">
                <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-calendar-check-o" aria-hidden="true"></i></span><span>Attendance</span></span>
                <span class="help-desk-arrow">⌄</span>
            </a><?php endif; ?>
            <div class="collapse" id="attendanceMenu">
                <?php if (nav_href_allowed('attendance-dashboard.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-dashboard.php' ? 'active' : '' ?>" href="attendance-dashboard.php"><span class="nav-icon"><i class="fa fa-tachometer" aria-hidden="true"></i></span><span>Dashboard</span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-daily.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-daily.php' ? 'active' : '' ?>" href="attendance-daily.php"><span class="nav-icon"><i class="fa fa-calendar-check-o" aria-hidden="true"></i></span><span><?= user_can('view_attendance') ? 'Daily Attendance' : 'My Attendance' ?></span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-punches.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-punches.php' ? 'active' : '' ?>" href="attendance-punches.php"><span class="nav-icon"><i class="fa fa-hand-pointer-o" aria-hidden="true"></i></span><span>Punch Log</span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-exceptions.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-exceptions.php' ? 'active' : '' ?>" href="attendance-exceptions.php"><span class="nav-icon"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i></span><span>Exceptions</span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-reports.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-reports.php' ? 'active' : '' ?>" href="attendance-reports.php"><span class="nav-icon"><i class="fa fa-bar-chart" aria-hidden="true"></i></span><span>Reports</span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-my-report.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-my-report.php' ? 'active' : '' ?>" href="attendance-my-report.php"><span class="nav-icon"><i class="fa fa-file-text-o" aria-hidden="true"></i></span><span>My Report</span></a><?php endif; ?>
                <?php if (nav_href_allowed('attendance-extra-duty.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'attendance-extra-duty.php' ? 'active' : '' ?>" href="attendance-extra-duty.php"><span class="nav-icon"><i class="fa fa-moon-o" aria-hidden="true"></i></span><span>Extra Duty</span></a><?php endif; ?>
                <?php if (nav_href_allowed('#attendanceConfigMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between collapsed <?= $currentPage === 'attendance-configuration.php' ? 'active' : '' ?>"
                   data-sidebar-toggle href="#attendanceConfigMenu" role="button" aria-expanded="false" aria-controls="attendanceConfigMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-cogs" aria-hidden="true"></i></span><span>Configuration</span></span>
                    <span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= $currentPage === 'attendance-configuration.php' ? 'show' : '' ?>" id="attendanceConfigMenu">
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=devices')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'devices')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=devices"><span class="nav-icon"><i class="fa fa-hdd-o" aria-hidden="true"></i></span><span>Devices</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=enrolments')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'enrolments')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=enrolments"><span class="nav-icon"><i class="fa fa-id-card-o" aria-hidden="true"></i></span><span>Enrolments</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=schedules')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'schedules')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=schedules"><span class="nav-icon"><i class="fa fa-clock-o" aria-hidden="true"></i></span><span>Schedules</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=holidays')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'holidays')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=holidays"><span class="nav-icon"><i class="fa fa-calendar" aria-hidden="true"></i></span><span>Holidays</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=leaves')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'leaves')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=leaves"><span class="nav-icon"><i class="fa fa-plane" aria-hidden="true"></i></span><span>Leaves &amp; Absence</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('attendance-configuration.php?tab=leave_types')): ?><a class="sidebar-link sidebar-submenu-level2 <?= ($currentPage === 'attendance-configuration.php' && (($_GET['tab'] ?? 'devices') === 'leave_types')) ? 'active' : '' ?>" href="attendance-configuration.php?tab=leave_types"><span class="nav-icon"><i class="fa fa-tags" aria-hidden="true"></i></span><span>Leave Types</span></a><?php endif; ?>
                </div>
            </div>

            <!-- =================================================
                 STAFF PERMISSIONS MAIN MENU  (Sicksheet: includes/sicksheet.php)
            ================================================== -->
            <?php $ssPages = ['sicksheet-my.php','sicksheet-authorization.php','sicksheet-excuse-duty.php','sicksheet-emergency.php','sicksheet-section.php','sicksheet-register.php']; $ssOpen = in_array($currentPage, $ssPages, true);
                $ssCounts = ['my' => 0, 'auth' => 0, 'ed' => 0, 'em' => 0, 'total' => 0];
                if (nav_href_allowed('#sicksheetMenu')) { try { require_once __DIR__ . '/sicksheet.php'; $ssCounts = ss_sidebar_counts($pdo, (int)($user['id'] ?? 0)) + ['em' => 0]; ss_remind_tick($pdo);
                    if (nav_href_allowed('sicksheet-emergency.php')) { require_once __DIR__ . '/emergency.php'; $ssCounts['em'] = em_sidebar_count($pdo, (int)($user['id'] ?? 0), user_can('record_emergency_treatment')); }
                    if (nav_href_allowed('sicksheet-section.php')) { $sc = ss_section_scope($pdo, (int)($user['id'] ?? 0)); $ssCounts['sec'] = $sc ? ss_duty_unconfirmed($pdo, $sc, (int)(ss_employee_of_user($pdo, (int)($user['id'] ?? 0))['id'] ?? 0), (int)($user['id'] ?? 0)) : count(array_filter(ss_section_duty($pdo, $sc, (int)($user['id'] ?? 0)), fn($r) => $r['ed_start'] <= date('Y-m-d') && $r['ed_end'] >= date('Y-m-d'))); } } catch (Throwable $e) { error_log('PRIMIS sicksheet sidebar counts: ' . $e->getMessage()); } } ?>
            <?php $opOpen = in_array($currentPage, ['official-permission-my.php','official-permission-recommend.php','official-permission-approve.php','official-permission-register.php'], true); $spOpen = $ssOpen || $opOpen || $currentPage === 'staff-permissions-dashboard.php';
                $opCounts = ['my' => 0, 'hos' => 0, 'ras' => 0, 'reg' => 0];
                if (nav_href_allowed('#officialPermissionMenu')) { try { require_once __DIR__ . '/official_permission.php'; $opCounts = op_sidebar_counts($pdo, (int)($user['id'] ?? 0)); } catch (Throwable $e) { error_log('PRIMIS official permission sidebar counts: ' . $e->getMessage()); } } ?>
            <?php if (nav_href_allowed('#staffPermissionsMenu')): ?><a class="sidebar-link d-flex align-items-center justify-content-between <?= $spOpen ? 'active' : 'collapsed' ?>" data-sidebar-toggle href="#staffPermissionsMenu" role="button" aria-expanded="<?= $spOpen ? 'true' : 'false' ?>" aria-controls="staffPermissionsMenu">
                <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-shield" aria-hidden="true"></i></span><span>Staff Permissions</span></span><span class="help-desk-arrow">⌄</span>
            </a><?php endif; ?>
            <div class="collapse <?= $spOpen ? 'show' : '' ?>" id="staffPermissionsMenu">
                <?php if (nav_href_allowed('staff-permissions-dashboard.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'staff-permissions-dashboard.php' ? 'active' : '' ?>" href="staff-permissions-dashboard.php"><span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-tachometer" aria-hidden="true"></i></span><span>Dashboard</span></span></a><?php endif; ?>
                <?php if (nav_href_allowed('#sicksheetMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= $ssOpen ? '' : 'collapsed' ?>" data-sidebar-toggle href="#sicksheetMenu" role="button" aria-expanded="<?= $ssOpen ? 'true' : 'false' ?>" aria-controls="sicksheetMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-medkit" aria-hidden="true"></i></span><span>Sicksheet</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= $ssOpen ? 'show' : '' ?>" id="sicksheetMenu">
                    <?php if (nav_href_allowed('sicksheet-my.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-my.php' ? 'active' : '' ?>" href="sicksheet-my.php"><span class="nav-icon"><i class="fa fa-user-md" aria-hidden="true"></i></span><span>My Sick Sheets</span><span class="sidebar-count-badge"><?= $ssCounts['my'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('sicksheet-authorization.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-authorization.php' ? 'active' : '' ?>" href="sicksheet-authorization.php"><span class="nav-icon"><i class="fa fa-pencil-square-o" aria-hidden="true"></i></span><span>Authorization</span><span class="sidebar-count-badge"><?= $ssCounts['auth'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('sicksheet-excuse-duty.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-excuse-duty.php' ? 'active' : '' ?>" href="sicksheet-excuse-duty.php"><span class="nav-icon"><i class="fa fa-bed" aria-hidden="true"></i></span><span>Excuse Duty</span><span class="sidebar-count-badge"><?= $ssCounts['ed'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('sicksheet-emergency.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-emergency.php' ? 'active' : '' ?>" href="sicksheet-emergency.php"><span class="nav-icon"><i class="fa fa-ambulance" aria-hidden="true"></i></span><span>Emergency Treatment</span><span class="sidebar-count-badge"><?= $ssCounts['em'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('sicksheet-section.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-section.php' ? 'active' : '' ?>" href="sicksheet-section.php"><span class="nav-icon"><i class="fa fa-users" aria-hidden="true"></i></span><span>Section Duty</span><span class="sidebar-count-badge"><?= (int)($ssCounts['sec'] ?? 0) ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('sicksheet-register.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'sicksheet-register.php' ? 'active' : '' ?>" href="sicksheet-register.php"><span class="nav-icon"><i class="fa fa-list-alt" aria-hidden="true"></i></span><span>Register</span><span class="sidebar-count-badge"><?= $ssCounts['total'] ?></span></a><?php endif; ?>
                </div>
                <?php if (nav_href_allowed('#officialPermissionMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= $opOpen ? '' : 'collapsed' ?>" data-sidebar-toggle href="#officialPermissionMenu" role="button" aria-expanded="<?= $opOpen ? 'true' : 'false' ?>" aria-controls="officialPermissionMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-car" aria-hidden="true"></i></span><span>Official Permission</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= $opOpen ? 'show' : '' ?>" id="officialPermissionMenu">
                    <?php if (nav_href_allowed('official-permission-my.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'official-permission-my.php' ? 'active' : '' ?>" href="official-permission-my.php"><span class="nav-icon"><i class="fa fa-user" aria-hidden="true"></i></span><span>My Official Permissions</span><span class="sidebar-count-badge"><?= (int)$opCounts['my'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('official-permission-recommend.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'official-permission-recommend.php' ? 'active' : '' ?>" href="official-permission-recommend.php"><span class="nav-icon"><i class="fa fa-thumbs-up" aria-hidden="true"></i></span><span>HoS/HoU Approval</span><span class="sidebar-count-badge"><?= (int)$opCounts['hos'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('official-permission-approve.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'official-permission-approve.php' ? 'active' : '' ?>" href="official-permission-approve.php"><span class="nav-icon"><i class="fa fa-check-square-o" aria-hidden="true"></i></span><span>RAS Approval</span><span class="sidebar-count-badge"><?= (int)$opCounts['ras'] ?></span></a><?php endif; ?>
                    <?php if (nav_href_allowed('official-permission-register.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'official-permission-register.php' ? 'active' : '' ?>" href="official-permission-register.php"><span class="nav-icon"><i class="fa fa-list-alt" aria-hidden="true"></i></span><span>Register</span><span class="sidebar-count-badge"><?= (int)($opCounts['reg'] ?? 0) ?></span></a><?php endif; ?>
                </div>
            </div>

            <!-- =================================================
                 TASK MANAGEMENT MAIN MENU
            ================================================== -->

            <?php if (nav_href_allowed('#taskManagementMenu')): ?><a
                class="sidebar-link d-flex align-items-center justify-content-between <?= in_array($currentPage, ['targets.php','task-reports.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','progress-budget-creation.php','progress-task-creation.php','progress-task-reporting.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'active' : 'collapsed' ?>"
                data-sidebar-toggle
                href="#taskManagementMenu"
                role="button"
                aria-expanded="<?= in_array($currentPage, ['targets.php','task-reports.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','progress-budget-creation.php','progress-task-creation.php','progress-task-reporting.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'true' : 'false' ?>"
                aria-controls="taskManagementMenu">

                <span class="d-flex align-items-center">

                    <span class="nav-icon">
                        <i class="fa fa-check-square-o" aria-hidden="true"></i>
                    </span>

                    <span>
                        Tasks Management
                    </span>

                </span>

                <span class="help-desk-arrow">
                    ⌄
                </span>

            </a><?php endif; ?>


            <!-- =================================================
                 TASK MANAGEMENT SUBMENU
            ================================================== -->

            <div
                class="collapse <?= in_array($currentPage, ['targets.php','task-reports.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','progress-budget-creation.php','progress-task-creation.php','progress-task-reporting.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'show' : '' ?>"
                id="taskManagementMenu">


                <!-- Dashboard -->

                <?php if (nav_href_allowed('task-dashboard.php')): ?><a
                    class="sidebar-link sidebar-submenu <?= $currentPage === 'task-dashboard.php' ? 'active' : '' ?>"
                    href="task-dashboard.php">

                    <span class="nav-icon">
                        <i class="fa fa-dashboard" aria-hidden="true"></i>
                    </span>

                    <span>
                        Dashboard
                    </span>

                </a><?php endif; ?>


                <!-- =================================================
                     PLANNING & BUDGETING
                ================================================== -->

                <?php if (nav_href_allowed('#planningBudgetingMenu')): ?><a
                    class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php'], true) ? '' : 'collapsed' ?>"
                    data-sidebar-toggle
                    href="#planningBudgetingMenu"
                    role="button"
                    aria-expanded="<?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php'], true) ? 'true' : 'false' ?>"
                    aria-controls="planningBudgetingMenu">

                    <span class="d-flex align-items-center">

                        <span class="nav-icon">
                            <i class="fa fa-calendar" aria-hidden="true"></i>
                        </span>

                        <span>
                            Budget &amp; Planning
                        </span>

                    </span>

                    <span class="help-desk-arrow">
                        ⌄
                    </span>

                </a><?php endif; ?>


                <!-- Planning & Budgeting Submenu -->

                <div
                    class="collapse <?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php'], true) ? 'show' : '' ?>"
                    id="planningBudgetingMenu">


                    <!-- Targets -->

                    <?php if (nav_href_allowed('targets.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'targets.php' ? 'active' : '' ?>"
                        href="targets.php">

                        <span class="nav-icon">
                            <i class="fa fa-bullseye" aria-hidden="true"></i>
                        </span>

                        <span>
                            Targets
                        </span>

                    </a><?php endif; ?>


                    <!-- Activities -->

                    <?php if (nav_href_allowed('activities.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'activities.php' ? 'active' : '' ?>"
                        href="activities.php">

                        <span class="nav-icon">
                            <i class="fa fa-tasks" aria-hidden="true"></i>
                        </span>

                        <span>
                            Activity
                        </span>

                    </a><?php endif; ?>


                    <!-- Budget Tasks -->

                    <?php if (nav_href_allowed('budget-tasks.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= in_array($currentPage, ['budget-tasks.php','budget-details.php'], true) ? 'active' : '' ?>"
                        href="budget-tasks.php">

                        <span class="nav-icon">
                            <i class="fa fa-money" aria-hidden="true"></i>
                        </span>

                        <span>
                            Budget
                        </span>

                    </a><?php endif; ?>

                </div>

                <!-- =================================================
                     TASKS CREATION (nested workflow)
                ================================================== -->
                <?php if (nav_href_allowed('#tasksCreationMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= in_array($currentPage, ['task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php'], true) ? '' : 'collapsed' ?>" data-sidebar-toggle href="#tasksCreationMenu" role="button" aria-expanded="<?= in_array($currentPage, ['task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php'], true) ? 'true' : 'false' ?>" aria-controls="tasksCreationMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-tasks" aria-hidden="true"></i></span><span>Task Requests</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= in_array($currentPage, ['task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php'], true) ? 'show' : '' ?>" id="tasksCreationMenu">
                    <?php if (nav_href_allowed('task-creation.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'task-creation.php' ? 'active' : '' ?>" href="task-creation.php"><span class="nav-icon"><i class="fa fa-plus-square-o" aria-hidden="true"></i></span><span>Creation</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('task-review.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'task-review.php' ? 'active' : '' ?>" href="task-review.php"><span class="nav-icon"><i class="fa fa-eye" aria-hidden="true"></i></span><span>Review</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('task-analysis.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'task-analysis.php' ? 'active' : '' ?>" href="task-analysis.php"><span class="nav-icon"><i class="fa fa-search" aria-hidden="true"></i></span><span>Analysis</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('task-approval.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'task-approval.php' ? 'active' : '' ?>" href="task-approval.php"><span class="nav-icon"><i class="fa fa-check-square-o" aria-hidden="true"></i></span><span>Approval</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('task-payment.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'task-payment.php' ? 'active' : '' ?>" href="task-payment.php"><span class="nav-icon"><i class="fa fa-money" aria-hidden="true"></i></span><span>Payment</span></a><?php endif; ?>
                </div>

                <!-- =================================================
                     IMPLEMENTATION REPORTS (nested workflow)
                ================================================== -->
                <?php if (nav_href_allowed('#implementationReportsMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= in_array($currentPage, ['implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php'], true) ? '' : 'collapsed' ?>" data-sidebar-toggle href="#implementationReportsMenu" role="button" aria-expanded="<?= in_array($currentPage, ['implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php'], true) ? 'true' : 'false' ?>" aria-controls="implementationReportsMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-file-text-o" aria-hidden="true"></i></span><span>Tasks Implementation</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= in_array($currentPage, ['implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php'], true) ? 'show' : '' ?>" id="implementationReportsMenu">
                    <?php if (nav_href_allowed('implementation-creation.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'implementation-creation.php' ? 'active' : '' ?>" href="implementation-creation.php"><span class="nav-icon"><i class="fa fa-plus-square-o" aria-hidden="true"></i></span><span>Creation</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('implementation-review.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'implementation-review.php' ? 'active' : '' ?>" href="implementation-review.php"><span class="nav-icon"><i class="fa fa-eye" aria-hidden="true"></i></span><span>Review</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('implementation-analysis.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'implementation-analysis.php' ? 'active' : '' ?>" href="implementation-analysis.php"><span class="nav-icon"><i class="fa fa-bar-chart" aria-hidden="true"></i></span><span>Analysis</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('implementation-approval.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'implementation-approval.php' ? 'active' : '' ?>" href="implementation-approval.php"><span class="nav-icon"><i class="fa fa-check-square-o" aria-hidden="true"></i></span><span>Approval</span></a><?php endif; ?>
                </div>

                <!-- =================================================
                     PROGRESS MONITORING
                ================================================== -->
                <?php $pmPages = ['progress-budget-creation.php','progress-task-creation.php','progress-task-reporting.php','progress-department-budget.php','budget-breakdown.php']; ?>
                <?php if (nav_href_allowed('#progressMonitoringMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= in_array($currentPage, $pmPages, true) ? '' : 'collapsed' ?>" data-sidebar-toggle href="#progressMonitoringMenu" role="button" aria-expanded="<?= in_array($currentPage, $pmPages, true) ? 'true' : 'false' ?>" aria-controls="progressMonitoringMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-line-chart" aria-hidden="true"></i></span><span>Progress Monitoring</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= in_array($currentPage, $pmPages, true) ? 'show' : '' ?>" id="progressMonitoringMenu">
                    <?php if (nav_href_allowed('progress-budget-creation.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'progress-budget-creation.php' ? 'active' : '' ?>" href="progress-budget-creation.php"><span class="nav-icon"><i class="fa fa-pie-chart" aria-hidden="true"></i></span><span>Budget Creation</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('progress-task-creation.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'progress-task-creation.php' ? 'active' : '' ?>" href="progress-task-creation.php"><span class="nav-icon"><i class="fa fa-tasks" aria-hidden="true"></i></span><span>Task Creation</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('progress-task-reporting.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'progress-task-reporting.php' ? 'active' : '' ?>" href="progress-task-reporting.php"><span class="nav-icon"><i class="fa fa-file-text-o" aria-hidden="true"></i></span><span>Task Reporting</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('progress-department-budget.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'progress-department-budget.php' ? 'active' : '' ?>" href="progress-department-budget.php"><span class="nav-icon"><i class="fa fa-university" aria-hidden="true"></i></span><span>Department Budget</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('budget-breakdown.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'budget-breakdown.php' ? 'active' : '' ?>" href="budget-breakdown.php"><span class="nav-icon"><i class="fa fa-list-alt" aria-hidden="true"></i></span><span>Budget Breakdown</span></a><?php endif; ?>
                </div>

                <!-- Reports over a range of dates -->
                <?php if (nav_href_allowed('task-reports.php')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'task-reports.php' ? 'active' : '' ?>" href="task-reports.php">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-file-pdf-o" aria-hidden="true"></i></span><span>Reports</span></span>
                </a><?php endif; ?>

                <!-- Task Management configurations -->
                <?php if (nav_href_allowed('#tasksmisConfigurationsMenu')): ?><a class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between <?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? '' : 'collapsed' ?> <?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'active' : '' ?>" data-sidebar-toggle href="#tasksmisConfigurationsMenu" role="button" aria-expanded="<?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'true' : 'false' ?>" aria-controls="tasksmisConfigurationsMenu">
                    <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-cogs" aria-hidden="true"></i></span><span>Configurations</span></span><span class="help-desk-arrow">⌄</span>
                </a><?php endif; ?>
                <div class="collapse <?= in_array($currentPage, ['targets.php','activities.php','budget-tasks.php','budget-details.php','tasksmis-cashflow-month.php','tasksmis-tasks-month.php','tasksmis-cashflow.php','task-creation.php','task-review.php','task-analysis.php','task-approval.php','task-payment.php','implementation-creation.php','implementation-review.php','implementation-analysis.php','implementation-approval.php','tasksmis-budget-ceiling.php','tasksmis-budget-deadline.php'], true) ? 'show' : '' ?>" id="tasksmisConfigurationsMenu">
                    <?php if (nav_href_allowed('tasksmis-cashflow-month.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'tasksmis-cashflow-month.php' ? 'active' : '' ?>" href="tasksmis-cashflow-month.php"><span class="nav-icon"><i class="fa fa-calendar" aria-hidden="true"></i></span><span>Cashflow Month</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tasksmis-tasks-month.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'tasksmis-tasks-month.php' ? 'active' : '' ?>" href="tasksmis-tasks-month.php"><span class="nav-icon"><i class="fa fa-calendar-check-o" aria-hidden="true"></i></span><span>Tasks Month</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tasksmis-cashflow.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'tasksmis-cashflow.php' ? 'active' : '' ?>" href="tasksmis-cashflow.php"><span class="nav-icon"><i class="fa fa-calculator" aria-hidden="true"></i></span><span>Cashflow</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tasksmis-budget-ceiling.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'tasksmis-budget-ceiling.php' ? 'active' : '' ?>" href="tasksmis-budget-ceiling.php"><span class="nav-icon"><i class="fa fa-sliders" aria-hidden="true"></i></span><span>Budget Ceiling</span></a><?php endif; ?>
                    <?php if (nav_href_allowed('tasksmis-budget-deadline.php')): ?><a class="sidebar-link sidebar-submenu-level2 <?= $currentPage === 'tasksmis-budget-deadline.php' ? 'active' : '' ?>" href="tasksmis-budget-deadline.php"><span class="nav-icon"><i class="fa fa-hourglass-end" aria-hidden="true"></i></span><span>Budget Deadline</span></a><?php endif; ?>
                </div>

                <!-- =================================================
                     SETTINGS
                ================================================== -->

                <?php if (nav_href_allowed('#taskSettingsMenu')): ?><a
                    class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between collapsed"
                    data-sidebar-toggle
                    href="#taskSettingsMenu"
                    role="button"
                    aria-expanded="false"
                    aria-controls="taskSettingsMenu">

                    <span class="d-flex align-items-center">

                        <span class="nav-icon">
                            <i class="fa fa-cog" aria-hidden="true"></i>
                        </span>

                        <span>
                            Settings
                        </span>

                    </span>

                    <span class="help-desk-arrow">
                        ⌄
                    </span>

                </a><?php endif; ?>


                <!-- Settings Submenu -->

                <div
                    class="collapse"
                    id="taskSettingsMenu">


                    <!-- Financial Year -->

                    <?php if (nav_href_allowed('financial-year.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'financial-year.php' ? 'active' : '' ?>"
                        href="financial-year.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            Financial Year
                        </span>

                    </a><?php endif; ?>


                    <!-- Task Month -->

                    <?php if (nav_href_allowed('task-month.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'task-month.php' ? 'active' : '' ?>"
                        href="task-month.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            Task Month
                        </span>

                    </a><?php endif; ?>


                    <!-- Cashflow Month -->

                    <?php if (nav_href_allowed('cashflow-month.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'cashflow-month.php' ? 'active' : '' ?>"
                        href="cashflow-month.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            Cashflow Month
                        </span>

                    </a><?php endif; ?>


                    <!-- Cashflow Amount -->

                    <?php if (nav_href_allowed('cashflow-amount.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'cashflow-amount.php' ? 'active' : '' ?>"
                        href="cashflow-amount.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            Cashflow Amount
                        </span>

                    </a><?php endif; ?>

                </div>


                <!-- =================================================
                     REPORTS
                ================================================== -->

                <?php if (nav_href_allowed('#taskReportsMenu')): ?><a
                    class="sidebar-link sidebar-submenu d-flex align-items-center justify-content-between collapsed"
                    data-sidebar-toggle
                    href="#taskReportsMenu"
                    role="button"
                    aria-expanded="false"
                    aria-controls="taskReportsMenu">

                    <span class="d-flex align-items-center">

                        <span class="nav-icon">
                            <i class="fa fa-bar-chart" aria-hidden="true"></i>
                        </span>

                        <span>
                            Reports
                        </span>

                    </span>

                    <span class="help-desk-arrow">
                        ⌄
                    </span>

                </a><?php endif; ?>


                <!-- Reports Submenu -->

                <div
                    class="collapse"
                    id="taskReportsMenu">


                    <!-- OC Requested -->

                    <?php if (nav_href_allowed('oc-requested.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'oc-requested.php' ? 'active' : '' ?>"
                        href="oc-requested.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            OC Requested
                        </span>

                    </a><?php endif; ?>


                    <!-- OC Analysed -->

                    <?php if (nav_href_allowed('oc-analysed.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'oc-analysed.php' ? 'active' : '' ?>"
                        href="oc-analysed.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            OC Analysed
                        </span>

                    </a><?php endif; ?>


                    <!-- OC Approved -->

                    <?php if (nav_href_allowed('oc-approved.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'oc-approved.php' ? 'active' : '' ?>"
                        href="oc-approved.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            OC Approved
                        </span>

                    </a><?php endif; ?>


                    <!-- OC Paid -->

                    <?php if (nav_href_allowed('oc-paid.php')): ?><a
                        class="sidebar-link sidebar-submenu sidebar-submenu-level2 <?= $currentPage === 'oc-paid.php' ? 'active' : '' ?>"
                        href="oc-paid.php">

                        <span class="nav-icon">
                            <i class="fa fa-circle-o" aria-hidden="true"></i>
                        </span>

                        <span>
                            OC Paid
                        </span>

                    </a><?php endif; ?>

                </div>

            </div>

            <?php $showSettingsMenu = user_can_any(['view_financial_years','add_financial_years','edit_financial_years','activate_financial_years']) || user_can_any(['view_employees','add_employees','edit_employees','deactivate_employees']) || user_can('manage_users') || user_can('manage_roles') || user_can('manage_role_permissions') || user_can('manage_organization') || user_can('manage_system_configuration') || user_can('view_audit_logs') || user_can('manage_security_policies'); ?>
            <?php if ($showSettingsMenu): ?>
            <?php if (nav_href_allowed('#settingsMenu')): ?><a class="sidebar-link d-flex align-items-center justify-content-between <?= $currentPage === 'settings.php' ? 'active' : '' ?>" data-sidebar-toggle href="#settingsMenu" role="button" aria-expanded="<?= $currentPage === 'settings.php' ? 'true' : 'false' ?>" aria-controls="settingsMenu">
                <span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-cog" aria-hidden="true"></i></span><span>Settings</span></span><span class="help-desk-arrow">⌄</span>
            </a><?php endif; ?>
            <div class="collapse <?= $currentPage === 'settings.php' ? 'show' : '' ?>" id="settingsMenu">
                <?php if (user_can('manage_users')): ?><?php if (nav_href_allowed('settings.php?tab=users')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'users') ? 'active' : '' ?>" href="settings.php?tab=users"><span class="nav-icon"><i class="fa fa-users" aria-hidden="true"></i></span><span>Users</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can_any(['view_employees','add_employees','edit_employees','deactivate_employees'])): ?><?php if (nav_href_allowed('settings.php?tab=employees')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'employees') ? 'active' : '' ?>" href="settings.php?tab=employees"><span class="nav-icon"><i class="fa fa-id-card" aria-hidden="true"></i></span><span>Employees</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can_any(['view_financial_years','add_financial_years','edit_financial_years','activate_financial_years'])): ?><?php if (nav_href_allowed('settings.php?tab=financial_years')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'financial_years') ? 'active' : '' ?>" href="settings.php?tab=financial_years"><span class="nav-icon"><i class="fa fa-calendar" aria-hidden="true"></i></span><span>Financial Years</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_organization')): ?><?php if (nav_href_allowed('settings.php?tab=titles')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'titles') ? 'active' : '' ?>" href="settings.php?tab=titles"><span class="nav-icon"><i class="fa fa-briefcase" aria-hidden="true"></i></span><span>Titles</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_organization')): ?><?php if (nav_href_allowed('settings.php?tab=departments')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'departments') ? 'active' : '' ?>" href="settings.php?tab=departments"><span class="nav-icon"><i class="fa fa-sitemap" aria-hidden="true"></i></span><span>Departments</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_organization')): ?><?php if (nav_href_allowed('settings.php?tab=offices')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'offices') ? 'active' : '' ?>" href="settings.php?tab=offices"><span class="nav-icon"><i class="fa fa-building-o" aria-hidden="true"></i></span><span>Office Locations</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_organization')): ?><?php if (nav_href_allowed('settings.php?tab=workstations')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'workstations') ? 'active' : '' ?>" href="settings.php?tab=workstations"><span class="nav-icon"><i class="fa fa-map-marker" aria-hidden="true"></i></span><span>Work Stations</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_roles')): ?><?php if (nav_href_allowed('settings.php?tab=roles')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'roles') ? 'active' : '' ?>" href="settings.php?tab=roles"><span class="nav-icon"><i class="fa fa-shield" aria-hidden="true"></i></span><span>Roles</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_role_permissions')): ?><?php if (nav_href_allowed('settings.php?tab=role_permissions')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'role_permissions') ? 'active' : '' ?>" href="settings.php?tab=role_permissions"><span class="nav-icon"><i class="fa fa-th-list" aria-hidden="true"></i></span><span>Permission Matrix</span></a><?php endif; ?><?php endif; ?>
                <?php if (user_can('manage_system_configuration')): ?><?php if (nav_href_allowed('settings.php?tab=configuration')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'configuration') ? 'active' : '' ?>" href="settings.php?tab=configuration"><span class="nav-icon"><i class="fa fa-sliders" aria-hidden="true"></i></span><span>System Configuration</span></a><?php endif; ?><?php endif; ?>
                <?php if (primis_is_super_admin() && (user_can('view_audit_logs') || user_can('manage_security_policies'))): ?><?php if (nav_href_allowed('settings.php?tab=audit')): ?><a class="sidebar-link sidebar-submenu <?= $currentPage === 'settings.php' && (($_GET['tab'] ?? '') === 'audit') ? 'active' : '' ?>" href="settings.php?tab=audit"><span class="nav-icon"><i class="fa fa-history" aria-hidden="true"></i></span><span>Security &amp; Audit</span></a><?php endif; ?><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (nav_href_allowed('dashboard.php#integrated-systems')): ?><a class="sidebar-link d-flex align-items-center portal-planned-menu" href="dashboard.php#integrated-systems"><span class="d-flex align-items-center"><span class="nav-icon"><i class="fa fa-calendar" aria-hidden="true"></i></span><span>Events Management</span></span><span class="menu-soon-dot" title="Planned integration"></span></a><?php endif; ?>

        </nav>
        <script>
        /* every menu click loads a new page: keep the sidebar where it was, and always keep the current page's link in view */
        (function () {
            var nav = document.querySelector('.sidebar-nav'); if (!nav) return;
            var key = 'primisSidebarScroll';
            try { var y = sessionStorage.getItem(key); if (y !== null) nav.scrollTop = Number(y) || 0; } catch (e) {}
            var active = nav.querySelector('.sidebar-link.active:not([data-sidebar-toggle])');
            if (active) {
                var a = active.getBoundingClientRect(), n = nav.getBoundingClientRect();
                if (a.top < n.top || a.bottom > n.bottom) nav.scrollTop += a.top - n.top - (n.height - a.height) / 2;
            }
            var save = function () { try { sessionStorage.setItem(key, String(nav.scrollTop)); } catch (e) {} };
            nav.addEventListener('scroll', save, { passive: true });
            window.addEventListener('pagehide', save);
        })();
        </script>

    </aside>


    <!-- =====================================================
         SIDEBAR OVERLAY
    ====================================================== -->

    <div
        class="sidebar-overlay"
        data-sidebar-close>
    </div>


    <!-- =====================================================
         MAIN AREA
    ====================================================== -->

    <div class="main-area">


        <!-- =================================================
             TOPBAR
        ================================================== -->

        <?php
        // Central notification bell: counts are loaded live from api/notifications.php (see includes/notifications.php).
        ?>
        <header class="topbar">


            <button
                class="mobile-menu btn btn-link sidebar-hamburger"
                type="button"
                data-sidebar-open
                aria-label="Open menu">

                ☰

            </button>


            <div class="topbar-title">

                <?php
                // Module label = the sidebar menu that holds this page (no page lists to keep up to date)
                $mainMenuTitle = primis_sidebar_section((string)$currentPage);
                ?>
                <span class="eyebrow" id="topbarMainMenuTitle"><?= e($mainMenuTitle) ?></span>

                <h1>
                    <?= e($title ?? APP_NAME) ?>
                </h1>

            </div>


            <div class="topbar-actions">

                <div class="dropdown topbar-user-wrap">
                    <button type="button" class="theme-toggle" data-theme-toggle aria-label="Switch to dark theme" title="Switch to dark theme" aria-pressed="false"><i class="fa fa-moon-o" aria-hidden="true"></i></button>
                    <div class="dropdown notif-wrap" id="notifWrap">
                        <button type="button" class="notif-bell" id="notifBell" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications" title="Notifications">
                            <i class="fa fa-bell" aria-hidden="true"></i>
                            <span class="notif-badge" id="notifBadge" hidden>0</span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-end notif-panel" id="notifPanel" aria-labelledby="notifBell">
                            <div class="notif-head">
                                <div><strong>Notifications</strong><small id="notifSummary">Loading…</small></div>
                                <button type="button" class="notif-refresh" id="notifRefresh" title="Refresh" aria-label="Refresh notifications"><i class="fa fa-refresh"></i></button>
                            </div>
                            <div class="notif-body" id="notifBody"><div class="notif-empty"><i class="fa fa-spinner fa-spin"></i> Loading…</div></div>
                        </div>
                    </div>

                    <?php
                    $topbarFullName = trim((string)($user['full_name'] ?? 'Employee'));
                    $nameParts = preg_split('/\s+/', $topbarFullName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $topbarInitials = '';
                    if ($nameParts) {
                        $topbarInitials = mb_strtoupper(mb_substr($nameParts[0], 0, 1));
                        if (count($nameParts) > 1) $topbarInitials .= mb_strtoupper(mb_substr($nameParts[count($nameParts) - 1], 0, 1));
                    }
                    // Top bar shows "First M. Surname" (each middle name as an initial); the full name stays in the tooltip.
                    $topbarShortName = $topbarFullName;
                    if (count($nameParts) > 2) {
                        $middle = array_map(static fn(string $m): string => mb_strtoupper(mb_substr($m, 0, 1)) . '.', array_slice($nameParts, 1, -1));
                        $topbarShortName = $nameParts[0] . ' ' . implode(' ', $middle) . ' ' . $nameParts[count($nameParts) - 1];
                    }
                    // the signed-in employee's own passport photo, when the administrator has uploaded one; otherwise the initials
                    $topbarPhoto = '';
                    try {
                        require_once __DIR__ . '/settings_employees.php';
                        $tpq = $pdo->prepare('SELECT employee_id FROM users WHERE id=?'); $tpq->execute([(int)($user['id'] ?? 0)]);
                        $tpEmp = (int)($tpq->fetchColumn() ?: 0);
                        if ($tpEmp > 0) $topbarPhoto = emp_photo_url($tpEmp);
                    } catch (Throwable $e) { $topbarPhoto = ''; }
                    ?>
                    <button
                        type="button"
                        class="topbar-user btn btn-link dropdown-toggle p-0"
                        data-bs-toggle="dropdown"
                        title="<?= e($topbarFullName) ?>"
                        aria-expanded="false">
                        <?php if ($topbarPhoto !== ''): ?><img class="topbar-avatar topbar-avatar-photo" src="<?= e($topbarPhoto) ?>" alt=""><?php else: ?><span class="topbar-avatar" aria-hidden="true"><?= e($topbarInitials ?: 'U') ?></span><?php endif; ?>
                        <strong class="topbar-name-line">
                            <?= e($topbarShortName) ?>
                        </strong>
                    </button>

                    <ul class="dropdown-menu dropdown-menu-end shadow-sm profile-dropdown-menu">
                        <?php
                        $profileTitleAbbreviation = '';
                        try {
                            $profileTitleStmt = $pdo->prepare('SELECT t.abbreviation FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN titles t ON t.id=e.title WHERE u.id=? LIMIT 1');
                            $profileTitleStmt->execute([(int)($user['id'] ?? 0)]);
                            $profileTitleAbbreviation = (string)($profileTitleStmt->fetchColumn() ?: '');
                        } catch (Throwable $e) { $profileTitleAbbreviation = ''; }
                        ?>
                        <li class="profile-dropdown-heading profile-dropdown-role-only">
                            <span><?= e($profileTitleAbbreviation ?: 'Title not set') ?></span>
                        </li>
                        <li><a class="dropdown-item profile-dropdown-row" href="profile.php?modal=1" data-ajax-modal="profile.php?modal=1" data-modal-size="xl"><span class="profile-dropdown-icon"><i class="fa fa-user-o"></i></span><span>Profile</span><i class="fa fa-angle-right profile-dropdown-chevron"></i></a></li>
                        <li><a class="dropdown-item profile-dropdown-row" href="change-password.php?modal=1" data-ajax-modal="change-password.php?modal=1"><span class="profile-dropdown-icon"><i class="fa fa-shield"></i></span><span>Change Password</span><i class="fa fa-angle-right profile-dropdown-chevron"></i></a></li>
                        <li><a class="dropdown-item profile-dropdown-row profile-logout" href="logout.php" id="openLogoutModal"><span class="profile-dropdown-icon"><i class="fa fa-power-off"></i></span><span>Logout</span></a></li>
                    </ul>

                </div>

            </div>

        </header>


        <!-- =================================================
             PAGE CONTENT
        ================================================== -->

        <main class="page-content">


<?php else: ?>


        <!-- =================================================
             AUTH PAGE
        ================================================== -->

        <main class="auth-main">


<?php endif; ?>


<?php foreach (flashes() as $f): ?>

    <div
        class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show"
        role="alert">

        <?php $flashLines = explode("\n", (string)$f['message']); ?>
        <?php if (count($flashLines) > 1): /* first line is the heading, the others a list */ ?>
            <strong><?= e($flashLines[0]) ?></strong>
            <ul class="mb-0 mt-1 ps-3"><?php foreach (array_slice($flashLines, 1) as $flashLine): ?><li><?= e($flashLine) ?></li><?php endforeach; ?></ul>
        <?php else: ?>
            <?= e($f['message']) ?>
        <?php endif; ?>

        <button
            type="button"
            class="btn-close"
            data-bs-dismiss="alert"
            aria-label="Close">
        </button>

    </div>

<?php endforeach; ?>