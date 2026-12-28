<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.3 keeps the API keys encrypted. The saved ones are encrypted here; they stay the same keys.
 * If the server cannot encrypt, the upgrade goes on and it is tried again when the key is used.
 */
function upgrade_module_1_1_3($module)
{
    if (Configuration::getGlobalValue(BuhocInvoiceReportKeys::SEALED) === false) {
        Configuration::updateGlobalValue(BuhocInvoiceReportKeys::SEALED, '0');
    }
    (new BuhocInvoiceReportKeys($module))->sealAll();
    $module->sendInstallNotice('upgrade');

    return true;
}
