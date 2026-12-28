<?php
/**
 * Buhoc Invoice Report for Accountants
 *
 * Exhaustive report of the invoices and credit slips of a period, for the accountant: issued
 * invoices with the VAT breakdown, credit slips, VAT summary, sales by country, line detail and a
 * list of checks (gaps in the numbering, orders without invoice, totals that do not match...).
 * Exports to CSV, Excel and PDF, works with multistore and can explain the checks with Claude.
 * Read-only: it never changes orders, invoices or credit slips.
 *
 * Written for PHP 7.2 or later. The AI and the tools for the official MCP server need PHP 8.1.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/BuhocInvoiceReportData.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportChecks.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportNif.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportXlsx.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportPdf.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportExport.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportKeyring.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportKeys.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportAi.php';
require_once __DIR__ . '/classes/BuhocInvoiceReportOpenAi.php';

// AI client (Anthropic SDK) and tools for the official MCP server (src/). PHP 8.1 or later only.
if (version_compare(PHP_VERSION, '8.1.0', '>=')) {
    spl_autoload_register(function ($class) {
        $prefix = 'Buhoc\\Module\\InvoiceReport\\';
        if (strpos($class, $prefix) === 0) {
            $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    });
}

class Buhocinvoicereport extends Module
{
    public const NOTICE_URL = 'https://www.buhoc.com/wp-json/buhoc/v1/aviso';

    public const GUIDE_URL = 'https://www.buhoc.com/exportar-facturas-prestashop-gestoria/';

    public const TAB_CLASS = 'AdminBuhocInvoiceReport';

    /** Global settings (Configuration::getGlobalValue). */
    public const CONFIG = [
        'BUHOCINVREP_AI_PROVIDER' => 'anthropic',
        'BUHOCINVREP_AI_KEY' => '',
        'BUHOCINVREP_AI_MODEL' => 'claude-opus-5-5',
        'BUHOCINVREP_AI_OPENAI_KEY' => '',
        'BUHOCINVREP_AI_OPENAI_MODEL' => 'gpt-6.2-sol',
        'BUHOCINVREP_AI_BUDGET' => '5',
        // 1 when the saved keys are encrypted: a plain one found later was not saved from the panel.
        'BUHOCINVREP_KEYS_SEALED' => '1',
        'BUHOCINVREP_PERSONAL' => '0',
        'BUHOCINVREP_LINES' => '1',
    ];

    /** Tools and prompts of src/Mcp/InvoiceTools.php, for the panel. */
    public const TOOLS = ['invoice_summary', 'invoice_checks', 'find_invoices', 'credit_slips'];
    public const PROMPTS = ['accountant_report', 'explain_checks'];

    public function __construct()
    {
        $this->name = 'buhocinvoicereport';
        $this->tab = 'billing_invoicing';
        $this->version = '1.1.3';
        $this->author = 'Buhoc';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => '9.99.99'];

        parent::__construct();

        $this->displayName = $this->t('Buhoc Invoice Report for Accountants');
        $this->description = $this->t('Exports every invoice and credit slip of a period with the VAT breakdown, checks that the numbering and the totals add up, and explains it with AI. CSV, Excel and PDF, multistore. Read-only. Free module by Buhoc.');
    }

    /**
     * Text translated by translations/*.php, without the HTML escaping of Module::l(), so it can
     * go to CSV, Excel and PDF files as it is. Templates escape it again.
     */
    public function t($text)
    {
        return html_entity_decode($this->l($text), ENT_QUOTES, 'UTF-8');
    }

    /* --------------------------------------------------------- Installation */

    public function install()
    {
        if (!parent::install() || !$this->installTables() || !$this->installTab()) {
            return false;
        }
        foreach (self::CONFIG as $key => $default) {
            if (Configuration::getGlobalValue($key) === false) {
                Configuration::updateGlobalValue($key, $default);
            }
        }
        $this->refreshMcp();
        $this->sendInstallNotice('install');

        return true;
    }

    public function uninstall()
    {
        $id = (int) $this->id;
        foreach (array_keys(self::CONFIG) as $key) {
            Configuration::deleteByName($key);
        }
        $this->uninstallTab();
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'buhocinvrep_log`, `' . _DB_PREFIX_ . 'buhocinvrep_ai_usage`');
        if (!parent::uninstall()) {
            return false;
        }
        $this->refreshMcp($id);

        return true;
    }

    public function installTables()
    {
        $engine = _MYSQL_ENGINE_;

        return Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'buhocinvrep_log` (
                `id_log` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
                `employee` VARCHAR(255) NOT NULL DEFAULT "",
                `format` VARCHAR(16) NOT NULL DEFAULT "",
                `report` VARCHAR(32) NOT NULL DEFAULT "",
                `date_from` DATE NOT NULL,
                `date_to` DATE NOT NULL,
                `shops` VARCHAR(255) NOT NULL DEFAULT "",
                `invoices` INT UNSIGNED NOT NULL DEFAULT 0,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_log`),
                KEY `date_add` (`date_add`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4')
            && Db::getInstance()->execute('CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'buhocinvrep_ai_usage` (
                `id_usage` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `feature` VARCHAR(32) NOT NULL DEFAULT "",
                `model` VARCHAR(64) NOT NULL DEFAULT "",
                `input_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
                `output_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
                `cache_read_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
                `cache_write_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
                `cost_usd` DECIMAL(12,6) NOT NULL DEFAULT 0,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_usage`),
                KEY `date_add` (`date_add`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4');
    }

    /**
     * Back office page under Orders, so that each employee profile can be given access to it in
     * Advanced Parameters › Team › Permissions without access to the module settings.
     */
    public function installTab()
    {
        if (Tab::getIdFromClassName(self::TAB_CLASS)) {
            return true;
        }
        $tab = new Tab();
        $tab->class_name = self::TAB_CLASS;
        $tab->module = $this->name;
        $tab->id_parent = (int) Tab::getIdFromClassName('AdminParentOrders');
        $tab->active = 1;
        $tab->icon = 'receipt_long';
        $names = ['es' => 'Informe para la gestoría', 'en' => 'Accountant report'];
        foreach (Language::getLanguages(false) as $lang) {
            $iso = strtolower(substr($lang['iso_code'], 0, 2));
            $tab->name[(int) $lang['id_lang']] = isset($names[$iso]) ? $names[$iso] : $names['en'];
        }

        return (bool) $tab->add();
    }

    private function uninstallTab()
    {
        $id = (int) Tab::getIdFromClassName(self::TAB_CLASS);
        if ($id) {
            $tab = new Tab($id);
            $tab->delete();
        }
    }

    /**
     * Tells Buhoc the domain where the module is installed or upgraded, with the module, PrestaShop
     * and PHP versions. Waits 3 seconds at most and never makes the installation fail. It sends no
     * data about invoices, orders or customers.
     */
    public function sendInstallNotice($event)
    {
        try {
            if (!function_exists('curl_init')) {
                return;
            }
            $shop = isset($this->context->shop) ? $this->context->shop : null;
            $domain = $shop && $shop->domain ? $shop->domain : (string) Configuration::get('PS_SHOP_DOMAIN');
            $url = $shop && method_exists($shop, 'getBaseURL') ? (string) $shop->getBaseURL(true) : '';
            $ch = curl_init(self::NOTICE_URL);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query([
                    'module' => $this->name,
                    'version' => $this->version,
                    'event' => $event,
                    'domain' => $domain,
                    'shop_url' => $url,
                    'shop_name' => (string) Configuration::get('PS_SHOP_NAME'),
                    'ps' => _PS_VERSION_,
                    'php' => PHP_VERSION,
                ]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_USERAGENT => 'Buhoc module notice',
            ]);
            curl_exec($ch);
        } catch (\Throwable $e) {
            // No connection or no cURL: the installation goes on.
        }
    }

    /** The module page opens the report. */
    public function getContent()
    {
        Tools::redirectAdmin($this->context->link->getAdminLink(self::TAB_CLASS));
    }

    /* --------------------------------------------------------------- Data */

    /**
     * Report of a period.
     *
     * @param string $from YYYY-MM-DD
     * @param string $to YYYY-MM-DD, included
     * @param int[] $shopIds empty for every shop
     * @param bool|null $personal customer names and tax IDs; null takes the setting for Claude
     */
    public function report($from, $to, array $shopIds = [], $basis = 'invoice', $personal = true, $idLang = null)
    {
        if ($personal === null) {
            $personal = (bool) Configuration::getGlobalValue('BUHOCINVREP_PERSONAL');
        }

        return new BuhocInvoiceReportData($this, $from, $to, $shopIds, $basis, (bool) $personal, $idLang ? (int) $idLang : (int) $this->context->language->id);
    }

    /** Lets PrestaShop MCP Server find the tools of src/. */
    public function isMcpCompliant()
    {
        return true;
    }

    /** State of the official MCP server and of the registration of this module in it. */
    public function mcpStatus()
    {
        $compatible = version_compare(_PS_VERSION_, '8.2.0', '>=') && version_compare(PHP_VERSION, '8.1.0', '>=');
        $installed = Module::isInstalled('ps_mcp_server');
        $enabled = $installed && Module::isEnabled('ps_mcp_server');
        $status = [
            'compatible' => $compatible,
            'installed' => $installed,
            'enabled' => $enabled,
            'started' => $enabled && (bool) Configuration::get('PS_MCP_SERVER_STARTED'),
            'registered' => false,
            'features' => 0,
            'config_url' => '',
        ];
        if ($enabled) {
            try {
                $db = Db::getInstance();
                $status['registered'] = (bool) $db->getValue('SELECT module_id FROM `' . _DB_PREFIX_ . 'mcp_server_modules` WHERE module_id = ' . (int) $this->id);
                $status['features'] = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'mcp_server_features` WHERE module_id = ' . (int) $this->id . ' AND is_active = 1');
                $status['config_url'] = $this->context->link->getAdminLink('McpServerConfigController', true, ['route' => 'ps_mcp_server_config']);
            } catch (\Throwable $e) {
                // Other versions of ps_mcp_server may use other tables.
            }
        }

        return $status;
    }

    /**
     * Asks PrestaShop MCP Server to look for compliant modules and their tools again.
     *
     * @param int|null $removedId ID of this module when it is being uninstalled
     */
    public function refreshMcp($removedId = null)
    {
        if (version_compare(PHP_VERSION, '8.1.0', '<') || !Module::isEnabled('ps_mcp_server')) {
            return false;
        }
        try {
            $server = Module::getInstanceByName('ps_mcp_server');
            $service = $server ? $server->getService('PrestaShop\Module\PsMcpServer\Services\McpService') : null;
            if (!$service) {
                Configuration::updateValue('PS_MCP_SERVER_FEATURES_NEED_DISCOVER', 1);

                return false;
            }
            if ($removedId) {
                $service->removeModuleRegistered($removedId);
            } else {
                $service->fetchAllModulesCompliantWithMcp();
            }
            $service->discover();

            return true;
        } catch (\Throwable $e) {
            Configuration::updateValue('PS_MCP_SERVER_FEATURES_NEED_DISCOVER', 1);

            return false;
        }
    }

    /** Common Buhoc footer: link to buhoc.com and to the PDF guides in docs/. */
    public function buhocFooter()
    {
        $guides = [];
        foreach (['es' => 'Guía (ES)', 'en' => 'Guide (EN)'] as $lang => $label) {
            if (is_file(_PS_MODULE_DIR_ . $this->name . '/docs/readme_' . $lang . '.pdf')) {
                $guides[] = ['label' => $label, 'url' => $this->_path . 'docs/readme_' . $lang . '.pdf'];
            }
        }

        return [
            'by' => $this->t('Developed by'),
            'name' => $this->t('Invoice Report for Accountants'),
            'version' => $this->version,
            'guides' => $guides,
        ];
    }
}
