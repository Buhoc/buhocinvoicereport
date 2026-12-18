<?php
/**
 * Buhoc Invoice Report for Accountants · tools and prompts for the official PrestaShop MCP server.
 *
 * Loaded only by PrestaShop MCP Server (ps_mcp_server, PrestaShop 8.2+ with PHP 8.1), which adds
 * the module name before each name: clients see buhocinvoicereport-invoice_summary, etc.
 * Every tool is read-only. Customer names and tax IDs are sent only when the setting
 * «Customer data for Claude» is on.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */

namespace Buhoc\Module\InvoiceReport\Mcp;

use BuhocInvoiceReportData;
use BuhocInvoiceReportExport;
use Buhocinvoicereport;
use Module;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpPrompt;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpSchema;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpTool;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpToolAnnotations;
use PrestaShop\Module\PsMcpServer\Server\Exceptions\PsMcpToolCallException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class InvoiceTools
{
    private const PERIOD = [
        'date_from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD. Default: first day of the current month.'],
        'date_to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD, included. Default: today.'],
    ];
    private const SHOP = ['type' => ['integer', 'null'], 'description' => 'Multistore only: ID of one shop. Default: all shops.'];
    private const LIMIT = ['type' => 'integer', 'description' => 'Maximum rows to return, 1 to 200.'];

    #[PsMcpTool(
        name: 'invoice_summary',
        title: 'Invoices summary for the accountant',
        description: 'Totals of the issued invoices and credit slips of a period, as the accountant needs them: number of invoices and credit slips, base, VAT and total of each, net VAT by tax rate (invoices minus credit slips), first and last number of each series, and sales by zone (domestic, Canary Islands, Ceuta and Melilla, EU businesses, EU consumers/OSS, outside the EU) and country. Use it for any question about invoiced amounts, VAT to declare or the quarter. Amounts in the default currency. Read-only.',
        annotations: new PsMcpToolAnnotations(title: 'Invoices summary', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        meta: ['category' => 'invoicing']
    )]
    #[PsMcpSchema(properties: self::PERIOD + [
        'basis' => ['type' => 'string', 'enum' => ['invoice', 'order'], 'description' => 'Period by date of the invoice (default, the one that counts for taxes) or of the order.'],
        'shop_id' => self::SHOP,
    ])]
    public function summary(string $date_from = '', string $date_to = '', string $basis = 'invoice', ?int $shop_id = null): array
    {
        return $this->run(function (BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export) {
            $summary = $data->summary();
            $zones = [];
            foreach ($data->byCountry() as $row) {
                $row['zone_label'] = $export->zoneLabel($row['zone']);
                $zones[] = $row;
            }

            return $summary + ['vat_by_rate' => $data->vatSummary(), 'by_zone_and_country' => $zones];
        }, $date_from, $date_to, $basis, $shop_id);
    }

    #[PsMcpTool(
        name: 'invoice_checks',
        title: 'Checks of the invoices',
        description: 'Runs the checks an accountant would do on the invoices of a period: gaps and duplicates in the numbering, invoices dated before the previous number, paid orders without invoice, invoices that do not match their order, VAT breakdowns that do not add up, payments that do not match, credit slips larger than the order or without invoice, companies without tax ID, tax IDs with a wrong format and VAT that does not fit the country of the customer. Each check has a level (error, warning, info), an explanation and the documents found. Read-only.',
        annotations: new PsMcpToolAnnotations(title: 'Checks of the invoices', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        meta: ['category' => 'invoicing']
    )]
    #[PsMcpSchema(properties: self::PERIOD + [
        'include_correct' => ['type' => 'boolean', 'description' => 'Also list the checks without findings. Default: false.'],
        'shop_id' => self::SHOP,
    ])]
    public function checks(string $date_from = '', string $date_to = '', bool $include_correct = false, ?int $shop_id = null): array
    {
        return $this->run(function (BuhocInvoiceReportData $data) use ($include_correct) {
            $checks = $data->checks();
            $counts = \BuhocInvoiceReportChecks::counts($checks);
            if (!$include_correct) {
                $checks = array_values(array_filter($checks, function ($c) {
                    return $c['count'] > 0;
                }));
            }

            return ['period' => $data->period(), 'counts' => $counts, 'checks' => $checks];
        }, $date_from, $date_to, 'invoice', $shop_id);
    }

    #[PsMcpTool(
        name: 'find_invoices',
        title: 'Find invoices',
        description: 'Lists the issued invoices of a period with their number, date, order, country, zone, VAT breakdown by rate, totals, payment method and paid amount. Filter by part of the invoice number or of the order reference, by country ISO code or by minimum total. Read-only.',
        annotations: new PsMcpToolAnnotations(title: 'Find invoices', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        meta: ['category' => 'invoicing']
    )]
    #[PsMcpSchema(properties: self::PERIOD + [
        'search' => ['type' => 'string', 'description' => 'Part of the invoice number or of the order reference.'],
        'country' => ['type' => 'string', 'description' => 'ISO code of the country of the invoice address, for example ES or FR.'],
        'min_total' => ['type' => 'number', 'description' => 'Only invoices with a total with tax of at least this amount.'],
        'limit' => self::LIMIT,
        'shop_id' => self::SHOP,
    ])]
    public function findInvoices(string $date_from = '', string $date_to = '', string $search = '', string $country = '', float $min_total = 0, int $limit = 50, ?int $shop_id = null): array
    {
        return $this->run(function (BuhocInvoiceReportData $data) use ($search, $country, $min_total, $limit) {
            $rows = $this->filter($data->invoices(), $search, $country, $min_total);

            return ['period' => $data->period(), 'found' => count($rows), 'invoices' => array_slice($this->clean($rows), 0, max(1, min(200, $limit)))];
        }, $date_from, $date_to, 'invoice', $shop_id);
    }

    #[PsMcpTool(
        name: 'credit_slips',
        title: 'Credit slips',
        description: 'Lists the credit slips (corrective invoices of refunds) of a period with their number, date, corrected invoice, order, country, VAT breakdown by rate and totals as negative amounts. Read-only.',
        annotations: new PsMcpToolAnnotations(title: 'Credit slips', readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        meta: ['category' => 'invoicing']
    )]
    #[PsMcpSchema(properties: self::PERIOD + [
        'search' => ['type' => 'string', 'description' => 'Part of the credit slip number, of the corrected invoice or of the order reference.'],
        'limit' => self::LIMIT,
        'shop_id' => self::SHOP,
    ])]
    public function creditSlips(string $date_from = '', string $date_to = '', string $search = '', int $limit = 50, ?int $shop_id = null): array
    {
        return $this->run(function (BuhocInvoiceReportData $data) use ($search, $limit) {
            $rows = $data->slips();
            if ($search !== '') {
                $rows = array_values(array_filter($rows, function ($r) use ($search) {
                    return stripos($r['number_formatted'] . ' ' . $r['invoice_number'] . ' ' . $r['reference'], $search) !== false;
                }));
            }

            return ['period' => $data->period(), 'found' => count($rows), 'credit_slips' => array_slice($this->clean($rows), 0, max(1, min(200, $limit)))];
        }, $date_from, $date_to, 'invoice', $shop_id);
    }

    /* ------------------------------------------------------------- Prompts */

    #[PsMcpPrompt(
        name: 'accountant_report',
        title: 'Invoices of the quarter for my accountant',
        description: 'Checks the invoices of the last quarter, explains what must be fixed and writes the email to the accountant with the totals.',
        meta: ['category' => 'invoicing']
    )]
    public function accountantReport(): array
    {
        return [['role' => 'user', 'content' => 'Use the buhocinvoicereport tools for the last full calendar quarter: invoice_summary and invoice_checks. Then write in my language: 1) the totals of the quarter in a short table (invoices, credit slips, net base, net VAT, net total) and the net VAT by rate; 2) the findings of the checks, starting with errors, each one with what it means for the tax return and how to fix it in PrestaShop, and say which ones I should confirm with my accountant; 3) a short email to my accountant that sends the Excel and PDF of the period (I will export them from Orders › Accountant report), gives the key totals and mentions the findings that are not fixed. Never invent figures that the tools did not return.']];
    }

    #[PsMcpPrompt(
        name: 'explain_checks',
        title: 'What is wrong with my invoices',
        description: 'Explains in plain words the errors and warnings found in the invoices of this month and how to fix them.',
        meta: ['category' => 'invoicing']
    )]
    public function explainChecks(): array
    {
        return [['role' => 'user', 'content' => 'Use buhocinvoicereport-invoice_checks for this month and explain each error and warning to me as someone who is not an accountant: what it is, whether it is a real problem, and the steps to fix it in PrestaShop. Order them by importance and use the invoice numbers and order references the tool returns. If everything is correct, say so in one line.']];
    }

    /* ------------------------------------------------------------- Helpers */

    private function run(callable $callback, string $from, string $to, string $basis, ?int $shopId): array
    {
        $module = Module::getInstanceByName('buhocinvoicereport');
        if (!$module instanceof Buhocinvoicereport || !$module->active) {
            throw new PsMcpToolCallException('The Buhoc Invoice Report module is not installed or not enabled.', 503);
        }

        try {
            $data = $module->report($from, $to, $shopId ? [$shopId] : [], $basis, null);

            return $callback($data, new BuhocInvoiceReportExport($module, $data));
        } catch (\InvalidArgumentException $e) {
            throw new PsMcpToolCallException($e->getMessage(), 400, $e);
        } catch (\Throwable $e) {
            throw new PsMcpToolCallException('The report failed: ' . $e->getMessage(), 500, $e);
        }
    }

    private function filter(array $rows, string $search, string $country, float $min): array
    {
        return array_values(array_filter($rows, function ($r) use ($search, $country, $min) {
            if ($search !== '' && stripos($r['number_formatted'] . ' ' . $r['reference'], $search) === false) {
                return false;
            }
            if ($country !== '' && strcasecmp($r['country_iso'], $country) !== 0) {
                return false;
            }

            return $r['total_incl'] >= $min;
        }));
    }

    /** Leaves out internal and empty fields. */
    private function clean(array $rows): array
    {
        return array_map(function ($r) {
            unset($r['id_order_invoice'], $r['conversion_rate'], $r['nif_valid']);
            $r['taxes'] = array_values($r['taxes']);

            return array_filter($r, function ($v) {
                return $v !== '' && $v !== null;
            });
        }, $rows);
    }
}
