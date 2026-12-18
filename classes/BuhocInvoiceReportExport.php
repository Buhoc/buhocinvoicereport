<?php
/**
 * Buhoc Invoice Report for Accountants · tables of the reports and CSV, Excel and PDF files.
 *
 * Every report is a table: title, columns [label, type, width], rows and totals. The same tables
 * feed the panel, the CSV files, the Excel sheets and the PDF.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportExport
{
    /** Reports, in the order of the Excel sheets. */
    public const REPORTS = ['summary', 'invoices', 'slips', 'vat', 'countries', 'lines', 'checks'];

    /** @var Buhocinvoicereport */
    private $module;
    /** @var BuhocInvoiceReportData */
    private $data;

    public function __construct($module, BuhocInvoiceReportData $data)
    {
        $this->module = $module;
        $this->data = $data;
    }

    /**
     * @param string $report one of REPORTS
     *
     * @return array title, file, columns, rows, totals
     */
    public function table($report)
    {
        switch ($report) {
            case 'summary':
                return $this->summaryTable();
            case 'invoices':
                return $this->invoicesTable();
            case 'slips':
                return $this->slipsTable();
            case 'vat':
                return $this->vatTable();
            case 'countries':
                return $this->countriesTable();
            case 'lines':
                return $this->linesTable();
            case 'checks':
                return $this->checksTable();
        }
        throw new InvalidArgumentException('Unknown report.');
    }

    /* --------------------------------------------------------------- Tables */

    private function summaryTable()
    {
        $s = $this->data->summary();
        $p = $s['period'];
        $t = function ($text) {
            return $this->module->t($text);
        };
        $rows = [
            [$t('Shop'), $this->shopsLabel()],
            [$t('From'), Tools::displayDate($p['from'])],
            [$t('To'), Tools::displayDate($p['to'])],
            [$t('Period by'), $p['basis'] === 'order' ? $t('Date of the order') : $t('Date of the invoice')],
            [$t('Currency'), $p['currency']],
            [$t('Invoices'), (string) $s['invoices']],
            [$t('Credit slips'), (string) $s['slips']],
            [$t('Invoices: base'), self::csvMoney($s['invoices_total_excl'])],
            [$t('Invoices: VAT'), self::csvMoney($s['invoices_total_tax'])],
            [$t('Invoices: total'), self::csvMoney($s['invoices_total_incl'])],
            [$t('Credit slips: base'), self::csvMoney($s['slips_total_excl'])],
            [$t('Credit slips: VAT'), self::csvMoney($s['slips_total_tax'])],
            [$t('Credit slips: total'), self::csvMoney($s['slips_total_incl'])],
            [$t('Net base'), self::csvMoney($s['net_base'])],
            [$t('Net VAT'), self::csvMoney($s['net_tax'])],
            [$t('Net total'), self::csvMoney($s['net_total'])],
        ];
        foreach ($s['series'] as $series) {
            $rows[] = [sprintf($t('Series %s'), $series['series']), sprintf($t('%1$d invoices, from %2$s to %3$s'), $series['invoices'], $series['first'], $series['last'])];
        }
        foreach ($this->data->vatSummary()['rates'] as $rate) {
            $rows[] = [sprintf($t('Net VAT at %s'), self::rateLabel($rate['rate'])), sprintf($t('base %1$s, VAT %2$s'), self::csvMoney($rate['net_base']), self::csvMoney($rate['net_tax']))];
        }
        $counts = BuhocInvoiceReportChecks::counts($this->data->checks());
        $rows[] = [$t('Checks'), sprintf($t('%1$d errors, %2$d warnings, %3$d notes, %4$d correct'), $counts['error'], $counts['warning'], $counts['info'], $counts['ok'])];
        $rows[] = [$t('Generated'), date('d/m/Y H:i') . ' · ' . $this->module->displayName . ' ' . $this->module->version];

        return [
            'title' => $t('Summary'),
            'file' => 'resumen',
            'columns' => [[$t('Concept'), 'text', 34], [$t('Value'), 'text', 70]],
            'rows' => $rows,
            'totals' => null,
            'no_filter' => true,
        ];
    }

    private function invoicesTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $invoices = $this->data->invoices();
        $rates = $this->ratesOf($invoices);
        $multishop = $this->data->isMultishop();
        $personal = $this->data->personal();

        $columns = [[$t('Date'), 'date', 11], [$t('Invoice number'), 'text', 16], [$t('Order'), 'text', 12]];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text', 16];
        }
        $columns[] = [$t('Customer'), 'text', 24];
        $columns[] = [$t('Company'), 'text', 22];
        $columns[] = [$t('Tax ID'), 'text', 14];
        if ($personal) {
            $columns[] = [$t('Address'), 'text', 30];
            $columns[] = [$t('Postcode'), 'text', 9];
            $columns[] = [$t('City'), 'text', 16];
            $columns[] = [$t('State'), 'text', 14];
        }
        $columns[] = [$t('Country'), 'text', 14];
        $columns[] = [$t('Zone'), 'text', 18];
        foreach ($rates as $rate) {
            $columns[] = [sprintf($t('Base %s'), self::rateLabel($rate)), 'money', 12];
            $columns[] = [sprintf($t('VAT %s'), self::rateLabel($rate)), 'money', 11];
        }
        $columns[] = [$t('Total base'), 'money', 12];
        $columns[] = [$t('Total VAT'), 'money', 11];
        $columns[] = [$t('Total'), 'money', 12];
        $columns[] = [$t('Shipping excl. tax'), 'money', 11];
        $columns[] = [$t('Discounts excl. tax'), 'money', 11];
        $columns[] = [$t('Payment method'), 'text', 18];
        $columns[] = [$t('Paid'), 'money', 11];
        $columns[] = [$t('Currency'), 'text', 8];
        $columns[] = [$t('Total in currency'), 'money', 12];
        $columns[] = [$t('Order status'), 'text', 18];

        $rows = [];
        $totals = array_fill(0, count($columns), null);
        foreach ($invoices as $row) {
            $r = [substr($row['date'], 0, 10), $row['number_formatted'], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            $r[] = $row['customer'];
            $r[] = $row['company'];
            $r[] = $row['nif'];
            if ($personal) {
                $r[] = $row['address'];
                $r[] = $row['postcode'];
                $r[] = $row['city'];
                $r[] = $row['state'];
            }
            $r[] = $row['country'];
            $r[] = $this->zoneLabel($row['zone']);
            foreach ($rates as $key => $rate) {
                $r[] = isset($row['taxes'][$key]) ? $row['taxes'][$key]['base'] : null;
                $r[] = isset($row['taxes'][$key]) ? $row['taxes'][$key]['tax'] : null;
            }
            array_push($r, $row['total_excl'], $row['total_tax'], $row['total_incl'], $row['shipping_excl'], $row['discounts_excl'], $row['payment'], $row['paid'], $row['currency'], $row['total_incl_currency'], $row['order_state']);
            $rows[] = $r;
        }

        return [
            'title' => $t('Invoices'),
            'file' => 'facturas',
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $this->totals($columns, $rows, sprintf($t('Total: %d invoices'), count($rows)), [$t('Total in currency'), $t('Paid')]),
        ];
    }

    private function slipsTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $slips = $this->data->slips();
        $rates = $this->ratesOf($slips);
        $multishop = $this->data->isMultishop();
        $columns = [[$t('Date'), 'date', 11], [$t('Credit slip number'), 'text', 15], [$t('Corrected invoice'), 'text', 16], [$t('Invoice date'), 'date', 11], [$t('Order'), 'text', 12]];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text', 16];
        }
        array_push($columns, [$t('Customer'), 'text', 24], [$t('Company'), 'text', 22], [$t('Tax ID'), 'text', 14], [$t('Country'), 'text', 14], [$t('Zone'), 'text', 18], [$t('Refund of'), 'text', 18]);
        foreach ($rates as $rate) {
            $columns[] = [sprintf($t('Base %s'), self::rateLabel($rate)), 'money', 12];
            $columns[] = [sprintf($t('VAT %s'), self::rateLabel($rate)), 'money', 11];
        }
        array_push($columns, [$t('Total base'), 'money', 12], [$t('Total VAT'), 'money', 11], [$t('Total'), 'money', 12], [$t('Currency'), 'text', 8]);

        $types = ['products' => $t('Products'), 'shipping' => $t('Shipping'), 'products_shipping' => $t('Products and shipping')];
        $rows = [];
        foreach ($slips as $row) {
            $r = [substr($row['date'], 0, 10), $row['number_formatted'], $row['invoice_number'], substr($row['invoice_date'], 0, 10), $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            array_push($r, $row['customer'], $row['company'], $row['nif'], $row['country'], $this->zoneLabel($row['zone']), $types[$row['type']] . ($row['partial'] ? ' · ' . $t('partial') : ''));
            foreach ($rates as $key => $rate) {
                $r[] = isset($row['taxes'][$key]) ? $row['taxes'][$key]['base'] : null;
                $r[] = isset($row['taxes'][$key]) ? $row['taxes'][$key]['tax'] : null;
            }
            array_push($r, $row['total_excl'], $row['total_tax'], $row['total_incl'], $row['currency']);
            $rows[] = $r;
        }

        return [
            'title' => $t('Credit slips'),
            'file' => 'abonos',
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $this->totals($columns, $rows, sprintf($t('Total: %d credit slips'), count($rows))),
        ];
    }

    private function vatTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $vat = $this->data->vatSummary();
        $rows = [];
        foreach ($vat['rates'] as $rate) {
            $rows[] = [self::rateLabel($rate['rate']), $rate['invoices_base'], $rate['invoices_tax'], $rate['slips_base'], $rate['slips_tax'], $rate['net_base'], $rate['net_tax'], $rate['net_total']];
        }
        $total = $vat['total'];

        return [
            'title' => $t('VAT summary'),
            'file' => 'resumen-iva',
            'columns' => [
                [$t('VAT rate'), 'text', 12], [$t('Invoices: base'), 'money', 14], [$t('Invoices: VAT'), 'money', 14],
                [$t('Credit slips: base'), 'money', 14], [$t('Credit slips: VAT'), 'money', 14],
                [$t('Net base'), 'money', 14], [$t('Net VAT'), 'money', 14], [$t('Net total'), 'money', 14],
            ],
            'rows' => $rows,
            'totals' => [$t('Total'), $total['invoices_base'], $total['invoices_tax'], $total['slips_base'], $total['slips_tax'], $total['net_base'], $total['net_tax'], $total['net_total']],
            'no_filter' => true,
        ];
    }

    private function countriesTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $rows = [];
        foreach ($this->data->byCountry() as $row) {
            $rows[] = [$this->zoneLabel($row['zone']), $row['country_iso'], $row['country'], $row['invoices'], $row['slips'], $row['base'], $row['tax'], $row['total']];
        }
        $columns = [
            [$t('Zone'), 'text', 26], [$t('ISO'), 'text', 6], [$t('Country'), 'text', 18], [$t('Invoices'), 'int', 10], [$t('Credit slips'), 'int', 10],
            [$t('Net base'), 'money', 14], [$t('Net VAT'), 'money', 14], [$t('Net total'), 'money', 14],
        ];

        return [
            'title' => $t('By country'),
            'file' => 'paises',
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $this->totals($columns, $rows, $t('Total')),
        ];
    }

    private function linesTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $multishop = $this->data->isMultishop();
        $columns = [[$t('Date'), 'date', 11], [$t('Invoice number'), 'text', 16], [$t('Order'), 'text', 12]];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text', 16];
        }
        array_push($columns, [$t('Reference'), 'text', 14], [$t('Product'), 'text', 40], [$t('Quantity'), 'int', 9], [$t('Unit price excl. tax'), 'money', 12], [$t('VAT rate'), 'percent', 9], [$t('Base'), 'money', 12], [$t('VAT'), 'money', 11], [$t('Total'), 'money', 12]);
        $rows = [];
        foreach ($this->data->lines() as $row) {
            $r = [substr($row['date'], 0, 10), $row['number_formatted'], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            array_push($r, $row['product_reference'], $row['product_name'], $row['quantity'], $row['unit_excl'], $row['tax_rate'], $row['total_excl'], $row['total_tax'], $row['total_incl']);
            $rows[] = $r;
        }

        return [
            'title' => $t('Lines'),
            'file' => 'lineas',
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $this->totals($columns, $rows, sprintf($t('Total: %d lines (before order discounts)'), count($rows)), [$t('Unit price excl. tax'), $t('VAT rate')]),
        ];
    }

    private function checksTable()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $levels = $this->levelLabels();
        $rows = [];
        foreach ($this->data->checks() as $check) {
            if ($check['count'] === 0) {
                $rows[] = [[$t('Correct'), 'ok'], $check['title'], '', $t('Nothing found.')];
                continue;
            }
            $rows[] = [[$levels[$check['level']], $check['level']], $check['title'], sprintf($t('%d found'), $check['count']), $check['help']];
            foreach ($check['items'] as $item) {
                $rows[] = ['', '', $item['label'], $item['text']];
            }
            if ($check['more'] > 0) {
                $rows[] = ['', '', '', sprintf($t('… and %d more.'), $check['more'])];
            }
        }

        return [
            'title' => $t('Checks'),
            'file' => 'comprobaciones',
            'columns' => [[$t('Level'), 'level', 12], [$t('Check'), 'text', 40], [$t('Document'), 'text', 22], [$t('Detail'), 'text', 90]],
            'rows' => $rows,
            'totals' => null,
            'no_filter' => true,
        ];
    }

    /* ---------------------------------------------------------------- Files */

    /**
     * CSV for Excel in Spanish: semicolon, decimal comma and UTF-8 with BOM.
     */
    public function csv($report)
    {
        $table = $this->table($report);
        $csv = "\xEF\xBB\xBF" . self::csvLine(array_column($table['columns'], 0));
        $all = $table['rows'];
        if ($table['totals']) {
            $all[] = $table['totals'];
        }
        foreach ($all as $row) {
            $line = [];
            foreach (array_values($row) as $i => $value) {
                $type = isset($table['columns'][$i][1]) ? $table['columns'][$i][1] : 'text';
                $line[] = self::csvValue($value, $type);
            }
            $csv .= self::csvLine($line);
        }

        return $csv;
    }

    /** One CSV line ending in CRLF, quoting the values that need it. */
    private static function csvLine(array $values)
    {
        $out = [];
        foreach ($values as $value) {
            $value = (string) $value;
            // A value that starts like a formula is not run by the spreadsheet.
            if ($value !== '' && strpos('=+-@', $value[0]) !== false && !is_numeric(str_replace(',', '.', $value))) {
                $value = "'" . $value;
            }
            $out[] = preg_match('/[;"\r\n]/', $value) ? '"' . str_replace('"', '""', $value) . '"' : $value;
        }

        return implode(';', $out) . "\r\n";
    }

    /** Excel workbook with one sheet per report. */
    public function xlsx($withLines)
    {
        $sheets = [];
        foreach (self::REPORTS as $report) {
            if ($report === 'lines' && !$withLines) {
                continue;
            }
            $sheets[] = $this->table($report);
        }

        return BuhocInvoiceReportXlsx::build($sheets);
    }

    /** PDF for the accountant: summary, VAT, countries, invoices, credit slips and checks. */
    public function pdf()
    {
        $pdf = new BuhocInvoiceReportPdf($this->module, $this->data, $this);

        return $pdf->render();
    }

    /** File name without extension: facturas-gestoria_<shop>_<from>_<to>[_<report>]. */
    public function fileName($report = '')
    {
        $shops = $this->data->period()['shops'];
        $shop = count($shops) === 1 ? Tools::str2url($shops[0]['name']) : 'todas';

        return 'facturas-gestoria_' . $shop . '_' . $this->data->from() . '_' . $this->data->to() . ($report ? '_' . $report : '');
    }

    /* -------------------------------------------------------------- Helpers */

    /** Tax rates found in the rows, from the highest. */
    private function ratesOf(array $rows)
    {
        $rates = [];
        foreach ($rows as $row) {
            foreach ($row['taxes'] as $key => $tax) {
                $rates[$key] = $tax['rate'];
            }
        }
        krsort($rates, SORT_NUMERIC);

        return $rates;
    }

    /**
     * Totals row: label in the first column and the sum of every money and integer column,
     * except the ones named in $skip.
     */
    private function totals(array $columns, array $rows, $label, array $skip = [])
    {
        $totals = [$label];
        for ($i = 1; $i < count($columns); ++$i) {
            $type = $columns[$i][1];
            if (($type !== 'money' && $type !== 'int') || in_array($columns[$i][0], $skip, true)) {
                $totals[] = null;
                continue;
            }
            $sum = 0.0;
            foreach ($rows as $row) {
                $sum += (float) $row[$i];
            }
            $totals[] = $type === 'int' ? (int) $sum : $this->data->money($sum);
        }

        return $totals;
    }

    public function zoneLabel($zone)
    {
        $labels = [
            'domestic' => $this->module->t('Domestic'),
            'es_canary' => $this->module->t('Canary Islands'),
            'es_ceuta_melilla' => $this->module->t('Ceuta and Melilla'),
            'eu_b2b' => $this->module->t('EU, businesses'),
            'eu_b2c' => $this->module->t('EU, consumers (OSS)'),
            'export' => $this->module->t('Outside the EU'),
        ];

        return isset($labels[$zone]) ? $labels[$zone] : $zone;
    }

    public function levelLabels()
    {
        return [
            'error' => $this->module->t('Error'),
            'warning' => $this->module->t('Warning'),
            'info' => $this->module->t('Note'),
            'ok' => $this->module->t('Correct'),
        ];
    }

    public function shopsLabel()
    {
        $p = $this->data->period();
        if ($p['all_shops'] && $this->data->isMultishop()) {
            return $this->module->t('All shops');
        }

        return implode(', ', array_column($p['shops'], 'name'));
    }

    /** 21 → «21 %», 5.5 → «5,5 %». */
    public static function rateLabel($rate)
    {
        $text = rtrim(rtrim(number_format((float) $rate, 2, ',', ''), '0'), ',');

        return $text . ' %';
    }

    public static function csvMoney($value)
    {
        return number_format((float) $value, 2, ',', '.');
    }

    private static function csvValue($value, $type)
    {
        if (is_array($value)) {
            $value = $value[0];
        }
        if ($value === null || $value === '') {
            return '';
        }
        switch ($type) {
            case 'money':
                return number_format((float) $value, 2, ',', '');
            case 'percent':
                return rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',');
            case 'int':
                return (string) (int) $value;
            case 'date':
                return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $value, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : (string) $value;
        }

        return (string) $value;
    }
}
