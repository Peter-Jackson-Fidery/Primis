<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_extra.php';
require_login();

if (!user_can('view_attendance_reports') || !user_can('export_attendance_reports')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$format = strtolower((string)($_GET['format'] ?? ''));
if (!in_array($format, ['pdf', 'xlsx'], true)) { http_response_code(400); exit('Unsupported format.'); }
$okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
$from = (string)($_GET['from'] ?? date('Y-m-01')); if (!$okDate($from)) $from = date('Y-m-01');
$to = (string)($_GET['to'] ?? date('Y-m-t', strtotime($from))); if (!$okDate($to) || $to < $from) $to = date('Y-m-t', strtotime($from));
if ((strtotime($to) - strtotime($from)) / 86400 > 365) $to = date('Y-m-d', strtotime($from) + 365 * 86400);
$dept = (int)($_GET['department'] ?? 0); $emp = (int)($_GET['employee'] ?? 0);
$type = (string)($_GET['type'] ?? 'all'); if (!in_array($type, ['all', 'days', 'hours'], true)) $type = 'all';
try {
    $userId = (int)(current_user_id() ?? 0);
    $x = att_extra_duty($pdo, $from, $to, ['department' => $dept, 'employee_id' => $emp], $type);
    $labels = att_extra_labels($pdo, $from, $to, $dept, $emp, $type); $signer = hr_signer($pdo, $userId);
    $base = 'Extra_Duty_Report_' . $from . '_to_' . $to . '_' . date('Ymd_His');
    write_audit_log('attendance_report.exported', 'Exported extra duty report ' . $from . ' to ' . $to . ' (' . strtoupper($format) . ', ' . count($x['people']) . ' employees)', $userId);
    while (ob_get_level() > 0) ob_end_clean();
    header('Cache-Control: no-store, no-cache, must-revalidate'); header('X-Content-Type-Options: nosniff');
    if ($format === 'pdf') {
        $pdf = att_extra_pdf($labels, $x, $signer);
        header('Content-Type: application/pdf'); header('Content-Disposition: attachment; filename="' . $base . '.pdf"'); header('Content-Length: ' . strlen($pdf)); echo $pdf;
    } else {
        $tmp = tempnam(sys_get_temp_dir(), 'att'); att_extra_xlsx($tmp, $labels, $x, $signer);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $base . '.xlsx"'); header('Content-Length: ' . filesize($tmp)); readfile($tmp); @unlink($tmp);
    }
} catch (Throwable $e) {
    error_log('PRIMIS extra duty export failed: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500); exit('The report could not be generated. Please try again or contact the administrator.');
}
