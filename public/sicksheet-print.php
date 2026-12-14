<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet.php';
require_login();

/* The official Sick Sheet Form, APPENDIX K/III (Standing Order K.11), reproduced exactly as in the Standing Orders of the
   Public Service, 2009 (pages 203-204): page 1 = parts 1-4, page 2 = record of attendances and visits + instructions.
   Nothing is added to the official form; part 1 is filled in by the HRO who authorised it. */
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$rows = $id > 0 ? ss_rows($pdo, 's.id=?', [$id]) : [];
$r = $rows[0] ?? null;
if (!$r) { http_response_code(404); exit('Sick sheet not found.'); }
$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$own = $me && (int)$me['id'] === (int)$r['employee_id'];
$staff = user_can_any(['view_sick_sheet_requests', 'authorize_sick_sheet', 'view_returned_sick_sheet_forms', 'record_excuse_duty', 'view_sick_sheet_register']) && ws_same($pdo, $userId, (int)$r['employee_id']);   // staff: own work station only
if (!($own && user_can('view_own_sick_sheets')) && !$staff) { http_response_code(403); exit('Access denied.'); }
if ((int)$r['status_id'] === SS_ST_REPLACED) { http_response_code(409); exit('Sick sheet ' . $r['sheet_no'] . ' was replaced by ' . ($r['replaced_by_no'] ?: 'another sick sheet') . ' (change of health facility) and is no longer valid. Print ' . ($r['replaced_by_no'] ?: 'the new sick sheet') . ' instead.'); }
if (!in_array((int)$r['status_id'], [SS_ST_AUTHORIZED, SS_ST_RETURNED, SS_ST_COMPLETED], true)) { http_response_code(409); exit('The sick sheet form can be printed once it has been authorised by the Human Resource Officer.'); }
if ($r['effective_status'] === 'Expired') { http_response_code(409); exit('Sick sheet ' . $r['sheet_no'] . ' expired on ' . date('d M Y', strtotime((string)$r['valid_until'])) . ' (a sick sheet form is valid for three months). Request a new sick sheet.'); }

$at = strtotime((string)$r['authorized_at']);
// "Delete whichever is inapplicable": the choice stays, every other option is struck through (nothing is struck when the choice is not one of them)
$pick = fn(array $all, string $chosen): string => implode('/', array_map(fn($o) => $o === $chosen || !in_array($chosen, $all, true) ? e($o) : '<s>' . e($o) . '</s>', $all));
$titleShown = rtrim((string)$r['patient_title'], '.') === 'Miss' ? 'Miss' : (string)$r['patient_title'];
$he = ss_pronoun((string)$r['patient_title']) === 'He';
// the authorising officer's signature: the sheet's own copy, taken when it was authorised; sheets authorised before that print the officer's current one
require_once __DIR__ . '/../includes/official_permission.php';
$sigPath = $r['authorized_signature'] ? ss_storage_dir() . '/' . basename((string)$r['authorized_signature']) : op_signature_path((int)$r['authorized_by']);
$signature = is_file($sigPath) ? 'data:image/png;base64,' . base64_encode((string)file_get_contents($sigPath)) : null;
// the requester as Firstname M. Lastname
$mid = trim((string)$r['middlename']);
$patient = mb_convert_case(trim($r['firstname'] . ' ' . ($mid !== '' ? mb_substr($mid, 0, 1) . '. ' : '') . $r['surname']), MB_CASE_TITLE);
write_audit_log('sicksheet.printed', 'Printed sick sheet form ' . $r['sheet_no']);

/* Every line of the printed form sits where it is in the Standing Orders (x and baseline y in points from the page's top left,
   Arial 12 pt, the line's width from the book so justified lines spread the same). The filled-in values are a separate layer
   written in blue just above the dots, so they never move the form; a value too long for its dots is made smaller to fit. */
