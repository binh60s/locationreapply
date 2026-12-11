<?php

use Glpi\Plugin\Hooks;

define('PLUGIN_LOCATIONREAPPLY_VERSION', '0.3.4');
define('PLUGIN_LOCATIONREAPPLY_MIN_GLPI_VERSION', '10.0.0');
define('PLUGIN_LOCATIONREAPPLY_MAX_GLPI_VERSION', '10.0.99');

/**
 * Initialize plugin hooks.
 *
 * @return void
 */
function plugin_init_locationreapply()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['locationreapply'] = true;
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['locationreapply'] = 'front/index.php';

    require_once __DIR__ . '/inc/menu.class.php';
    require_once __DIR__ . '/inc/ocsdata.class.php';
    require_once __DIR__ . '/inc/service.class.php';

    if (Session::getLoginUserID() && Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['locationreapply'] = [
            'tools' => PluginLocationreapplyMenu::class,
        ];
    }
}

/**
 * Plugin metadata.
 *
 * @return array
 */
function plugin_version_locationreapply()
{
    return [
        'name'         => 'Location Rule Reapply',
        'version'      => PLUGIN_LOCATIONREAPPLY_VERSION,
        'author'       => 'TS24 - Internal',
        'license'      => 'GPL-2.0-or-later',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_LOCATIONREAPPLY_MIN_GLPI_VERSION,
                'max' => PLUGIN_LOCATIONREAPPLY_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Check plugin prerequisites.
 *
 * @return boolean
 */
function plugin_locationreapply_check_prerequisites()
{
    if (version_compare(PHP_VERSION, '7.4.0', '<')) {
        echo 'PHP 7.4 or newer is required.';
        return false;
    }

    if (!extension_loaded('mysqli') || !extension_loaded('json')) {
        echo 'PHP mysqli and json extensions are required.';
        return false;
    }

    if (!class_exists('RuleLocationCollection') || !class_exists('Computer_Item')) {
        echo 'GLPI Location Rule APIs are not available.';
        return false;
    }

    return true;
}

/**
 * Check plugin configuration.
 *
 * @param boolean $verbose
 * @return boolean
 */
function plugin_locationreapply_check_config($verbose = false)
{
    global $DB;

    if (!isset($DB) || !$DB->tableExists('glpi_plugin_ocsinventoryng_ocslinks')) {
        if ($verbose) {
            echo 'OCS Inventory NG link table was not found. Install/enable OCS Inventory NG first.';
        }
        return false;
    }

    if (
        !$DB->tableExists('glpi_plugin_locationreapply_runs')
        || !$DB->tableExists('glpi_plugin_locationreapply_managed')
    ) {
        if ($verbose) {
            echo 'Location Rule Reapply storage is missing. Reinstall the plugin to initialize its tables.';
        }
        return false;
    }

    return true;
}
