<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/official_permission.php';
require_once __DIR__ . '/../includes/vendor/fpdf/fpdf.php';
require_login();

/* The decided form, in English, same layout as the "Fomu ya maombi ya ruhusa" of tasksmis (the decisions stay stored in Swahili): applicant, HoS/HoU, RAS, with each signer's PNG signature. Staff stop at the HoS/HoU (section 3 stays empty); a HoS/HoU goes to the RAS (section 2 stays empty). The RAS stamp prints only when the RAS decided. */
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$rows = $id > 0 ? op_rows($pdo, 'p.id=?', [$id]) : [];
$r = $rows[0] ?? null;
if (!$r) { http_response_code(404); exit('Request not found.'); }
if (!op_can_view($pdo, (int)(current_user_id() ?? 0), $r)) { http_response_code(403); exit('Access denied.'); }
if (!in_array($r['status'], [OP_ST_APPROVED, OP_ST_REFUSED], true)) { http_response_code(409); exit('The form can be printed once the Regional Administrative Secretary has decided.'); }

$assets = dirname(__DIR__) . '/includes/official_permission_assets';
$pdfText = fn($v) => (string)mb_convert_encoding((string)$v, 'ISO-8859-1', 'UTF-8');
$date = fn($v) => $v ? date('d/m/Y', strtotime((string)$v)) : '';
$person = function (?int $employeeId) use ($pdo, $pdfText): string {
    if (!$employeeId) return '';
    $q = $pdo->prepare('SELECT firstname, middlename, surname FROM employees WHERE id=?'); $q->execute([$employeeId]); $e = $q->fetch(PDO::FETCH_ASSOC);
    if (!$e) return '';
    $mid = trim((string)$e['middlename']);
    return $pdfText(mb_strtoupper($e['firstname'] . ' ' . ($mid !== '' ? mb_substr($mid, 0, 1) . '. ' : '') . $e['surname']));
};
$position = function ($titleId) use ($pdo, $pdfText): string {
    if (!$titleId) return '';
    $q = $pdo->prepare('SELECT abbreviation FROM titles WHERE id=?'); $q->execute([$titleId]);
    return $pdfText(mb_strtoupper((string)$q->fetchColumn()));
};

$pdf = new FPDF();
$pdf->AddPage();
$pdf->SetAutoPageBreak(false);
/* One line of the form from its parts, placed by measured width so the English text, the dots and the values always line up:
   a number = move to that many mm from the left margin; a string = black text; ['v' => value, 'w' => mm or 0 = fill to the right edge] = dots
   with the value in blue over them; ['s' => text, 'strike' => bool] = text struck through in blue ("delete whichever is inapplicable"). */
$line = function (array $parts, string $style = '', float $size = 11) use ($pdf): void {
    $x0 = $pdf->GetX(); $y = $pdf->GetY(); $right = 190; $x = $x0;
    $pdf->SetFont('Arial', $style, $size); $dot = $pdf->GetStringWidth('.');
    $end = $x0; $fills = 0;   // where the line ends without the fill fields: they share the room left to the right edge
    foreach ($parts as $p) {
        if (is_int($p) || is_float($p)) $end = $x0 + $p;
        elseif (is_string($p)) $end += $pdf->GetStringWidth($p);
        elseif (isset($p['s'])) $end += $pdf->GetStringWidth($p['s']);
        elseif (($p['w'] ?? 0) > 0) $end += $p['w'];
        else $fills++;
    }
    $fillW = $fills ? max(10, ($right - $end) / $fills) : 0;
    foreach ($parts as $p) {
        if (is_int($p) || is_float($p)) { $x = $x0 + $p; continue; }
        if (is_string($p)) { $w = $pdf->GetStringWidth($p); $pdf->SetXY($x, $y); $pdf->Cell($w, 10, $p, 0, 0); $x += $w; continue; }
        if (isset($p['s'])) {
            $w = $pdf->GetStringWidth($p['s']); $pdf->SetXY($x, $y); $pdf->Cell($w, 10, $p['s'], 0, 0);
            if (!empty($p['strike'])) { $pdf->SetDrawColor(0, 0, 255); $pdf->SetLineWidth(0.8); $pdf->Line($x, $y + 5.8, $x + $w, $y + 4.2); $pdf->SetDrawColor(0, 0, 0); }
            $x += $w; continue;
        }
        $w = ($p['w'] ?? 0) > 0 ? (float)$p['w'] : $fillW;
        $pdf->SetXY($x, $y); $pdf->Cell($w, 10, str_repeat('.', max(1, (int)floor($w / $dot))), 0, 0);
        $value = (string)($p['v'] ?? '');
        if ($value !== '') {   // blue, just above the dots; smaller when it is longer than its dots
            $vs = (float)($p['size'] ?? 11); $pdf->SetFont('Arial', (string)($p['style'] ?? 'B'), $vs);
            while ($vs > 6 && $pdf->GetStringWidth($value) > $w - 2) { $vs -= 0.5; $pdf->SetFontSize($vs); }
            $pdf->SetTextColor(0, 0, 255); $pdf->SetXY($x + 1.5, $y); $pdf->Cell($w - 1.5, 8, $value, 0, 0); $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Arial', $style, $size);
        }
        $x += $w;
    }
    $pdf->SetXY($x0, $y);
};
$signature = function (?string $file, float $cx, float $bottom) use ($pdf): void {   // fits a 36 x 15 mm box, centred on x and standing on the SIGNATURE dots
    $path = op_storage_dir() . '/' . basename((string)$file);
    if (!$file || !is_file($path)) return;
    $size = getimagesize($path); if (!$size || !$size[0] || !$size[1]) return;
    $ratio = min(36 / $size[0], 15 / $size[1]);
    $w = $size[0] * $ratio; $h = $size[1] * $ratio;
    $pdf->Image($path, $cx - $w / 2, $bottom - $h, $w, $h, 'PNG');
};
/* The signer's row: four columns (name, designation, signature, date) across the section's rule (36 to 191 mm). In each column the dots,
   the blue value and the label below are centred; a value longer than its dots is made smaller. The signature image stands on its dots. */
