<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_reports.php';
require_login();
if (!user_can('view_sick_sheet_register') || !user_can('export_sick_sheet_register')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }
try {
    $o = ssr_options($_GET);
    $x = ssr_data($pdo, $o, $userId); $labels = ssr_labels($pdo, $o, $x, $format === 'pdf'); $signer = hr_signer($pdo, $userId);   // the PDF names the section/unit by its abbreviation
    $base = ssr_filename($o);
    write_audit_log('sicksheet.register_downloaded', 'Downloaded sick sheet register ' . $o['from'] . ' to ' . $o['to'] . ' (' . strtoupper($format) . ', ' . ($o['department'] > 0 ? 'department ' . $o['department'] : 'all departments') . ', ' . ($o['status'] !== '' ? 'status ' . $o['status'] : 'all statuses') . ', ' . count($x['rows']) . ' rows)', $userId);
    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate'); header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = ssr_pdf($labels, $x, $signer);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $base . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'ssr'); ssr_xlsx($tmp, $labels, $x, $signer);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $base . '.xlsx"'); header('Content-Length: ' . filesize($tmp));
        readfile($tmp); @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS sick sheet register export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500); exit('The register could not be generated. Please try again or contact the administrator.');
}
