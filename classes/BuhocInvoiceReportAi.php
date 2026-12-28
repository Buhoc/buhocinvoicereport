<?php
/**
 * Buhoc Invoice Report for Accountants · explanation of the checks with Claude or ChatGPT.
 *
 * Claude is the main provider and the default; ChatGPT (OpenAI) is the second option. The AI receives the totals of the period and the findings of the checks, and returns an
 * explanation for the shop owner and a draft email to the accountant. It never calculates the
 * figures: they come from the database. Without the personal data setting, it receives no names,
 * addresses or tax IDs, only invoice numbers, amounts and countries.
 *
 * The API key of each provider is the one of this module or, if empty, the one of another Buhoc
 * module with AI (BuhocInvoiceReportKeyring). The spend is logged and limited by a monthly budget
 * shared by both providers. The call to Claude (src/Ai/Claude.php, official Anthropic SDK) needs
 * PHP 8.1; the call to ChatGPT (BuhocInvoiceReportOpenAi, cURL) works on every PHP version.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportAi
{
    /**
     * Providers in the order they are offered (Claude first) and their models, with the price per
     * million tokens in dollars. 'config' are the settings of the key and of the model.
     */
    public const PROVIDERS = [
        'anthropic' => [
            'label' => 'Claude',
            'company' => 'Anthropic',
            'key_config' => 'BUHOCINVREP_AI_KEY',
            'model_config' => 'BUHOCINVREP_AI_MODEL',
            'default' => 'claude-opus-5-5',
            'models' => [
                'claude-opus-5-5' => ['label' => 'Claude Opus 5.5', 'input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
                'claude-sonnet-5-5' => ['label' => 'Claude Sonnet 5.5', 'input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
            ],
        ],
        'openai' => [
            'label' => 'ChatGPT',
            'company' => 'OpenAI',
            'key_config' => 'BUHOCINVREP_AI_OPENAI_KEY',
            'model_config' => 'BUHOCINVREP_AI_OPENAI_MODEL',
            'default' => 'gpt-6.2-sol',
            'models' => [
                'gpt-6.2-sol' => ['label' => 'GPT-6.2 Sol', 'input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 0.0],
                'gpt-6.2-astra' => ['label' => 'GPT-6.2 Astra', 'input' => 8.00, 'output' => 40.00, 'cache_read' => 0.40, 'cache_write' => 0.0],
                'gpt-6.1-terra' => ['label' => 'GPT-6.1 Terra', 'input' => 1.00, 'output' => 5.00, 'cache_read' => 0.05, 'cache_write' => 0.0],
            ],
        ],
    ];
    public const DEFAULT_PROVIDER = 'anthropic';

    /** Price of a model that is not in the list (the most expensive one), so the budget is not underestimated. */
    public const UNKNOWN_PRICE = ['input' => 8.00, 'output' => 40.00, 'cache_read' => 0.40, 'cache_write' => 5.00];

    /** Most findings of each check sent to Claude. */
    public const MAX_ITEMS = 25;

    /** For the tests: replaces the call to Claude with a function (system, text, schema) => data. */
    public static $fake = null;

    /** @var Buhocinvoicereport */
    private $module;

    public function __construct($module)
    {
        $this->module = $module;
    }

    /**
     * Claude: PHP 8.1 and the SDK in vendor/sdk/ (not vendor/autoload.php, which PrestaShop would
     * load on every request). ChatGPT: cURL.
     */
    public static function supported($provider = self::DEFAULT_PROVIDER)
    {
        if ($provider === 'openai') {
            return function_exists('curl_init');
        }

        return version_compare(PHP_VERSION, '8.1.0', '>=') && is_file(_PS_MODULE_DIR_ . 'buhocinvoicereport/vendor/sdk/autoload.php');
    }

    /** Chosen provider; Claude unless the shop chose ChatGPT. */
    public function provider()
    {
        $provider = (string) Configuration::getGlobalValue('BUHOCINVREP_AI_PROVIDER');

        return isset(self::PROVIDERS[$provider]) ? $provider : self::DEFAULT_PROVIDER;
    }

    /** Name of the provider for the texts: Claude or ChatGPT. */
    public function label($provider = null)
    {
        return self::PROVIDERS[$provider ?: $this->provider()]['label'];
    }

    /**
     * Key of this module or, if empty, of another Buhoc module. 'source' names the module that lends it.
     * 'unreadable': there is a key of this module but it cannot be decrypted; no other key replaces it.
     *
     * @return array{key: string, source: string, unreadable: bool}
     */
    public function key($provider = null)
    {
        $provider = $provider ?: $this->provider();
        $keys = new BuhocInvoiceReportKeys($this->module);
        $own = $keys->own($provider);
        if ($own['unreadable']) {
            return ['key' => '', 'source' => '', 'unreadable' => true];
        }
        $found = BuhocInvoiceReportKeyring::resolve($provider, (int) Context::getContext()->shop->id, $own['key']);

        return ['key' => $found['key'], 'source' => $found['name'], 'unreadable' => false];
    }

    public function model($provider = null)
    {
        $provider = $provider ?: $this->provider();
        $model = (string) Configuration::getGlobalValue(self::PROVIDERS[$provider]['model_config']);

        return isset(self::PROVIDERS[$provider]['models'][$model]) ? $model : self::PROVIDERS[$provider]['default'];
    }

    /** Cost in dollars of a call, with the prices of PROVIDERS. */
    public static function cost($model, array $usage)
    {
        $price = self::UNKNOWN_PRICE;
        foreach (self::PROVIDERS as $provider) {
            if (isset($provider['models'][$model])) {
                $price = $provider['models'][$model];
                break;
            }
        }

        return ($usage['input'] * $price['input'] + $usage['output'] * $price['output'] + $usage['cache_read'] * $price['cache_read'] + $usage['cache_write'] * $price['cache_write']) / 1000000;
    }

    public function budget()
    {
        return max(0.0, (float) Configuration::getGlobalValue('BUHOCINVREP_AI_BUDGET'));
    }

    public function monthSpend()
    {
        return (float) Db::getInstance()->getValue(
            'SELECT COALESCE(SUM(`cost_usd`), 0) FROM `' . _DB_PREFIX_ . 'buhocinvrep_ai_usage` WHERE `date_add` >= "' . date('Y-m-01 00:00:00') . '"'
        );
    }

    /** Usage of this month for the common card «AI spend this month». */
    public function monthUsage()
    {
        $row = Db::getInstance()->getRow(
            'SELECT COUNT(*) requests, COALESCE(SUM(`input_tokens` + `cache_read_tokens` + `cache_write_tokens`), 0) input_tokens,
                    COALESCE(SUM(`output_tokens`), 0) output_tokens, COALESCE(SUM(`cost_usd`), 0) cost
             FROM `' . _DB_PREFIX_ . 'buhocinvrep_ai_usage` WHERE `date_add` >= "' . date('Y-m-01 00:00:00') . '"'
        ) ?: [];
        $cost = (float) (isset($row['cost']) ? $row['cost'] : 0);
        $budget = $this->budget();
        $usage = [
            'requests' => (int) (isset($row['requests']) ? $row['requests'] : 0),
            'input_tokens' => (int) (isset($row['input_tokens']) ? $row['input_tokens'] : 0),
            'output_tokens' => (int) (isset($row['output_tokens']) ? $row['output_tokens'] : 0),
            'cost' => $cost,
            'budget' => $budget,
            'pct' => $budget > 0 ? (int) min(100, round($cost / $budget * 100)) : 0,
        ];
        foreach (['requests', 'input_tokens', 'output_tokens'] as $field) {
            $usage[$field . '_txt'] = number_format($usage[$field], 0, ',', '.');
        }
        $usage['cost_txt'] = number_format($cost, 2, ',', '.');
        $usage['budget_txt'] = number_format($budget, 0, ',', '.');

        return $usage;
    }

    /**
     * Explanation of the checks of a period and a draft email to the accountant.
     *
     * @return array summary, issues [title, explanation, how_to_fix, priority], email_subject, email_body
     */
    public function explain(BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export)
    {
        $provider = $this->provider();
        if (!self::supported($provider) && !self::$fake) {
            throw new RuntimeException($provider === 'openai'
                ? $this->module->t('ChatGPT needs the cURL extension of PHP.')
                : $this->module->t('Claude needs PHP 8.1 or later. Choose ChatGPT in the AI settings or update PHP.'));
        }
        $budget = $this->budget();
        if ($budget > 0 && $this->monthSpend() >= $budget) {
            throw new RuntimeException(sprintf($this->module->t('The AI budget of this month (%s $) has been reached. Raise it in the AI settings.'), number_format($budget, 2, ',', '.')));
        }
        $found = $this->key();
        if ($found['unreadable'] && !self::$fake) {
            throw new RuntimeException(sprintf($this->module->t('The saved %s API key cannot be read, because the encryption key of the shop has changed. Enter it again in the AI settings.'), self::PROVIDERS[$provider]['company']));
        }
        $key = $found['key'];
        if ($key === '' && !self::$fake) {
            throw new RuntimeException(sprintf($this->module->t('There is no %s API key. Add it in the AI settings.'), self::PROVIDERS[$provider]['company']));
        }

        $language = Context::getContext()->language;
        $system = 'You help the owner of a PrestaShop shop to prepare the invoices of a period for their accountant. '
            . 'You receive the totals and the findings of automatic checks made by a module that reads the invoices, credit slips and orders. '
            . 'The figures are exact: never recalculate or invent amounts, numbers or dates that are not in the data. '
            . 'Explain each finding in plain words for someone who is not an accountant: what it means, whether it is a real problem for the tax return and how to fix it in PrestaShop '
            . '(for example: regenerate the invoice from the order, issue a credit slip, correct the address and the tax ID, check the tax rules in International › Taxes). '
            . 'Be careful with tax rules: say when something must be confirmed with the accountant. Do not give legal advice as certain. '
            . 'Then write a short, polite email from the shop to the accountant that sends the report of the period, gives the key totals and mentions the findings that are not fixed yet. '
            . 'Write everything in ' . $language->name . ' (' . $language->iso_code . ').';

        $payload = $this->payload($data, $export);
        $schema = [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'Two or three sentences on the state of the period.'],
                'issues' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'priority' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                            'explanation' => ['type' => 'string'],
                            'how_to_fix' => ['type' => 'string'],
                        ],
                        'required' => ['title', 'priority', 'explanation', 'how_to_fix'],
                        'additionalProperties' => false,
                    ],
                ],
                'email_subject' => ['type' => 'string'],
                'email_body' => ['type' => 'string'],
            ],
            'required' => ['summary', 'issues', 'email_subject', 'email_body'],
            'additionalProperties' => false,
        ];
        $text = "Data of the period (JSON):\n" . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        try {
            // Tests replace the call with $fake, which returns the same as Claude::json().
            if (self::$fake) {
                $result = call_user_func(self::$fake, $system, $text, $schema);
            } elseif ($provider === 'openai') {
                $result = BuhocInvoiceReportOpenAi::json($key, $this->model(), $system, $text, $schema);
            } else {
                $result = \Buhoc\Module\InvoiceReport\Ai\Claude::json($key, $this->model(), $system, $text, $schema);
            }
        } catch (RuntimeException $e) {
            throw new RuntimeException($this->errorMessage($e->getMessage(), $provider));
        }
        $this->logUsage('explain', $result['model'], $result['usage']);
        if ($result['error'] !== '') {
            throw new RuntimeException($this->errorMessage($result['error'], $provider));
        }

        return $result['data'];
    }

    /** What the AI receives: totals and findings, without personal data unless allowed. */
    public function payload(BuhocInvoiceReportData $data, BuhocInvoiceReportExport $export)
    {
        $summary = $data->summary();
        $vat = $data->vatSummary();
        $checks = [];
        foreach ($data->checks() as $check) {
            $checks[] = [
                'id' => $check['id'],
                'level' => $check['level'],
                'title' => $check['title'],
                'meaning' => $check['help'],
                'found' => $check['count'],
                'examples' => array_map(function ($item) {
                    return $item['label'] . ': ' . $item['text'];
                }, array_slice($check['items'], 0, self::MAX_ITEMS)),
            ];
        }
        $zones = [];
        foreach ($data->byCountry() as $row) {
            $zones[] = ['zone' => $export->zoneLabel($row['zone']), 'country' => $row['country'], 'invoices' => $row['invoices'], 'credit_slips' => $row['slips'], 'net_base' => $row['base'], 'net_vat' => $row['tax'], 'net_total' => $row['total']];
        }

        return [
            'shop' => (string) Configuration::get('PS_SHOP_NAME'),
            'shops_in_report' => $export->shopsLabel(),
            'period' => ['from' => $data->from(), 'to' => $data->to(), 'by' => $data->basis() === 'order' ? 'order date' : 'invoice date'],
            'currency' => $summary['period']['currency'],
            'invoices' => $summary['invoices'],
            'credit_slips' => $summary['slips'],
            'invoices_total' => ['base' => $summary['invoices_total_excl'], 'vat' => $summary['invoices_total_tax'], 'total' => $summary['invoices_total_incl']],
            'credit_slips_total' => ['base' => $summary['slips_total_excl'], 'vat' => $summary['slips_total_tax'], 'total' => $summary['slips_total_incl']],
            'net' => ['base' => $summary['net_base'], 'vat' => $summary['net_tax'], 'total' => $summary['net_total']],
            'vat_by_rate' => array_map(function ($r) {
                return ['rate_percent' => $r['rate'], 'net_base' => $r['net_base'], 'net_vat' => $r['net_tax']];
            }, $vat['rates']),
            'series' => $summary['series'],
            'by_zone_and_country' => $zones,
            'checks' => $checks,
            'personal_data_included' => $data->personal(),
        ];
    }

    private function logUsage($feature, $model, array $usage)
    {
        $cost = self::cost($model, $usage);
        Db::getInstance()->insert('buhocinvrep_ai_usage', [
            'feature' => pSQL($feature),
            'model' => pSQL(substr((string) $model, 0, 64)),
            'input_tokens' => (int) $usage['input'],
            'output_tokens' => (int) $usage['output'],
            'cache_read_tokens' => (int) $usage['cache_read'],
            'cache_write_tokens' => (int) $usage['cache_write'],
            'cost_usd' => round($cost, 6),
            'date_add' => date('Y-m-d H:i:s'),
        ]);
    }

    private function errorMessage($code, $provider)
    {
        $name = self::PROVIDERS[$provider]['label'];
        $messages = [
            'auth' => sprintf($this->module->t('The %s API key is not valid or has no permission.'), self::PROVIDERS[$provider]['company']),
            'credit' => $provider === 'openai'
                ? $this->module->t('The OpenAI account has no credit. Check the billing in platform.openai.com.')
                : $this->module->t('The Anthropic account has no credit. Check the billing in platform.claude.com.'),
            'ip' => $provider === 'openai'
                ? $this->module->t('OpenAI has rejected the request because it comes from an IP address that is not allowed. The key may be correct: add the outgoing IP address of the server (ask your hosting provider for it) to the IP allowlist in platform.openai.com.')
                : $this->module->t('Anthropic has rejected the request because it comes from an IP address that is not allowed. The key may be correct: add the outgoing IP address of the server (ask your hosting provider for it) to the IP allowlist in platform.claude.com.'),
            'limit' => $provider === 'openai'
                ? $this->module->t('The spending limit of your OpenAI account, project or key has been reached. The key is still valid: raise the limit in platform.openai.com or wait until it renews.')
                : $this->module->t('The spending limit of your Anthropic account or workspace has been reached. The key is still valid: raise the limit in platform.claude.com or wait until it renews.'),
            'permission' => $this->module->t('Anthropic does not allow this request. Check in platform.claude.com that the key has permission and, if you use an IP allowlist, that it includes the IP address of the server.'),
            'busy' => sprintf($this->module->t('%s is very busy right now. Try again in a moment.'), $name),
            'connection' => sprintf($this->module->t('%s cannot be reached. Check the connection of the server.'), $name),
            'refusal' => sprintf($this->module->t('%s did not want to process this request.'), $name),
            'truncated' => sprintf($this->module->t('The answer of %s was cut off. Try a shorter period.'), $name),
            'unreadable' => sprintf($this->module->t('%s returned an answer that cannot be read.'), $name),
        ];
        if (isset($messages[$code])) {
            return $messages[$code];
        }

        return sprintf($this->module->t('Error calling %1$s (%2$s).'), $name, $code);
    }
}