$signRow = function (string $name, string $title, string $when, string $nameLabel, ?string $sigFile) use ($pdf, $signature): void {
    $cols = [[36, 50, $name, $nameLabel], [92, 32, $title, 'DESIGNATION'], [126, 32, '', 'SIGNATURE'], [164, 27, $when, 'DATE']];
    $pdf->Ln(12); $y = $pdf->GetY();
    $signature($sigFile, 142, $y + 6);
    $pdf->SetFont('Arial', 'B', 10); $dot = $pdf->GetStringWidth('.');
    foreach ($cols as [$x, $w, $value, $label]) {
        $pdf->SetFont('Arial', 'B', 10); $pdf->SetXY($x, $y); $pdf->Cell($w, 10, str_repeat('.', (int)floor($w / $dot)), 0, 0, 'C');
        if ($value !== '') {
            $size = 10; $pdf->SetFontSize($size);
            while ($size > 6 && $pdf->GetStringWidth($value) > $w - 1) { $size -= 0.5; $pdf->SetFontSize($size); }
            $pdf->SetTextColor(0, 0, 255); $pdf->SetXY($x, $y); $pdf->Cell($w, 8, $value, 0, 0, 'C'); $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->SetFont('Arial', 'B', 11); $pdf->SetXY($x, $y + 4); $pdf->Cell($w, 10, $label, 0, 0, 'C');
    }
    $pdf->SetXY($pdf->GetX(), $y + 4);   // below the labels, as before
};

$pdf->SetLineWidth(0.8);
$pdf->Line(36, 140, 191, 140);
$pdf->Line(36, 186, 191, 186);
$pdf->Line(36, 231, 191, 231);
$pdf->SetFont('Arial', 'B', 10);
$pdf->Ln(-5);
if ($r['ras_decision']) $pdf->Image($assets . '/ras_stamp.png', 120, 225);
$pdf->Cell(196, 10, 'THE UNITED REPUBLIC OF TANZANIA', 0, 0, 'C'); $pdf->Ln(4);
$pdf->Cell(196, 10, "PRESIDENT'S OFFICE - REGIONAL ADMINISTRATION AND LOCAL GOVERNMENT", 0, 0, 'C'); $pdf->Ln(4);
$pdf->Cell(196, 10, "PWANI REGIONAL COMMISSIONER'S OFFICE", 0, 0, 'C'); $pdf->Ln(4);
$pdf->Image($assets . '/government1.png', 100, 21);
$pdf->Ln(20);
$pdf->Cell(196, 10, 'APPLICATION FOR PERMISSION TO TRAVEL OUTSIDE THE WORK STATION FOR STAFF OF THE', 0, 0, 'C'); $pdf->Ln(4);
$pdf->Cell(196, 10, "PWANI REGIONAL COMMISSIONER'S OFFICE", 0, 0, 'C'); $pdf->Ln(6);
$pdf->SetFont('Arial', '', 7);
$pdf->Cell(196, 8, 'To be filled in triplicate. One completed copy shall be given to the applicant as proof of his/her permission.', 0, 0, 'C'); $pdf->Ln(6);
$pdf->SetMargins(20, 15);

// 1. the applicant
$pdf->SetFont('Arial', 'B', 10);
$pdf->Cell(10, 10, '', 0, 0); $pdf->Cell(1, 10, "1.   APPLICANT'S DETAILS", 0, 0); $pdf->Ln(6);
$line([5, '(i)', 14, 'I request permission for ', ['v' => (string)$r['days_requested'], 'w' => 12], ' days from ', ['v' => $date($r['start_date']), 'w' => 30], ' to ', ['v' => $date($r['end_date'])]]);
$pdf->Ln(6);
$line([14, 'so that I may travel to ', ['v' => $pdfText(mb_strtoupper((string)$r['place_to_go']))], ' for the purpose of']);
$pdf->Ln(6);
$line([14, ['v' => $pdfText($r['purpose']), 'size' => 10]]);
$pdf->Ln(6);
$line([14, ['v' => '']]);
$pdf->Ln(6);
$line([5, '(ii)', 14, 'This trip will be funded by ', ['v' => $pdfText(mb_strtoupper((string)$r['sponsor']))]]);
$pdf->Ln(6);
$line([5, '(iii)', 14, 'I request permission to use the vehicle with registration No. ', ['v' => $pdfText(mb_strtoupper((string)$r['car_number']))]]);
$pdf->Ln(6);
$line([5, '(iv)', 14, 'While I am away, my duties will be handled by ', ['v' => $person((int)$r['handover_employee_id'])]]);
$pdf->Ln(6);
$line([14, 'whose designation is ', ['v' => $position($r['handover_title_id'])]]);
$pdf->Ln(6);
$line([14, 'I will hand over the office to him/her in writing and, on my return, I will submit']);
$pdf->Ln(6);
$line([14, 'a written report on the work for which I travelled.']);
$signRow($person((int)$r['employee_id']), $position($r['title_id']), $date($r['sent_at']), 'NAME OF APPLICANT', $r['signature_file']);

// 2. the head of section / unit (empty when the head of section is the applicant); the inapplicable choice is struck through
$pdf->Ln(18);
$pdf->SetFont('Arial', 'B', 11);
$pdf->Cell(1, 10, '2.   RECOMMENDATION OF THE HEAD OF SECTION/UNIT', 0, 0); $pdf->Ln(6);
$hosYes = $r['hos_decision'] === 'Aruhusiwe'; $hosNo = $r['hos_decision'] === 'Asiruhusiwe';
$line($hosNo
    ? [5, 'I recommend he/she be ', ['s' => 'permitted', 'strike' => true], '/', ['s' => 'not permitted'], '.']
    : [5, 'I recommend he/she be ', ['s' => 'permitted'], '/', ['s' => 'not permitted', 'strike' => $hosYes], ' for ', ['v' => $hosYes ? (string)$r['hos_days'] : '', 'w' => 8], ' days from ', ['v' => $hosYes ? $date($r['hos_start']) : '', 'w' => 23, 'size' => 10], ' to ', ['v' => $hosYes ? $date($r['hos_end']) : '', 'size' => 10]]);
$pdf->Ln(6);
$line([5, 'because ', ['v' => $r['hos_decision'] ? $pdfText($r['hos_reason']) : '']]);
$signRow($person($r['hos_employee_id'] ? (int)$r['hos_employee_id'] : null), $position($r['hos_title_id']), $date($r['hos_at']), 'NAME', $r['hos_signature']);

// 3. the RAS
$pdf->Ln(18);
$pdf->SetFont('Arial', 'B', 11);
$pdf->Cell(1, 10, '3.   APPROVAL OF THE REGIONAL ADMINISTRATIVE SECRETARY', 0, 0); $pdf->Ln(6);
$rasYes = $r['ras_decision'] === 'Nakubali'; $rasNo = $r['ras_decision'] === 'Sikubali';
$line($rasNo
    ? [5, 'I ', ['s' => 'approve', 'strike' => true], '/', ['s' => 'do not approve'], ' this request for permission.']
    : [5, 'I ', ['s' => 'approve'], '/', ['s' => 'do not approve', 'strike' => $rasYes], ' permission for ', ['v' => $rasYes ? (string)$r['ras_days'] : '', 'w' => 12], ' days from ', ['v' => $rasYes ? $date($r['ras_start']) : '', 'w' => 25, 'size' => 10], ' to ', ['v' => $rasYes ? $date($r['ras_end']) : '', 'size' => 10]]);
$pdf->Ln(6);
$line([5, 'because ', ['v' => $r['ras_decision'] ? $pdfText($r['ras_reason']) : '']]);
$signRow($person($r['ras_employee_id'] ? (int)$r['ras_employee_id'] : null), $position($r['ras_title_id']), $date($r['ras_at']), 'NAME', $r['ras_signature']);

write_audit_log('official_permission.printed', 'Printed official permission form ' . $r['ref_no']);
$pdf->Output('I', 'Official-Permission-' . $r['ref_no'] . '.pdf');
