<?php
/**
 * Buhoc Invoice Report for Accountants · checks of a period.
 *
 * What an accountant would find wrong: gaps and duplicates in the numbering, dates out of order,
 * orders without invoice, totals that do not match the order or the VAT breakdown, payments that
 * do not match, credit slips larger than their invoice, missing or wrong tax IDs and VAT that does
 * not fit the country of the customer. Read-only.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportChecks
{
    public const LEVEL_ERROR = 'error';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_INFO = 'info';

    /** Most items listed for each check. */
    public const MAX_ITEMS = 200;

    /** Limit of the simplified invoice in Spain (Real Decreto 1619/2012, art. 4). */
    public const SIMPLIFIED_LIMIT = 400;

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
     * @return array[] id, level, title, help, count, items [label, text, id_order]
     */
    public function run()
    {
        $invoices = $this->data->invoices();
        $slips = $this->data->slips();
        $checks = [];

        $checks[] = $this->numberingGaps($invoices);
        $checks[] = $this->duplicates($invoices);
        $checks[] = $this->dateOrder($invoices);
        $checks[] = $this->notInvoiced();
        $checks[] = $this->orderMismatch($invoices);
        $checks[] = $this->breakdown($invoices, false);
        $checks[] = $this->breakdown($invoices, true);
        $checks[] = $this->payments($invoices);
        $checks[] = $this->slipsExceed($slips);
        $checks[] = $this->slipsWithoutInvoice($slips);
        $checks[] = $this->invoiceBeforeOrder($invoices);
        $checks[] = $this->companyWithoutNif($invoices);
        $checks[] = $this->invalidNif($invoices);
        $checks[] = $this->largeWithoutNif($invoices);
        $checks[] = $this->vatByZone($invoices);
        $checks[] = $this->zeroInvoices($invoices);
        $checks[] = $this->currencies($invoices);

        $order = [self::LEVEL_ERROR => 0, self::LEVEL_WARNING => 1, self::LEVEL_INFO => 2];
        $checks = array_values(array_filter($checks));
        usort($checks, function ($a, $b) use ($order) {
            $aEmpty = $a['count'] === 0;
            $bEmpty = $b['count'] === 0;
            if ($aEmpty !== $bEmpty) {
                return $aEmpty ? 1 : -1;
            }

            return $order[$a['level']] - $order[$b['level']];
        });

        return $checks;
    }

    /** Counters by level, only of the checks that found something. */
    public static function counts(array $checks)
    {
        $counts = [self::LEVEL_ERROR => 0, self::LEVEL_WARNING => 0, self::LEVEL_INFO => 0, 'ok' => 0];
        foreach ($checks as $check) {
            if ($check['count'] > 0) {
                ++$counts[$check['level']];
            } else {
                ++$counts['ok'];
            }
        }

        return $counts;
    }

    /* ------------------------------------------------------------ Numbering */

    private function numberingGaps(array $invoices)
    {
        $bySeries = [];
        foreach ($invoices as $row) {
            $bySeries[$row['series']][$row['series_number']] = $row;
        }
        $items = [];
        $count = 0;
        foreach ($bySeries as $series => $rows) {
            ksort($rows);
            $numbers = array_keys($rows);
            $missing = [];
            for ($i = 1; $i < count($numbers); ++$i) {
                for ($n = $numbers[$i - 1] + 1; $n < $numbers[$i]; ++$n) {
                    $missing[] = $n;
                    if (count($missing) > 5000) {
                        break 2;
                    }
                }
            }
            // The first invoice of the period must follow the last one before it.
            $first = reset($rows);
            $previous = $this->previousInSeries($series, $first);
            if ($previous !== null) {
                for ($n = $previous + 1; $n < $first['series_number'] && count($missing) <= 5000; ++$n) {
                    $missing[] = $n;
                }
            }
            $missing = $this->notElsewhere($series, $missing);
            sort($missing);
            foreach (self::ranges($missing) as $range) {
                $count += $range[1] - $range[0] + 1;
                $from = str_replace('#', self::pad($range[0], $first), $series);
                $to = str_replace('#', self::pad($range[1], $first), $series);
                $items[] = [
                    'label' => $range[0] === $range[1] ? $from : $from . ' – ' . $to,
                    'text' => $range[0] === $range[1]
                        ? $this->module->t('This number is missing.')
                        : sprintf($this->module->t('%d numbers are missing.'), $range[1] - $range[0] + 1),
                    'id_order' => 0,
                ];
            }
        }

        return $this->check(
            'numbering_gaps',
            self::LEVEL_ERROR,
            $this->module->t('Gaps in the numbering'),
            $this->module->t('Invoice numbers must follow each other without gaps in each series. A missing number has to be explained to the tax office: an invoice deleted from the database, a number reserved by a module or a test.'),
            $items,
            $count
        );
    }

    /**
     * Number of the last invoice of the same series issued before the period, or null.
     */
    private function previousInSeries($series, array $first)
    {
        if (Configuration::get('PS_INVOICE_RESET') && (int) $first['series_number'] === 1) {
            return null;
        }
        $rows = Db::getInstance()->executeS(
            'SELECT oi.`id_order_invoice`, o.`id_shop`
             FROM `' . _DB_PREFIX_ . 'order_invoice` oi
             INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = oi.`id_order`
             WHERE oi.`number` > 0 AND oi.`date_add` < "' . pSQL($this->data->from()) . ' 00:00:00"
             ORDER BY oi.`date_add` DESC, oi.`number` DESC
             LIMIT 50'
        ) ?: [];
        foreach ($rows as $row) {
            $invoice = new OrderInvoice((int) $row['id_order_invoice']);
            $formatted = (string) $invoice->getInvoiceNumberFormatted($this->data->idLang(), (int) $row['id_shop']);
            list($s, $n) = BuhocInvoiceReportData::series($formatted, (int) $invoice->number);
            if (Configuration::get('PS_INVOICE_RESET')) {
                $s .= ' · ' . substr($invoice->date_add, 0, 4);
            }
            if ($s === $series) {
                return $n < $first['series_number'] ? $n : null;
            }
        }

        return null;
    }

    /**
     * Missing numbers that do exist, in another shop or outside the period, are not gaps.
     */
    private function notElsewhere($series, array $missing)
    {
        if (!$missing) {
            return [];
        }
        $found = [];
        foreach (array_chunk($missing, 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT oi.`id_order_invoice`, oi.`number`, o.`id_shop`
                 FROM `' . _DB_PREFIX_ . 'order_invoice` oi
                 INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = oi.`id_order`
                 WHERE oi.`number` IN (' . implode(',', array_map('intval', $chunk)) . ')'
            ) ?: [];
            foreach ($rows as $row) {
                $invoice = new OrderInvoice((int) $row['id_order_invoice']);
                $formatted = (string) $invoice->getInvoiceNumberFormatted($this->data->idLang(), (int) $row['id_shop']);
                list($s, $n) = BuhocInvoiceReportData::series($formatted, (int) $invoice->number);
                if (Configuration::get('PS_INVOICE_RESET')) {
                    $s .= ' · ' . substr($invoice->date_add, 0, 4);
                }
                if ($s === $series) {
                    $found[$n] = true;
                }
            }
        }

        return array_values(array_filter($missing, function ($n) use ($found) {
            return !isset($found[$n]);
        }));
    }

    private function duplicates(array $invoices)
    {
        $seen = [];
        foreach ($invoices as $row) {
            $seen[$row['number_formatted']][] = $row;
        }
        $items = [];
        foreach ($seen as $number => $rows) {
            if (count($rows) > 1) {
                foreach ($rows as $row) {
                    $items[] = ['label' => $number, 'text' => sprintf($this->module->t('Order %1$s, %2$s'), $row['reference'], self::show($row['date'])), 'id_order' => $row['id_order']];
                }
            }
        }

        return $this->check(
            'duplicates',
            self::LEVEL_ERROR,
            $this->module->t('Duplicate invoice numbers'),
            $this->module->t('Two invoices cannot have the same number. It usually happens when two shops share the prefix but number separately.'),
            $items
        );
    }

    private function dateOrder(array $invoices)
    {
        $bySeries = [];
        foreach ($invoices as $row) {
            $bySeries[$row['series']][$row['series_number']] = $row;
        }
        $items = [];
        foreach ($bySeries as $rows) {
            ksort($rows);
            $previous = null;
            foreach ($rows as $row) {
                if ($previous && self::day($row['date']) < self::day($previous['date'])) {
                    $items[] = [
                        'label' => $row['number_formatted'],
                        'text' => sprintf($this->module->t('Dated %1$s, before %2$s of %3$s.'), self::show($row['date']), $previous['number_formatted'], self::show($previous['date'])),
                        'id_order' => $row['id_order'],
                    ];
                }
                $previous = $row;
            }
        }

        return $this->check(
            'date_order',
            self::LEVEL_ERROR,
            $this->module->t('Invoices dated before the previous number'),
            $this->module->t('In each series, a higher number cannot have an earlier date.'),
            $items
        );
    }

    /* --------------------------------------------------------------- Orders */

    private function notInvoiced()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT o.`id_order`, o.`reference`, o.`date_add`, o.`total_paid_tax_incl`, osl.`name` AS state
             FROM `' . _DB_PREFIX_ . 'orders` o
             INNER JOIN `' . _DB_PREFIX_ . 'order_state` os ON os.`id_order_state` = o.`current_state`
             LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON osl.`id_order_state` = os.`id_order_state` AND osl.`id_lang` = ' . (int) $this->data->idLang() . '
             WHERE (os.`invoice` = 1 OR os.`paid` = 1)
               AND o.`date_add` BETWEEN "' . pSQL($this->data->from()) . ' 00:00:00" AND "' . pSQL($this->data->to()) . ' 23:59:59"'
            . $this->data->shopWhere('o') . '
               AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_invoice` oi WHERE oi.`id_order` = o.`id_order` AND oi.`number` > 0)
             ORDER BY o.`date_add`
             LIMIT 1000'
        ) ?: [];
        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'label' => $row['reference'],
                'text' => sprintf($this->module->t('%1$s, state «%2$s», %3$s with tax'), self::show($row['date_add']), $row['state'], self::amount($row['total_paid_tax_incl'])),
                'id_order' => (int) $row['id_order'],
            ];
        }

        return $this->check(
            'not_invoiced',
            self::LEVEL_WARNING,
            $this->module->t('Paid or invoiceable orders without invoice'),
            $this->module->t('Orders of the period in a state that generates the invoice, or paid, that have no invoice number. Generate the invoice from the order, or check the states in Shop Parameters › Order Settings › Statuses.'),
            $items
        );
    }

    private function orderMismatch(array $invoices)
    {
        $byOrder = [];
        foreach ($invoices as $row) {
            $byOrder[$row['id_order']][] = $row;
        }
        $counts = $this->invoicesPerOrder(array_keys($byOrder));
        $items = [];
        foreach ($byOrder as $idOrder => $rows) {
            if ((isset($counts[$idOrder]) ? $counts[$idOrder] : 1) !== 1) {
                continue;
            }
            $row = $rows[0];
            $diff = round($row['total_incl'] - $row['order_total_incl'], 2);
            if (abs($diff) > 0.01) {
                $items[] = [
                    'label' => $row['number_formatted'],
                    'text' => sprintf($this->module->t('Invoice %1$s, order %2$s %3$s: difference %4$s.'), self::amount($row['total_incl']), $row['reference'], self::amount($row['order_total_incl']), self::amount($diff)),
                    'id_order' => $row['id_order'],
                ];
            }
        }

        return $this->check(
            'order_mismatch',
            self::LEVEL_WARNING,
            $this->module->t('Invoices that do not match their order'),
            $this->module->t('The total of the invoice is not the total of the order. It happens when the order is edited after the invoice is issued: the invoice is not regenerated with the new amounts.'),
            $items
        );
    }

    /** Number of invoices of each order, in or out of the period. */
    private function invoicesPerOrder(array $orderIds)
    {
        $counts = [];
        foreach (array_chunk(array_map('intval', $orderIds), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT `id_order`, COUNT(*) AS n FROM `' . _DB_PREFIX_ . 'order_invoice`
                 WHERE `number` > 0 AND `id_order` IN (' . implode(',', $chunk) . ') GROUP BY `id_order`'
            ) ?: [];
            foreach ($rows as $row) {
                $counts[(int) $row['id_order']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    /**
     * VAT breakdown against the total of the invoice. Up to 5 cents is rounding (info); more is
     * a breakdown that does not match (warning).
     */
    private function breakdown(array $invoices, $rounding)
    {
        $items = [];
        foreach ($invoices as $row) {
            $base = 0.0;
            $tax = 0.0;
            foreach ($row['taxes'] as $t) {
                $base += $t['base'];
                $tax += $t['tax'];
            }
            $diffBase = round($base - $row['total_excl'], 2);
            $diffTotal = round($base + $tax - $row['total_incl'], 2);
            $diff = max(abs($diffBase), abs($diffTotal));
            if ($diff <= 0.009 || ($rounding ? $diff > 0.05 : $diff <= 0.05)) {
                continue;
            }
            $items[] = [
                'label' => $row['number_formatted'],
                'text' => sprintf($this->module->t('Breakdown: base %1$s and total %2$s. Invoice: base %3$s and total %4$s.'), self::amount($base), self::amount($base + $tax), self::amount($row['total_excl']), self::amount($row['total_incl'])),
                'id_order' => $row['id_order'],
            ];
        }

        return $rounding
            ? $this->check(
                'breakdown_rounding',
                self::LEVEL_INFO,
                $this->module->t('Rounding differences in the VAT breakdown'),
                $this->module->t('Bases and taxes by rate add up to the total with a difference of a few cents. It comes from rounding each line; the accountant may ask about it.'),
                $items
            )
            : $this->check(
                'breakdown_mismatch',
                self::LEVEL_WARNING,
                $this->module->t('VAT breakdown that does not match the total'),
                $this->module->t('Bases and taxes by rate do not add up to the total of the invoice by more than 5 cents. Check the taxes of the products and the carrier of those orders.'),
                $items
            );
    }

    private function payments(array $invoices)
    {
        $paidStates = [];
        $ids = array_unique(array_column($invoices, 'id_order'));
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT o.`id_order` FROM `' . _DB_PREFIX_ . 'orders` o
                 INNER JOIN `' . _DB_PREFIX_ . 'order_state` os ON os.`id_order_state` = o.`current_state`
                 WHERE os.`paid` = 1 AND o.`id_order` IN (' . implode(',', $chunk) . ')'
            ) ?: [];
            foreach ($rows as $row) {
                $paidStates[(int) $row['id_order']] = true;
            }
        }
        $items = [];
        foreach ($invoices as $row) {
            if (!isset($paidStates[$row['id_order']]) || $row['total_incl'] <= 0) {
                continue;
            }
            $diff = round($row['paid'] - $row['total_incl'], 2);
            if (abs($diff) > 0.01) {
                $items[] = [
                    'label' => $row['number_formatted'],
                    'text' => $row['paid'] == 0
                        ? sprintf($this->module->t('Paid order, but no payment is linked to the invoice (%s).'), $row['payment'])
                        : sprintf($this->module->t('Payments %1$s for an invoice of %2$s: difference %3$s.'), self::amount($row['paid']), self::amount($row['total_incl']), self::amount($diff)),
                    'id_order' => $row['id_order'],
                ];
            }
        }

        return $this->check(
            'payments',
            self::LEVEL_WARNING,
            $this->module->t('Payments that do not match the invoice'),
            $this->module->t('Orders in a paid state whose payments, as recorded in the order, do not add up to the total of the invoice. Compare them with the bank or the payment gateway.'),
            $items
        );
    }

    /* --------------------------------------------------------- Credit slips */

    private function slipsExceed(array $slips)
    {
        $byOrder = [];
        foreach ($slips as $row) {
            $byOrder[$row['id_order']][] = $row;
        }
        $totals = [];
        foreach (array_chunk(array_map('intval', array_keys($byOrder)), 500) as $chunk) {
            $rows = Db::getInstance()->executeS(
                'SELECT os.`id_order`, SUM(os.`total_products_tax_incl` + os.`total_shipping_tax_incl`) AS refunded, o.`total_paid_tax_incl` AS total
                 FROM `' . _DB_PREFIX_ . 'order_slip` os
                 INNER JOIN `' . _DB_PREFIX_ . 'orders` o ON o.`id_order` = os.`id_order`
                 WHERE os.`id_order` IN (' . implode(',', $chunk) . ') GROUP BY os.`id_order`, o.`total_paid_tax_incl`'
            ) ?: [];
            foreach ($rows as $row) {
                $totals[(int) $row['id_order']] = $row;
            }
        }
        $items = [];
        foreach ($byOrder as $idOrder => $rows) {
            if (!isset($totals[$idOrder])) {
                continue;
            }
            $refunded = (float) $totals[$idOrder]['refunded'];
            $total = (float) $totals[$idOrder]['total'];
            if ($refunded - $total > 0.01) {
                $items[] = [
                    'label' => $rows[0]['reference'],
                    'text' => sprintf($this->module->t('Refunded %1$s of an order of %2$s.'), self::amount($refunded), self::amount($total)),
                    'id_order' => $idOrder,
                ];
            }
        }

        return $this->check(
            'slips_exceed',
            self::LEVEL_WARNING,
            $this->module->t('Credit slips larger than the order'),
            $this->module->t('All the credit slips of the order add up to more than what was invoiced (amounts in the currency of the order).'),
            $items
        );
    }

    private function slipsWithoutInvoice(array $slips)
    {
        $items = [];
        foreach ($slips as $row) {
            if ($row['invoice_number'] === '') {
                $items[] = ['label' => $row['number_formatted'], 'text' => sprintf($this->module->t('Order %s has no invoice.'), $row['reference']), 'id_order' => $row['id_order']];
            }
        }

        return $this->check(
            'slips_without_invoice',
            self::LEVEL_WARNING,
            $this->module->t('Credit slips without invoice'),
            $this->module->t('A credit slip corrects an invoice. If the order has none, the credit slip does not correct anything for the accountant.'),
            $items
        );
    }

    /* ------------------------------------------------------------ Customers */

    private function invoiceBeforeOrder(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            if (self::day($row['date']) < self::day($row['order_date'])) {
                $items[] = ['label' => $row['number_formatted'], 'text' => sprintf($this->module->t('Invoice of %1$s for an order of %2$s.'), self::show($row['date']), self::show($row['order_date'])), 'id_order' => $row['id_order']];
            }
        }

        return $this->check(
            'invoice_before_order',
            self::LEVEL_WARNING,
            $this->module->t('Invoices dated before their order'),
            $this->module->t('Usually an invoice date changed by hand or by a module.'),
            $items
        );
    }

    private function companyWithoutNif(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            // A point of sale bills counter sales to the shop itself: a simplified invoice, not a business customer.
            if ($row['company'] !== '' && !$row['has_tax_id'] && !$row['own_company']) {
                $items[] = ['label' => $row['number_formatted'], 'text' => $this->data->personal() ? $row['company'] : sprintf($this->module->t('Customer %s'), $row['customer']), 'id_order' => $row['id_order']];
            }
        }

        return $this->check(
            'company_without_nif',
            self::LEVEL_WARNING,
            $this->module->t('Companies without tax ID'),
            $this->module->t('The invoice address has a company name but no VAT number or tax ID. An invoice to a business must show its tax ID.'),
            $items
        );
    }

    private function invalidNif(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            if ($row['nif_valid'] === false) {
                $items[] = [
                    'label' => $row['number_formatted'],
                    'text' => $this->data->personal()
                        ? sprintf($this->module->t('%1$s (%2$s)'), $row['nif'], $row['country'])
                        : sprintf($this->module->t('Customer %1$s (%2$s)'), $row['customer'], $row['country']),
                    'id_order' => $row['id_order'],
                ];
            }
        }

        return $this->check(
            'invalid_nif',
            self::LEVEL_WARNING,
            $this->module->t('Tax IDs with a wrong format'),
            $this->module->t('The control letter of a Spanish NIF, NIE or CIF does not match, or the VAT number does not have the format of its EU country. Correct the address of the customer and issue a corrective invoice if needed.'),
            $items
        );
    }

    private function largeWithoutNif(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            if ($this->data->shopCountryIso($row['id_shop']) !== 'ES' || $row['has_tax_id'] || $row['total_incl'] <= self::SIMPLIFIED_LIMIT || $row['zone'] === 'export' || strpos($row['zone'], 'eu_') === 0) {
                continue;
            }
            $items[] = ['label' => $row['number_formatted'], 'text' => sprintf($this->module->t('%1$s with tax, customer %2$s'), self::amount($row['total_incl']), $row['customer']), 'id_order' => $row['id_order']];
        }

        return $this->check(
            'large_without_nif',
            self::LEVEL_INFO,
            $this->module->t('Invoices over 400 € without tax ID'),
            $this->module->t('Not an error for consumers. If any of these customers is a business or a self-employed professional, the invoice must show their tax ID.'),
            $items
        );
    }

    private function vatByZone(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            $text = '';
            if ($row['zone'] === 'eu_b2b' && $row['total_tax'] > 0) {
                $text = $this->module->t('EU business with VAT number, charged with VAT. If the number is valid in VIES, the sale may be exempt (reverse charge).');
            } elseif ($row['zone'] === 'eu_b2c' && $row['total_tax'] == 0 && $row['total_incl'] > 0) {
                $text = $this->module->t('EU consumer without VAT. Sales to EU consumers carry VAT, of the shop country or of the customer (OSS).');
            } elseif ($row['zone'] === 'export' && $row['total_tax'] > 0) {
                $text = $this->module->t('Customer outside the EU, charged with VAT. Exports are usually exempt.');
            } elseif (($row['zone'] === 'es_canary' || $row['zone'] === 'es_ceuta_melilla') && $row['total_tax'] > 0) {
                $text = $this->module->t('Canary Islands, Ceuta or Melilla, charged with Spanish VAT. These territories are outside the VAT area.');
            }
            if ($text !== '') {
                $items[] = ['label' => $row['number_formatted'], 'text' => $row['country'] . ': ' . $text, 'id_order' => $row['id_order']];
            }
        }

        return $this->check(
            'vat_by_zone',
            self::LEVEL_WARNING,
            $this->module->t('VAT that does not fit the country of the customer'),
            $this->module->t('Review them with the accountant: they depend on the tax rules configured in International › Taxes and on whether the customer is a business.'),
            $items
        );
    }

    private function zeroInvoices(array $invoices)
    {
        $items = [];
        foreach ($invoices as $row) {
            if ($row['total_incl'] == 0) {
                $items[] = ['label' => $row['number_formatted'], 'text' => sprintf($this->module->t('Order %s'), $row['reference']), 'id_order' => $row['id_order']];
            }
        }

        return $this->check(
            'zero_invoices',
            self::LEVEL_INFO,
            $this->module->t('Invoices for 0'),
            $this->module->t('Gifts, full discounts or replacement orders. They count in the numbering.'),
            $items
        );
    }

    private function currencies(array $invoices)
    {
        $default = $this->data->currencyIso();
        $items = [];
        foreach ($invoices as $row) {
            if ($row['currency'] !== $default) {
                $items[] = [
                    'label' => $row['number_formatted'],
                    'text' => sprintf($this->module->t('%1$s %2$s at %3$s'), number_format($row['total_incl_currency'], 2, ',', '.'), $row['currency'], rtrim(rtrim(number_format($row['conversion_rate'], 6, ',', ''), '0'), ',')),
                    'id_order' => $row['id_order'],
                ];
            }
        }

        return $this->check(
            'currencies',
            self::LEVEL_INFO,
            $this->module->t('Invoices in another currency'),
            sprintf($this->module->t('Converted to %s with the exchange rate saved in each order.'), $default),
            $items
        );
    }

    /* -------------------------------------------------------------- Helpers */

    private function check($id, $level, $title, $help, array $items, $count = null)
    {
        return [
            'id' => $id,
            'level' => $level,
            'title' => $title,
            'help' => $help,
            'count' => $count === null ? count($items) : (int) $count,
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'more' => max(0, count($items) - self::MAX_ITEMS),
        ];
    }

    /** Consecutive numbers as [first, last] ranges. */
    public static function ranges(array $numbers)
    {
        $ranges = [];
        foreach ($numbers as $n) {
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] === $n - 1) {
                $ranges[$last][1] = $n;
            } else {
                $ranges[] = [$n, $n];
            }
        }

        return $ranges;
    }

    /** Number with the same zero padding as an invoice of the series. */
    private static function pad($n, array $sample)
    {
        if (preg_match('/0*' . (int) $sample['series_number'] . '/', $sample['number_formatted'], $m)) {
            return str_pad((string) $n, strlen($m[0]), '0', STR_PAD_LEFT);
        }

        return (string) $n;
    }

    private static function day($datetime)
    {
        return substr((string) $datetime, 0, 10);
    }

    /** Date for the texts, in the format of the employee's language. */
    private static function show($datetime)
    {
        $day = substr((string) $datetime, 0, 10);

        return $day ? Tools::displayDate($day) : '';
    }

    private static function amount($value)
    {
        return number_format((float) $value, 2, ',', '.');
    }
}
