<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/task_reports.php';
require_login();
if (!user_can('view_task_reports')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$scope = trp_scope($pdo, $userId);
if (!$scope['can_download']) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }
try {
    // The department is always decided by the user's permission: own-department users cannot download anyone else's report.
    $o = trp_options($_GET, $scope);
    $x = trp_data($pdo, $o); $labels = trp_labels($pdo, $o, $format === 'pdf'); $signer = hr_signer($pdo, $userId);   // the PDF names the section/unit by its abbreviation
    $base = trp_filename($o);
    write_audit_log('task_report.downloaded', 'Downloaded ' . TRP_TYPES[$o['type']][0] . ' report ' . $o['from'] . ' to ' . $o['to'] . ' (' . strtoupper($format) . ', ' . ($o['department'] > 0 ? 'department ' . $o['department'] : ($o['department'] === 0 ? 'all departments' : 'none')) . ', ' . count($x['rows']) . ' rows)', $userId);
    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate'); header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = trp_pdf($labels, $o, $x, $signer, $pdo);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $base . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'trp'); trp_xlsx($pdo, $tmp, $labels, $o, $x, $signer);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $base . '.xlsx"'); header('Content-Length: ' . filesize($tmp));
        readfile($tmp); @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS task report export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500); exit('The report could not be generated. Please try again or contact the administrator.');
}
