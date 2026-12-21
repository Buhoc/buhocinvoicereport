<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.0 adds ChatGPT (OpenAI) as the second AI option. Claude stays the provider of every shop
 * that upgrades; its key, model and budget do not change. Only the new settings are added.
 */
function upgrade_module_1_1_0($module)
{
    foreach (['BUHOCINVREP_AI_PROVIDER', 'BUHOCINVREP_AI_OPENAI_KEY', 'BUHOCINVREP_AI_OPENAI_MODEL'] as $key) {
        if (Configuration::getGlobalValue($key) === false) {
            Configuration::updateGlobalValue($key, Buhocinvoicereport::CONFIG[$key]);
        }
    }
    $module->sendInstallNotice('upgrade');

    return true;
}
