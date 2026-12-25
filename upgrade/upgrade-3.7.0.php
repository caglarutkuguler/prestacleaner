<?php
/**
 * @author    MEG Venture <info@megventure.com>
 * @copyright 2019-2026 MEG Venture & Consulting Ltd.
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 3.7.0: the monthly health e-mail. It stays off until the merchant ticks it.
 *
 * @param Module $module
 *
 * @return bool
 */
function upgrade_module_3_7_0($module)
{
    $ok = true;
    foreach ([
        PrestaCleaner::CONF_REPORT_ENABLED => 0,
        PrestaCleaner::CONF_REPORT_EMAIL => '',
    ] as $key => $default) {
        if (Configuration::get($key) === false) {
            $ok = Configuration::updateGlobalValue($key, $default) && $ok;
        }
    }

    return $ok;
}
