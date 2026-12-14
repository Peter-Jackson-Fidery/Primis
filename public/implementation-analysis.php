<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

/* AAS PC stage: Under Analysis (3) / Analyzed . to forward (7). Reports of all departments. */
$cfg = [
    'file' => 'implementation-analysis.php', 'title' => 'Implementation Reports — Analysis', 'summary_title' => 'Analysis Summary', 'icon' => 'fa-search',
    'role_label' => 'AAS PC', 'scope' => 'all',
    'view_perms' => ['view_implementation_report_awaiting_analysis'],
    'reached' => [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED, IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED],
    'open' => [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED],
    'cards' => [
        ['label' => 'Total reports received by AAS PC', 'statuses' => null],
        ['label' => 'Reports awaiting analysis', 'statuses' => [IMP_ST_UNDER_ANALYSIS]],
        ['label' => 'Reports analysed — to forward', 'statuses' => [IMP_ST_ANALYSED]],
        ['label' => 'Reports forwarded to RAS', 'statuses' => [IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED]],
    ],
    'actions' => [
        'analyze_save' => ['label' => 'Save Analysis', 'perm' => ['analyze_implementation_report'], 'from' => [IMP_ST_UNDER_ANALYSIS], 'to' => IMP_ST_ANALYSED, 'log' => 'Analysed', 'cls' => 'btn-primary', 'icon' => 'fa-save',
            'help' => 'Record your analysis of performance, targets achieved and budget utilisation. The report moves to Analyzed . to forward and stays with AAS PC until it is forwarded to RAS.'],
        'analyze_forward' => ['label' => 'Analyze & forward to RAS', 'perm' => ['analyze_implementation_report', 'forward_analyzed_implementation_report_to_ras'], 'from' => [IMP_ST_UNDER_ANALYSIS], 'to' => IMP_ST_PENDING_APPROVAL, 'log' => 'Forwarded to RAS', 'cls' => 'btn-success', 'icon' => 'fa-paper-plane',
            'help' => 'Analyse the report and forward it to RAS for approval in one step.'],
        'forward_analyzed' => ['label' => 'Forward analyzed to RAS', 'perm' => ['forward_analyzed_implementation_report_to_ras'], 'from' => [IMP_ST_ANALYSED], 'to' => IMP_ST_PENDING_APPROVAL, 'log' => 'Forwarded to RAS', 'cls' => 'btn-success', 'icon' => 'fa-share',
            'help' => 'The report has already been analysed. Forward it to RAS for approval.'],
        'return' => ['label' => 'Return to HoS/HoU', 'perm' => ['return_implementation_report_to_hos'], 'from' => [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED], 'to' => IMP_ST_UNDER_REVIEW, 'log' => 'Returned to HoS/HoU', 'cls' => 'btn-danger', 'icon' => 'fa-rotate-left',
            'help' => 'The report goes back to HoS/HoU (Under Review) for review or clarification.'],
    ],
];
require __DIR__ . '/../includes/impl_stage_page.php';
