<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.2 asks for the edit permission to use the AI explanation. Settings and tables do not change.
 */
function upgrade_module_1_1_2($module)
{
    $module->sendInstallNotice('upgrade');

    return true;
}
