<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.0.2 sends the notice of the upgrade to Buhoc, like every Buhoc module does; the 1.0.1
 * script left it out. Settings and tables do not change.
 */
function upgrade_module_1_0_2($module)
{
    $module->sendInstallNotice('upgrade');

    return true;
}
