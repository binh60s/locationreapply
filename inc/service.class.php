<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

/**
 * Read-only planning and controlled application of Location changes.
 *
 * Inventory data is read through GLPI DB/API classes. Inventory updates are
 * performed through CommonDBTM::update(), never with direct SQL UPDATEs.
 */
class PluginLocationreapplyService
{
    const RUN_TABLE = 'glpi_plugin_locationreapply_runs';

    private $locationCache = [];
    private $entityAncestorsCache = [];

    /**
     * Create a fresh preview and persist its plan in the plugin audit table.
     *
     * @param integer $userId
     * @return array
     */
    public function createPreview($userId)
    {
        global $DB;

        $lock = $this->acquireOperationLock();
        if ($lock === false) {
            return [
                'ok'      => false,
                'message' => 'Đang có thao tác Preview hoặc Apply khác chạy. Vui lòng chờ rồi thử lại.',
            ];
        }

        try {
            try {
                $plan = $this->buildPlan();
            } catch (Throwable $e) {
                return [
                    'ok'      => false,
                    'message' => $e->getMessage(),
                ];
            }

            if (empty($plan['rules'])) {
                return [
                    'ok'      => false,
                    'message' => 'Không có Location Rule active hợp lệ để xử lý.',
                ];
            }

            $plan['preview_version'] = '0.3.0';

            // Initialize selective-apply progress for every proposed change.
            foreach ($plan['updates'] as &$update) {
                $update['apply_state'] = 'pending';
                $update['apply_message'] = '';
                $update['selection_key'] = $update['itemtype'] . ':' . (int) $update['items_id'];
            }
            unset($update);
            foreach ($plan['rows'] as &$row) {
                if ($row['status'] === 'change') {
                    $row['apply_state'] = 'pending';
                    $row['apply_message'] = '';
                    $row['selection_key'] = $row['itemtype'] . ':' . (int) $row['items_id'];
                }
            }
            unset($row);

            $encodedSummary = json_encode($plan['summary'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $encodedPlan = json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encodedSummary === false || $encodedPlan === false) {
                return [
                    'ok'      => false,
                    'message' => 'Không thể đóng gói kết quả Preview thành JSON.',
                ];
            }

            // Insert the new plan first so a failed insert does not destroy the
            // currently usable Preview. Older rows are removed after this succeeds.
            $inserted = $DB->insert(self::RUN_TABLE, [
                'users_id'       => (int) $userId,
                'date_created'   => date('Y-m-d H:i:s'),
                'status'         => 'preview',
                'rules_hash'     => $plan['rules_hash'],
                'plan_hash'      => $plan['plan_hash'],
                'summary_json'   => $encodedSummary,
                'plan_json'      => $encodedPlan,
                'apply_log_json' => json_encode([], JSON_UNESCAPED_UNICODE),
            ]);

            if (!$inserted) {
                return [
                    'ok'      => false,
                    'message' => 'Không lưu được Preview mới vào bảng plugin.',
                ];
            }

            $newRunId = (int) $DB->insertId();
            $oldRowsRemoved = $DB->doQuery('DELETE FROM `' . self::RUN_TABLE . '` WHERE `id` <> ' . $newRunId);

            return [
                'ok'      => true,
                'run_id'  => $newRunId,
                'summary' => $plan['summary'],
                'message' => $oldRowsRemoved
                    ? 'Preview mới đã thay Preview trước. Chưa có dữ liệu tài sản nào được cập nhật.'
                    : 'Preview mới đã tạo nhưng không xóa hết bản Preview cũ trong bảng plugin. Hãy kiểm tra bảng runs; Preview mới vẫn được hiển thị.',
            ];
        } finally {
            $this->releaseOperationLock($lock);
        }
    }


    /**
     * Load a previous run.
     *
     * @param integer $runId
     * @return array|null
     */
    public function getRun($runId)
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => '*',
            'FROM'   => self::RUN_TABLE,
            'WHERE'  => ['id' => (int) $runId],
            'LIMIT'  => 1,
        ])->current();

        if (!$row) {
            return null;
        }

        $row['summary'] = json_decode($row['summary_json'], true);
        $row['plan'] = json_decode($row['plan_json'], true);
        $row['apply_log'] = $row['apply_log_json'] ? json_decode($row['apply_log_json'], true) : [];

        return $row;
    }

    /**
     * Return recent runs.
     *
     * @param integer $limit
     * @return array
     */
    public function getRecentRuns($limit = 10)
    {
        global $DB;

        $result = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'users_id', 'date_created', 'date_applied', 'status', 'summary_json'],
            'FROM'   => self::RUN_TABLE,
            'ORDER'  => ['id DESC'],
            'LIMIT'  => max(1, min(20, (int) $limit)),
        ]);

        foreach ($iterator as $row) {
            $row['summary'] = json_decode($row['summary_json'], true);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * Apply selected changes from the current Preview in one or more batches.
     * Active Rules and each selected item current Location are rechecked.
     *
     * @param integer $runId
     * @return array
     */
    public function applyRun($runId, array $selectedKeys)
    {
        global $DB;

        $lock = $this->acquireOperationLock();
        if ($lock === false) {
            return [
                'ok'      => false,
                'message' => 'Đang có thao tác Preview hoặc Apply khác chạy. Vui lòng thử lại sau.',
            ];
        }

        try {
            $run = $this->getRun($runId);
            if (!$run) {
                return ['ok' => false, 'message' => 'Không tìm thấy Preview hiện tại. Preview có thể đã được thay thế.'];
            }
            if ($run['status'] !== 'preview') {
                return ['ok' => false, 'message' => 'Preview hiện tại đã hoàn tất Apply.'];
            }

            $plan = $run['plan'];
            if (!isset($plan['preview_version']) || $plan['preview_version'] !== '0.3.0') {
                return ['ok' => false, 'message' => 'Preview này được tạo bởi phiên bản cũ. Hãy chạy Preview mới trước khi Apply.'];
            }
            $updates = isset($plan['updates']) ? $plan['updates'] : [];
            $safeSelectedKeys = [];
            foreach ($selectedKeys as $selectedKey) {
                if (is_scalar($selectedKey)) {
                    $safeSelectedKeys[] = (string) $selectedKey;
                }
            }
            $selectedSet = array_fill_keys($safeSelectedKeys, true);
            $selectedIndexes = [];
            foreach ($updates as $index => $update) {
                $key = isset($update['selection_key'])
                    ? (string) $update['selection_key']
                    : ($update['itemtype'] . ':' . (int) $update['items_id']);
                if (isset($selectedSet[$key]) && $update['apply_state'] !== 'applied') {
                    $selectedIndexes[] = $index;
                }
            }
            if (!$selectedIndexes) {
                return ['ok' => false, 'message' => 'Bạn chưa chọn thay đổi nào đang chờ Apply.'];
            }

            // Verify that active Rules remain identical, but do not compare the
            // entire plan hash: selected Apply batches intentionally change GLPI
            // data and therefore change the plan after each batch.
            try {
                $freshPlan = $this->buildPlan();
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'Không thể kiểm tra Rules trước Apply: ' . $e->getMessage()];
            }
            if (!hash_equals((string) $run['rules_hash'], (string) $freshPlan['rules_hash'])) {
                return [
                    'ok'      => false,
                    'message' => 'Location Rules đã thay đổi từ lúc Preview. Hãy tạo Preview mới trước khi Apply.',
                ];
            }

            $applyLog = is_array($run['apply_log']) ? $run['apply_log'] : [];
            $applied = 0;
            $failed = 0;
            foreach ($selectedIndexes as $index) {
                $update = $updates[$index];
                $itemtype = $update['itemtype'];
                $itemId = (int) $update['items_id'];
                $oldLocation = (int) $update['old_location_id'];
                $newLocation = (int) $update['new_location_id'];
                $entry = [
                    'itemtype' => $itemtype,
                    'items_id' => $itemId,
                    'name'     => $update['name'],
                    'old'      => $oldLocation,
                    'new'      => $newLocation,
                    'status'   => 'failed',
                    'message'  => '',
                    'date'     => date('Y-m-d H:i:s'),
                ];

                try {
                    $item = getItemForItemtype($itemtype);
                    if (!$item instanceof CommonDBTM) {
                        throw new RuntimeException('Không tìm được lớp GLPI cho đối tượng.');
                    }
                    if (!$item->getFromDB($itemId)) {
                        throw new RuntimeException('Đối tượng không còn tồn tại.');
                    }
                    $current = (int) $item->fields['locations_id'];
                    if ($current !== $oldLocation) {
                        throw new RuntimeException('Location hiện tại không còn bằng Location lúc Preview; dòng này được bỏ qua để tránh ghi đè.');
                    }
                    $ok = $this->updateLocationWithoutComputerCascade($item, $itemtype, $itemId, $newLocation);
                    if (!$ok) {
                        throw new RuntimeException('GLPI từ chối cập nhật đối tượng (kiểm tra quyền Update của loại tài sản).');
                    }
                    $entry['status'] = 'applied';
                    $entry['message'] = 'Đã cập nhật qua GLPI CommonDBTM API';
                    if ($itemtype === 'User' && !$this->saveManagedUserLocation($itemId, $newLocation)) {
                        $entry['message'] .= '; cảnh báo: không lưu được dấu quản lý Location của plugin';
                    }
                    $updates[$index]['apply_state'] = 'applied';
                    $updates[$index]['apply_message'] = $entry['message'];
                    $applied++;
                } catch (Throwable $e) {
                    $entry['message'] = $e->getMessage();
                    $updates[$index]['apply_state'] = 'failed';
                    $updates[$index]['apply_message'] = $entry['message'];
                    $failed++;
                }
                $applyLog[] = $entry;

                // Update the corresponding report row with the processing state.
                foreach ($plan['rows'] as &$reportRow) {
                    if ($reportRow['itemtype'] === $itemtype && (int) $reportRow['items_id'] === $itemId) {
                        $reportRow['apply_state'] = $updates[$index]['apply_state'];
                        $reportRow['apply_message'] = $updates[$index]['apply_message'];
                        break;
                    }
                }
                unset($reportRow);
            }

            $plan['updates'] = $updates;
            $pending = 0;
            foreach ($updates as $update) {
                if ($update['apply_state'] !== 'applied') {
                    $pending++;
                }
            }
            $newStatus = ($pending === 0) ? (($failed > 0) ? 'partial' : 'applied') : 'preview';
            $DB->update(self::RUN_TABLE, [
                'status'          => $newStatus,
                'date_applied'    => ($pending === 0) ? date('Y-m-d H:i:s') : null,
                'plan_json'       => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                'apply_log_json'  => json_encode($applyLog, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ], ['id' => (int) $runId]);

            return [
                'ok'      => ($failed === 0),
                'applied' => $applied,
                'failed'  => $failed,
                'pending' => $pending,
                'message' => ($pending === 0)
                    ? (($failed === 0) ? 'Đã Apply hoàn tất tất cả thay đổi được Preview.' : 'Đã kết thúc Apply; một số dòng lỗi. Có thể tạo Preview mới để kiểm tra lại.')
                    : ('Đã Apply ' . $applied . ' dòng; còn ' . $pending . ' dòng chưa Apply. Có thể chọn tiếp trong Preview hiện tại.'),
            ];
        } finally {
            $this->releaseOperationLock($lock);
        }
    }


    /**
     * Build a complete fresh plan from current GLPI data and active rules.
     *
     * @return array
     */
    private function buildPlan()
    {
        global $DB;

        if (!$DB->tableExists(PluginLocationreapplyOcsData::OCS_LINK_TABLE)) {
            throw new RuntimeException('Không tìm thấy bảng OCS Link: ' . PluginLocationreapplyOcsData::OCS_LINK_TABLE);
        }

        $rulesData = $this->loadFreshRules();
        $rules = $rulesData['objects'];
        $computerResult = $this->buildComputerPlan($rules);
        $computerMap = $computerResult['map'];
        $userResult = $this->buildUserPlan($computerMap);
        $userMap = $userResult['map'];

        // Decorate Computer rows with the assigned User and the User's Entity
        // (department). Location and department remain separate dimensions.
        foreach ($computerResult['rows'] as &$computerRow) {
            $assignedUserId = (int) $computerRow['user_id'];
            if ($assignedUserId > 0 && isset($userMap[$assignedUserId])) {
                $computerRow['user_name'] = $userMap[$assignedUserId]['name'];
                $computerRow['department'] = $userMap[$assignedUserId]['department'];
            }
            if (!empty($computerRow['proposed_location_id'])) {
                $computerRow['new_location'] = $this->locationName($computerRow['proposed_location_id']);
            }
        }
        unset($computerRow);

        foreach ($userResult['rows'] as &$userRow) {
            $userRow['user_name'] = $userRow['name'];
            if (!empty($userRow['proposed_location_id'])) {
                $userRow['new_location'] = $this->locationName($userRow['proposed_location_id']);
            }
        }
        unset($userRow);

        $rows = array_merge($computerResult['rows'], $userResult['rows']);
        $updates = array_merge($computerResult['updates'], $userResult['updates']);

        $assetResult = $this->buildRelatedAssetPlan($computerMap, $userMap);
        foreach ($assetResult['rows'] as &$assetRow) {
            if (!empty($assetRow['proposed_location_id'])) {
                $assetRow['new_location'] = $this->locationName($assetRow['proposed_location_id']);
            }
        }
        unset($assetRow);
        $rows = array_merge($rows, $assetResult['rows']);
        $updates = array_merge($updates, $assetResult['updates']);

        $summary = [
            'generated_at' => date('Y-m-d H:i:s'),
            'rules_active' => count($rules),
            'computers'    => $computerResult['summary'],
            'users'        => $userResult['summary'],
            'assets'       => $assetResult['summary'],
            'total_updates' => count($updates),
            'total_rows'    => count($rows),
        ];

        $ruleHash = $rulesData['hash'];
        $hashData = [
            'rules_hash' => $ruleHash,
            'rows'       => $rows,
            'updates'    => $updates,
        ];
        $planHash = hash('sha256', json_encode($hashData, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return [
            'rules'      => $rulesData['descriptions'],
            'rules_hash' => $ruleHash,
            'plan_hash'  => $planHash,
            'summary'    => $summary,
            'rows'       => $rows,
            'updates'    => $updates,
        ];
    }

    /**
     * Reload active Location Rules from database on every call.
     * Only the explicitly agreed form is accepted: criteria ip and one assign
     * action locations_id. regex_result is rejected.
     *
     * @return array
     */
    private function loadFreshRules()
    {
        $collection = new RuleLocationCollection();
        $collection->getCollectionPart([
            'start'     => 0,
            'limit'     => 0,
            'recursive' => true,
            'childrens' => 0,
            'condition' => 0,
        ]);

        $objects = [];
        $descriptions = [];

        foreach ($collection->RuleList->list as $ruleInfo) {
            if (empty($ruleInfo->fields['is_active'])) {
                continue;
            }

            $ruleId = (int) $ruleInfo->fields['id'];
            $rule = new PluginLocationreapplyPreviewRule();
            if (!$rule->getRuleWithCriteriasAndActions($ruleId, 1, 1)) {
                throw new RuntimeException('Không tải được Location Rule ID ' . $ruleId . '.');
            }

            if (count($rule->criterias) < 1) {
                throw new RuntimeException('Rule ID ' . $ruleId . ' không có criteria.');
            }

            foreach ($rule->criterias as $criterion) {
                if ($criterion->fields['criteria'] !== 'ip') {
                    throw new RuntimeException(
                        'Rule ID ' . $ruleId . ' dùng criteria không hỗ trợ ('
                        . $criterion->fields['criteria'] . '). Chỉ hỗ trợ criteria ip.'
                    );
                }
            }

            if (count($rule->actions) !== 1) {
                throw new RuntimeException('Rule ID ' . $ruleId . ' phải có đúng một action locations_id/assign.');
            }

            $action = reset($rule->actions);
            if (
                $action->fields['field'] !== 'locations_id'
                || $action->fields['action_type'] !== 'assign'
            ) {
                throw new RuntimeException(
                    'Rule ID ' . $ruleId . ' có action không hỗ trợ. Plugin chỉ chấp nhận locations_id / assign; không hỗ trợ regex_result.'
                );
            }

            $targetId = (int) $action->fields['value'];
            $targetName = $this->locationName($targetId);
            if ($targetId <= 0 || $targetName === null) {
                throw new RuntimeException('Rule ID ' . $ruleId . ' trỏ tới Location không tồn tại (ID ' . $targetId . ').');
            }

            $rule->enablePreviewMode();
            $objects[] = $rule;
            $criteriaDesc = [];
            foreach ($rule->criterias as $criterion) {
                $criteriaDesc[] = [
                    'field'     => $criterion->fields['criteria'],
                    'condition' => (int) $criterion->fields['condition'],
                    'pattern'   => (string) $criterion->fields['pattern'],
                ];
            }

            $descriptions[] = [
                'id'          => $ruleId,
                'name'        => (string) $rule->fields['name'],
                'ranking'     => (int) $rule->fields['ranking'],
                'match'       => (string) $rule->fields['match'],
                'criteria'    => $criteriaDesc,
                'location_id' => $targetId,
                'location'    => $targetName,
            ];
        }

        $hash = hash('sha256', json_encode($descriptions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return [
            'objects'     => $objects,
            'descriptions' => $descriptions,
            'hash'        => $hash,
        ];
    }

    /**
     * Build location proposals for active Computers.
     *
     * @param array $rules
     * @return array
     */
    private function buildComputerPlan(array $rules)
    {
        global $DB;

        $map = [];
        $rows = [];
        $updates = [];
        $summary = [
            'checked'       => 0,
            'changed'       => 0,
            'unchanged'     => 0,
            'no_rule_match' => 0,
            'ocs_unresolved' => 0,
            'errors'        => 0,
        ];

        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'users_id', 'locations_id', 'entities_id'],
            'FROM'   => 'glpi_computers',
            'WHERE'  => [
                'is_deleted'  => 0,
                'is_template' => 0,
            ],
            'ORDER'  => ['id'],
        ]);

        foreach ($iterator as $computer) {
            $summary['checked']++;
            $id = (int) $computer['id'];
            $oldLocation = (int) $computer['locations_id'];
            $userId = (int) $computer['users_id'];
            $entityId = (int) $computer['entities_id'];
            $ocs = PluginLocationreapplyOcsData::getForComputer($id);

            $entry = $this->newRow('Computer', $id, $computer['name'], $oldLocation, $userId, $entityId);
            $entry['ip'] = null;
            $entry['rule_id'] = null;
            $entry['source'] = 'OCS IP → GLPI Location Rule';
            $entry['proposed_location_id'] = null;

            $effectiveLocation = null;
            $ruleMatched = false;
            $reason = null;

            if ($ocs['status'] !== 'ok') {
                $reason = $ocs['reason'];
                $summary['ocs_unresolved']++;
                $entry['status'] = 'ocs_unresolved';
                $entry['note'] = $reason;
                if ($oldLocation > 0) {
                    $effectiveLocation = $oldLocation;
                }
            } else {
                $entry['ip'] = $ocs['ip'];
                $matched = $this->matchRules($rules, $ocs['ip']);

                if ($matched === null) {
                    $summary['no_rule_match']++;
                    $entry['status'] = 'no_rule_match';
                    $entry['note'] = 'Không có Location Rule active khớp IP';
                    if ($oldLocation > 0) {
                        $effectiveLocation = $oldLocation;
                    }
                } else {
                    $targetId = (int) $matched['location_id'];
                    $entry['rule_id'] = (int) $matched['rule_id'];
                    $entry['proposed_location_id'] = $targetId;

                    if (!$this->isLocationAllowedForEntity($targetId, $entityId)) {
                        $summary['errors']++;
                        $entry['status'] = 'entity_scope_review';
                        $entry['note'] = 'Location đích không khả dụng trong Entity của Computer';
                        $effectiveLocation = ($oldLocation > 0) ? $oldLocation : null;
                    } else {
                        $ruleMatched = true;
                        $effectiveLocation = $targetId;
                        if ($targetId === $oldLocation) {
                            $summary['unchanged']++;
                            $entry['status'] = 'unchanged';
                        } else {
                            $summary['changed']++;
                            $entry['status'] = 'change';
                            $entry['new_location_id'] = $targetId;
                            $updates[] = $this->newUpdate(
                                'Computer', $id, $computer['name'], $oldLocation, $targetId,
                                'ip_rule', (int) $matched['rule_id'], $userId, $entityId
                            );
                        }
                    }
                }
            }

            $entry['effective_location_id'] = $effectiveLocation;
            $entry['rule_matched'] = $ruleMatched;
            $entry['ocs_status'] = $ocs['status'];
            $map[$id] = [
                'id'                    => $id,
                'name'                  => (string) $computer['name'],
                'users_id'              => $userId,
                'entities_id'           => $entityId,
                'old_location_id'       => $oldLocation,
                'effective_location_id' => $effectiveLocation,
                'rule_matched'          => $ruleMatched,
                'rule_id'               => $entry['rule_id'],
                'ip'                    => $entry['ip'],
                'ocs_status'            => $ocs['status'],
                'reason'                => $reason,
            ];
            $rows[] = $entry;
        }

        return [
            'map'     => $map,
            'rows'    => $rows,
            'updates' => $updates,
            'summary' => $summary,
        ];
    }

    /**
     * Build User location proposals from all active Computers assigned to each User.
     * Existing User locations are preserved. A blank User location is proposed only
     * when every active assigned Computer has a matching rule and all target IDs agree.
     *
     * @param array $computerMap
     * @return array
     */
    private function buildUserPlan(array $computerMap)
    {
        global $DB;

        $userRows = [];
        $userIds = [];
        foreach ($computerMap as $computer) {
            if ($computer['users_id'] > 0) {
                $userIds[$computer['users_id']] = true;
            }
        }

        $users = $this->loadUsers(array_keys($userIds));
        $managedUserLocations = $this->loadManagedUserLocations(array_keys($userIds));
        $groups = [];
        foreach ($computerMap as $computer) {
            $userId = (int) $computer['users_id'];
            if ($userId <= 0) {
                continue;
            }
            if (!isset($groups[$userId])) {
                $groups[$userId] = [];
            }
            $groups[$userId][] = $computer;
        }

        $map = [];
        $rows = [];
        $updates = [];
        $summary = [
            'checked'          => 0,
            'changed'          => 0,
            'keep_existing'    => 0,
            'incomplete'        => 0,
            'multiple_locations' => 0,
        ];

        foreach ($groups as $userId => $computers) {
            if (!isset($users[$userId])) {
                continue;
            }

            $user = $users[$userId];
            $summary['checked']++;
            $currentLocation = (int) $user['locations_id'];
            $managedLocation = isset($managedUserLocations[$userId])
                ? (int) $managedUserLocations[$userId]['managed_location_id']
                : 0;
            $isPluginManaged = ($currentLocation > 0 && $managedLocation > 0 && $currentLocation === $managedLocation);
            $isManualOverride = ($currentLocation > 0 && !$isPluginManaged);
            $locationIds = [];
            $unresolved = [];

            foreach ($computers as $computer) {
                if (!$computer['rule_matched'] || !$computer['effective_location_id']) {
                    $unresolved[] = $computer['id'];
                    continue;
                }
                $locationIds[(int) $computer['effective_location_id']] = true;
            }

            $effectiveLocation = null;
            $source = null;
            $status = 'incomplete';
            $note = '';

            // A manually set User Location is never overwritten. A Location
            // previously populated by this plugin may be refreshed when the
            // current Computer rules yield a new unambiguous result.
            if ($isManualOverride) {
                $effectiveLocation = $currentLocation;
                $source = 'existing_user_location';
                $status = 'keep_existing';
                $summary['keep_existing']++;
                $note = 'User có Location được thiết lập ngoài plugin; giữ nguyên';
            } elseif (count($unresolved) > 0) {
                $effectiveLocation = $isPluginManaged ? $currentLocation : null;
                $source = $isPluginManaged ? 'plugin_managed_user_location' : null;
                $status = 'incomplete';
                $summary['incomplete']++;
                $note = $isPluginManaged
                    ? 'Thiếu dữ liệu Computer; giữ Location do plugin đã xác định trước đó'
                    : 'Có Computer được giao chưa xác định được Location từ IP Rule';
            } elseif (count($locationIds) > 1) {
                $effectiveLocation = $isPluginManaged ? $currentLocation : null;
                $source = $isPluginManaged ? 'plugin_managed_user_location' : null;
                $status = 'multiple_locations';
                $summary['multiple_locations']++;
                $note = $isPluginManaged
                    ? 'Computer hiện có nhiều Location khác nhau; giữ Location plugin đã xác định trước đó'
                    : 'Các Computer được giao có Location khác nhau';
            } elseif (count($locationIds) === 1) {
                $targetId = (int) key($locationIds);
                if ($this->isLocationAllowedForEntity($targetId, (int) $user['entities_id'])) {
                    $effectiveLocation = $targetId;
                    $source = 'assigned_computer_rules';
                    if ($targetId === $currentLocation) {
                        $status = 'unchanged';
                        $summary['keep_existing']++;
                        $note = $isPluginManaged
                            ? 'Location do plugin quản lý vẫn khớp Computer được giao'
                            : 'User đã có đúng Location theo Computer được giao';
                    } else {
                        $status = 'change';
                        $summary['changed']++;
                        $updates[] = $this->newUpdate(
                            'User', (int) $userId, $user['name'], $currentLocation, $targetId,
                            $source, null, (int) $userId, (int) $user['entities_id']
                        );
                        $note = 'Đề xuất Location theo Computer được giao';
                    }
                } else {
                    $effectiveLocation = $isPluginManaged ? $currentLocation : null;
                    $source = $isPluginManaged ? 'plugin_managed_user_location' : null;
                    $status = 'incomplete';
                    $summary['incomplete']++;
                    $note = 'Location của Computer không khả dụng trong Entity của User';
                }
            } else {
                $effectiveLocation = $isPluginManaged ? $currentLocation : null;
                $source = $isPluginManaged ? 'plugin_managed_user_location' : null;
                $status = 'incomplete';
                $summary['incomplete']++;
                $note = 'User không có Computer được giao có Location từ Rule';
            }

            $map[$userId] = [
                'id'                    => (int) $userId,
                'name'                  => $user['name'],
                'entities_id'           => (int) $user['entities_id'],
                'department'            => $user['department'],
                'location_id'           => $effectiveLocation,
                'source'                => $source,
                'status'                => $status,
                'assigned_computers'    => count($computers),
                'unresolved_computers'  => count($unresolved),
            ];

            $row = $this->newRow('User', (int) $userId, $user['name'], $currentLocation, (int) $userId, (int) $user['entities_id']);
            $row['user_name'] = $user['name'];
            $row['department'] = $user['department'];
            $row['source'] = ($source === 'existing_user_location')
                ? 'Location đã được quản trị viên thiết lập'
                : 'Computer được giao → Location Rule';
            $row['proposed_location_id'] = in_array($status, ['change', 'unchanged', 'keep_existing'], true)
                ? $effectiveLocation
                : null;
            $row['status'] = $status;
            $row['note'] = $note;
            $row['new_location_id'] = ($status === 'change') ? $effectiveLocation : null;
            $row['assigned_computers'] = count($computers);
            $row['unresolved_computers'] = count($unresolved);
            $rows[] = $row;
        }

        // Make every active User available as a report source, including Users
        // without a Computer or without a Location. They remain unresolved in that case.
        $allUsers = $this->loadUsers([]);
        foreach ($allUsers as $userId => $user) {
            if (!isset($map[$userId])) {
                $existingLocation = (int) $user['locations_id'];
                $map[$userId] = [
                    'id'                   => (int) $userId,
                    'name'                 => $user['name'],
                    'entities_id'          => (int) $user['entities_id'],
                    'department'           => $user['department'],
                    'location_id'          => ($existingLocation > 0) ? $existingLocation : null,
                    'source'               => ($existingLocation > 0) ? 'existing_user_location' : null,
                    'status'               => ($existingLocation > 0) ? 'keep_existing' : 'no_location',
                    'assigned_computers'   => 0,
                    'unresolved_computers' => 0,
                ];
            } else {
                $map[$userId]['name'] = $user['name'];
                $map[$userId]['department'] = $user['department'];
                $map[$userId]['entities_id'] = (int) $user['entities_id'];
                if (empty($map[$userId]['location_id']) && (int) $user['locations_id'] > 0) {
                    $map[$userId]['location_id'] = (int) $user['locations_id'];
                    $map[$userId]['source'] = 'existing_user_location';
                }
            }
        }

        return [
            'map'     => $map,
            'rows'    => $rows,
            'updates' => $updates,
            'summary' => $summary,
        ];
    }

    /**
     * Plan locations for related asset types.
     * Printer uses its assigned manager/user. Monitor and Peripheral prefer linked
     * Computer; without a Computer link they use the assigned User.
     * Generic Object itemtypes registered by GLPI are included when they expose
     * users_id and locations_id.
     *
     * @param array $computerMap
     * @param array $userMap
     * @return array
     */
    private function buildRelatedAssetPlan(array $computerMap, array $userMap)
    {
        global $DB;

        $rows = [];
        $updates = [];
        $summary = [
            'checked'       => 0,
            'changed'       => 0,
            'unchanged'     => 0,
            'unresolved'    => 0,
            'skipped_virtual_printer' => 0,
            'entity_scope_review' => 0,
            'by_type'       => [],
        ];

        $types = $this->getRelatedAssetTypes();
        $relations = $this->loadComputerRelations();

        foreach ($types as $assetType) {
            $item = getItemForItemtype($assetType);
            if (!$item instanceof CommonDBTM) {
                continue;
            }

            $table = $item->getTable();
            if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'locations_id')) {
                continue;
            }

            $fields = ['id', 'locations_id'];
            foreach (['name', 'users_id', 'entities_id', 'is_deleted', 'is_template'] as $field) {
                if ($DB->fieldExists($table, $field)) {
                    $fields[] = $field;
                }
            }

            $where = [];
            if ($DB->fieldExists($table, 'is_deleted')) {
                $where['is_deleted'] = 0;
            }
            if ($DB->fieldExists($table, 'is_template')) {
                $where['is_template'] = 0;
            }

            $query = [
                'SELECT' => $fields,
                'FROM'   => $table,
                'ORDER'  => ['id'],
            ];
            if (count($where) > 0) {
                $query['WHERE'] = $where;
            }
            $iterator = $DB->request($query);

            $typeSummary = [
                'checked' => 0,
                'changed' => 0,
                'unchanged' => 0,
                'unresolved' => 0,
                'skipped_virtual_printer' => 0,
            ];

            foreach ($iterator as $asset) {
                $summary['checked']++;
                $typeSummary['checked']++;

                $id = (int) $asset['id'];
                $name = isset($asset['name']) ? (string) $asset['name'] : ($assetType . ' #' . $id);
                $oldLocation = (int) $asset['locations_id'];
                $userId = isset($asset['users_id']) ? (int) $asset['users_id'] : 0;
                $entityId = isset($asset['entities_id']) ? (int) $asset['entities_id'] : 0;
                $row = $this->newRow($assetType, $id, $name, $oldLocation, $userId, $entityId);
                $row['department'] = isset($userMap[$userId]) ? $userMap[$userId]['department'] : '';
                $row['user_name'] = isset($userMap[$userId]) ? $userMap[$userId]['name'] : '';
                $row['source'] = '';
                $row['proposed_location_id'] = null;

                if ($assetType === 'Printer' && $this->isVirtualPrinter($name)) {
                    $summary['skipped_virtual_printer']++;
                    $typeSummary['skipped_virtual_printer']++;
                    $row['status'] = 'skipped_virtual_printer';
                    $row['note'] = 'Tên máy in có dấu hiệu là máy in ảo; tạm bỏ qua để tránh gán vị trí vật lý sai';
                    $rows[] = $row;
                    continue;
                }

                $targetId = null;
                $source = null;
                $sourceNote = '';

                if ($assetType === 'Printer') {
                    // Printer's users_id represents the assigned manager in this workflow.
                    if ($userId > 0 && isset($userMap[$userId]) && $userMap[$userId]['location_id']) {
                        $targetId = (int) $userMap[$userId]['location_id'];
                        $source = 'user_manager';
                        $sourceNote = 'Location của User quản lý Printer';
                    }
                } else {
                    $linkedComputerIds = isset($relations[$assetType][$id]) ? $relations[$assetType][$id] : [];

                    // When a linked Monitor/Peripheral has no direct User field,
                    // show the assigned User of its single linked Computer. This
                    // affects report attribution only; it never changes users_id.
                    if ($userId <= 0 && count($linkedComputerIds) === 1) {
                        $linkedComputerId = (int) reset($linkedComputerIds);
                        if (isset($computerMap[$linkedComputerId])) {
                            $computerUserId = (int) $computerMap[$linkedComputerId]['users_id'];
                            if ($computerUserId > 0 && isset($userMap[$computerUserId])) {
                                $row['user_id'] = $computerUserId;
                                $row['user_name'] = $userMap[$computerUserId]['name'];
                                $row['department'] = $userMap[$computerUserId]['department'];
                            }
                        }
                    }

                    if (count($linkedComputerIds) > 0) {
                        $computerLocations = [];
                        $missingComputerLocation = false;
                        foreach ($linkedComputerIds as $computerId) {
                            if (!isset($computerMap[$computerId]) || !$computerMap[$computerId]['effective_location_id']) {
                                $missingComputerLocation = true;
                                break;
                            }
                            $computerLocations[(int) $computerMap[$computerId]['effective_location_id']] = true;
                        }

                        if (!$missingComputerLocation && count($computerLocations) === 1) {
                            $targetId = (int) key($computerLocations);
                            $source = 'linked_computer';
                            $sourceNote = 'Location của Computer liên kết';
                        } elseif (count($computerLocations) > 1) {
                            $sourceNote = 'Liên kết nhiều Computer có Location khác nhau';
                        } else {
                            $sourceNote = 'Computer liên kết chưa xác định được Location';
                        }
                    } elseif ($userId > 0 && isset($userMap[$userId]) && $userMap[$userId]['location_id']) {
                        $targetId = (int) $userMap[$userId]['location_id'];
                        $source = 'assigned_user';
                        $sourceNote = 'Location của User được giao';
                    }
                }

                $row['source'] = $sourceNote;
                if (!$targetId) {
                    $summary['unresolved']++;
                    $typeSummary['unresolved']++;
                    $row['status'] = 'unresolved';
                    $row['note'] = $sourceNote !== '' ? $sourceNote : 'Chưa có Computer/User với Location xác định được';
                    $rows[] = $row;
                    continue;
                }

                if (!$this->isLocationAllowedForEntity($targetId, $entityId)) {
                    $summary['entity_scope_review']++;
                    $typeSummary['unresolved']++;
                    $row['status'] = 'entity_scope_review';
                    $row['note'] = 'Location nguồn không khả dụng trong Entity của tài sản';
                    $rows[] = $row;
                    continue;
                }

                $row['proposed_location_id'] = $targetId;
                if ($targetId === $oldLocation) {
                    $summary['unchanged']++;
                    $typeSummary['unchanged']++;
                    $row['status'] = 'unchanged';
                    $row['note'] = 'Location đã phù hợp với nguồn hiện tại';
                } else {
                    $summary['changed']++;
                    $typeSummary['changed']++;
                    $row['status'] = 'change';
                    $row['new_location_id'] = $targetId;
                    $updates[] = $this->newUpdate(
                        $assetType, $id, $name, $oldLocation, $targetId,
                        $source, null, $userId, $entityId
                    );
                    $row['note'] = 'Location sẽ được cập nhật theo nguồn hiện tại';
                }

                $rows[] = $row;
            }

            $summary['by_type'][$assetType] = $typeSummary;
        }

        return [
            'rows'    => $rows,
            'updates' => $updates,
            'summary' => $summary,
        ];
    }

    /**
     * Itemtypes considered for inventory preparation.
     * Generic Object types registered in GLPI's location_types list are added
     * dynamically; no hard-coded custom table IDs are used.
     *
     * @return array
     */
    private function getRelatedAssetTypes()
    {
        global $CFG_GLPI;

        $types = ['Monitor', 'Printer', 'Peripheral', 'Phone', 'NetworkEquipment'];
        $locationTypes = isset($CFG_GLPI['location_types']) ? $CFG_GLPI['location_types'] : [];

        foreach ($locationTypes as $type) {
            if (strpos($type, 'PluginGenericobject') === 0 && class_exists($type)) {
                $item = getItemForItemtype($type);
                if ($item instanceof CommonDBTM && $item->maybeLocated()) {
                    $types[] = $type;
                }
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Load Computer_Item relations for supported connected itemtypes.
     *
     * @return array
     */
    private function loadComputerRelations()
    {
        global $DB;

        $map = [];
        if (!$DB->tableExists('glpi_computers_items')) {
            return $map;
        }

        $relationWhere = [
            'itemtype' => ['Monitor', 'Peripheral', 'Phone'],
        ];
        if ($DB->fieldExists('glpi_computers_items', 'is_deleted')) {
            $relationWhere['is_deleted'] = 0;
        }

        $iterator = $DB->request([
            'SELECT' => ['computers_id', 'itemtype', 'items_id'],
            'FROM'   => 'glpi_computers_items',
            'WHERE'  => $relationWhere,
            'ORDER'  => ['itemtype', 'items_id', 'computers_id'],
        ]);

        foreach ($iterator as $row) {
            $type = $row['itemtype'];
            $itemId = (int) $row['items_id'];
            $computerId = (int) $row['computers_id'];
            if (!isset($map[$type])) {
                $map[$type] = [];
            }
            if (!isset($map[$type][$itemId])) {
                $map[$type][$itemId] = [];
            }
            $map[$type][$itemId][$computerId] = $computerId;
        }

        foreach ($map as $type => $items) {
            foreach ($items as $itemId => $computerIds) {
                $map[$type][$itemId] = array_values($computerIds);
            }
        }

        return $map;
    }

    /**
     * Load Location values previously populated by this plugin for Users.
     * This allows a plugin-managed User Location to follow changed Computer
     * rules while preserving Locations manually set by administrators.
     *
     * @param array $userIds
     * @return array
     */
    private function loadManagedUserLocations(array $userIds)
    {
        global $DB;

        if (count($userIds) === 0 || !$DB->tableExists('glpi_plugin_locationreapply_managed')) {
            return [];
        }

        $result = [];
        $iterator = $DB->request([
            'SELECT' => ['items_id', 'managed_location_id'],
            'FROM'   => 'glpi_plugin_locationreapply_managed',
            'WHERE'  => [
                'itemtype' => 'User',
                'items_id' => $userIds,
            ],
        ]);

        foreach ($iterator as $row) {
            $result[(int) $row['items_id']] = [
                'managed_location_id' => (int) $row['managed_location_id'],
            ];
        }

        return $result;
    }

    /**
     * Persist the plugin-managed Location marker after a successful User update.
     *
     * @param integer $userId
     * @param integer $locationId
     * @return boolean
     */
    private function saveManagedUserLocation($userId, $locationId)
    {
        global $DB;

        $table = 'glpi_plugin_locationreapply_managed';
        if (!$DB->tableExists($table)) {
            return false;
        }

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => [
                'itemtype' => 'User',
                'items_id' => (int) $userId,
            ],
            'LIMIT' => 1,
        ])->current();

        $values = [
            'managed_location_id' => (int) $locationId,
            'source'              => 'assigned_computer_rules',
            'date_mod'            => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            return (bool) $DB->update($table, $values, ['id' => (int) $existing['id']]);
        }

        $values['itemtype'] = 'User';
        $values['items_id'] = (int) $userId;
        return (bool) $DB->insert($table, $values);
    }

    /**
     * Bulk-load User data and their User Entity (department) path.
     *
     * @param array $userIds Empty means all active Users.
     * @return array
     */
    private function loadUsers(array $userIds)
    {
        global $DB;

        $where = [
            'glpi_users.is_deleted' => 0,
            'glpi_users.is_active'  => 1,
        ];
        if (count($userIds) > 0) {
            $where['glpi_users.id'] = $userIds;
        }

        $iterator = $DB->request([
            'SELECT' => [
                'id',
                'name',
                'entities_id',
                'locations_id',
            ],
            'FROM'  => 'glpi_users',
            'WHERE' => $where,
        ]);

        $users = [];
        $entityNames = [];
        foreach ($iterator as $row) {
            $entityId = (int) $row['entities_id'];
            if (!array_key_exists($entityId, $entityNames)) {
                $entity = new Entity();
                $entityNames[$entityId] = $entity->getFromDB($entityId)
                    ? (string) $entity->fields['name']
                    : '';
            }

            $users[(int) $row['id']] = [
                'id'          => (int) $row['id'],
                'name'        => (string) $row['name'],
                'entities_id' => $entityId,
                'locations_id' => (int) $row['locations_id'],
                'department'  => $entityNames[$entityId],
            ];
        }

        return $users;
    }

    /**
     * Match IP against Rules in GLPI order and return the first result.
     * Rule::process() is intentionally not called because it fires RULE_MATCHED hooks.
     *
     * @param array $rules
     * @param string $ip
     * @return array|null
     */
    private function matchRules(array $rules, $ip)
    {
        foreach ($rules as $rule) {
            $rule->regex_results = [];
            $rule->criterias_results = [];

            $input = ['ip' => $ip];
            $params = [];
            $output = [];
            $input = $rule->prepareInputDataForProcess($input, $params);

            if (!$rule->validateCriterias([])) {
                continue;
            }

            if (!$rule->checkCriterias($input)) {
                continue;
            }

            $output = $rule->executeActions($output, $params, $input);
            if (!isset($output['locations_id'])) {
                throw new RuntimeException('Rule ID ' . $rule->fields['id'] . ' không trả về locations_id.');
            }

            return [
                'rule_id'     => (int) $rule->fields['id'],
                'location_id' => (int) $output['locations_id'],
            ];
        }

        return null;
    }

    /**
     * Check whether the Location is available in an item's Entity.
     * A Location in the same Entity is allowed; a recursive Location in an
     * ancestor Entity is also allowed.
     *
     * @param integer $locationId
     * @param integer $itemEntityId
     * @return boolean
     */
    private function isLocationAllowedForEntity($locationId, $itemEntityId)
    {
        $location = new Location();
        if (!$location->getFromDB((int) $locationId)) {
            return false;
        }

        $locationEntity = (int) $location->fields['entities_id'];
        $itemEntityId = (int) $itemEntityId;

        if ($locationEntity === $itemEntityId) {
            return true;
        }

        if (!(int) $location->fields['is_recursive']) {
            return false;
        }

        // Do not call getAncestorsOf() here: on GLPI 10.0.x it may populate
        // ancestors_cache in glpi_entities. Preview must not write to core data.
        $ancestors = $this->getEntityAncestorsReadOnly($itemEntityId);
        return isset($ancestors[$locationEntity]);
    }

    /**
     * Read an Entity's ancestor chain without GLPI's helper that may persist
     * ancestors_cache. This keeps Preview read-only for core GLPI tables.
     *
     * @param integer $entityId
     * @return array<int, int>
     */
    private function getEntityAncestorsReadOnly($entityId)
    {
        global $DB;

        $entityId = (int) $entityId;
        if (isset($this->entityAncestorsCache[$entityId])) {
            return $this->entityAncestorsCache[$entityId];
        }

        $ancestors = [];
        $currentId = $entityId;
        $visited = [];

        while ($currentId >= 0 && !isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $ancestors[$currentId] = $currentId;

            if ($currentId === 0) {
                break;
            }

            $parentRow = $DB->request([
                'SELECT' => ['entities_id'],
                'FROM'   => 'glpi_entities',
                'WHERE'  => ['id' => $currentId],
                'LIMIT'  => 1,
            ])->current();

            if (!$parentRow) {
                break;
            }

            $parentId = (int) $parentRow['entities_id'];
            if ($parentId === $currentId) {
                break;
            }
            $currentId = $parentId;
        }

        $this->entityAncestorsCache[$entityId] = $ancestors;
        return $ancestors;
    }

    /**
     * Display label for a Location including its ID to distinguish duplicate names
     * in different Entities.
     *
     * @param integer $locationId
     * @return string|null
     */
    private function locationName($locationId)
    {
        $locationId = (int) $locationId;
        if ($locationId <= 0) {
            return null;
        }

        if (!array_key_exists($locationId, $this->locationCache)) {
            $location = new Location();
            if (!$location->getFromDB($locationId)) {
                $this->locationCache[$locationId] = null;
            } else {
                $name = $location->fields['completename'];
                if ($name === '' || $name === null) {
                    $name = $location->fields['name'];
                }
                $this->locationCache[$locationId] = '[' . $locationId . '] ' . $name;
            }
        }

        return $this->locationCache[$locationId];
    }

    /**
     * Check common virtual printer names. This is intentionally conservative.
     *
     * @param string $name
     * @return boolean
     */
    private function isVirtualPrinter($name)
    {
        return (bool) preg_match(
            '/(pdf|snagit|xps|onenote|fax|virtual|print\s*to\s*file|adobe|foxit|bullzip|nitro|baocaonoibo|bao\s*cao\s*noi\s*bo)/iu',
            (string) $name
        );
    }

    /**
     * Common row format used by the report.
     */
    private function newRow($itemtype, $id, $name, $oldLocation, $userId, $entityId)
    {
        return [
            'itemtype'              => (string) $itemtype,
            'items_id'              => (int) $id,
            'name'                  => (string) $name,
            'ip'                    => null,
            'user_id'               => (int) $userId,
            'user_name'             => '',
            'department'            => '',
            'entity_id'             => (int) $entityId,
            'old_location_id'       => (int) $oldLocation,
            'new_location_id'       => null,
            'proposed_location_id'  => null,
            'old_location'          => $this->locationName($oldLocation),
            'new_location'          => null,
            'rule_id'               => null,
            'source'                => '',
            'status'                => '',
            'note'                  => '',
        ];
    }

    /**
     * Create an update action.
     */
    private function newUpdate($itemtype, $id, $name, $oldLocation, $newLocation, $source, $ruleId, $userId, $entityId)
    {
        return [
            'itemtype'         => (string) $itemtype,
            'items_id'         => (int) $id,
            'name'             => (string) $name,
            'old_location_id'  => (int) $oldLocation,
            'new_location_id'  => (int) $newLocation,
            'source'           => (string) $source,
            'rule_id'          => $ruleId ? (int) $ruleId : null,
            'user_id'          => (int) $userId,
            'entity_id'        => (int) $entityId,
        ];
    }

    /**
     * Update one item's Location through GLPI API. Computer updates are wrapped
     * with a request-local guard to prevent GLPI's optional automatic Location
     * cascade from overwriting the plugin's explicit per-item decisions.
     *
     * @param CommonDBTM $item
     * @param string $itemtype
     * @param integer $itemId
     * @param integer $locationId
     * @return boolean
     */
    private function updateLocationWithoutComputerCascade($item, $itemtype, $itemId, $locationId)
    {
        global $CFG_GLPI;

        if ($itemtype !== 'Computer') {
            return (bool) $item->update([
                'id'           => (int) $itemId,
                'locations_id' => (int) $locationId,
            ]);
        }

        $hadSetting = array_key_exists('is_location_autoupdate', $CFG_GLPI);
        $previousSetting = $hadSetting ? $CFG_GLPI['is_location_autoupdate'] : null;
        $CFG_GLPI['is_location_autoupdate'] = false;

        try {
            return (bool) $item->update([
                'id'           => (int) $itemId,
                'locations_id' => (int) $locationId,
            ]);
        } finally {
            if ($hadSetting) {
                $CFG_GLPI['is_location_autoupdate'] = $previousSetting;
            } else {
                unset($CFG_GLPI['is_location_autoupdate']);
            }
        }
    }

    /**
     * Acquire a single-process Preview/Apply operation lock.
     *
     * @return resource|false
     */
    private function acquireOperationLock()
    {
        if (!defined('GLPI_VAR_DIR')) {
            return false;
        }

        $dir = rtrim(GLPI_VAR_DIR, '/') . '/_plugins/locationreapply';
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }

        $handle = @fopen($dir . '/operation.lock', 'c');
        if (!$handle) {
            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }

        return $handle;
    }

    /**
     * Release Preview/Apply operation lock.
     *
     * @param resource $handle
     * @return void
     */
    private function releaseOperationLock($handle)
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}

/**
 * RuleLocation subclass exposing its preview flag without changing GLPI core.
 */
class PluginLocationreapplyPreviewRule extends RuleLocation
{
    public function enablePreviewMode()
    {
        $this->is_preview = true;
    }
}
