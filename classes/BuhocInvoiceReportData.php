<?php
/**
 * Buhoc Invoice Report for Accountants · data of a period.
 *
 * Reads the issued invoices (order_invoice) and the credit slips (order_slip) of a period and
 * builds the rows of every report. The VAT breakdown of each invoice comes from the same methods
 * PrestaShop uses for the PDF invoice (OrderInvoice::get*TaxesBreakdown), so the figures match
 * what the customer received. Read-only: only SELECT queries.
 *
 * Amounts are converted to the default currency with the rate saved in each order.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportData
{
    /** EU member states (ISO 3166-1 alpha-2). */
    public const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

    /** Zones of the sales by country, in this order. */
    public const ZONES = ['domestic', 'es_canary', 'es_ceuta_melilla', 'eu_b2b', 'eu_b2c', 'export'];

    /** Maximum number of invoices of one report, so that a whole history does not exhaust the server. */
    public const MAX_INVOICES = 20000;

    /** @var Buhocinvoicereport */
    private $module;
    private $from;
    private $to;
    private $shopIds;
    private $basis;
    private $personal;
    private $idLang;
    private $precision;

    private $invoices;
    private $slips;
    private $lines;
    private $checks;
    private $shopNames = [];
    private $shopCountry = [];

    /** @var array<int, string[]> */
    private $ownNames = [];
    private $countries = [];
    private $states = [];

    /**
     * @param string $from YYYY-MM-DD
     * @param string $to YYYY-MM-DD, included
     * @param int[] $shopIds empty for every shop
     * @param string $basis 'invoice' (date of the invoice, the default) or 'order' (date of the order)
     * @param bool $personal include customer names, addresses and tax IDs
     */
    public function __construct($module, $from, $to, array $shopIds, $basis, $personal, $idLang)
    {
        $this->module = $module;
        $this->from = self::date($from, date('Y-m-01'));
        $this->to = self::date($to, date('Y-m-d'));
        if ($this->from > $this->to) {
            throw new InvalidArgumentException('date_from must be before date_to.');
        }
        $this->shopIds = array_values(array_filter(array_map('intval', $shopIds)));
        $this->basis = $basis === 'order' ? 'order' : 'invoice';
        $this->personal = (bool) $personal;
        $this->idLang = (int) $idLang;
        $context = Context::getContext();
        // Calls from the MCP server and the command line have no currency in the context.
        if (!Validate::isLoadedObject($context->currency)) {
            $context->currency = Currency::getDefaultCurrency();
        }
        $this->precision = method_exists($context, 'getComputingPrecision') ? (int) $context->getComputingPrecision() : 2;
        foreach (Shop::getShops(false) as $shop) {
            $this->shopNames[(int) $shop['id_shop']] = $shop['name'];
        }
    }

    /** First and last day, shops and options of the report. */
    public function period()
    {
        $shops = [];
        foreach ($this->shopIds ?: array_keys($this->shopNames) as $id) {
            if (isset($this->shopNames[$id])) {
                $shops[] = ['id' => (int) $id, 'name' => $this->shopNames[$id]];
            }
        }

        return [
            'from' => $this->from,
            'to' => $this->to,
            'basis' => $this->basis,
            'shops' => $shops,
            'all_shops' => !$this->shopIds,
            'currency' => $this->currencyIso(),
            'personal' => $this->personal,
        ];
    }

    public function personal()
    {
        return $this->personal;
    }

    public function shopIds()
    {
        return $this->shopIds;
    }

    public function isMultishop()
    {
        return count($this->shopNames) > 1;
    }

    /* ------------------------------------------------------------ Invoices */

    /**
     * Issued invoices of the period, ordered by date and number.
     *
     * @return array[]
     */
    public function invoices()
    {
        if ($this->invoices !== null) {
            return $this->invoices;
        }
        $dateField = $this->basis === 'order' ? 'o.`date_add`' : 'oi.`date_add`';
        $ids = Db::getInstance()->executeS(
            'SELECT oi.`id_order_invoice`
             FROM `' . _DB_PREFIX_ . 'order_invoice` oi
             INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = oi.`id_order`
             WHERE oi.`number` > 0 AND ' . $dateField . ' BETWEEN "' . pSQL($this->from) . ' 00:00:00" AND "' . pSQL($this->to) . ' 23:59:59"'
            . $this->shopWhere('o') . '
             ORDER BY oi.`date_add`, oi.`number`, oi.`id_order_invoice`
             LIMIT ' . (self::MAX_INVOICES + 1)
        ) ?: [];
        if (count($ids) > self::MAX_INVOICES) {
            throw new InvalidArgumentException(sprintf('The period has more than %d invoices. Choose a shorter period.', self::MAX_INVOICES));
        }

        $payments = $this->paymentsByInvoice(array_column($ids, 'id_order_invoice'));
        $this->invoices = [];
        foreach ($ids as $row) {
            $invoice = new OrderInvoice((int) $row['id_order_invoice']);
            if (!Validate::isLoadedObject($invoice)) {
                continue;
            }
            $this->invoices[] = $this->invoiceRow($invoice, isset($payments[$invoice->id]) ? $payments[$invoice->id] : 0.0);
        }

        return $this->invoices;
    }

    private function invoiceRow(OrderInvoice $invoice, $paid)
    {
        $order = new Order((int) $invoice->id_order);
        $rate = $this->rate($order->conversion_rate, $order->id_currency);

        $taxes = [];
        $add = function ($percent, $base, $tax) use (&$taxes) {
            $key = sprintf('%.3f', (float) $percent);
            if (!isset($taxes[$key])) {
                $taxes[$key] = ['rate' => (float) $key, 'base' => 0.0, 'tax' => 0.0];
            }
            $taxes[$key]['base'] += (float) $base;
            $taxes[$key]['tax'] += (float) $tax;
        };
        foreach ($invoice->getProductTaxesBreakdown($order) as $line) {
            $add($line['rate'], $line['total_price_tax_excl'], $line['total_amount']);
        }
        foreach ($invoice->getShippingTaxesBreakdown($order) as $line) {
            // Some orders store carrier_tax_rate = 0 while charging tax on shipping: take the
            // rate from the amounts so that tax does not show under 0 %.
            $percent = (float) $line['rate'];
            if ($percent == 0 && abs((float) $line['total_amount']) >= 0.005 && abs((float) $line['total_tax_excl']) >= 0.005) {
                $percent = round((float) $line['total_amount'] / (float) $line['total_tax_excl'] * 100, 1);
            }
            $add($percent, $line['total_tax_excl'], $line['total_amount']);
        }
        foreach ($invoice->getWrappingTaxesBreakdown() as $line) {
            $add($line['rate'], $line['total_tax_excl'], $line['total_amount']);
        }
        // Products without tax (exports, exempt sales) have no row in order_detail_tax, so
        // PrestaShop leaves them out of the breakdown. The untaxed remainder of the invoice goes
        // to 0 %; a remainder that carries tax stays out, so the check still reports it.
        $sumBase = 0.0;
        $sumTax = 0.0;
        foreach ($taxes as $tax) {
            $sumBase += $tax['base'];
            $sumTax += $tax['tax'];
        }
        $restBase = (float) $invoice->total_paid_tax_excl - $sumBase;
        $restTax = (float) $invoice->total_paid_tax_incl - (float) $invoice->total_paid_tax_excl - $sumTax;
        if (abs($restBase) >= 0.005 && abs($restTax) < 0.005) {
            $add(0, $restBase, 0);
        }
        ksort($taxes, SORT_NUMERIC);
        $taxes = array_reverse($taxes, true);
        foreach ($taxes as &$tax) {
            $tax['base'] = $this->money($tax['base'] / $rate);
            $tax['tax'] = $this->money($tax['tax'] / $rate);
        }
        unset($tax);

        $customer = $this->customerData((int) $order->id_customer, (int) $order->id_address_invoice, (int) $order->id_shop);
        $formatted = (string) $invoice->getInvoiceNumberFormatted($this->idLang, (int) $order->id_shop);
        list($series, $seriesNumber) = self::series($formatted, (int) $invoice->number);
        if (Configuration::get('PS_INVOICE_RESET')) {
            $series .= ' · ' . substr($invoice->date_add, 0, 4);
        }

        $totalExcl = $this->money($invoice->total_paid_tax_excl / $rate);
        $totalIncl = $this->money($invoice->total_paid_tax_incl / $rate);

        return [
            'id_order_invoice' => (int) $invoice->id,
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'id_shop' => (int) $order->id_shop,
            'shop' => isset($this->shopNames[$order->id_shop]) ? $this->shopNames[$order->id_shop] : '',
            'number' => (int) $invoice->number,
            'number_formatted' => $formatted,
            'series' => $series,
            'series_number' => $seriesNumber,
            'date' => (string) $invoice->date_add,
            'order_date' => (string) $order->date_add,
            'currency' => $this->currencyIso((int) $order->id_currency),
            'conversion_rate' => (float) $order->conversion_rate,
            'total_incl_currency' => $this->money($invoice->total_paid_tax_incl),
            'products_excl' => $this->money($invoice->total_products / $rate),
            'shipping_excl' => $this->money($invoice->total_shipping_tax_excl / $rate),
            'wrapping_excl' => $this->money($invoice->total_wrapping_tax_excl / $rate),
            'discounts_excl' => $this->money($invoice->total_discount_tax_excl / $rate),
            'total_excl' => $totalExcl,
            'total_tax' => $this->money($totalIncl - $totalExcl),
            'total_incl' => $totalIncl,
            'taxes' => $taxes,
            'payment' => (string) $order->payment,
            'paid' => $this->money($paid / $rate),
            'order_total_incl' => $this->money($order->total_paid_tax_incl / $rate),
            'order_state' => $this->stateName((int) $order->current_state),
        ] + $customer;
    }

    /** Payments linked to each invoice, in the currency of the order. */
    private function paymentsByInvoice(array $ids)
    {
        $paid = [];
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT oip.`id_order_invoice`, SUM(op.`amount` * IF(op.`conversion_rate` > 0 AND o.`conversion_rate` > 0, o.`conversion_rate` / op.`conversion_rate`, 1)) AS amount
                 FROM `' . _DB_PREFIX_ . 'order_invoice_payment` oip
                 INNER JOIN `' . _DB_PREFIX_ . 'order_payment` op ON op.`id_order_payment` = oip.`id_order_payment`
                 INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = oip.`id_order`
                 WHERE oip.`id_order_invoice` IN (' . implode(',', $chunk) . ')
                 GROUP BY oip.`id_order_invoice`'
            ) ?: [];
            foreach ($rows as $row) {
                $paid[(int) $row['id_order_invoice']] = (float) $row['amount'];
            }
        }

        return $paid;
    }

    /* -------------------------------------------------------- Credit slips */

    /**
     * Credit slips of the period, with negative amounts. The VAT breakdown splits the refunded
     * products by the tax rate of each order line and the shipping by the carrier tax rate.
     *
     * @return array[]
     */
    public function slips()
    {
        if ($this->slips !== null) {
            return $this->slips;
        }
        $db = Db::getInstance();
        $rows = $db->executeS(
            'SELECT os.*, o.`reference`, o.`id_shop`, o.`id_currency`, o.`id_address_invoice`, o.`carrier_tax_rate`, o.`conversion_rate` AS order_rate
             FROM `' . _DB_PREFIX_ . 'order_slip` os
             INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = os.`id_order`
             WHERE os.`date_add` BETWEEN "' . pSQL($this->from) . ' 00:00:00" AND "' . pSQL($this->to) . ' 23:59:59"'
            . $this->shopWhere('o') . '
             ORDER BY os.`date_add`, os.`id_order_slip`'
        ) ?: [];

        $details = [];
        foreach (array_chunk(array_map('intval', array_column($rows, 'id_order_slip')), 500) as $chunk) {
            $lines = $db->executeS(
                'SELECT osd.`id_order_slip`, osd.`total_price_tax_excl`, osd.`total_price_tax_incl`, osd.`amount_tax_excl`, osd.`amount_tax_incl`,
                        (SELECT COALESCE(SUM(t.`rate`), 0) FROM `' . _DB_PREFIX_ . 'order_detail_tax` odt
                         INNER JOIN `' . _DB_PREFIX_ . 'tax` t ON t.`id_tax` = odt.`id_tax`
                         WHERE odt.`id_order_detail` = osd.`id_order_detail`) AS rate
                 FROM `' . _DB_PREFIX_ . 'order_slip_detail` osd
                 WHERE osd.`id_order_slip` IN (' . implode(',', $chunk) . ')'
            ) ?: [];
            foreach ($lines as $line) {
                $details[(int) $line['id_order_slip']][] = $line;
            }
        }

        $invoices = $this->firstInvoices(array_column($rows, 'id_order'));
        $this->slips = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_order_slip'];
            $rate = $this->rate($row['conversion_rate'] > 0 ? $row['conversion_rate'] : $row['order_rate'], $row['id_currency']);
            $productsExcl = (float) $row['total_products_tax_excl'];
            $productsTax = (float) $row['total_products_tax_incl'] - $productsExcl;
            $shippingExcl = (float) $row['total_shipping_tax_excl'];
            $shippingTax = (float) $row['total_shipping_tax_incl'] - $shippingExcl;

            // Weight of each tax rate in the refunded products.
            $weights = [];
            foreach (isset($details[$id]) ? $details[$id] : [] as $line) {
                $excl = (float) $line['total_price_tax_excl'] ?: (float) $line['amount_tax_excl'];
                $key = sprintf('%.3f', (float) $line['rate']);
                $weights[$key] = (isset($weights[$key]) ? $weights[$key] : 0) + $excl;
            }
            if (!$weights && $productsExcl != 0) {
                $weights[sprintf('%.3f', $productsExcl > 0 ? round($productsTax / $productsExcl * 100, 1) : 0)] = 1;
            }
            $taxes = [];
            $this->spread($taxes, $weights, $productsExcl, $productsTax);
            if ($shippingExcl != 0) {
                $shippingRate = (float) $row['carrier_tax_rate'];
                if ($shippingRate == 0 && abs($shippingTax) >= 0.005) {
                    $shippingRate = round($shippingTax / $shippingExcl * 100, 1);
                }
                $this->spread($taxes, [sprintf('%.3f', $shippingRate) => 1], $shippingExcl, $shippingTax);
            }
            ksort($taxes, SORT_NUMERIC);
            $taxes = array_reverse($taxes, true);
            foreach ($taxes as &$tax) {
                $tax['base'] = -$this->money($tax['base'] / $rate);
                $tax['tax'] = -$this->money($tax['tax'] / $rate);
            }
            unset($tax);

            $totalExcl = $this->money(($productsExcl + $shippingExcl) / $rate);
            $totalIncl = $this->money(($productsExcl + $productsTax + $shippingExcl + $shippingTax) / $rate);
            $invoice = isset($invoices[(int) $row['id_order']]) ? $invoices[(int) $row['id_order']] : null;
            if ($productsExcl != 0 && $shippingExcl != 0) {
                $type = 'products_shipping';
            } elseif ($shippingExcl != 0) {
                $type = 'shipping';
            } else {
                $type = 'products';
            }

            $this->slips[] = [
                'id_order_slip' => $id,
                'number_formatted' => Configuration::get('PS_CREDIT_SLIP_PREFIX', $this->idLang, null, (int) $row['id_shop']) . sprintf('%06d', $id),
                'date' => (string) $row['date_add'],
                'id_order' => (int) $row['id_order'],
                'reference' => (string) $row['reference'],
                'id_shop' => (int) $row['id_shop'],
                'shop' => isset($this->shopNames[(int) $row['id_shop']]) ? $this->shopNames[(int) $row['id_shop']] : '',
                'invoice_number' => $invoice ? $invoice['number_formatted'] : '',
                'invoice_date' => $invoice ? $invoice['date'] : '',
                'invoice_total_incl' => $invoice ? $this->money($invoice['total_incl'] / $rate) : 0.0,
                'type' => $type,
                'partial' => (bool) $row['partial'],
                'currency' => $this->currencyIso((int) $row['id_currency']),
                'products_excl' => -$this->money($productsExcl / $rate),
                'shipping_excl' => -$this->money($shippingExcl / $rate),
                'total_excl' => -$totalExcl,
                'total_tax' => -$this->money($totalIncl - $totalExcl),
                'total_incl' => -$totalIncl,
                'taxes' => $taxes,
            ] + $this->customerData((int) $row['id_customer'], (int) $row['id_address_invoice'], (int) $row['id_shop']);
        }

        return $this->slips;
    }

    /** Spreads a base and a tax amount over tax rates by weight, without losing cents. */
    private function spread(array &$taxes, array $weights, $base, $tax)
    {
        $total = array_sum($weights);
        $keys = array_keys($weights);
        $leftBase = $base;
        $leftTax = $tax;
        foreach ($keys as $i => $key) {
            $last = $i === count($keys) - 1;
            $share = $total != 0 ? $weights[$key] / $total : 1 / count($keys);
            $b = $last ? $leftBase : round($base * $share, $this->precision);
            $t = $last ? $leftTax : round($tax * $share, $this->precision);
            $leftBase -= $b;
            $leftTax -= $t;
            if (!isset($taxes[$key])) {
                $taxes[$key] = ['rate' => (float) $key, 'base' => 0.0, 'tax' => 0.0];
            }
            $taxes[$key]['base'] += $b;
            $taxes[$key]['tax'] += $t;
        }
    }

    /** First invoice of each order: number, date and total in the currency of the order. */
    private function firstInvoices(array $orderIds)
    {
        $found = [];
        foreach (array_chunk(array_unique(array_map('intval', $orderIds)), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT oi.`id_order_invoice`, oi.`id_order`, oi.`date_add`, oi.`total_paid_tax_incl`
                 FROM `' . _DB_PREFIX_ . 'order_invoice` oi
                 WHERE oi.`number` > 0 AND oi.`id_order` IN (' . implode(',', $chunk) . ')
                 ORDER BY oi.`id_order_invoice` DESC'
            ) ?: [];
            foreach ($rows as $row) {
                $invoice = new OrderInvoice((int) $row['id_order_invoice']);
                $order = new Order((int) $row['id_order']);
                $found[(int) $row['id_order']] = [
                    'number_formatted' => (string) $invoice->getInvoiceNumberFormatted($this->idLang, (int) $order->id_shop),
                    'date' => (string) $row['date_add'],
                    'total_incl' => (float) $row['total_paid_tax_incl'],
                ];
            }
        }

        return $found;
    }

    /* --------------------------------------------------------------- Lines */

    /**
     * One row per product line of the invoices of the period. Amounts before the discounts of the
     * whole order, which appear as a separate line.
     *
     * @return array[]
     */
    public function lines()
    {
        if ($this->lines !== null) {
            return $this->lines;
        }
        $invoices = [];
        foreach ($this->invoices() as $invoice) {
            $invoices[$invoice['id_order_invoice']] = $invoice;
        }
        $this->lines = [];
        foreach (array_chunk(array_keys($invoices), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT od.`id_order_invoice`, od.`product_reference`, od.`product_name`, od.`product_quantity`, od.`unit_price_tax_excl`,
                        od.`total_price_tax_excl`, od.`total_price_tax_incl`,
                        (SELECT COALESCE(SUM(t.`rate`), 0) FROM `' . _DB_PREFIX_ . 'order_detail_tax` odt
                         INNER JOIN `' . _DB_PREFIX_ . 'tax` t ON t.`id_tax` = odt.`id_tax`
                         WHERE odt.`id_order_detail` = od.`id_order_detail`) AS rate
                 FROM `' . _DB_PREFIX_ . 'order_detail` od
                 WHERE od.`id_order_invoice` IN (' . implode(',', $chunk) . ')
                 ORDER BY od.`id_order_invoice`, od.`id_order_detail`'
            ) ?: [];
            foreach ($rows as $row) {
                $invoice = $invoices[(int) $row['id_order_invoice']];
                $rate = $invoice['conversion_rate'] > 0 && $invoice['currency'] !== $this->currencyIso() ? $invoice['conversion_rate'] : 1;
                $excl = $this->money($row['total_price_tax_excl'] / $rate);
                $incl = $this->money($row['total_price_tax_incl'] / $rate);
                $this->lines[] = [
                    'number_formatted' => $invoice['number_formatted'],
                    'date' => $invoice['date'],
                    'reference' => $invoice['reference'],
                    'shop' => $invoice['shop'],
                    'product_reference' => (string) $row['product_reference'],
                    'product_name' => (string) $row['product_name'],
                    'quantity' => (int) $row['product_quantity'],
                    'unit_excl' => $this->money($row['unit_price_tax_excl'] / $rate),
                    'tax_rate' => (float) $row['rate'],
                    'total_excl' => $excl,
                    'total_tax' => $this->money($incl - $excl),
                    'total_incl' => $incl,
                ];
            }
        }

        return $this->lines;
    }

    /* ----------------------------------------------------------- Summaries */

    /**
     * VAT summary: base and tax by rate of the invoices, of the credit slips and the net result.
     */
    public function vatSummary()
    {
        $rates = [];
        $sum = function ($rows, $prefix) use (&$rates) {
            foreach ($rows as $row) {
                foreach ($row['taxes'] as $key => $tax) {
                    if (!isset($rates[$key])) {
                        $rates[$key] = ['rate' => $tax['rate'], 'invoices_base' => 0.0, 'invoices_tax' => 0.0, 'slips_base' => 0.0, 'slips_tax' => 0.0];
                    }
                    $rates[$key][$prefix . '_base'] += $tax['base'];
                    $rates[$key][$prefix . '_tax'] += $tax['tax'];
                }
            }
        };
        $sum($this->invoices(), 'invoices');
        $sum($this->slips(), 'slips');
        ksort($rates, SORT_NUMERIC);
        $rates = array_values(array_reverse($rates, true));

        $total = ['rate' => null, 'invoices_base' => 0.0, 'invoices_tax' => 0.0, 'slips_base' => 0.0, 'slips_tax' => 0.0];
        foreach ($rates as &$row) {
            foreach (['invoices_base', 'invoices_tax', 'slips_base', 'slips_tax'] as $field) {
                $row[$field] = $this->money($row[$field]);
                $total[$field] += $row[$field];
            }
            $row['net_base'] = $this->money($row['invoices_base'] + $row['slips_base']);
            $row['net_tax'] = $this->money($row['invoices_tax'] + $row['slips_tax']);
            $row['net_total'] = $this->money($row['net_base'] + $row['net_tax']);
        }
        unset($row);
        foreach (['invoices_base', 'invoices_tax', 'slips_base', 'slips_tax'] as $field) {
            $total[$field] = $this->money($total[$field]);
        }
        $total['net_base'] = $this->money($total['invoices_base'] + $total['slips_base']);
        $total['net_tax'] = $this->money($total['invoices_tax'] + $total['slips_tax']);
        $total['net_total'] = $this->money($total['net_base'] + $total['net_tax']);

        return ['rates' => $rates, 'total' => $total];
    }

    /**
     * Sales by zone and country: domestic, Canary Islands, Ceuta and Melilla (Spanish shops), EU
     * businesses with a VAT number, EU consumers (one-stop shop, OSS) and exports.
     */
    public function byCountry()
    {
        $rows = [];
        $add = function ($row, $kind) use (&$rows) {
            $key = $row['zone'] . '|' . $row['country_iso'];
            if (!isset($rows[$key])) {
                $rows[$key] = [
                    'zone' => $row['zone'], 'country_iso' => $row['country_iso'], 'country' => $row['country'],
                    'invoices' => 0, 'slips' => 0, 'base' => 0.0, 'tax' => 0.0, 'total' => 0.0,
                    'slips_total' => 0.0,
                ];
            }
            $rows[$key][$kind]++;
            $rows[$key]['base'] += $row['total_excl'];
            $rows[$key]['tax'] += $row['total_tax'];
            $rows[$key]['total'] += $row['total_incl'];
            if ($kind === 'slips') {
                $rows[$key]['slips_total'] += $row['total_incl'];
            }
        };
        foreach ($this->invoices() as $row) {
            $add($row, 'invoices');
        }
        foreach ($this->slips() as $row) {
            $add($row, 'slips');
        }
        $order = array_flip(self::ZONES);
        uasort($rows, function ($a, $b) use ($order) {
            if ($a['zone'] !== $b['zone']) {
                return $order[$a['zone']] - $order[$b['zone']];
            }

            return $b['total'] <=> $a['total'];
        });
        foreach ($rows as &$row) {
            foreach (['base', 'tax', 'total', 'slips_total'] as $field) {
                $row[$field] = $this->money($row[$field]);
            }
        }
        unset($row);

        return array_values($rows);
    }

    /** Totals and counters of the period. */
    public function summary()
    {
        $invoices = $this->invoices();
        $slips = $this->slips();
        $vat = $this->vatSummary();
        $series = [];
        foreach ($invoices as $row) {
            $s = $row['series'];
            if (!isset($series[$s])) {
                $series[$s] = ['series' => $s, 'invoices' => 0, 'first' => $row['number_formatted'], 'last' => $row['number_formatted'], 'min' => $row['series_number'], 'max' => $row['series_number']];
            }
            ++$series[$s]['invoices'];
            if ($row['series_number'] < $series[$s]['min']) {
                $series[$s]['min'] = $row['series_number'];
                $series[$s]['first'] = $row['number_formatted'];
            }
            if ($row['series_number'] > $series[$s]['max']) {
                $series[$s]['max'] = $row['series_number'];
                $series[$s]['last'] = $row['number_formatted'];
            }
        }
        $currencies = array_values(array_unique(array_merge(array_column($invoices, 'currency'), array_column($slips, 'currency'))));

        return [
            'period' => $this->period(),
            'invoices' => count($invoices),
            'slips' => count($slips),
            'invoices_total_excl' => $this->money(array_sum(array_column($invoices, 'total_excl'))),
            'invoices_total_tax' => $this->money(array_sum(array_column($invoices, 'total_tax'))),
            'invoices_total_incl' => $this->money(array_sum(array_column($invoices, 'total_incl'))),
            'slips_total_excl' => $this->money(array_sum(array_column($slips, 'total_excl'))),
            'slips_total_tax' => $this->money(array_sum(array_column($slips, 'total_tax'))),
            'slips_total_incl' => $this->money(array_sum(array_column($slips, 'total_incl'))),
            'net_base' => $vat['total']['net_base'],
            'net_tax' => $vat['total']['net_tax'],
            'net_total' => $vat['total']['net_total'],
            'series' => array_values(array_map(function ($s) {
                unset($s['min'], $s['max']);

                return $s;
            }, $series)),
            'currencies' => $currencies,
        ];
    }

    /** Checks of the period (BuhocInvoiceReportChecks). */
    public function checks()
    {
        if ($this->checks === null) {
            $checks = new BuhocInvoiceReportChecks($this->module, $this);
            $this->checks = $checks->run();
        }

        return $this->checks;
    }

    /* ------------------------------------------------------------- Helpers */

    /** SQL condition on the shops of the report, for the orders table alias $alias. */
    public function shopWhere($alias)
    {
        return $this->shopIds ? ' AND ' . $alias . '.`id_shop` IN (' . implode(',', $this->shopIds) . ')' : '';
    }

    public function from()
    {
        return $this->from;
    }

    public function to()
    {
        return $this->to;
    }

    public function basis()
    {
        return $this->basis;
    }

    public function idLang()
    {
        return $this->idLang;
    }

    /** Country of the shop, for the zones: PS_SHOP_COUNTRY_ID or the default country. */
    public function shopCountryIso($idShop)
    {
        $idShop = (int) $idShop;
        if (!isset($this->shopCountry[$idShop])) {
            $id = (int) Configuration::get('PS_SHOP_COUNTRY_ID', null, null, $idShop) ?: (int) Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop);
            $this->shopCountry[$idShop] = $id ? strtoupper((string) Country::getIsoById($id)) : '';
        }

        return $this->shopCountry[$idShop];
    }

    /** Customer and invoice address data, without names and tax IDs when personal data is off. */
    private function customerData($idCustomer, $idAddress, $idShop)
    {
        $row = $idAddress ? Db::getInstance()->getRow(
            'SELECT a.`firstname`, a.`lastname`, a.`company`, a.`vat_number`, a.`dni`, a.`address1`, a.`address2`, a.`postcode`, a.`city`, a.`id_country`, a.`id_state`
             FROM `' . _DB_PREFIX_ . 'address` a WHERE a.`id_address` = ' . (int) $idAddress
        ) : [];
        $row = $row ?: [];
        $country = $this->country(isset($row['id_country']) ? (int) $row['id_country'] : 0);
        $vat = isset($row['vat_number']) ? trim((string) $row['vat_number']) : '';
        $dni = isset($row['dni']) ? trim((string) $row['dni']) : '';
        $postcode = isset($row['postcode']) ? trim((string) $row['postcode']) : '';
        $hasVat = (bool) preg_match('/\d/', $vat);
        $company = isset($row['company']) ? trim((string) $row['company']) : '';

        $data = [
            'id_customer' => (int) $idCustomer,
            'customer' => trim((isset($row['firstname']) ? $row['firstname'] : '') . ' ' . (isset($row['lastname']) ? $row['lastname'] : '')),
            'company' => $company,
            'own_company' => $company !== '' && $this->isShopName($company, $idShop),
            'nif' => $vat !== '' ? $vat : $dni,
            'vat_number' => $vat,
            'dni' => $dni,
            'address' => trim((isset($row['address1']) ? $row['address1'] : '') . ' ' . (isset($row['address2']) ? $row['address2'] : '')),
            'postcode' => $postcode,
            'city' => isset($row['city']) ? (string) $row['city'] : '',
            'state' => $this->stateNameById(isset($row['id_state']) ? (int) $row['id_state'] : 0),
            'country_iso' => $country['iso'],
            'country' => $country['name'],
            'zone' => $this->zone($country['iso'], $postcode, $hasVat, $idShop),
            'has_tax_id' => (bool) preg_match('/\d/', $vat . $dni),
            'nif_valid' => BuhocInvoiceReportNif::isValid($vat !== '' ? $vat : $dni, $country['iso']),
        ];
        if (!$this->personal) {
            $data['customer'] = sprintf('#%d', $idCustomer);
            $data['company'] = $data['company'] !== '' ? '*' : '';
            $data['nif'] = '';
            $data['vat_number'] = '';
            $data['dni'] = '';
            $data['address'] = '';
            $data['city'] = '';
        }

        return $data;
    }

    /** Whether a company name is the shop itself, as in the counter sales of a point of sale. */
    private function isShopName($company, $idShop)
    {
        $idShop = (int) $idShop;
        if (!isset($this->ownNames[$idShop])) {
            $names = [(string) Configuration::get('PS_SHOP_NAME', null, null, $idShop)];
            $shop = new Shop($idShop);
            $names[] = (string) $shop->name;
            $this->ownNames[$idShop] = array_filter(array_map(function ($name) {
                return Tools::strtolower(trim($name));
            }, $names));
        }

        return in_array(Tools::strtolower($company), $this->ownNames[$idShop], true);
    }

    private function zone($iso, $postcode, $hasVat, $idShop)
    {
        $shopIso = $this->shopCountryIso($idShop);
        if ($iso === '' || $iso === $shopIso) {
            if ($shopIso === 'ES' && $iso === 'ES') {
                $prefix = substr(preg_replace('/\D/', '', $postcode), 0, 2);
                if ($prefix === '35' || $prefix === '38') {
                    return 'es_canary';
                }
                if ($prefix === '51' || $prefix === '52') {
                    return 'es_ceuta_melilla';
                }
            }

            return 'domestic';
        }
        if (in_array($iso, self::EU, true) && in_array($shopIso, self::EU, true)) {
            return $hasVat ? 'eu_b2b' : 'eu_b2c';
        }

        return 'export';
    }

    private function country($id)
    {
        if (!isset($this->countries[$id])) {
            $this->countries[$id] = ['iso' => '', 'name' => ''];
            if ($id) {
                $this->countries[$id] = [
                    'iso' => strtoupper((string) Country::getIsoById($id)),
                    'name' => (string) Country::getNameById($this->idLang, $id),
                ];
            }
        }

        return $this->countries[$id];
    }

    private function stateNameById($id)
    {
        if (!$id) {
            return '';
        }
        if (!isset($this->states['s' . $id])) {
            $this->states['s' . $id] = (string) State::getNameById($id);
        }

        return $this->states['s' . $id];
    }

    private function stateName($idOrderState)
    {
        if (!isset($this->states['o' . $idOrderState])) {
            $this->states['o' . $idOrderState] = (string) Db::getInstance()->getValue(
                'SELECT `name` FROM `' . _DB_PREFIX_ . 'order_state_lang` WHERE `id_order_state` = ' . (int) $idOrderState . ' AND `id_lang` = ' . (int) $this->idLang
            );
        }

        return $this->states['o' . $idOrderState];
    }

    /** ISO code of a currency, or of the default currency. */
    public function currencyIso($idCurrency = null)
    {
        static $cache = [];
        $id = $idCurrency ?: (int) Configuration::get('PS_CURRENCY_DEFAULT');
        if (!isset($cache[$id])) {
            $currency = new Currency($id);
            $cache[$id] = (string) $currency->iso_code;
        }

        return $cache[$id];
    }

    /** Conversion rate to divide by, 1 for the default currency. */
    private function rate($conversionRate, $idCurrency)
    {
        return (int) $idCurrency === (int) Configuration::get('PS_CURRENCY_DEFAULT') || (float) $conversionRate <= 0 ? 1.0 : (float) $conversionRate;
    }

    public function money($amount)
    {
        $value = round((float) $amount, $this->precision);

        return $value == 0 ? 0.0 : $value;
    }

    /**
     * Series and number inside the series, from the formatted number: the digits that hold the
     * invoice number are replaced by «#» (FA000123 → FA#, FA2026/000123 → FA2026/#).
     *
     * @return array [series, number]
     */
    public static function series($formatted, $number)
    {
        if (preg_match_all('/\d+/', $formatted, $matches, PREG_OFFSET_CAPTURE)) {
            for ($i = count($matches[0]) - 1; $i >= 0; --$i) {
                list($digits, $offset) = $matches[0][$i];
                if ((int) $digits === (int) $number) {
                    return [substr($formatted, 0, $offset) . '#' . substr($formatted, $offset + strlen($digits)), (int) $number];
                }
            }
            // Number of another series (for example a module that numbers each shop): last digits.
            list($digits, $offset) = $matches[0][count($matches[0]) - 1];

            return [substr($formatted, 0, $offset) . '#' . substr($formatted, $offset + strlen($digits)), (int) $digits];
        }

        return [$formatted . '#', (int) $number];
    }

    private static function date($value, $default)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $default;
        }
        $d = DateTime::createFromFormat('Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Dates must be YYYY-MM-DD.');
        }

        return $value;
    }
}
