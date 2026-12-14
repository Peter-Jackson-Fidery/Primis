<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();

/* HoS/HoU stage: Under Review (2) / Reviewed . to forward (6). Reports of the user's own department only. */
$cfg = [
    'file' => 'implementation-review.php', 'title' => 'Implementation Reports — Review', 'summary_title' => 'Review Summary', 'icon' => 'fa-eye',
    'role_label' => 'HoS/HoU', 'scope' => 'department',
    'view_perms' => ['view_implementation_report_awaiting_review'],
    'reached' => [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED, IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED, IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED],
    'open' => [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED],
    'cards' => [
        ['label' => 'Total reports submitted to HoS/HoU', 'statuses' => null],
        ['label' => 'Reports awaiting review', 'statuses' => [IMP_ST_UNDER_REVIEW]],
        ['label' => 'Reports reviewed — to forward', 'statuses' => [IMP_ST_REVIEWED]],
        ['label' => 'Reports forwarded to AAS PC', 'statuses' => [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED, IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED]],
    ],
    'actions' => [
        'review_save' => ['label' => 'Save Review', 'perm' => ['review_implementation_report'], 'from' => [IMP_ST_UNDER_REVIEW], 'to' => IMP_ST_REVIEWED, 'log' => 'Reviewed', 'cls' => 'btn-primary', 'icon' => 'fa-save',
            'help' => 'Record your review. The report moves to Reviewed . to forward and stays with HoS/HoU until it is forwarded to AAS PC.'],
        'review_forward' => ['label' => 'Review & forward to AAS PC', 'perm' => ['review_implementation_report', 'forward_reviewed_implementation_report_to_aas_pc'], 'from' => [IMP_ST_UNDER_REVIEW], 'to' => IMP_ST_UNDER_ANALYSIS, 'log' => 'Forwarded', 'cls' => 'btn-success', 'icon' => 'fa-paper-plane',
            'help' => 'Review the report and forward it to AAS PC for analysis in one step.'],
        'forward_reviewed' => ['label' => 'Forward reviewed to AAS PC', 'perm' => ['forward_reviewed_implementation_report_to_aas_pc'], 'from' => [IMP_ST_REVIEWED], 'to' => IMP_ST_UNDER_ANALYSIS, 'log' => 'Forwarded', 'cls' => 'btn-success', 'icon' => 'fa-share',
            'help' => 'The report has already been reviewed. Forward it to AAS PC for analysis.'],
        'return' => ['label' => 'Return to Budget Officer', 'perm' => ['return_implementation_report_to_budget_officer'], 'from' => [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED], 'to' => IMP_ST_DRAFT, 'log' => 'Returned', 'cls' => 'btn-danger', 'icon' => 'fa-rotate-left',
            'help' => 'The report goes back to the Budget Officer as a Draft for correction. Explain what must be corrected.'],
    ],
];
require __DIR__ . '/../includes/impl_stage_page.php';
