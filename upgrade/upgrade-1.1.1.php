<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.1 only changes texts of the panel. Settings and tables do not change.
 */
function upgrade_module_1_1_1($module)
{
    $module->sendInstallNotice('upgrade');

    return true;
}
