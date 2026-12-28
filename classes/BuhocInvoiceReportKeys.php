<?php
/**
 * Buhoc Invoice Report for Accountants · saves the API keys of this module.
 *
 * The keys are kept encrypted (BuhocInvoiceReportKeyring::seal) and every change is emailed to the
 * shop and to its active SuperAdmins. Encryption protects a stolen copy of the database; it does
 * not protect the key from someone who can already read the files of the shop.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportKeys
{
    public const SEALED = 'BUHOCINVREP_KEYS_SEALED';

    /** For the tests: replaces the email with a function (address, subject, template variables) => bool. */
    public static $mailer = null;

    /** @var Buhocinvoicereport */
    private $module;

    public function __construct($module)
    {
        $this->module = $module;
    }

    /**
     * Key of this module, decrypted. A plain key found once the keys are encrypted was not saved
     * from the panel: it is encrypted and the change is notified.
     *
     * @return array{key: string, unreadable: bool}
     */
    public function own($provider)
    {
        $value = $this->stored($provider);
        if ($value === '') {
            return ['key' => '', 'unreadable' => false];
        }
        if (BuhocInvoiceReportKeyring::isEncrypted($value)) {
            $key = BuhocInvoiceReportKeyring::open($value, $provider);

            return ['key' => $key, 'unreadable' => $key === ''];
        }
        if (!Configuration::getGlobalValue(self::SEALED)) {
            $this->sealAll();
        } elseif ($this->store($provider, $value)) {
            $this->notify($provider, 'outside', $value, null);
        }

        return ['key' => $value, 'unreadable' => false];
    }

    /**
     * Saves, replaces or deletes ('') the key and notifies it if it is a different one.
     *
     * @return string saved, unchanged, not_encrypted (nothing is saved) or not_notified (saved)
     */
    public function save($provider, $key, $employee)
    {
        $key = trim((string) $key);
        $before = $this->stored($provider);
        $old = $this->own($provider);
        if ($key === '' ? $before === '' : $key === $old['key']) {
            return 'unchanged';
        }
        if (!$this->store($provider, $key)) {
            return 'not_encrypted';
        }
        $change = $key === '' ? 'deleted' : ($before === '' ? 'added' : 'replaced');

        return $this->notify($provider, $change, $key, $employee) ? 'saved' : 'not_notified';
    }

    /**
     * Encrypts the keys that versions before 1.1.3 saved as they were. The keys do not change, so
     * there is nothing to notify. Without OpenSSL they stay as they are and it is tried again later.
     *
     * @return bool all the keys are encrypted
     */
    public function sealAll()
    {
        foreach (array_keys(BuhocInvoiceReportAi::PROVIDERS) as $provider) {
            $value = $this->stored($provider);
            if ($value !== '' && !BuhocInvoiceReportKeyring::isEncrypted($value) && !$this->store($provider, $value)) {
                return false;
            }
        }
        Configuration::updateGlobalValue(self::SEALED, '1');

        return true;
    }

    private function stored($provider)
    {
        return trim((string) Configuration::getGlobalValue(BuhocInvoiceReportAi::PROVIDERS[$provider]['key_config']));
    }

    private function store($provider, $key)
    {
        $value = $key === '' ? '' : BuhocInvoiceReportKeyring::seal($key, $provider);
        if ($key !== '' && $value === '') {
            return false;
        }

        return (bool) Configuration::updateGlobalValue(BuhocInvoiceReportAi::PROVIDERS[$provider]['key_config'], $value);
    }

    /** Log entry and email about a change. The key is never included, only its last 4 characters. */
    private function notify($provider, $change, $key, $employee)
    {
        $company = BuhocInvoiceReportAi::PROVIDERS[$provider]['company'];
        $texts = [
            'added' => $this->module->t('A key has been added'),
            'replaced' => $this->module->t('The key has been replaced by another one'),
            'deleted' => $this->module->t('The key has been deleted'),
            'outside' => $this->module->t('The key has been changed outside the module panel'),
        ];
        $who = $employee && $employee->id
            ? trim($employee->firstname . ' ' . $employee->lastname) . ' (' . $employee->email . ')'
            : $this->module->t('Unknown');
        $ip = $employee && $employee->id ? (string) Tools::getRemoteAddr() : '';
        PrestaShopLogger::addLog('Buhoc Invoice Report AI: API key ' . $change . ' (' . $company . ')', 2, null, 'Buhocinvoicereport', 0, true, $employee && $employee->id ? (int) $employee->id : null);

        $shop = (string) Configuration::get('PS_SHOP_NAME');
        $vars = [
            '{bir_shop}' => $shop,
            '{bir_company}' => $company,
            '{bir_change}' => $texts[$change],
            '{bir_ending}' => $key === '' ? '-' : '…' . preg_replace('/[^A-Za-z0-9_-]/', '?', substr($key, -4)),
            '{bir_who}' => $who,
            '{bir_ip}' => $ip === '' ? '-' : $ip,
            '{bir_date}' => date('Y-m-d H:i:s'),
        ];
        $subject = sprintf($this->module->t('The %s API key has changed'), $company);
        $sent = false;
        foreach ($this->recipients() as $email => $idLang) {
            try {
                $sent = (self::$mailer
                    ? call_user_func(self::$mailer, $email, $subject, $vars)
                    : Mail::Send($idLang, 'bir_key_changed', $subject, $vars, $email, null, null, null, null, null, _PS_MODULE_DIR_ . 'buhocinvoicereport/mails/', false)) || $sent;
            } catch (Throwable $e) {
                PrestaShopLogger::addLog('Buhoc Invoice Report: ' . get_class($e) . ' sending the notice of the API key', 3, null, 'Buhocinvoicereport', 0, true);
            }
        }

        return $sent;
    }

    /** @return array<string, int> email of the shop and of its active SuperAdmins => language */
    private function recipients()
    {
        $list = [];
        $rows = Db::getInstance()->executeS(
            'SELECT `email`, `id_lang` FROM `' . _DB_PREFIX_ . 'employee` WHERE `active` = 1 AND `id_profile` = ' . (int) _PS_ADMIN_PROFILE_ . ' ORDER BY `id_employee`'
        ) ?: [];
        $rows[] = ['email' => (string) Configuration::get('PS_SHOP_EMAIL'), 'id_lang' => (int) Configuration::get('PS_LANG_DEFAULT')];
        foreach ($rows as $row) {
            $email = strtolower(trim($row['email']));
            if ($email !== '' && Validate::isEmail($email) && !isset($list[$email])) {
                $list[$email] = (int) $row['id_lang'];
            }
        }

        return $list;
    }
}
