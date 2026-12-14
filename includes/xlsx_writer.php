<?php
declare(strict_types=1);
/**
 * Minimal dependency-free .xlsx writer (ZipArchive + hand written OOXML).
 * Supports styled cells, merged cells, column widths, frozen header, autofilter, print setup with
 * "Page X of Y" footer, repeated header rows and an optional embedded image (e.g. a signature).
 */
final class XlsxWriter
{
    /** Style ids (see styles()). */
    public const S_DEFAULT = 0, S_TITLE = 1, S_HEAD = 2, S_CELL = 3, S_CELL_C = 4, S_LABEL = 5, S_NOTE = 6, S_NUM = 7, S_SUB = 8, S_VALUE = 9, S_SIGN = 10,
        S_ORG = 11, S_RTITLE = 12, S_KPI = 13, S_KPILAB = 14, S_CELL_Z = 15, S_CELL_CZ = 16, S_STATUS_BASE = 17,
        /** Subtotal rows (after the 2 x 7 status styles): bold label / bold #,##0 number on the light-blue fill. */
        S_SUBT = 31, S_SUBN = 32,
        /** Grouped tables (budget breakdown): level 1/2/3 label + #,##0 number, an indented detail line, and a red bold number. */
        S_L1 = 33, S_L1N = 34, S_L2 = 35, S_L2N = 36, S_L3 = 37, S_L3N = 38, S_LINE = 39, S_NUMRED = 40;
    /** Status text colours (ARGB) used for the status cell of the ticket listing; style = S_STATUS_BASE + 2*index (+1 on zebra rows). */
    public const STATUS_COLOURS = ['Open' => 'FF2563EB', 'Assigned' => 'FF7C3AED', 'In Progress' => 'FFD97706', 'Pending' => 'FFB45309', 'Resolved' => 'FF16A34A', 'Closed' => 'FF475569', 'Cancelled' => 'FFB91C1C'];
    public static function statusStyle(string $status, bool $zebra): int
    {
        $i = array_search($status, array_keys(self::STATUS_COLOURS), true);
        return $i === false ? ($zebra ? self::S_CELL_CZ : self::S_CELL_C) : self::S_STATUS_BASE + 2 * $i + ($zebra ? 1 : 0);
    }

    private array $sheets = [];

