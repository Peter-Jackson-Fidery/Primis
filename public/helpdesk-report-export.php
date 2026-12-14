<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpdesk_report_export.php';
require_login();

// Two independent PRIMIS permissions: seeing the report AND exporting it.
if (!user_can_any(['view_reports']) || !user_can_any(['export_reports'])) {
    http_response_code(403);
    require __DIR__ . '/access-denied.php';
    exit;
}
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }

try {
    $userId = (int)(current_user_id() ?? 0);
    $f = hr_filters($_GET);                         // agent scope is enforced inside hr_filters()
    $opt = hr_options($pdo);
    [$rows, $truncated] = hr_rows($pdo, $f);
    $sum = hr_summary($rows);
    $labels = hr_filter_labels($pdo, $f, $opt);
    $signer = hr_signer($pdo, $userId);
    $base = 'Helpdesk_Tickets_Report_' . date('Ymd_His');

    write_audit_log('report.exported', 'Exported Help Desk report (' . strtoupper($format) . ', ' . count($rows) . ' tickets)', $userId);

    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = hr_build_pdf($f, $rows, $sum, $labels, $signer, $truncated);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $base . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'hdr');
        hr_build_xlsx($tmp, $f, $rows, $sum, $labels, $signer, $truncated);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $base . '.xlsx"');
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS report export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500);
    exit('The report could not be generated. Please try again or contact the administrator.');
}
