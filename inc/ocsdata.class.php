<?php

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access directly to this file");
}

/**
 * Read and validate OCS Link information for a GLPI Computer.
 * This class is read-only and uses the OCSNG link table inside GLPI's database.
 */
class PluginLocationreapplyOcsData
{
    const OCS_LINK_TABLE = 'glpi_plugin_ocsinventoryng_ocslinks';

    /**
     * Validate one IPv4 address.
     *
     * @param mixed $value
     * @return array
     */
    public static function validateIpv4($value)
    {
        if ($value === null || trim((string) $value) === '') {
            return [
                'valid'  => false,
                'ip'     => null,
                'reason' => 'ip_missing',
            ];
        }

        if (!is_scalar($value)) {
            return [
                'valid'  => false,
                'ip'     => null,
                'reason' => 'ip_invalid_or_multiple',
            ];
        }

        $ip = trim((string) $value);
        if (preg_match('/[\s,;|]/', $ip)) {
            return [
                'valid'  => false,
                'ip'     => null,
                'reason' => 'ip_invalid_or_multiple',
            ];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return [
                'valid'  => false,
                'ip'     => null,
                'reason' => 'ip_invalid_or_multiple',
            ];
        }

        return [
            'valid'  => true,
            'ip'     => $ip,
            'reason' => null,
        ];
    }

    /**
     * Return the OCS link data for a Computer only when exactly one link exists.
     *
     * @param integer $computerId
     * @return array
     */
    public static function getForComputer($computerId)
    {
        global $DB;

        $computerId = (int) $computerId;
        if ($computerId <= 0) {
            return ['status' => 'skip', 'reason' => 'invalid_computer_id'];
        }

        if (!isset($DB) || !is_object($DB)) {
            return ['status' => 'error', 'reason' => 'database_unavailable'];
        }

        if (!$DB->tableExists(self::OCS_LINK_TABLE)) {
            return ['status' => 'error', 'reason' => 'ocs_table_missing'];
        }

        $iterator = $DB->request([
            'SELECT' => ['computers_id', 'ocsid', 'ip_src', 'tag'],
            'FROM'   => self::OCS_LINK_TABLE,
            'WHERE'  => ['computers_id' => $computerId],
        ]);

        $links = [];
        foreach ($iterator as $row) {
            $links[] = $row;
            if (count($links) > 1) {
                break;
            }
        }

        if (count($links) === 0) {
            return ['status' => 'skip', 'reason' => 'ocs_link_missing'];
        }

        if (count($links) !== 1) {
            return ['status' => 'skip', 'reason' => 'multiple_ocs_links'];
        }

        $link = $links[0];
        $ipResult = self::validateIpv4(isset($link['ip_src']) ? $link['ip_src'] : null);
        if (!$ipResult['valid']) {
            return ['status' => 'skip', 'reason' => $ipResult['reason']];
        }

        return [
            'status'       => 'ok',
            'reason'       => null,
            'computers_id' => $computerId,
            'ocsid'        => (int) $link['ocsid'],
            'ip'           => $ipResult['ip'],
            'tag'          => trim((string) (isset($link['tag']) ? $link['tag'] : '')),
        ];
    }
}
