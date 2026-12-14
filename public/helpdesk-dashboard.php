<?php
require_once __DIR__ . '/../includes/auth.php'; require_once __DIR__ . '/../includes/dashboard_widgets.php'; require_login();
if (!user_can_any(['view_helpdesk_dashboard', 'view_ticket', 'create_ticket'])) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$title = 'Help Desk Dashboard';

// Get the currently logged-in user
$user = auth_user();

if (!$user) {
    header('Location: login.php');
    exit;
}

$isAgentDashboard = (hd_ticket_scope() === 'agent');
$statusNames = $isAgentDashboard ? ['Assigned','In Progress','Pending','Resolved','Closed','Cancelled'] : ['Open','Assigned','In Progress','Pending','Resolved','Closed','Cancelled'];
$stats = [];
$dashboardWhere = '';
$dashboardParams = [];
if ($isAgentDashboard) {
    $dashboardWhere = ' AND assigned_to = ?';
    $dashboardParams[] = (int)$user['id'];
} elseif (hd_requester_scope()) {
    $dashboardWhere = ' AND requester_id = ?';
    $dashboardParams[] = hd_my_employee_id();
}
foreach ($statusNames as $status) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM hd_tickets WHERE status = ?{$dashboardWhere}");
    $q->execute(array_merge([$status], $dashboardParams));
    $stats[$status] = (int) $q->fetchColumn();
}

$total = array_sum($stats);

$priorityNames = ['Low','Medium','High','Critical'];
$priorityStats = [];
foreach ($priorityNames as $priority) {
    $q = $pdo->prepare("SELECT COUNT(*) FROM hd_tickets WHERE priority = ?{$dashboardWhere}");
    $q->execute(array_merge([$priority], $dashboardParams));
    $priorityStats[$priority] = (int) $q->fetchColumn();
}

$openWork = ($stats['Assigned'] ?? 0) + ($stats['In Progress'] ?? 0) + ($stats['Pending'] ?? 0);
$resolvedWork = ($stats['Resolved'] ?? 0) + ($stats['Closed'] ?? 0);
$maxStatus = max(1, max($stats));
$priorityTotal = array_sum($priorityStats);

$firstName = explode(' ', trim($user['full_name']))[0] ?? 'User';

require __DIR__ . '/../includes/header.php';
?>

