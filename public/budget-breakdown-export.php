<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_breakdown.php';
require_login();
if (!user_can('view_all_departmental_budgets')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

/* Department Budget Breakdown download: ?format=xlsx|pdf&department=ID. The table is laid out exactly as on the page. */
$userId = (int)(current_user_id() ?? 0);
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }
$fy = bc_active_fy($pdo);
if (!$fy) { http_response_code(404); exit('No active financial year is configured.'); }
$departments = bb_departments($pdo, (int)$fy['id']);
$deptId = (int)($_GET['department'] ?? 0);
if (!isset($departments[$deptId])) { http_response_code(404); exit('This department has no budget for the active financial year.'); }
try {
    $x = bb_data($pdo, $fy, $departments[$deptId]);
    $signer = hr_signer($pdo, $userId);
    $base = bb_filename($x);
    write_audit_log('budget_breakdown.downloaded', 'Downloaded the budget breakdown of ' . $x['dept']['name'] . ' (' . $fy['financial_year'] . ', ' . strtoupper($format) . ', ' . count($x['lines']) . ' lines)', $userId);
    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate'); header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = bb_pdf($x, $signer);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $base . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'bbx'); bb_xlsx($tmp, $x, $signer);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $base . '.xlsx"'); header('Content-Length: ' . filesize($tmp));
        readfile($tmp); @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS budget breakdown export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500); exit('The budget breakdown could not be generated. Please try again or contact the administrator.');
}
