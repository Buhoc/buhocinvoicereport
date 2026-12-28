<?php
/**
 * Buhoc Invoice Report for Accountants · page of the report (Orders › Accountant report).
 *
 * Filters by period, shops and date basis; shows the reports in tabs; exports them to CSV, Excel
 * and PDF; explains the checks with Claude and keeps the settings. Who can open it is decided by
 * the permissions of the employee profile on this tab.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class AdminBuhocInvoiceReportController extends ModuleAdminController
{
    /** Rows of the long tables shown in the page. The files always have every row. */
    public const PAGE_ROWS = 300;

    /** @var Buhocinvoicereport */
    public $module;

    private $messages = [];

    public function __construct()
    {
        $this->bootstrap = true;
        parent::__construct();
        $this->meta_title = $this->module->t('Accountant report');
    }

    public function setMedia($isNewTheme = false)
    {
        parent::setMedia($isNewTheme);
        $suffix = version_compare(_PS_VERSION_, '8.0.0', '>=') ? '?v=' . $this->module->version : '';
        $this->addCSS($this->module->getPathUri() . 'views/css/admin.css' . $suffix);
        $this->addJS($this->module->getPathUri() . 'views/js/admin.js' . $suffix);
    }

    /* ------------------------------------------------------------- Actions */

    public function postProcess()
    {
        if (Tools::getValue('export')) {
            $this->export((string) Tools::getValue('export'));
        }
        if (Tools::isSubmit('submitBuhocinvrepSettings')) {
            $this->saveSettings();
        }

        return parent::postProcess();
    }

    private function export($format)
    {
        if (!$this->access('view')) {
            $this->errors[] = $this->module->t('You do not have permission to export the report.');

            return;
        }
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');
        $filters = $this->filters();
        try {
            $data = $this->module->report($filters['from'], $filters['to'], $filters['shops'], $filters['basis'], true);
            $export = new BuhocInvoiceReportExport($this->module, $data);
            $report = (string) Tools::getValue('report', 'invoices');
            if ($format === 'csv') {
                if (!in_array($report, BuhocInvoiceReportExport::REPORTS, true)) {
                    $report = 'invoices';
                }
                $table = $export->table($report);
                $content = $export->csv($report);
                $name = $export->fileName($table['file']) . '.csv';
                $type = 'text/csv; charset=UTF-8';
            } elseif ($format === 'xlsx') {
                $report = 'all';
                $content = $export->xlsx((bool) Tools::getValue('lines', Configuration::getGlobalValue('BUHOCINVREP_LINES')));
                $name = $export->fileName() . '.xlsx';
                $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } elseif ($format === 'pdf') {
                $report = 'all';
                $content = $export->pdf();
                $name = $export->fileName() . '.pdf';
                $type = 'application/pdf';
            } else {
                return;
            }
            $this->log($format, $report, $filters, count($data->invoices()));
        } catch (Throwable $e) {
            $this->errors[] = $this->module->t('The report could not be generated:') . ' ' . $e->getMessage();

            return;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        echo $content;
        exit;
    }

    /** Who exported what. The files are not kept on the server. */
    private function log($format, $report, array $filters, $invoices)
    {
        $employee = $this->context->employee;
        Db::getInstance()->insert('buhocinvrep_log', [
            'id_employee' => (int) $employee->id,
            'employee' => pSQL(trim($employee->firstname . ' ' . $employee->lastname)),
            'format' => pSQL($format),
            'report' => pSQL($report),
            'date_from' => pSQL($filters['from']),
            'date_to' => pSQL($filters['to']),
            'shops' => pSQL(implode(',', $filters['shops'])),
            'invoices' => (int) $invoices,
            'date_add' => date('Y-m-d H:i:s'),
        ]);
    }

    private function saveSettings()
    {
        if (!$this->access('edit')) {
            $this->errors[] = $this->module->t('You do not have permission to change the settings.');

            return;
        }
        // Keys first: a wrong key stops the save, so nothing is half saved.
        $keys = [];
        foreach (BuhocInvoiceReportAi::PROVIDERS as $provider => $info) {
            $field = $info['key_config'];
            $key = trim((string) Tools::getValue($field));
            if (Tools::getValue('delete_key_' . $provider)) {
                $keys[$provider] = '';
            } elseif ($key !== '' && strpos($key, '…') === false) {
                if (!BuhocInvoiceReportKeyring::looksValid($provider, $key)) {
                    $this->errors[] = $provider === 'openai'
                        ? $this->module->t('That does not look like an OpenAI API key. It starts with sk- (and not with sk-ant-, which is a Claude key).')
                        : $this->module->t('That does not look like a Claude API key. It starts with sk-ant-.');

                    return;
                }
                $keys[$provider] = $key;
            }
        }
        $store = new BuhocInvoiceReportKeys($this->module);
        foreach ($keys as $provider => $key) {
            $result = $store->save($provider, $key, $this->context->employee);
            if ($result === 'not_encrypted') {
                $this->errors[] = $this->module->t('The API key has not been saved: this server cannot encrypt it. Ask your hosting provider to enable the OpenSSL extension of PHP.');

                return;
            }
            if ($result === 'not_notified') {
                $this->warnings[] = $this->module->t('The API key has been changed, but the notice could not be emailed. Check the email settings of the shop.');
            }
        }
        foreach (BuhocInvoiceReportAi::PROVIDERS as $provider => $info) {
            $model = (string) Tools::getValue($info['model_config']);
            if (isset($info['models'][$model])) {
                Configuration::updateGlobalValue($info['model_config'], $model);
            }
        }
        $provider = (string) Tools::getValue('BUHOCINVREP_AI_PROVIDER');
        if (isset(BuhocInvoiceReportAi::PROVIDERS[$provider])) {
            Configuration::updateGlobalValue('BUHOCINVREP_AI_PROVIDER', $provider);
        }
        Configuration::updateGlobalValue('BUHOCINVREP_AI_BUDGET', (string) max(0, (float) str_replace(',', '.', (string) Tools::getValue('BUHOCINVREP_AI_BUDGET'))));
        Configuration::updateGlobalValue('BUHOCINVREP_PERSONAL', (int) (bool) Tools::getValue('BUHOCINVREP_PERSONAL'));
        Configuration::updateGlobalValue('BUHOCINVREP_LINES', (int) (bool) Tools::getValue('BUHOCINVREP_LINES'));
        if (Tools::getValue('register_mcp')) {
            $this->module->refreshMcp();
        }
        $this->confirmations[] = $this->module->t('Settings saved.');
    }

    /** Explanation of the checks with Claude or ChatGPT (POST, JSON). */
    public function ajaxProcessExplain()
    {
        header('Content-Type: application/json; charset=UTF-8');
        // Each explanation is charged to the API key of the shop.
        if (!$this->access('edit')) {
            exit(json_encode(['ok' => false, 'error' => $this->module->t('You do not have permission to use the AI.')]));
        }
        @set_time_limit(300);
        try {
            $filters = $this->filters();
            $data = $this->module->report($filters['from'], $filters['to'], $filters['shops'], $filters['basis'], null);
            $ai = new BuhocInvoiceReportAi($this->module);
            $result = $ai->explain($data, new BuhocInvoiceReportExport($this->module, $data));
            exit(json_encode(['ok' => true, 'result' => $result, 'usage' => $ai->monthUsage()], JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            exit(json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE));
        }
    }

    /* ---------------------------------------------------------------- Page */

    public function initContent()
    {
        parent::initContent();
        @set_time_limit(300);
        $filters = $this->filters();
        $view = [
            'logo' => $this->module->getPathUri() . 'logo.png',
            'shop' => Configuration::get('PS_SHOP_NAME'),
            'version' => $this->module->version,
            'pie' => $this->module->buhocFooter(),
            'action' => $this->context->link->getAdminLink('AdminBuhocInvoiceReport', false),
            'token' => Tools::getAdminTokenLite('AdminBuhocInvoiceReport'),
            'ajax_url' => $this->context->link->getAdminLink('AdminBuhocInvoiceReport') . '&ajax=1&action=explain',
            'filters' => $filters,
            'presets' => $this->presets(),
            'shops' => array_map(function ($shop) use ($filters) {
                return $shop + ['checked' => in_array($shop['id'], $filters['selected'], true)];
            }, $this->allowedShops()),
            'multishop' => count($this->allowedShops()) > 1,
            'can_edit' => $this->access('edit'),
            'guide_url' => Buhocinvoicereport::GUIDE_URL,
            'error' => '',
            'report' => null,
        ];
        try {
            $data = $this->module->report($filters['from'], $filters['to'], $filters['shops'], $filters['basis'], true);
            $view['report'] = $this->reportView($data);
        } catch (Throwable $e) {
            $view['error'] = $e->getMessage();
        }
        $view['ai'] = $this->aiView();
        $view['mcp'] = $this->module->mcpStatus();
        $view['tools'] = Buhocinvoicereport::TOOLS;
        $view['prompts'] = Buhocinvoicereport::PROMPTS;
        $view['history'] = $this->history();
        $view['lines_default'] = (bool) Configuration::getGlobalValue('BUHOCINVREP_LINES');
        $view['personal'] = (bool) Configuration::getGlobalValue('BUHOCINVREP_PERSONAL');

        $this->context->smarty->assign(['bir' => $view]);
        $this->content = $this->context->smarty->fetch(_PS_MODULE_DIR_ . 'buhocinvoicereport/views/templates/admin/report.tpl');
        $this->context->smarty->assign('content', $this->content);
    }

    /** Period, shops and date basis from the request, within what the employee can see. */
    private function filters()
    {
        $presets = $this->presets();
        $preset = (string) Tools::getValue('preset');
        $from = (string) Tools::getValue('from');
        $to = (string) Tools::getValue('to');
        if (isset($presets[$preset])) {
            $from = $presets[$preset]['from'];
            $to = $presets[$preset]['to'];
        }
        if (!Validate::isDateFormat($from) || !Validate::isDateFormat($to)) {
            $from = $presets['this_month']['from'];
            $to = $presets['this_month']['to'];
            $preset = 'this_month';
        }
        if ($from > $to) {
            list($from, $to) = [$to, $from];
        }
        $allowed = array_column($this->allowedShops(), 'id');
        $shops = array_map('intval', (array) Tools::getValue('shops', []));
        $shops = array_values(array_intersect($shops, $allowed));
        if (!$shops) {
            $context = Shop::isFeatureActive() ? array_map('intval', Shop::getContextListShopID()) : $allowed;
            $shops = array_values(array_intersect($context, $allowed)) ?: $allowed;
        }
        if (count($shops) === count($allowed) && count($allowed) > 1 && count(Shop::getShops(false)) === count($allowed)) {
            $all = true;
        } else {
            $all = false;
        }

        return [
            'from' => $from,
            'to' => $to,
            'preset' => isset($presets[$preset]) ? $preset : '',
            'shops' => $all ? [] : $shops,
            'selected' => $shops,
            'basis' => Tools::getValue('basis') === 'order' ? 'order' : 'invoice',
            'tab' => preg_replace('/[^a-z_]/', '', (string) Tools::getValue('tab', 'summary')),
        ];
    }

    private function presets()
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $now = new DateTime('today');
        $q = (int) ceil((int) $now->format('n') / 3);
        $y = (int) $now->format('Y');
        $qStart = function ($year, $quarter) {
            return sprintf('%04d-%02d-01', $year, ($quarter - 1) * 3 + 1);
        };
        $qEnd = function ($year, $quarter) {
            return (new DateTime(sprintf('%04d-%02d-01', $year, $quarter * 3)))->format('Y-m-t');
        };
        $prevQ = $q === 1 ? 4 : $q - 1;
        $prevQY = $q === 1 ? $y - 1 : $y;
        $lastMonth = (new DateTime('first day of last month'));

        return [
            'this_month' => ['label' => $t('This month'), 'from' => $now->format('Y-m-01'), 'to' => $now->format('Y-m-t')],
            'last_month' => ['label' => $t('Last month'), 'from' => $lastMonth->format('Y-m-01'), 'to' => $lastMonth->format('Y-m-t')],
            'this_quarter' => ['label' => sprintf($t('Quarter %d'), $q) . ' ' . $y, 'from' => $qStart($y, $q), 'to' => $qEnd($y, $q)],
            'last_quarter' => ['label' => sprintf($t('Quarter %d'), $prevQ) . ' ' . $prevQY, 'from' => $qStart($prevQY, $prevQ), 'to' => $qEnd($prevQY, $prevQ)],
            'this_year' => ['label' => sprintf($t('Year %d'), $y), 'from' => $y . '-01-01', 'to' => $y . '-12-31'],
            'last_year' => ['label' => sprintf($t('Year %d'), $y - 1), 'from' => ($y - 1) . '-01-01', 'to' => ($y - 1) . '-12-31'],
        ];
    }

    /** Shops the employee can see. */
    private function allowedShops()
    {
        static $shops = null;
        if ($shops !== null) {
            return $shops;
        }
        $employee = $this->context->employee;
        $ids = method_exists($employee, 'getAssociatedShops') ? array_map('intval', $employee->getAssociatedShops()) : [];
        $shops = [];
        foreach (Shop::getShops(false) as $shop) {
            $id = (int) $shop['id_shop'];
            if (!$ids || in_array($id, $ids, true) || $employee->isSuperAdmin()) {
                $shops[] = ['id' => $id, 'name' => $shop['name']];
            }
        }

        return $shops;
    }

    /* -------------------------------------------------------------- Views */

    private function reportView(BuhocInvoiceReportData $data)
    {
        $export = new BuhocInvoiceReportExport($this->module, $data);
        $summary = $data->summary();
        $checks = $data->checks();
        $counts = BuhocInvoiceReportChecks::counts($checks);
        $levels = $export->levelLabels();

        $checksView = [];
        foreach ($checks as $check) {
            $items = [];
            foreach ($check['items'] as $item) {
                $items[] = $item + ['url' => $item['id_order'] ? $this->orderUrl($item['id_order']) : ''];
            }
            $checksView[] = [
                'id' => $check['id'],
                'level' => $check['count'] ? $check['level'] : 'ok',
                'level_label' => $check['count'] ? $levels[$check['level']] : $levels['ok'],
                'title' => $check['title'],
                'help' => $check['help'],
                'count' => $check['count'],
                'items' => $items,
                'more' => $check['more'],
            ];
        }

        $vat = $export->table('vat');
        $tabs = [
            'invoices' => $this->tableView($this->invoiceTable($data, $export), 'invoices'),
            'slips' => $this->tableView($this->slipTable($data, $export), 'slips'),
            'countries' => $this->tableView($export->table('countries'), 'countries'),
        ];
        if (Configuration::getGlobalValue('BUHOCINVREP_LINES')) {
            $tabs['lines'] = $this->tableView($export->table('lines'), 'lines');
        }

        return [
            'period_label' => sprintf($this->module->t('From %1$s to %2$s'), Tools::displayDate($data->from()), Tools::displayDate($data->to())),
            'shops_label' => $export->shopsLabel(),
            'currency' => $summary['period']['currency'],
            'kpis' => [
                ['label' => $this->module->t('Invoices'), 'value' => (string) $summary['invoices'], 'sub' => $this->money($summary['invoices_total_incl'])],
                ['label' => $this->module->t('Credit slips'), 'value' => (string) $summary['slips'], 'sub' => $this->money($summary['slips_total_incl'])],
                ['label' => $this->module->t('Net base'), 'value' => $this->money($summary['net_base']), 'sub' => ''],
                ['label' => $this->module->t('Net VAT'), 'value' => $this->money($summary['net_tax']), 'sub' => ''],
                ['label' => $this->module->t('Net total'), 'value' => $this->money($summary['net_total']), 'sub' => ''],
            ],
            'series' => $summary['series'],
            'currencies' => $summary['currencies'],
            'multi_currency' => count($summary['currencies']) > 1,
            'vat' => $this->tableView($vat, 'vat'),
            'tabs' => $tabs,
            'checks' => $checksView,
            'counts' => $counts,
            'csv_reports' => $this->csvReports(),
        ];
    }

    private function csvReports()
    {
        $labels = [
            'invoices' => $this->module->t('Invoices'),
            'slips' => $this->module->t('Credit slips'),
            'vat' => $this->module->t('VAT summary'),
            'countries' => $this->module->t('By country'),
            'lines' => $this->module->t('Lines'),
            'checks' => $this->module->t('Checks'),
            'summary' => $this->module->t('Summary'),
        ];
        $out = [];
        foreach ($labels as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label];
        }

        return $out;
    }

    /** Short list of invoices for the page, with a link to each order. */
    private function invoiceTable(BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export)
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $multishop = $data->isMultishop();
        $columns = [[$t('Date'), 'date'], [$t('Invoice number'), 'link'], [$t('Order'), 'text']];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text'];
        }
        array_push($columns, [$t('Customer'), 'text'], [$t('Tax ID'), 'text'], [$t('Country'), 'text'], [$t('Zone'), 'text'], [$t('VAT rates'), 'text'], [$t('Base'), 'money'], [$t('VAT'), 'money'], [$t('Total'), 'money'], [$t('Payment method'), 'text']);
        $rows = [];
        $totals = [0.0, 0.0, 0.0];
        foreach ($data->invoices() as $row) {
            $rates = [];
            foreach ($row['taxes'] as $tax) {
                $rates[] = BuhocInvoiceReportExport::rateLabel($tax['rate']);
            }
            $r = [substr($row['date'], 0, 10), [$row['number_formatted'], $this->orderUrl($row['id_order'])], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            array_push($r, $row['company'] !== '' ? $row['company'] . ' · ' . $row['customer'] : $row['customer'], $row['nif'], $row['country'], $export->zoneLabel($row['zone']), implode(' · ', array_unique($rates)), $row['total_excl'], $row['total_tax'], $row['total_incl'], $row['payment']);
            $rows[] = $r;
            $totals[0] += $row['total_excl'];
            $totals[1] += $row['total_tax'];
            $totals[2] += $row['total_incl'];
        }
        $n = count($columns);
        $total = array_merge([sprintf($t('Total: %d invoices'), count($rows))], array_fill(0, $n - 5, null), [$totals[0], $totals[1], $totals[2], null]);

        return ['columns' => $columns, 'rows' => $rows, 'totals' => $total];
    }

    private function slipTable(BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export)
    {
        $t = function ($text) {
            return $this->module->t($text);
        };
        $multishop = $data->isMultishop();
        $columns = [[$t('Date'), 'date'], [$t('Credit slip number'), 'link'], [$t('Corrected invoice'), 'text'], [$t('Order'), 'text']];
        if ($multishop) {
            $columns[] = [$t('Shop'), 'text'];
        }
        array_push($columns, [$t('Customer'), 'text'], [$t('Tax ID'), 'text'], [$t('Country'), 'text'], [$t('Base'), 'money'], [$t('VAT'), 'money'], [$t('Total'), 'money']);
        $rows = [];
        $totals = [0.0, 0.0, 0.0];
        foreach ($data->slips() as $row) {
            $r = [substr($row['date'], 0, 10), [$row['number_formatted'], $this->orderUrl($row['id_order'])], $row['invoice_number'], $row['reference']];
            if ($multishop) {
                $r[] = $row['shop'];
            }
            array_push($r, $row['company'] !== '' ? $row['company'] . ' · ' . $row['customer'] : $row['customer'], $row['nif'], $row['country'], $row['total_excl'], $row['total_tax'], $row['total_incl']);
            $rows[] = $r;
            $totals[0] += $row['total_excl'];
            $totals[1] += $row['total_tax'];
            $totals[2] += $row['total_incl'];
        }
        $n = count($columns);
        $total = array_merge([sprintf($t('Total: %d credit slips'), count($rows))], array_fill(0, $n - 4, null), $totals);

        return ['columns' => $columns, 'rows' => $rows, 'totals' => $total];
    }

    /** Table with every cell already formatted for the template. */
    private function tableView(array $table, $key)
    {
        $columns = [];
        foreach ($table['columns'] as $column) {
            $columns[] = ['label' => $column[0], 'right' => in_array($column[1], ['money', 'int', 'percent'], true)];
        }
        $format = function (array $row, $isTotal) use ($table) {
            $cells = [];
            foreach (array_values($row) as $i => $value) {
                $type = isset($table['columns'][$i][1]) ? $table['columns'][$i][1] : 'text';
                $cell = ['text' => '', 'url' => '', 'right' => in_array($type, ['money', 'int', 'percent'], true), 'negative' => false, 'level' => ''];
                if (is_array($value) && $type === 'link') {
                    $cell['text'] = (string) $value[0];
                    $cell['url'] = (string) $value[1];
                } elseif (is_array($value)) {
                    $cell['text'] = (string) $value[0];
                    $cell['level'] = (string) $value[1];
                } elseif ($value === null || $value === '') {
                    $cell['text'] = '';
                } elseif ($type === 'money') {
                    $cell['text'] = BuhocInvoiceReportExport::csvMoney($value);
                    $cell['negative'] = $value < 0;
                } elseif ($type === 'percent') {
                    $cell['text'] = BuhocInvoiceReportExport::rateLabel($value);
                } elseif ($type === 'date') {
                    $cell['text'] = Tools::displayDate(substr((string) $value, 0, 10));
                } else {
                    $cell['text'] = (string) $value;
                }
                $cells[] = $cell;
            }

            return $cells;
        };
        $rows = [];
        foreach (array_slice($table['rows'], 0, self::PAGE_ROWS) as $row) {
            $rows[] = $format($row, false);
        }

        return [
            'key' => $key,
            'columns' => $columns,
            'rows' => $rows,
            'count' => count($table['rows']),
            'shown' => count($rows),
            'hidden' => max(0, count($table['rows']) - self::PAGE_ROWS),
            'totals' => !empty($table['totals']) ? $format($table['totals'], true) : null,
        ];
    }

    private function aiView()
    {
        $ai = new BuhocInvoiceReportAi($this->module);
        $keys = new BuhocInvoiceReportKeys($this->module);
        $current = $ai->provider();
        $providers = [];
        foreach (BuhocInvoiceReportAi::PROVIDERS as $id => $info) {
            $own = $keys->own($id);
            $key = $ai->key($id);
            $models = [];
            foreach ($info['models'] as $model => $price) {
                $models[] = ['id' => $model, 'label' => $price['label']];
            }
            $providers[] = [
                'id' => $id,
                'label' => $info['label'],
                'company' => $info['company'],
                'key_field' => $info['key_config'],
                'model_field' => $info['model_config'],
                'supported' => BuhocInvoiceReportAi::supported($id),
                'has_key' => $key['key'] !== '',
                'own_key' => $own['key'] !== '' ? BuhocInvoiceReportKeyring::mask($own['key']) : '',
                'unreadable' => $own['unreadable'],
                'shared_from' => $own['key'] === '' ? $key['source'] : '',
                'model' => $ai->model($id),
                'models' => $models,
            ];
        }
        $active = $providers[array_search($current, array_column($providers, 'id'), true)];

        return [
            'provider' => $current,
            'label' => $active['label'],
            'company' => $active['company'],
            'supported' => $active['supported'],
            'has_key' => $active['has_key'],
            'providers' => $providers,
            'budget' => $ai->budget(),
            'usage' => $ai->monthUsage(),
        ];
    }

    private function history()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'buhocinvrep_log` ORDER BY `id_log` DESC LIMIT 15'
        ) ?: [];
        $labels = array_column($this->csvReports(), 'label', 'key');
        foreach ($rows as &$row) {
            $row['report_label'] = isset($labels[$row['report']]) ? $labels[$row['report']] : '';
            // Date and time without the third argument, which changed between PrestaShop 1.7 and 8.
            $row['when'] = Tools::displayDate($row['date_add']) . ' ' . substr((string) $row['date_add'], 11, 5);
            $row['period'] = Tools::displayDate($row['date_from']) . ' – ' . Tools::displayDate($row['date_to']);
        }

        return $rows;
    }

    private function orderUrl($idOrder)
    {
        return $this->context->link->getAdminLink('AdminOrders', true, ['route' => 'admin_orders_view', 'orderId' => (int) $idOrder], ['id_order' => (int) $idOrder, 'vieworder' => 1]);
    }

    private function money($amount)
    {
        $iso = Currency::getDefaultCurrency()->iso_code;
        try {
            return $this->context->getCurrentLocale()->formatPrice((float) $amount, $iso);
        } catch (Throwable $e) {
            return number_format((float) $amount, 2, ',', '.') . ' ' . $iso;
        }
    }
}
