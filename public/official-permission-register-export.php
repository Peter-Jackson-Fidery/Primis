<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/official_permission_reports.php';
require_login();
if (!user_can('view_official_permission_register') || !user_can('export_official_permission_register')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }
try {
    $o = opr_options($_GET);
    $x = opr_data($pdo, $o, $userId); $labels = opr_labels($pdo, $o, $x, $format === 'pdf'); $signer = hr_signer($pdo, $userId);   // the PDF names the section/unit by its abbreviation
    $base = opr_filename($o);
    write_audit_log('official_permission.register_downloaded', 'Downloaded official permission register ' . $o['from'] . ' to ' . $o['to'] . ' (' . strtoupper($format) . ', ' . ($o['department'] > 0 ? 'department ' . $o['department'] : 'all departments') . ', ' . ($o['status'] !== '' ? 'status ' . $o['status'] : 'all statuses') . ($o['report'] !== '' ? ', report ' . $o['report'] : '') . ', ' . count($x['rows']) . ' rows)', $userId);
    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate'); header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = opr_pdf($labels, $x, $signer);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $base . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'opr'); opr_xlsx($tmp, $labels, $x, $signer);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $base . '.xlsx"'); header('Content-Length: ' . filesize($tmp));
        readfile($tmp); @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS official permission register export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500); exit('The register could not be generated. Please try again or contact the administrator.');
}
