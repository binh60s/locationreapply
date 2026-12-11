<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

/**
 * Tools menu entry for Location Rule Reapply.
 */
class PluginLocationreapplyMenu extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Chuẩn bị kiểm kê';
    }

    public static function getMenuName()
    {
        return 'Chuẩn bị kiểm kê';
    }

    public static function getMenuContent()
    {
        if (!Session::haveRight('config', UPDATE)) {
            return false;
        }

        $url = Plugin::getWebDir('locationreapply', false) . '/front/index.php';

        return [
            'title' => self::getMenuName(),
            'page'  => $url,
            'links' => [
                'search' => $url,
            ],
            'icon'  => 'ti ti-map-pin-cog',
        ];
    }
}
