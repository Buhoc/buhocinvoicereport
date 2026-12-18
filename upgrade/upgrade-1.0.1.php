<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.0.1 moves the Anthropic SDK from vendor/ to vendor/sdk/. PrestaShop loads
 * vendor/autoload.php of every active module on each request, and with PHP below 8.1 the
 * SDK's autoloader stopped the shop with an HTTP 500. Uploading the new ZIP leaves the old
 * files in place, so they are removed here. Configuration and tables do not change.
 */
function upgrade_module_1_0_1($module)
{
    $dir = _PS_MODULE_DIR_ . 'buhocinvoicereport/vendor/';
    if (is_file($dir . 'autoload.php')) {
        @unlink($dir . 'autoload.php');
    }
    foreach (['composer', 'anthropic-ai', 'open-telemetry', 'php-http', 'psr', 'standard-webhooks', 'symfony'] as $old) {
        if (is_dir($dir . $old)) {
            Tools::deleteDirectory($dir . $old);
        }
    }

    return !is_file($dir . 'autoload.php');
}
