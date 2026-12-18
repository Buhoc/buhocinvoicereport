<?php
/**
 * Buhoc Invoice Report for Accountants · Excel workbook (.xlsx) without libraries.
 *
 * One sheet per report, with the header frozen, filters, numbers as numbers (so the accountant can
 * add them up), dates as dates and a bold totals row. It needs no zip extension: the archive is
 * written here, compressed with zlib when it is available.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportXlsx
{
    // Cell styles defined in styles().
    public const S_DEFAULT = 0;
    public const S_HEADER = 1;
    public const S_TEXT = 2;
    public const S_MONEY = 3;
    public const S_DATE = 4;
    public const S_INT = 5;
    public const S_TOTAL_TEXT = 6;
    public const S_TOTAL_MONEY = 7;
    public const S_PERCENT = 8;
    public const S_ERROR = 9;
    public const S_WARNING = 10;
    public const S_INFO = 11;
    public const S_TOTAL_INT = 12;

    /**
     * @param array[] $sheets each [title, columns => [[label, type, width]], rows => [[...]], totals => [...]|null]
     *                        Types: text, money, date (YYYY-MM-DD...), int, percent, level.
     *
     * @return string binary content of the .xlsx file
     */
    public static function build(array $sheets)
    {
        $types = '';
        $workbookSheets = '';
        $rels = '';
        $files = [];
        $names = [];
        foreach (array_values($sheets) as $i => $sheet) {
            $n = $i + 1;
            $name = self::sheetName($sheet['title'], $names);
            $names[] = $name;
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $workbookSheets .= '<sheet name="' . self::xml($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $files['xl/worksheets/sheet' . $n . '.xml'] = self::sheet($sheet);
        }
        $count = count($names);
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . $types
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<bookViews><workbookView activeTab="0"/></bookViews>'
                . '<sheets>' . $workbookSheets . '</sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $rels
                . '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => self::styles(),
        ] + $files;

        return self::zip($files);
    }

    private static function sheet(array $sheet)
    {
        $columns = $sheet['columns'];
        $last = self::col(max(0, count($columns) - 1));
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>';
        foreach ($columns as $i => $column) {
            $xml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float) (isset($column[2]) ? $column[2] : 14) . '" customWidth="1"/>';
        }
        $xml .= '</cols><sheetData><row r="1">';
        foreach ($columns as $c => $column) {
            $xml .= self::text(self::col($c) . '1', $column[0], self::S_HEADER);
        }
        $xml .= '</row>';

        $r = 1;
        foreach ($sheet['rows'] as $row) {
            ++$r;
            $xml .= '<row r="' . $r . '">';
            foreach (array_values($row) as $c => $value) {
                $type = isset($columns[$c][1]) ? $columns[$c][1] : 'text';
                $xml .= self::cell(self::col($c) . $r, $value, $type, false);
            }
            $xml .= '</row>';
        }
        $lastData = $r;
        if (!empty($sheet['totals'])) {
            ++$r;
            $xml .= '<row r="' . $r . '">';
            foreach (array_values($sheet['totals']) as $c => $value) {
                $type = isset($columns[$c][1]) ? $columns[$c][1] : 'text';
                $xml .= self::cell(self::col($c) . $r, $value, $type, true);
            }
            $xml .= '</row>';
        }

        $xml .= '</sheetData>';
        if ($lastData > 1 && empty($sheet['no_filter'])) {
            $xml .= '<autoFilter ref="A1:' . $last . $lastData . '"/>';
        }

        return $xml . '<pageMargins left="0.4" right="0.4" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            . '</worksheet>';
    }

    private static function cell($ref, $value, $type, $total)
    {
        if ($value === null || $value === '') {
            return $total ? '<c r="' . $ref . '" s="' . self::S_TOTAL_TEXT . '"/>' : '';
        }
        switch ($type) {
            case 'money':
                return self::number($ref, $value, $total ? self::S_TOTAL_MONEY : self::S_MONEY);
            case 'int':
                return self::number($ref, $value, $total ? self::S_TOTAL_INT : self::S_INT);
            case 'percent':
                return self::number($ref, $value, self::S_PERCENT);
            case 'date':
                $serial = self::serial($value);

                return $serial === null ? self::text($ref, $value, self::S_TEXT) : self::number($ref, $serial, self::S_DATE);
            case 'level':
                $styles = ['error' => self::S_ERROR, 'warning' => self::S_WARNING, 'info' => self::S_INFO];
                $style = self::S_TEXT;
                if (is_array($value)) {
                    $style = isset($styles[$value[1]]) ? $styles[$value[1]] : self::S_TEXT;
                    $value = $value[0];
                }

                return self::text($ref, $value, $style);
            default:
                return self::text($ref, $value, $total ? self::S_TOTAL_TEXT : self::S_TEXT);
        }
    }

    private static function text($ref, $value, $style)
    {
        return '<c r="' . $ref . '" s="' . (int) $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml((string) $value) . '</t></is></c>';
    }

    private static function number($ref, $value, $style)
    {
        return '<c r="' . $ref . '" s="' . (int) $style . '"><v>' . self::num($value) . '</v></c>';
    }

    /** Excel date serial (days since 1899-12-30) of YYYY-MM-DD[ hh:mm:ss], without the time. */
    private static function serial($value)
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m) || $m[1] === '0000') {
            return null;
        }
        $days = (int) floor((gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) - gmmktime(0, 0, 0, 12, 30, 1899)) / 86400);

        return $days;
    }

    private static function num($value)
    {
        $value = (float) $value;

        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') ?: '0';
    }

    private static function styles()
    {
        $fill = function ($rgb) {
            return '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
        };
        $xf = function ($numFmt, $font, $fill, $border, $wrap = false) {
            return '<xf numFmtId="' . $numFmt . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . $border . '" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
                . '<alignment vertical="top"' . ($wrap ? ' wrapText="1"' : '') . '/></xf>';
        };

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy"/><numFmt numFmtId="166" formatCode="0.00&quot; %&quot;"/></numFmts>'
            . '<fonts count="6">'
            . '<font><sz val="10"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFA1211B"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF8A5A00"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FF1D5B98"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . $fill('173F7A') . $fill('EAF1FA') . '</fills>'
            . '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FFD7E0EC"/></bottom><diagonal/></border>'
            . '<border><left/><right/><top style="thin"><color rgb="FF173F7A"/></top><bottom style="thin"><color rgb="FF173F7A"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="13">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . $xf(0, 1, 2, 1, true)   // 1 header
            . $xf(0, 0, 0, 1, true)   // 2 text
            . $xf(164, 0, 0, 1)       // 3 money
            . $xf(165, 0, 0, 1)       // 4 date
            . $xf(1, 0, 0, 1)         // 5 integer
            . $xf(0, 2, 3, 2)         // 6 total text
            . $xf(164, 2, 3, 2)       // 7 total money
            . $xf(166, 0, 0, 1)       // 8 percent
            . $xf(0, 3, 0, 1, true)   // 9 error
            . $xf(0, 4, 0, 1, true)   // 10 warning
            . $xf(0, 5, 0, 1, true)   // 11 info
            . $xf(1, 2, 3, 2)         // 12 total integer
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /** ZIP archive, deflated when zlib is available. */
    private static function zip(array $files)
    {
        $data = '';
        $central = '';
        $time = getdate();
        $dosTime = ($time['hours'] << 11) | ($time['minutes'] << 5) | (int) ($time['seconds'] / 2);
        $dosDate = (max(0, $time['year'] - 1980) << 9) | ($time['mon'] << 5) | $time['mday'];
        $deflate = function_exists('gzdeflate');

        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $size = strlen($content);
            $stored = $deflate ? gzdeflate($content, 6) : $content;
            $method = $deflate ? 8 : 0;
            $offset = strlen($data);
            $common = pack('vvvvVVVv', 0x0800, $method, $dosTime, $dosDate, $crc, strlen($stored), $size, strlen($name));
            $data .= pack('Vv', 0x04034b50, 20) . $common . pack('v', 0) . $name . $stored;
            $central .= pack('Vvv', 0x02014b50, 20, 20) . $common . pack('vvvvVV', 0, 0, 0, 0, 0, $offset) . $name;
        }

        return $data . $central
            . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($data), 0);
    }

    private static function sheetName($title, array $used)
    {
        $name = trim(preg_replace('#[\[\]\*\?/\\\\:]#', ' ', (string) $title));
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 28, 'UTF-8') : substr($name, 0, 28);
        $base = $name;
        for ($i = 2; in_array($name, $used, true); ++$i) {
            $name = $base . ' ' . $i;
        }

        return $name;
    }

    private static function col($index)
    {
        $name = '';
        for ($i = $index + 1; $i > 0; $i = (int) (($i - 1) / 26)) {
            $name = chr(65 + (($i - 1) % 26)) . $name;
        }

        return $name;
    }

    private static function xml($text)
    {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);

        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
