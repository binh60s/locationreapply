<?php

/**
 * Install Location Rule Reapply plugin storage.
 *
 * @return boolean
 */
function plugin_locationreapply_install()
{
    global $DB;

    $charset = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $key = DBConnection::getDefaultPrimaryKeySignOption();

    $table = 'glpi_plugin_locationreapply_runs';
    if (!$DB->tableExists($table)) {
        $query = "CREATE TABLE IF NOT EXISTS `{$table}` (
            `id` int {$key} NOT NULL AUTO_INCREMENT,
            `users_id` int {$key} NOT NULL DEFAULT '0',
            `date_created` datetime NOT NULL,
            `date_applied` datetime DEFAULT NULL,
            `status` varchar(20) NOT NULL DEFAULT 'preview',
            `rules_hash` char(64) NOT NULL,
            `plan_hash` char(64) NOT NULL,
            `summary_json` longtext NOT NULL,
            `plan_json` longtext NOT NULL,
            `apply_log_json` longtext DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `users_id` (`users_id`),
            KEY `date_created` (`date_created`),
            KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;";

        if (!$DB->doQuery($query)) {
            return false;
        }
    }

    $managedTable = 'glpi_plugin_locationreapply_managed';
    if (!$DB->tableExists($managedTable)) {
        $managedQuery = "CREATE TABLE IF NOT EXISTS `{$managedTable}` (
            `id` int {$key} NOT NULL AUTO_INCREMENT,
            `itemtype` varchar(100) NOT NULL,
            `items_id` int {$key} NOT NULL DEFAULT '0',
            `managed_location_id` int {$key} NOT NULL DEFAULT '0',
            `source` varchar(100) NOT NULL DEFAULT '',
            `date_mod` datetime NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `itemtype_items_id` (`itemtype`, `items_id`),
            KEY `managed_location_id` (`managed_location_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;";

        if (!$DB->doQuery($managedQuery)) {
            return false;
        }
    }

    return true;
}

/**
 * Uninstall Location Rule Reapply plugin storage.
 *
 * The plugin only stores its own preview/apply audit records in this table.
 *
 * @return boolean
 */
function plugin_locationreapply_uninstall()
{
    global $DB;

    $success = true;
    if ($DB->tableExists('glpi_plugin_locationreapply_managed')) {
        $success = (bool) $DB->doQuery('DROP TABLE `glpi_plugin_locationreapply_managed`') && $success;
    }
    if ($DB->tableExists('glpi_plugin_locationreapply_runs')) {
        $success = (bool) $DB->doQuery('DROP TABLE `glpi_plugin_locationreapply_runs`') && $success;
    }

    return $success;
}
