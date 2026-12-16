<?php
/**
 * Penulis file Excel (.xlsx) minimal tanpa library & tanpa ekstensi php_zip
 * (hanya butuh zlib bawaan PHP). Cukup untuk laporan: banyak sheet, teks, angka,
 * header tebal + border, format 2 desimal, lebar kolom, freeze header, autofilter.
 *
 *   $x = new SimpleXlsx();
 *   $x->addSheet('Data', [['Nama', 'Jam'], ['Budi', 7.5]], ['header_row' => 1, 'widths' => [20, 10]]);
 *   $x->download('laporan.xlsx');
 *
 * Sel: nilai biasa (string / int / float / null) atau ['v' => nilai, 's' => SimpleXlsx::S_BOLD].
 * Float otomatis diformat 0.00.
 */
class SimpleXlsx
{
    const S_NORMAL = 0;
    const S_HEADER = 1;
    const S_DECIMAL = 2;
    const S_TITLE = 3;
    const S_BOLD = 4;

    private array $sheets = [];

    /**
     * $opts: header_row (int, baris header: tebal + freeze + autofilter), widths (array lebar kolom)
     */
    public function addSheet(string $name, array $rows, array $opts = []): void
    {
        $name = mb_substr(preg_replace('/[\[\]\*\?\/\\\\:]/', ' ', $name), 0, 31);
        $this->sheets[] = ['name' => $name, 'rows' => array_values($rows), 'opts' => $opts];
    }

    public function download(string $filename): void
    {
        $data = $this->build();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: no-store');
        echo $data;
    }

    public function build(): string
    {
        $n = count($this->sheets);
        $files = [];
        $files['[Content_Types].xml'] = $this->contentTypes($n);
        $files['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
        $files['xl/workbook.xml'] = $this->workbook();
        $files['xl/_rels/workbook.xml.rels'] = $this->workbookRels($n);
        $files['xl/styles.xml'] = $this->styles();
        foreach ($this->sheets as $i => $s) {
            $files['xl/worksheets/sheet' . ($i + 1) . '.xml'] = $this->sheetXml($s);
        }
        return self::zip($files);
    }

    // ── bagian XML ──

    private static function esc(string $s): string
    {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s); // karakter yang dilarang di XML
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function col(int $i): string // 0 → A, 26 → AA
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
        return $s;
    }

    private function sheetXml(array $sheet): string
    {
        $rows = $sheet['rows'];
        $opts = $sheet['opts'];
        $hdr = (int)($opts['header_row'] ?? 0);
        $maxCols = 1;
        foreach ($rows as $r) $maxCols = max($maxCols, count($r));

        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
           . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        if ($hdr > 0) {
            $x .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $hdr . '" topLeftCell="A' . ($hdr + 1)
                . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        }
        if (!empty($opts['widths'])) {
            $x .= '<cols>';
            foreach (array_values($opts['widths']) as $i => $w) {
                $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$w . '" customWidth="1"/>';
            }
            $x .= '</cols>';
        }
        $x .= '<sheetData>';
        foreach ($rows as $ri => $row) {
            $rn = $ri + 1;
            $x .= '<row r="' . $rn . '">';
            foreach (array_values($row) as $ci => $cell) {
                $style = null;
                if (is_array($cell)) { $style = $cell['s'] ?? null; $cell = $cell['v'] ?? null; }
                if ($rn === $hdr) $style = self::S_HEADER;
                if ($cell === null || $cell === '') {
                    if ($style !== null) $x .= '<c r="' . self::col($ci) . $rn . '" s="' . $style . '"/>';
                    continue;
                }
                $ref = self::col($ci) . $rn;
                if (is_int($cell) || is_float($cell)) {
                    $style ??= is_float($cell) ? self::S_DECIMAL : self::S_NORMAL;
                    $x .= '<c r="' . $ref . '" s="' . $style . '"><v>' . (is_float($cell) ? round($cell, 6) : $cell) . '</v></c>';
                } else {
                    $x .= '<c r="' . $ref . '" t="inlineStr" s="' . ($style ?? self::S_NORMAL) . '"><is><t xml:space="preserve">'
                        . self::esc((string)$cell) . '</t></is></c>';
                }
            }
            $x .= '</row>';
        }
        $x .= '</sheetData>';
        if ($hdr > 0 && count($rows) > $hdr) {
            $x .= '<autoFilter ref="A' . $hdr . ':' . self::col($maxCols - 1) . count($rows) . '"/>';
        }
        return $x . '</worksheet>';
    }

    private function contentTypes(int $n): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
           . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
           . '<Default Extension="xml" ContentType="application/xml"/>'
           . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
           . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $n; $i++) {
            $x .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $x . '</Types>';
    }

    private function workbook(): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
           . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach ($this->sheets as $i => $s) {
            $x .= '<sheet name="' . self::esc($s['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return $x . '</sheets></workbook>';
    }

    private function workbookRels(int $n): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $n; $i++) {
            $x .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $x .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $x . '</Relationships>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.00"/></numFmts>'
            . '<fonts count="3">'
            .   '<font><sz val="11"/><name val="Calibri"/></font>'
            .   '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .   '<font><b/><sz val="14"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .   '<fill><patternFill patternType="solid"><fgColor rgb="FFDDE7F0"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            .   '<border><left style="thin"><color auto="1"/></left><right style="thin"><color auto="1"/></right>'
            .   '<top style="thin"><color auto="1"/></top><bottom style="thin"><color auto="1"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .   '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            .   '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .   '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .   '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    // ── ZIP (metode deflate) ──

    private static function zip(array $files): string
    {
        $t = getdate();
        $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $dosDate = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];

        $out = '';
        $central = '';
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $comp = gzdeflate($data, 6);
            $offset = strlen($out);
            $common = pack('vvvvvVVVvv', 20, 0, 8, $dosTime, $dosDate, $crc, strlen($comp), strlen($data), strlen($name), 0);
            $out .= "PK\x03\x04" . $common . $name . $comp;
            $central .= "PK\x01\x02" . pack('v', 20) . $common . pack('vvvVV', 0, 0, 0, 0, $offset) . $name;
        }
        return $out . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }
}