<div class="dashboard-modern">

    <section class="dashboard-hero dashboard-hero-modern">
        <div class="dashboard-hero-content">
            <div class="dashboard-eyebrow">
                <i class="fa fa-dashboard" aria-hidden="true"></i>
                HELP DESK OVERVIEW
            </div>
            <h2>Good day, <?= e($firstName) ?>.</h2>
            <p>Monitor support requests, track service performance and keep ICT service delivery moving.</p>
            <div class="dashboard-hero-actions">
                <a class="btn btn-primary" href="submit-ticket.php">
                    <i class="fa fa-plus-circle me-1" aria-hidden="true"></i> Submit New Ticket
                </a>
                <a class="btn dashboard-hero-secondary" href="tickets.php">
                    <i class="fa fa-list-alt me-1" aria-hidden="true"></i> View All Tickets
                </a>
            </div>
        </div>
        <div class="dashboard-hero-art" aria-hidden="true">
            <span><i class="fa fa-line-chart"></i></span>
            <span><i class="fa fa-ticket"></i></span>
            <span><i class="fa fa-cogs"></i></span>
        </div>
    </section>

    <div id="statistics" class="section-heading dashboard-section-title">
        <div>
            <h2>Ticket Overview</h2>
            <p>Current service desk workload at a glance.</p>
        </div>
        <span class="dashboard-total-pill"><i class="fa fa-ticket"></i> <?= $total ?> total tickets</span>
    </div>

    <div class="dashboard-stat-grid <?= $isAgentDashboard ? 'agent-stat-grid' : 'manager-stat-grid' ?>">
        <?php
        $statIcons = [
            'Open' => 'fa-folder-open-o',
            'Assigned' => 'fa-user-plus',
            'In Progress' => 'fa-spinner',
            'Pending' => 'fa-clock-o',
            'Resolved' => 'fa-check-circle-o',
            'Closed' => 'fa-lock',
            'Cancelled' => 'fa-ban',
        ];
        foreach ($stats as $name => $count):
        ?>
        <div class="dashboard-stat-item">
            <a class="dashboard-stat-card dashboard-stat-card-link" style="--tone:<?= e(DASH_TICKET_TONES[$name] ?? '#2563eb') ?>" href="tickets.php?status=<?= urlencode($name) ?>" aria-label="View <?= e($name) ?> tickets">
                <div class="dashboard-stat-icon"><i class="fa <?= e($statIcons[$name]) ?>" aria-hidden="true"></i></div>
                <div class="stat-label"><?= e($name) ?></div>
                <div class="stat-value"><?= $count ?></div>
                <div class="dashboard-stat-foot"><?= $total > 0 ? round($count * 100 / $total) : 0 ?>% of all tickets</div>
                <div class="dash-card-meter" aria-hidden="true"><span style="width:<?= $total > 0 ? ($count ? max(6, (int)round($count * 100 / $total)) : 0) : 0 ?>%"></span></div>
            </a>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-4 mt-1">

        <div class="col-xl-8">
            <div class="dashboard-panel h-100">
                <div class="dashboard-panel-header">
                    <div>
                        <div class="dashboard-panel-kicker"><i class="fa fa-bar-chart"></i> PERFORMANCE</div>
                        <h3>Ticket Status</h3>
                        <p>Distribution of tickets across the current workflow.</p>
                    </div>
                    <span class="dashboard-panel-icon"><i class="fa fa-line-chart"></i></span>
                </div>

                <div class="dashboard-bar-chart" role="img" aria-label="Ticket counts by status">
                    <?php foreach ($stats as $name => $count): $height = $count ? max(8, round(($count / $maxStatus) * 100)) : 4; ?>
                    <div class="dashboard-bar-item">
                        <div class="dashboard-bar-value"><?= $count ?></div>
                        <div class="dashboard-bar-track">
                            <div class="dashboard-bar-fill" style="height: <?= $height ?>%;background:<?= e(DASH_TICKET_TONES[$name] ?? '#2563eb') ?>;"></div>
                        </div>
                        <div class="dashboard-bar-label"><?= e($name) ?></div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="dashboard-mini-summary">
                    <div><i class="fa fa-life-ring"></i><span>Active workload</span><strong><?= $openWork ?></strong></div>
                    <div><i class="fa fa-check-circle"></i><span>Resolved / closed</span><strong><?= $resolvedWork ?></strong></div>
                    <div><i class="fa fa-percent"></i><span>Completion rate</span><strong><?= $total ? round(($resolvedWork / $total) * 100) : 0 ?>%</strong></div>
                </div>
            </div>
        </div>

        <div class="col-xl-4">
            <div class="dashboard-panel h-100">
                <div class="dashboard-panel-header">
                    <div>
                        <div class="dashboard-panel-kicker"><i class="fa fa-pie-chart"></i> PRIORITY</div>
                        <h3>Priority Mix</h3>
                        <p>Ticket volume by priority level.</p>
                    </div>
                    <span class="dashboard-panel-icon"><i class="fa fa-pie-chart"></i></span>
                </div>

                <?php
                $donutParts = [];
                $offset = 0;
                $priorityColors = ['Low'=>'#4caf50','Medium'=>'#2e7bf4','High'=>'#f59e0b','Critical'=>'#e34b4b'];
                foreach ($priorityStats as $priority => $count) {
                    if ($priorityTotal <= 0 || $count <= 0) continue;
                    $deg = ($count / $priorityTotal) * 360;
                    $donutParts[] = $priorityColors[$priority] . ' ' . $offset . 'deg ' . ($offset + $deg) . 'deg';
                    $offset += $deg;
                }
                $donutBackground = $donutParts ? 'conic-gradient(' . implode(', ', $donutParts) . ')' : '#e7edf5';
                ?>
                <div class="dashboard-donut-wrap">
                    <div class="dashboard-donut" style="background: <?= e($donutBackground) ?>;">
                        <div class="dashboard-donut-hole">
                            <strong><?= $priorityTotal ?></strong>
                            <span>tickets</span>
                        </div>
                    </div>
                </div>

                <div class="dashboard-legend">
                    <?php foreach ($priorityStats as $priority => $count): ?>
                    <div class="dashboard-legend-item">
                        <span><i style="background: <?= e($priorityColors[$priority]) ?>"></i><?= e($priority) ?></span>
                        <strong><?= $count ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

    </div>

    <div class="row g-4 mt-1 dashboard-bottom-panels align-items-stretch">
        <div class="col-lg-8">
            <div class="dashboard-panel h-100">
                <div class="dashboard-panel-header">
                    <div>
                        <div class="dashboard-panel-kicker"><i class="fa fa-random"></i> WORKFLOW</div>
                        <h3>Help Desk Workflow</h3>
                        <p>A simple view of how requests move through PRIMIS.</p>
                    </div>
                    <a class="btn btn-sm btn-outline-primary" href="tickets.php"><i class="fa fa-external-link"></i> Open tickets</a>
                </div>
                <div class="workflow-modern">
                    <div class="workflow-step"><span><i class="fa fa-plus-circle"></i></span><div><small>01</small><strong>Request</strong><p>Submit the issue, location and priority.</p></div></div>
                    <div class="workflow-line"></div>
                    <div class="workflow-step"><span><i class="fa fa-users"></i></span><div><small>02</small><strong>Support</strong><p>Review, assign and work on the issue.</p></div></div>
                    <div class="workflow-line"></div>
                    <div class="workflow-step"><span><i class="fa fa-check"></i></span><div><small>03</small><strong>Resolve</strong><p>Track progress through resolution and closure.</p></div></div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="dashboard-panel dashboard-actions-panel h-100">
                <div class="dashboard-panel-kicker"><i class="fa fa-bolt"></i> QUICK ACTIONS</div>
                <h3>What would you like to do?</h3>
                <a class="dashboard-action" href="submit-ticket.php"><span><i class="fa fa-plus-circle"></i></span><div><strong>Create a ticket</strong><small>Report a new ICT issue</small></div><i class="fa fa-angle-right"></i></a>
                <a class="dashboard-action" href="tickets.php"><span><i class="fa fa-search"></i></span><div><strong>Search tickets</strong><small>Find and manage requests</small></div><i class="fa fa-angle-right"></i></a>
            </div>
        </div>
    </div>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