$t = function (float $x, float $y, string $html, float $w = 0, float $size = 12, string $cls = ''): string {
    $style = 'left:' . $x . 'pt;top:' . round($y - 0.8465 * $size, 2) . 'pt' . ($size != 12 ? ';font-size:' . $size . 'pt' : '') . ($w > 0 ? ';width:' . $w . 'pt' : '');
    return '<div class="t' . ($cls !== '' ? ' ' . $cls : '') . ($w > 0 && str_contains(strip_tags($html), ' ') ? ' j' : '') . '" style="' . $style . '">' . $html . '</div>';
};
$v = fn(float $x1, float $x2, float $y, string $html): string => $html === '' ? '' : '<div class="v" data-w="' . ($x2 - $x1 - 4) . '" data-y="' . $y . '" style="left:' . ($x1 + 2) . 'pt;top:' . round($y - 2 - 0.8465 * 11, 2) . 'pt">' . $html . '</div>';
$hline = fn(float $x, float $y, float $w, float $h = 0.5): string => '<div class="ln" style="left:' . $x . 'pt;top:' . $y . 'pt;width:' . $w . 'pt;height:' . $h . 'pt"></div>';
$vline = fn(float $x, float $y, float $h): string => '<div class="ln" style="left:' . $x . 'pt;top:' . $y . 'pt;width:.5pt;height:' . $h . 'pt"></div>';
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sick Sheet Form <?= e($r['sheet_no']) ?></title>
<style>
@page{size:A4;margin:0}
*{box-sizing:border-box}
html{-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:#dfe4ec}
.bar{width:210mm;margin:12px auto 0;display:flex;justify-content:flex-end;gap:8px;font-family:Arial,sans-serif}
.bar button,.bar a{border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer;text-decoration:none;background:#1a73b8;color:#fff}.bar a{background:#64748b}
.page{width:210mm;height:297mm;margin:10px auto;background:#fff;position:relative;overflow:hidden;box-shadow:0 4px 18px rgba(0,0,0,.14);page-break-after:always;break-after:page}
.page:last-of-type{page-break-after:auto;break-after:auto}
.t{position:absolute;font:12pt/1 Arial,Helvetica,sans-serif;color:#000;white-space:nowrap}
.t.j{text-align:justify;text-align-last:justify}
.t.b{font-weight:bold}
s{text-decoration-thickness:1px}
.ln{position:absolute;background:#000}
.v{position:absolute;font:bold 11pt/1 Arial,Helvetica,sans-serif;color:#00f;white-space:nowrap}
.v img{display:block;max-height:34pt;max-width:180pt}
@media print{body{background:#fff}.bar{display:none}.page{margin:0;box-shadow:none}}
</style></head>
<body>
<div class="bar"><button type="button" onclick="window.print()">Print</button><a href="javascript:window.close()">Close</a></div>

<!-- ============================== page 1 (Standing Orders p. 203) ============================== -->
<div class="page">
<?= $t(258.8, 83, 'APPENDIX K/III', 0, 12, 'b') ?>
<?= $t(209.7, 96.9, '(Made under Standing Order K.11)', 184.9) ?>
<?= $t(191.3, 124.5, 'THE UNITED REPUBLIC OF TANZANIA', 221.4, 12, 'b') ?>
<?= $t(151, 138.3, 'STANDING ORDERS OF THE PUBLIC SERVICE, 2009', 302, 12, 'b') ?>
<?= $t(246.8, 165.9, 'SICK SHEET FORM', 110.8, 12, 'b') ?>
<?= $t(120.6, 179.7, '(To be filled in by patient’s Office/Division and filed when completed)', 362.7) ?>

<?= $t(72, 207.3, '1.') ?>
<?= $t(108, 207.3, 'To: The Medical Officer in Charge of ………………………………………………...', 422.9) ?>
<?= $t(72, 221.1, $pick(['Hospital', 'Rural Health Centre', 'Clinic', 'Dispensary'], (string)$r['facility_type']), 248.7) ?>
<?= $t(320.8, 215.5, '2', 0, 8) ?>
<?= $t(325.3, 221.1, '*. ' . $pick(['Mr.', 'Mrs.', 'Miss'], $titleShown) . '………………………….', 206.8) ?>
<?= $t(72, 234.9, 'Designation…………………..', 154.1) ?>
<?= $t(226.1, 234.9, '.. requires treatment.  ' . ($he ? 'He/<s>Sh</s>' : '<s>He</s>/Sh'), 150.6) ?>
<?= $t(376.9, 234.9, ($he ? '<s>e</s>' : 'e') . ' is entitled to Grade ……..', 144.8) ?>
<?= $t(521.6, 234.9, '...') ?>
<?= $t(72, 248.7, 'treatment in terms of Standing Order K.2.', 219.6) ?>
<?= $t(72, 276.3, 'Date……………………………. Year ………………..', 271.3) ?>
<?= $t(72, 290.1, 'Time……………………………. Signature of Officer ……………………………………….', 458.7) ?>
<?= $t(72, 304, 'Station………………………….. Office/Division/Ministry…………………………………….', 460) ?>
<?= $hline(70.8, 307.8, 463.2, 1.5) ?>

<?= $t(72, 334, '2. To: The Officer-in-', 110.8) ?>
<?= $t(182.8, 334, 'Charge of ……………………………………………………………….', 347.4) ?>
<?= $t(72, 347.8, 'Office/Division/Ministry.') ?>
<?= $t(72, 361.6, 'I certify that M', 75.4) ?>
<?= $t(147.5, 361.6, 'r./Mrs./Miss…………………………….…………… is under treatment and', 380.5) ?>
<?= $t(72, 375.4, 'is able/unable* to follow his/her occupation.  He/She is admitted to Hospital/treated in', 451.9) ?>
<?= $t(72, 389.2, 'Quarters/to attend for ……………………………………… treatmen', 348) ?>
<?= $t(420.2, 389.2, 't*.') ?>
<?= $t(72, 416.8, 'Date……………………………. Year…………', 237.3) ?>
<?= $t(324.1, 416.8, 'Time………………………………………', 206.6) ?>
<?= $t(72, 430.6, 'Signature of Medical Officer in', 160.8) ?>
<?= $t(236.2, 430.6, 'Charge …….. Hospital/Rural health/Clinic/Centre/', 263.2) ?>
<?= $t(72, 444.5, 'Dispensary.') ?>
<?= $hline(70.8, 447.9, 463.2, 1.5) ?>

<?= $t(72, 474.4, '3. I certify that Mr./Mrs./Miss…………………………………………………………………..', 457.2) ?>
<?= $t(72, 488.2, 'has now sufficiently recovered to resume his/her occupation.', 321.7) ?>
<?= $t(72, 529.6, 'Date ……………………………', 160.7) ?>
<?= $t(242.7, 529.6, 'Year………..') ?>
<?= $t(324.1, 529.6, 'Time……………………………………..') ?>
<?= $t(324.1, 557.2, '……………………………………………') ?>
<?= $t(324.1, 571.1, 'Signature of Medical Officer in Charge', 203.3) ?>
<?= $hline(70.8, 575.1, 463.2, 1.5) ?>

<?= $t(72, 601.1, '4. I certify that Mr.', 96) ?>
<?= $t(168.1, 601.1, '/Mrs./Miss is granted ………………………………….. days excuse', 346.5) ?>
<?= $t(72, 614.9, 'duty/………………………….. days light duty.', 236) ?>
<?= $t(324.1, 642.6, '……………………………………………') ?>
<?= $t(324.1, 656.4, 'Signature of Medical Officer in Charge', 203.3) ?>
<?= $t(278.8, 670.2, 'Hospital/Rural Health Centre/Dispensary/Clinic', 248.5) ?>

<?= $t(108, 726.5, '2', 0, 6.5) ?>
<?= $t(114.4, 731.5, 'Delete whichever is inapplicable', 142.1, 10) ?>

<?= $v(304, 530.9, 207.3, e((string)$r['facility_name'])) ?>
<?= $v(408.3, 532.1, 221.1, e($patient)) ?>
<?= $v(135.4, 236, 234.9, e((string)($r['title_abbr'] ?: $r['title_name'] ?: ''))) ?>
<?= $v(97.4, 233.3, 276.3, e(date('d F', $at))) ?>
<?= $v(264.3, 343.3, 276.3, e(date('Y', $at))) ?>
<?= $v(98.5, 235, 290.1, e(date('H:i', $at))) ?>
<?= $v(345.8, 530.7, 290.1, $signature ? '<img src="' . $signature . '" alt="">' : '<i>' . e((string)$r['authorized_by_name']) . '</i>') ?>
<?= $v(109.4, 236.1, 304, e((string)($r['station'] ?: SS_STATION))) ?>
<?= $v(360.6, 532, 304, e((string)($r['office'] ?: SS_OFFICE))) ?>
</div>

<!-- ============================== page 2 (Standing Orders p. 204) ============================== -->
<div class="page">
<?= $t(184.7, 96.9, 'RECORD OF ATTENDANCES AND VISITS', 234.7) ?>
<?php
$tableRows = [113.6, 141.6]; for ($i = 1; $i <= 15; $i++) $tableRows[] = round(141.6 + $i * 14.313, 2);
foreach ($tableRows as $y) echo $hline(72, $y, 466.3);
foreach ([72, 135.2, 193.6, 405.3, 537.9] as $x) echo $vline($x, 113.6, 243.2);
?>
<?= $t(90.9, 124.9, 'Date') ?>
<?= $t(150.9, 124.9, 'Time') ?>
<?= $t(275.2, 124.9, 'Remarks') ?>
<?= $t(416.6, 124.9, 'Signature of Medical', 109.4) ?>
<?= $t(428.2, 138.7, 'Officer or Visitor', 86.1) ?>

<?= $t(257.1, 381.4, 'INSTRUCTIONS') ?>
<?= $t(72, 409, '(a)') ?>
<?= $t(94.5, 409, 'The sick sheet is to be used in all departments by all Government employees.', 412.1) ?>
<?= $t(72, 422.8, '(b)') ?>
<?= $t(94.5, 422.8, 'A supply will be kept in all departments.  Officers in medical charge may also keep', 437.3) ?>
<?= $t(94.5, 436.6, 'a supply of sick sheets for use in case of direct applications for treatment, in which', 437.5) ?>
<?= $t(94.5, 450.4, 'case the sick sheet will be sent by the patient to the Head of Division in the', 437.2) ?>
<?= $t(94.5, 464.2, 'Ministry/Independent Department/Region/Local Government Authority for', 437.3) ?>
<?= $t(94.5, 478, 'signature.') ?>
<?= $t(72, 491.8, '(c)') ?>
<?= $t(94.5, 491.8, 'The sick sheet form is valid for three months.', 238.6) ?>
<?= $t(72, 505.6, '(d)') ?>
<?= $t(94.5, 505.6, 'The sick sheet will be signed by the medical officer in charge of the patient and, if', 437.2) ?>
<?= $t(94.5, 519.4, 'so desired, by anyone detailed for that purpose except when admitted to hospital.', 431.3) ?>
</div>
<script>
// a filled-in value longer than its dots is made smaller (down to 7 pt), keeping it on the same line above the dots
document.querySelectorAll('.v').forEach(function (el) {
    var max = parseFloat(el.dataset.w), y = parseFloat(el.dataset.y), size = 11, img = el.querySelector('img');
    if (img) {   // the signature stands on the dots
        var place = function () { el.style.top = (y + 1 - el.getBoundingClientRect().height * 0.75) + 'pt'; };
        if (img.complete) place(); else img.addEventListener('load', place);
        return;
    }
    while (el.getBoundingClientRect().width * 0.75 > max && size > 7) {
        size -= 0.5; el.style.fontSize = size + 'pt'; el.style.top = (y - 2 - 0.8465 * size) + 'pt';
    }
});
</script>
</body></html>
