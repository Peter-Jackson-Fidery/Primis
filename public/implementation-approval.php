<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

/* RAS stage: Pending Approval (4) -> Approved (5, final). Reports of all departments. */
$cfg = [
    'file' => 'implementation-approval.php', 'title' => 'Implementation Reports — Approval', 'summary_title' => 'Approval Summary', 'icon' => 'fa-check-square-o',
    'role_label' => 'RAS', 'scope' => 'all',
    'view_perms' => ['view_implementation_report_pending_approval'],
    'reached' => [IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED],
    'open' => [IMP_ST_PENDING_APPROVAL],
    'cards' => [
        ['label' => 'Total reports received by RAS', 'statuses' => null],
        ['label' => 'Reports pending approval', 'statuses' => [IMP_ST_PENDING_APPROVAL]],
        ['label' => 'Reports approved', 'statuses' => [IMP_ST_APPROVED]],
    ],
    'actions' => [
        'approve' => ['label' => 'Approve', 'perm' => ['approve_implementation_report'], 'from' => [IMP_ST_PENDING_APPROVAL], 'to' => IMP_ST_APPROVED, 'log' => 'Approved', 'cls' => 'btn-success', 'icon' => 'fa-check',
            'help' => 'Formally approve the implementation report. Approval is final: the report is then complete.'],
        'return' => ['label' => 'Return to AAS PC', 'perm' => ['return_implementation_report_to_aas_pc'], 'from' => [IMP_ST_PENDING_APPROVAL], 'to' => IMP_ST_UNDER_ANALYSIS, 'log' => 'Returned to AAS PC', 'cls' => 'btn-danger', 'icon' => 'fa-rotate-left',
            'help' => 'The report goes back to AAS PC (Under Analysis) for further analysis.'],
    ],
];
require __DIR__ . '/../includes/impl_stage_page.php';
