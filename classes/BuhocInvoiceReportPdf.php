<?php
/**
 * Buhoc Invoice Report for Accountants · PDF for the accountant.
 *
 * A4 landscape with the TCPDF library that PrestaShop includes: cover with the summary and the VAT
 * by rate, sales by country, list of invoices, list of credit slips and the checks. Tables are drawn
 * cell by cell (not with HTML), so a quarter with thousands of invoices is still fast.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportPdf
{
    private const NAVY = [13, 39, 87];
    private const BLUE = [23, 63, 122];
    private const SOFT = [234, 241, 250];
    private const LINE = [215, 224, 236];
    private const MUTED = [107, 122, 144];

    /** @var Buhocinvoicereport */
    private $module;
    /** @var BuhocInvoiceReportData */
    private $data;
    /** @var BuhocInvoiceReportExport */
    private $export;
    /** @var TCPDF */
    private $pdf;
    private $font = 'helvetica';

    public function __construct($module, BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export)
    {
        $this->module = $module;
        $this->data = $data;
        $this->export = $export;
    }

    /** @return string PDF file content */
    public function render()
    {
        if (!class_exists('TCPDF')) {
            throw new RuntimeException('The TCPDF library of PrestaShop is not available.');
        }
        $pdf = new TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $this->pdf = $pdf;
        if (is_file(_PS_ROOT_DIR_ . '/vendor/tecnickcom/tcpdf/fonts/dejavusanscondensed.php')) {
            $this->font = 'dejavusanscondensed';
        }
        $title = $this->module->t('Invoice report for the accountant');
        $pdf->SetCreator($this->module->displayName . ' ' . $this->module->version);
        $pdf->SetAuthor((string) Configuration::get('PS_SHOP_NAME'));
        $pdf->SetTitle($title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(false);
        $pdf->setCellPaddings(1.2, 0.8, 1.2, 0.8);

        $this->cover($title);
        $this->tablePages($this->export->table('countries'), [0, 2, 3, 4, 5, 6, 7]);
        $this->tablePages($this->invoiceList(), null);
        if ($this->data->slips()) {
            $this->tablePages($this->slipList(), null);
        }
        $this->checksPages();
        $this->footers();

        return $pdf->Output('', 'S');
    }

    /* ---------------------------------------------------------------- Cover */

    private function cover($title)
    {
        $pdf = $this->pdf;
        $s = $this->data->summary();
        $t = function ($text) {
            return $this->module->t($text);
        };
        $pdf->AddPage();
        $pdf->SetFillColorArray(self::BLUE);
        $pdf->Rect(0, 0, 297, 30, 'F');
        $pdf->SetTextColor(214, 232, 255);
        $pdf->SetFont($this->font, 'B', 8);
        $pdf->SetXY(12, 7);
        $pdf->Cell(0, 4, 'BUHOC · ' . mb_strtoupper($t('Invoices and credit slips'), 'UTF-8'), 0, 1);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont($this->font, 'B', 18);
        $pdf->SetX(12);
        $pdf->Cell(180, 9, $title, 0, 0);
        $pdf->SetFont($this->font, '', 10);
        $pdf->Cell(0, 9, $this->export->shopsLabel(), 0, 1, 'R');
        $pdf->SetFont($this->font, '', 10);
        $pdf->SetX(12);
        $pdf->Cell(0, 5, sprintf($t('From %1$s to %2$s · by %3$s · amounts in %4$s'), Tools::displayDate($s['period']['from']), Tools::displayDate($s['period']['to']), $s['period']['basis'] === 'order' ? $t('date of the order') : $t('date of the invoice'), $s['period']['currency']), 0, 1);

        // Key figures.
        $pdf->SetY(38);
        $boxes = [
            [$t('Invoices'), (string) $s['invoices'], BuhocInvoiceReportExport::csvMoney($s['invoices_total_incl'])],
            [$t('Credit slips'), (string) $s['slips'], BuhocInvoiceReportExport::csvMoney($s['slips_total_incl'])],
            [$t('Net base'), BuhocInvoiceReportExport::csvMoney($s['net_base']), ''],
            [$t('Net VAT'), BuhocInvoiceReportExport::csvMoney($s['net_tax']), ''],
            [$t('Net total'), BuhocInvoiceReportExport::csvMoney($s['net_total']), ''],
        ];
        $w = (297 - 24 - 4 * 4) / 5;
        foreach ($boxes as $i => $box) {
            $x = 12 + $i * ($w + 4);
            $pdf->SetFillColorArray(self::SOFT);
            $pdf->RoundedRect($x, 38, $w, 22, 2, '1111', 'F');
            $pdf->SetTextColorArray(self::MUTED);
            $pdf->SetFont($this->font, '', 8);
            $pdf->SetXY($x + 3, 40);
            $pdf->Cell($w - 6, 4, $box[0], 0, 2);
            $pdf->SetTextColorArray(self::NAVY);
            $pdf->SetFont($this->font, 'B', 15);
            $pdf->Cell($w - 6, 8, $box[1], 0, 2);
            if ($box[2] !== '') {
                $pdf->SetTextColorArray(self::MUTED);
                $pdf->SetFont($this->font, '', 8);
                $pdf->Cell($w - 6, 4, sprintf($t('total %s'), $box[2]), 0, 2);
            }
        }

        // VAT by rate.
        $pdf->SetY(68);
        $this->heading($t('VAT by rate'));
        $vat = $this->export->table('vat');
        $this->table($vat['columns'], $vat['rows'], $vat['totals'], null);

        // Series and checks.
        $pdf->Ln(4);
        $this->heading($t('Numbering'));
        $pdf->SetFont($this->font, '', 9);
        $pdf->SetTextColorArray(self::NAVY);
        if (!$s['series']) {
            $pdf->Cell(0, 5, $t('No invoices in this period.'), 0, 1);
        }
        foreach ($s['series'] as $series) {
            $pdf->Cell(0, 5, sprintf($t('Series %1$s: %2$d invoices, from %3$s to %4$s'), $series['series'], $series['invoices'], $series['first'], $series['last']), 0, 1);
        }
        $counts = BuhocInvoiceReportChecks::counts($this->data->checks());
        $pdf->Ln(3);
        $this->heading($t('Checks'));
        $pdf->SetFont($this->font, '', 9);
        $pdf->SetTextColorArray(self::NAVY);
        $pdf->MultiCell(0, 5, sprintf($t('%1$d errors, %2$d warnings, %3$d notes and %4$d checks without findings. The detail is on the last pages.'), $counts['error'], $counts['warning'], $counts['info'], $counts['ok']), 0, 'L');
    }

    /* --------------------------------------------------------------- Tables */

    /** Short list of invoices for the PDF: the Excel file has every column. */
    private function invoiceList()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $multishop = $this->data->isMultishop();
        $columns = [[$t('Date'), 'date', 19], [$t('Invoice number'), 'text', 28], [$t('Order'), 'text', 22]];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text', 26];
        }
        array_push($columns, [$t('Customer'), 'text', $multishop ? 46 : 58], [$t('Tax ID'), 'text', 24], [$t('Country'), 'text', $multishop ? 22 : 36], [$t('VAT rates'), 'text', 20], [$t('Base'), 'money', 22], [$t('VAT'), 'money', 20], [$t('Total'), 'money', 24]);
        $rows = [];
        foreach ($this->data->invoices() as $row) {
            $r = [substr($row['date'], 0, 10), $row['number_formatted'], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            $rates = [];
            foreach ($row['taxes'] as $tax) {
                $rates[] = BuhocInvoiceReportExport::rateLabel($tax['rate']);
            }
            array_push($r, $row['company'] !== '' && $row['company'] !== '*' ? $row['company'] : $row['customer'], $row['nif'], $row['country'], implode(' · ', array_unique($rates)), $row['total_excl'], $row['total_tax'], $row['total_incl']);
            $rows[] = $r;
        }
        $n = count($columns);

        return [
            'title' => $t('Invoices'),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => array_merge([sprintf($t('Total: %d invoices'), count($rows))], array_fill(0, $n - 4, null), [
                $this->data->money(array_sum(array_column($rows, $n - 3))),
                $this->data->money(array_sum(array_column($rows, $n - 2))),
                $this->data->money(array_sum(array_column($rows, $n - 1))),
            ]),
        ];
    }

    private function slipList()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $multishop = $this->data->isMultishop();
        $columns = [[$t('Date'), 'date', 19], [$t('Credit slip number'), 'text', 26], [$t('Corrected invoice'), 'text', 28], [$t('Order'), 'text', 22]];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text', 24];
        }
        array_push($columns, [$t('Customer'), 'text', $multishop ? 42 : 56], [$t('Tax ID'), 'text', 24], [$t('Country'), 'text', $multishop ? 20 : 30], [$t('Base'), 'money', 22], [$t('VAT'), 'money', 20], [$t('Total'), 'money', 24]);
        $rows = [];
        foreach ($this->data->slips() as $row) {
            $r = [substr($row['date'], 0, 10), $row['number_formatted'], $row['invoice_number'], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            array_push($r, $row['company'] !== '' && $row['company'] !== '*' ? $row['company'] : $row['customer'], $row['nif'], $row['country'], $row['total_excl'], $row['total_tax'], $row['total_incl']);
            $rows[] = $r;
        }
        $n = count($columns);

        return [
            'title' => $t('Credit slips'),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => array_merge([sprintf($t('Total: %d credit slips'), count($rows))], array_fill(0, $n - 4, null), [
                $this->data->money(array_sum(array_column($rows, $n - 3))),
                $this->data->money(array_sum(array_column($rows, $n - 2))),
                $this->data->money(array_sum(array_column($rows, $n - 1))),
            ]),
        ];
    }

    /**
     * Table on new pages, with the header repeated on every page.
     *
     * @param int[]|null $only indexes of the columns to print
     */
    private function tablePages(array $table, $only)
    {
        $columns = $table['columns'];
        $rows = $table['rows'];
        $totals = $table['totals'];
        if ($only !== null) {
            $pick = function ($row) use ($only) {
                $out = [];
                foreach ($only as $i) {
                    $out[] = isset($row[$i]) ? $row[$i] : null;
                }

                return $out;
            };
            $columns = $pick($columns);
            $rows = array_map($pick, $rows);
            $totals = $totals ? $pick($totals) : null;
            $widths = array_column($columns, 2);
            $scale = (297 - 24) / max(1, array_sum($widths)) / 1.0;
            foreach ($columns as &$column) {
                $column[2] = min($column[2] * $scale, 80);
            }
            unset($column);
        }
        $this->pdf->AddPage();
        $this->heading($table['title']);
        $this->table($columns, $rows, $totals, $table['title']);
    }

    private function table(array $columns, array $rows, $totals, $continued)
    {
        $pdf = $this->pdf;
        $widths = array_map(function ($c) {
            return (float) $c[2];
        }, $columns);
        $sum = array_sum($widths);
        // Tables fill the width of the page.
        if ($sum > 0 && abs($sum - 273) > 0.5) {
            foreach ($widths as &$w) {
                $w = $w * 273 / $sum;
            }
            unset($w);
        }
        $header = function () use ($pdf, $columns, $widths) {
            $pdf->SetFont($this->font, 'B', 7.5);
            $pdf->SetFillColorArray(self::BLUE);
            $pdf->SetTextColor(255, 255, 255);
            foreach ($columns as $i => $column) {
                $pdf->Cell($widths[$i], 6, $this->fit($column[0], $widths[$i]), 0, 0, $this->align($column[1]), true);
            }
            $pdf->Ln();
            $pdf->SetFont($this->font, '', 7.5);
            $pdf->SetTextColorArray(self::NAVY);
        };
        $header();
        if (!$rows) {
            $pdf->SetTextColorArray(self::MUTED);
            $pdf->Cell(array_sum($widths), 6, $this->module->t('Nothing in this period.'), 0, 1);

            return;
        }
        $pdf->SetDrawColorArray(self::LINE);
        $all = $rows;
        if ($totals) {
            $all[] = $totals;
        }
        $last = count($all) - 1;
        foreach ($all as $r => $row) {
            if ($pdf->GetY() > 190) {
                $pdf->AddPage();
                if ($continued) {
                    $this->heading($continued . ' · ' . $this->module->t('continued'));
                }
                $header();
            }
            $isTotal = $totals && $r === $last;
            if ($isTotal) {
                $pdf->SetFont($this->font, 'B', 7.5);
                $pdf->SetFillColorArray(self::SOFT);
            }
            foreach (array_values($row) as $i => $value) {
                if (!isset($widths[$i])) {
                    continue;
                }
                $type = $columns[$i][1];
                $pdf->Cell($widths[$i], 5.2, $this->fit($this->text($value, $type), $widths[$i]), 'B', 0, $this->align($type), $isTotal);
            }
            $pdf->Ln();
        }
        $pdf->SetFont($this->font, '', 7.5);
    }

    private function checksPages()
    {
        $pdf = $this->pdf;
        $levels = $this->export->levelLabels();
        $colors = ['error' => [161, 33, 27], 'warning' => [138, 90, 0], 'info' => [29, 91, 152]];
        $pdf->AddPage();
        $this->heading($this->module->t('Checks'));
        $clean = [];
        foreach ($this->data->checks() as $check) {
            if ($check['count'] === 0) {
                $clean[] = $check['title'];
                continue;
            }
            if ($pdf->GetY() > 180) {
                $pdf->AddPage();
            }
            $pdf->SetFont($this->font, 'B', 9.5);
            $pdf->SetTextColorArray($colors[$check['level']]);
            $pdf->Cell(0, 6, $levels[$check['level']] . ' · ' . $check['title'] . ' (' . $check['count'] . ')', 0, 1);
            $pdf->SetFont($this->font, '', 8);
            $pdf->SetTextColorArray(self::MUTED);
            $pdf->MultiCell(0, 4, $check['help'], 0, 'L');
            $pdf->SetTextColorArray(self::NAVY);
            foreach ($check['items'] as $item) {
                if ($pdf->GetY() > 192) {
                    $pdf->AddPage();
                }
                $pdf->SetFont($this->font, 'B', 7.5);
                $pdf->Cell(42, 4.6, $this->fit($item['label'], 42), 0, 0);
                $pdf->SetFont($this->font, '', 7.5);
                $pdf->MultiCell(0, 4.6, $item['text'], 0, 'L');
            }
            if ($check['more'] > 0) {
                $pdf->Cell(0, 4.6, sprintf($this->module->t('… and %d more. The Excel file has the same list.'), $check['more']), 0, 1);
            }
            $pdf->Ln(2);
        }
        if ($clean) {
            if ($pdf->GetY() > 175) {
                $pdf->AddPage();
            }
            $pdf->SetFont($this->font, 'B', 9.5);
            $pdf->SetTextColor(30, 142, 90);
            $pdf->Cell(0, 6, $this->module->t('Correct'), 0, 1);
            $pdf->SetFont($this->font, '', 8);
            $pdf->SetTextColorArray(self::NAVY);
            $pdf->MultiCell(0, 4.6, implode(' · ', $clean), 0, 'L');
        }
    }

    /** Page number and module on every page. */
    private function footers()
    {
        $pdf = $this->pdf;
        $pages = $pdf->getNumPages();
        $label = sprintf('%s · %s %s · %s', (string) Configuration::get('PS_SHOP_NAME'), $this->module->t('Invoice Report for Accountants by Buhoc'), $this->module->version, date('d/m/Y H:i'));
        for ($i = 1; $i <= $pages; ++$i) {
            $pdf->setPage($i);
            $pdf->SetFont($this->font, '', 7);
            $pdf->SetTextColorArray(self::MUTED);
            $pdf->SetXY(12, 200);
            $pdf->Cell(220, 4, $label, 0, 0);
            $pdf->Cell(0, 4, sprintf($this->module->t('Page %1$d of %2$d'), $i, $pages), 0, 0, 'R');
        }
    }

    /* -------------------------------------------------------------- Helpers */

    private function heading($text)
    {
        $pdf = $this->pdf;
        $pdf->SetFont($this->font, 'B', 11);
        $pdf->SetTextColorArray(self::NAVY);
        $pdf->Cell(0, 7, $text, 0, 1);
        $pdf->SetFont($this->font, '', 7.5);
    }

    private function text($value, $type)
    {
        if (is_array($value)) {
            $value = $value[0];
        }
        if ($value === null || $value === '') {
            return '';
        }
        switch ($type) {
            case 'money':
                return BuhocInvoiceReportExport::csvMoney($value);
            case 'int':
                return (string) (int) $value;
            case 'percent':
                return BuhocInvoiceReportExport::rateLabel($value);
            case 'date':
                return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : (string) $value;
        }

        return (string) $value;
    }

    /** Cuts a text with «…» so that it fits in a cell. */
    private function fit($text, $width)
    {
        $text = (string) $text;
        $max = $width - 2.6;
        if ($this->pdf->GetStringWidth($text) <= $max) {
            return $text;
        }
        while ($text !== '' && $this->pdf->GetStringWidth($text . '…') > $max) {
            $text = function_exists('mb_substr') ? mb_substr($text, 0, -1, 'UTF-8') : substr($text, 0, -1);
        }

        return $text . '…';
    }

    private function align($type)
    {
        return $type === 'money' || $type === 'int' || $type === 'percent' ? 'R' : 'L';
    }
}