    /** @param array $rows list of rows; a cell is a scalar or ['v'=>mixed,'s'=>styleId] ; opts: widths[], merges[], freeze, filter, repeat, landscape, header, footer, image[path,col,row,w,h] */
    public function addSheet(string $name, array $rows, array $opts = []): void
    {
        $this->sheets[] = ['name' => mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $name) ?? 'Sheet', 0, 31), 'rows' => $rows, 'o' => $opts];
    }

    private static function col(int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
    private static function x(string $v): string { return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

    private function styles(): string
    {
        $fonts = ['<font><sz val="10"/><name val="Calibri"/></font>',
            '<font><b/><sz val="18"/><color rgb="FF0B2142"/><name val="Calibri"/></font>',
            '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>',
            '<font><b/><sz val="10"/><color rgb="FF0B2142"/><name val="Calibri"/></font>',
            '<font><i/><sz val="9"/><color rgb="FF64748B"/><name val="Calibri"/></font>',
            '<font><b/><sz val="12"/><color rgb="FF0B2142"/><name val="Calibri"/></font>',
            '<font><b/><sz val="13"/><color rgb="FF0B2142"/><name val="Calibri"/></font>',
            '<font><b/><sz val="15"/><color rgb="FF1769E0"/><name val="Calibri"/></font>',
            '<font><b/><sz val="16"/><color rgb="FF0B2142"/><name val="Calibri"/></font>',
            '<font><sz val="9"/><color rgb="FF64748B"/><name val="Calibri"/></font>'];
        foreach (self::STATUS_COLOURS as $argb) $fonts[] = '<font><b/><sz val="10"/><color rgb="' . $argb . '"/><name val="Calibri"/></font>';
        $fonts[] = '<font><b/><sz val="12"/><color rgb="FF0B2142"/><name val="Calibri"/></font>'; $fSub = count($fonts) - 1;
        $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FF0B2142"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFEEF3FA"/><bgColor indexed="64"/></patternFill></fill>',
            '<fill><patternFill patternType="solid"><fgColor rgb="FFF7FAFD"/><bgColor indexed="64"/></patternFill></fill>'];
        $b = '<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/></border>';
        $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>', $b,
            '<border><left/><right/><top/><bottom style="medium"><color rgb="FF0B2142"/></bottom><diagonal/></border>'];
        $xf = [
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>',
            '<xf numFmtId="0" fontId="1" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>',
            '<xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>',
            '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1"/>',
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>',
            '<xf numFmtId="0" fontId="6" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="7" fillId="0" borderId="2" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="8" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="9" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>',
            '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>',
            '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top" wrapText="1"/></xf>',
        ];
        foreach (array_keys(self::STATUS_COLOURS) as $i => $_) foreach ([0, 4] as $fill)
            $xf[] = '<xf numFmtId="0" fontId="' . (10 + $i) . '" fillId="' . $fill . '" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>';
        $xf[] = '<xf numFmtId="0" fontId="' . $fSub . '" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>';
        $xf[] = '<xf numFmtId="3" fontId="' . $fSub . '" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>';
        // grouped-table levels (S_L1 .. S_NUMRED): blue tints from strong to faint, bold navy text, growing indent
        $fills[] = '<fill><patternFill patternType="solid"><fgColor rgb="FFCFE0F7"/><bgColor indexed="64"/></patternFill></fill>'; $fL1 = count($fills) - 1;
        $fills[] = '<fill><patternFill patternType="solid"><fgColor rgb="FFE8F0FB"/><bgColor indexed="64"/></patternFill></fill>'; $fL2 = count($fills) - 1;
        $fills[] = '<fill><patternFill patternType="solid"><fgColor rgb="FFF5F8FC"/><bgColor indexed="64"/></patternFill></fill>'; $fL3 = count($fills) - 1;
        $fonts[] = '<font><b/><sz val="11"/><color rgb="FF0B2545"/><name val="Calibri"/></font>'; $fnL1 = count($fonts) - 1;
        $fonts[] = '<font><b/><sz val="10"/><color rgb="FFB91C1C"/><name val="Calibri"/></font>'; $fnRed = count($fonts) - 1;
        $lvl = static fn(int $font, int $fill, int $indent): array => [
            '<xf numFmtId="0" fontId="' . $font . '" fillId="' . $fill . '" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"' . ($indent ? ' indent="' . $indent . '"' : '') . '/></xf>',
            '<xf numFmtId="3" fontId="' . $font . '" fillId="' . $fill . '" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>'];
        array_push($xf, ...$lvl($fnL1, $fL1, 0), ...$lvl(3, $fL2, 1), ...$lvl(3, $fL3, 2));
        $xf[] = '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1" indent="3"/></xf>';
        $xf[] = '<xf numFmtId="3" fontId="' . $fnRed . '" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts><fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
            . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($xf) . '">' . implode('', $xf) . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function sheetXml(array $sh, int $idx, bool $hasImage): string
    {
        $o = $sh['o']; $rowsXml = ''; $maxCol = 0; $r = 0;
        foreach ($sh['rows'] as $row) {
            $r++; $cells = ''; $c = 0; $ht = '';
            if (isset($row['_h'])) { $ht = ' ht="' . (float)$row['_h'] . '" customHeight="1"'; unset($row['_h']); }
            foreach ($row as $cell) {
                $v = is_array($cell) ? ($cell['v'] ?? '') : $cell; $s = is_array($cell) ? (int)($cell['s'] ?? 0) : 0;
                $ref = self::col($c) . $r; $c++; $maxCol = max($maxCol, $c);
                if ($v === null || $v === '') { $cells .= $s ? '<c r="' . $ref . '" s="' . $s . '"/>' : ''; continue; }
                if (is_int($v) || is_float($v)) $cells .= '<c r="' . $ref . '" s="' . $s . '"><v>' . $v . '</v></c>';
                else $cells .= '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . self::x((string)$v) . '</t></is></c>';
            }
            $rowsXml .= '<row r="' . $r . '"' . $ht . '>' . $cells . '</row>';
        }
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $x .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="A1:' . self::col(max(0, $maxCol - 1)) . max(1, $r) . '"/>';
        $x .= '<sheetViews><sheetView workbookViewId="0" showGridLines="0"' . ($idx === 0 ? ' tabSelected="1"' : '') . '>';
        if (!empty($o['freeze'])) { $fr = (int)$o['freeze']; $x .= '<pane ySplit="' . $fr . '" topLeftCell="A' . ($fr + 1) . '" activePane="bottomLeft" state="frozen"/>'; }
        $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
        if (!empty($o['widths'])) { $x .= '<cols>'; foreach ($o['widths'] as $i => $w) $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$w . '" customWidth="1"/>'; $x .= '</cols>'; }
        $x .= '<sheetData>' . $rowsXml . '</sheetData>';
        if (!empty($o['filter'])) $x .= '<autoFilter ref="' . $o['filter'] . '"/>';
        if (!empty($o['merges'])) { $x .= '<mergeCells count="' . count($o['merges']) . '">'; foreach ($o['merges'] as $m) $x .= '<mergeCell ref="' . $m . '"/>'; $x .= '</mergeCells>'; }
        $x .= '<pageMargins left="0.5" right="0.5" top="0.9" bottom="0.8" header="0.3" footer="0.3"/>';
        $x .= '<pageSetup paperSize="9" orientation="' . (($o['landscape'] ?? true) ? 'landscape' : 'portrait') . '" fitToWidth="1" fitToHeight="0"/>';
        $hdr = self::x((string)($o['header'] ?? '')); $ftr = self::x((string)($o['footer'] ?? ''));
        $x .= '<headerFooter><oddHeader>&amp;L&amp;"Calibri,Bold"&amp;11' . $hdr . '&amp;R&amp;9Official report</oddHeader>'
            . '<oddFooter>&amp;L&amp;8' . $ftr . '&amp;R&amp;"Calibri,Bold"&amp;9Page &amp;P of &amp;N</oddFooter></headerFooter>';
        if ($hasImage) $x .= '<drawing r:id="rId1"/>';
        return $x . '</worksheet>';
    }

    public function save(string $path): void
    {
        // Always the built-in writer: PHP's zip extension is switched off on many XAMPP installs and caused "report could not be generated".
        $zip = new PrimisZip($path);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="jpg" ContentType="image/jpeg"/><Default Extension="jpeg" ContentType="image/jpeg"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><bookViews><workbookView activeTab="0"/></bookViews><sheets>';
        $wbRel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $names = '';
        $drawN = 0;
        foreach ($this->sheets as $i => $sh) {
            $n = $i + 1; $img = $sh['o']['image'] ?? null; $hasImg = $img && is_file($img['path']);
            $zip->addFromString("xl/worksheets/sheet$n.xml", $this->sheetXml($sh, $i, $hasImg));
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wb .= '<sheet name="' . self::x($sh['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $wbRel .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            if (!empty($sh['o']['repeat'])) $names .= '<definedName name="_xlnm.Print_Titles" localSheetId="' . $i . '">\'' . self::x($sh['name']) . '\'!$' . $sh['o']['repeat'] . ':$' . $sh['o']['repeat'] . '</definedName>';
            if ($hasImg) {
                $drawN++; $ext = strtolower(pathinfo($img['path'], PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpg';
                $zip->addFromString("xl/worksheets/_rels/sheet$n.xml.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . $drawN . '.xml"/></Relationships>');
                $emu = 9525;
                $zip->addFromString("xl/drawings/drawing$drawN.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><xdr:oneCellAnchor><xdr:from><xdr:col>' . (int)$img['col'] . '</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' . (int)$img['row'] . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:ext cx="' . ((int)$img['w'] * $emu) . '" cy="' . ((int)$img['h'] * $emu) . '"/><xdr:pic><xdr:nvPicPr><xdr:cNvPr id="2" name="Signature"/><xdr:cNvPicPr/></xdr:nvPicPr><xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . ((int)$img['w'] * $emu) . '" cy="' . ((int)$img['h'] * $emu) . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>');
                $zip->addFromString("xl/drawings/_rels/drawing$drawN.xml.rels", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/sign' . $drawN . '.' . $ext . '"/></Relationships>');
                $zip->addFile($img['path'], "xl/media/sign$drawN.$ext");
                $ct .= '<Override PartName="/xl/drawings/drawing' . $drawN . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
            }
        }
        $wb .= '</sheets>' . ($names ? '<definedNames>' . $names . '</definedNames>' : '') . '</workbook>';
        $sn = count($this->sheets) + 1;
        $wbRel .= '<Relationship Id="rId' . $sn . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
        $zip->addFromString('[Content_Types].xml', $ct . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', $wb);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRel);
        $zip->addFromString('xl/styles.xml', $this->styles());
        $zip->close();
    }
}


/** Minimal ZIP writer (stored/deflated entries) exposing the three ZipArchive methods the xlsx writer uses. */
final class PrimisZip
{
    private $fh; private array $central = []; private int $offset = 0;
    public function __construct(string $path)
    {
        $this->fh = @fopen($path, 'wb');
        if (!$this->fh) throw new RuntimeException('Cannot create the Excel file.');
    }
    private function w(string $d): void { fwrite($this->fh, $d); $this->offset += strlen($d); }
    public function addFromString(string $name, string $data): bool
    {
        $crc = crc32($data); $size = strlen($data); $method = 0; $comp = $data;
        if (function_exists('gzdeflate') && $size > 64) { $d = gzdeflate($data, 6); if ($d !== false && strlen($d) < $size) { $comp = $d; $method = 8; } }
        $nm = $name; $csize = strlen($comp); $off = $this->offset;
        $hdr = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, 0, 0x21, $crc, $csize, $size, strlen($nm), 0);   // 0x21 = 1980-01-01 date
        $this->w($hdr . $nm . $comp);
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, 0, 0x21, $crc, $csize, $size, strlen($nm), 0, 0, 0, 0, 0, $off) . $nm;
        return true;
    }
    public function addFile(string $path, string $name): bool
    {
        $d = @file_get_contents($path);
        if ($d === false) throw new RuntimeException('Cannot read ' . basename($path));
        return $this->addFromString($name, $d);
    }
    public function close(): bool
    {
        $start = $this->offset; $cd = implode('', $this->central);
        $this->w($cd);
        $this->w(pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->central), count($this->central), strlen($cd), $start, 0));
        fclose($this->fh);
        return true;
    }
}
