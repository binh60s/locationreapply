<?php

include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/ocsdata.class.php';
require_once __DIR__ . '/../inc/service.class.php';

Session::checkRight('config', UPDATE);

$service = new PluginLocationreapplyService();
$baseUrl = Plugin::getWebDir('locationreapply', true) . '/front/index.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
    if ($action === 'preview') {
        $result = $service->createPreview(Session::getLoginUserID());
        Session::addMessageAfterRedirect(
            $result['message'],
            false,
            !empty($result['ok']) ? INFO : ERROR
        );
        if (!empty($result['ok'])) {
            Html::redirect($baseUrl . '?run_id=' . (int) $result['run_id']);
        }
    } elseif ($action === 'apply') {
        $runId = isset($_POST['run_id']) ? (int) $_POST['run_id'] : 0;
        $selected = isset($_POST['selected_updates']) && is_array($_POST['selected_updates']) ? $_POST['selected_updates'] : [];
        $result = $service->applyRun($runId, $selected);
        Session::addMessageAfterRedirect(
            $result['message'],
            false,
            !empty($result['ok']) ? INFO : ERROR
        );
        Html::redirect($baseUrl . ($runId > 0 ? '?run_id=' . $runId : ''));
    }

    Html::redirect($baseUrl);
}

$requestedRunId = isset($_GET['run_id']) ? (int) $_GET['run_id'] : 0;
$run = ($requestedRunId > 0) ? $service->getRun($requestedRunId) : null;
if (!$run) {
    $recent = $service->getRecentRuns(1);
    if (count($recent) > 0) {
        $run = $service->getRun((int) $recent[0]['id']);
    }
}

function plugin_locationreapply_h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function plugin_locationreapply_status_label($status)
{
    $labels = [
        'change'               => 'Sẽ cập nhật',
        'unchanged'            => 'Đã phù hợp',
        'no_rule_match'        => 'Không khớp Rule',
        'ocs_unresolved'       => 'Thiếu OCS/IP',
        'entity_scope_review'  => 'Cần kiểm tra Entity',
        'keep_existing'        => 'Giữ Location User',
        'incomplete'           => 'Chưa đủ dữ liệu',
        'multiple_locations'   => 'Nhiều Location',
        'skipped_virtual_printer' => 'Bỏ qua máy in ảo',
        'unresolved'           => 'Chưa xác định',
    ];

    return isset($labels[$status]) ? $labels[$status] : $status;
}

function plugin_locationreapply_status_class($status)
{
    if ($status === 'change') {
        return 'badge bg-warning text-dark';
    }
    if ($status === 'unchanged' || $status === 'keep_existing') {
        return 'badge bg-success';
    }
    return 'badge bg-secondary';
}

Html::header('Chuẩn bị kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'pluginlocationreapplymenu');


echo '<style>
.locationreapply-results-wrap {
    display: block;
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

.locationreapply-results-table {
    width: 2100px;
    min-width: 2100px;
    table-layout: fixed;
}
.locationreapply-results-table th,
.locationreapply-results-table td {
    white-space: nowrap;
    vertical-align: middle;
    padding: 0.5rem 0.65rem;
    overflow: hidden;
    text-overflow: ellipsis;
}
.locationreapply-results-table th:nth-child(1), .locationreapply-results-table td:nth-child(1) { width: 78px; }
.locationreapply-results-table th:nth-child(2), .locationreapply-results-table td:nth-child(2) { width: 110px; }
.locationreapply-results-table th:nth-child(3), .locationreapply-results-table td:nth-child(3) { width: 70px; }
.locationreapply-results-table th:nth-child(4), .locationreapply-results-table td:nth-child(4) { width: 210px; }
.locationreapply-results-table th:nth-child(5), .locationreapply-results-table td:nth-child(5) { width: 150px; }
.locationreapply-results-table th:nth-child(6), .locationreapply-results-table td:nth-child(6) { width: 140px; }
.locationreapply-results-table th:nth-child(7), .locationreapply-results-table td:nth-child(7) { width: 190px; }
.locationreapply-results-table th:nth-child(8), .locationreapply-results-table td:nth-child(8) { width: 250px; }
.locationreapply-results-table th:nth-child(9), .locationreapply-results-table td:nth-child(9) { width: 250px; }
.locationreapply-results-table th:nth-child(10), .locationreapply-results-table td:nth-child(10) { width: 240px; }
.locationreapply-results-table th:nth-child(11), .locationreapply-results-table td:nth-child(11) { width: 180px; }
.locationreapply-results-table th:nth-child(12), .locationreapply-results-table td:nth-child(12) { width: 350px; }
.locationreapply-results-table th.locationreapply-sortable {
    cursor: pointer;
    user-select: none;
}
.locationreapply-results-table th.locationreapply-sortable:hover {
    background: var(--bs-tertiary-bg, #e9ecef);
}
.locationreapply-results-table th .locationreapply-sort-indicator {
    margin-left: 0.25rem;
    opacity: 0.65;
}
.locationreapply-filterbar {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    align-items: center;
    margin: 0.5rem 0 0.75rem;
}
.locationreapply-filterbar input,
.locationreapply-filterbar select {
    min-width: 200px;
    max-width: 100%;
    font-size: 1.05rem;
    min-height: 44px;
    padding-top: 0.45rem;
    padding-bottom: 0.45rem;
}
.locationreapply-filterbar .locationreapply-search {
    min-width: 280px;
    flex: 1 1 300px;
}
.locationreapply-results-count {
    flex-basis: 100%;
    color: var(--bs-secondary-color, #6c757d);
    font-size: 0.875rem;
}
.locationreapply-results-table td.locationreapply-note {
    white-space: normal !important;
    overflow-wrap: break-word;
    line-height: 1.45;
}
.locationreapply-toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 0.65rem;
    max-width: 100%;
    margin-bottom: 0.75rem;
}
.locationreapply-toolbar-group {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    align-items: center;
    padding: 0.4rem;
    border: 1px solid var(--bs-border-color, #dee2e6);
    border-radius: 0.375rem;
    max-width: 100%;
}
.locationreapply-toolbar .btn {
    white-space: nowrap;
}
.locationreapply-toolbar-apply {
    margin-left: auto;
}
.locationreapply-toolbar-help {
    flex-basis: 100%;
}
@media (max-width: 900px) {
    .locationreapply-toolbar-apply { margin-left: 0; }
}

.apply-log-scroll {
  scrollbar-width: thin;
  scrollbar-color: rgba(96, 111, 145, 0.8) transparent;
}

.apply-log-scroll::-webkit-scrollbar {
  width: 5px;
  height: 5px;
}

.apply-log-scroll::-webkit-scrollbar-track {
  background: transparent;
}

.apply-log-scroll::-webkit-scrollbar-thumb {
  background: rgba(96, 111, 145, 0.8);
  border-radius: 999px;
}

.apply-log-scroll thead th {
  position: sticky;
  top: 0;
  z-index: 1;
}


</style>';


echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap mb-3'>";
echo "<div><h2><i class='ti ti-map-pin-cog me-2'></i>Chuẩn bị kiểm kê</h2>";
echo "<p class='text-muted mb-0'><b>Trang này dành cho IT, Admin gán lại vị trí của máy tính.<br/>
Dựa trên lớp IP xác định vị trí đặt máy tính. Khi đó cũng xác định vị trí ngồi của user sử dụng máy đó.<br/>
Tính lại Location từ OCS, Location Rules và quan hệ giao/ghép thiết bị.<br/> Preview không thay đổi tài sản.</b></p></div>";
echo "<div class='d-flex gap-2'>";
echo "<form id='locationreapply-preview-form' method='post' action='" . plugin_locationreapply_h($baseUrl) . "' onsubmit=\"var b=this.querySelector('button[type=submit]'); if(b){b.disabled=true;b.innerHTML='Đang Preview…';} return true;\">";
echo "<input type='hidden' name='action' value='preview'>";
echo "<input type='hidden' name='_glpi_csrf_token' value='" . plugin_locationreapply_h(Session::getNewCSRFToken(true)) . "'>";
echo "<button type='submit' class='btn btn-primary'><i class='ti ti-refresh me-1'></i> Chuẩn bị kiểm kê / Preview</button>";
echo "</form>";
echo "</div></div>";

echo "<div class='alert alert-info'>";
echo "<strong>Thứ tự xử lý:</strong> Computer (OCS IP → Location Rules) → User (nếu chưa có Location, suy ra từ tất cả Computer được giao) → Monitor/Peripheral (ưu tiên Computer liên kết, nếu không có thì theo User) → Printer (theo User quản lý).";
echo "<br><strong>Phòng ban:</strong> lấy từ Entity của User; không dùng Group. Thiết bị chưa giao User vẫn để trống users_id; trách nhiệm nghiệp vụ mặc định thuộc Trưởng phòng HC-NS, không ghi vào Technician in Charge/users_id_tech.";
echo "<br><strong>Máy in ảo:</strong> tên có dấu hiệu PDF/Snagit/XPS/Fax/Virtual/BAOCAONOIBO được bỏ qua để tránh gán Location vật lý sai.";
echo "</div>";

if ($run) {
    $plan = is_array($run['plan']) ? $run['plan'] : [];
    $summary = is_array($run['summary']) ? $run['summary'] : [];
    $rows = isset($plan['rows']) && is_array($plan['rows']) ? $plan['rows'] : [];
    $updates = isset($plan['updates']) && is_array($plan['updates']) ? $plan['updates'] : [];
    $pendingUpdates = array_filter($updates, function ($u) { return !isset($u['apply_state']) || $u['apply_state'] !== 'applied'; });
    $isLegacyPreview = (!isset($plan['preview_version']) || $plan['preview_version'] !== '0.3.0');

    echo "<div class='card mb-3'><div class='card-header d-flex justify-content-between flex-wrap'>";
    echo "<strong>Preview #" . (int) $run['id'] . "</strong>";
    echo "<span class='text-muted'>Tạo lúc: " . plugin_locationreapply_h($run['date_created']) . " | Trạng thái: " . plugin_locationreapply_h($run['status']) . "</span>";
    echo "</div><div class='card-body'>";

    echo "<div class='row g-3 mb-3'>";
    $cards = [
        ['label' => 'Rules active', 'value' => isset($summary['rules_active']) ? $summary['rules_active'] : 0],
        ['label' => 'Computer kiểm tra', 'value' => isset($summary['computers']['checked']) ? $summary['computers']['checked'] : 0],
        ['label' => 'User có Computer', 'value' => isset($summary['users']['checked']) ? $summary['users']['checked'] : 0],
        ['label' => 'Tổng cập nhật đề xuất', 'value' => count($updates)],
    ];
    foreach ($cards as $card) {
        echo "<div class='col-6 col-xl-3'><div class='border rounded p-3 h-100 locationreapply-stat-card'><div class='text-muted locationreapply-stat-label' style='display:block;width:auto!important;max-width:100%;white-space:nowrap;word-break:normal;overflow-wrap:normal;'>"
            . plugin_locationreapply_h($card['label'])
            . "</div><div class='fs-3 fw-bold'>" . (int) $card['value'] . "</div></div></div>";
    }
    echo "</div>";

    echo "<h4>Computer</h4><div class='table-responsive mb-3'><table class='table table-sm table-striped table-hover'>";
    echo "<thead><tr><th>Đã kiểm tra</th><th>Thay đổi</th><th>Đã phù hợp</th><th>Không khớp Rule</th><th>Thiếu OCS/IP</th><th>Lỗi/Entity</th></tr></thead><tbody><tr>";
    foreach (['checked', 'changed', 'unchanged', 'no_rule_match', 'ocs_unresolved', 'errors'] as $key) {
        echo '<td>' . (int) (isset($summary['computers'][$key]) ? $summary['computers'][$key] : 0) . '</td>';
    }
    echo "</tr></tbody></table></div>";

    echo "<h4>User</h4><div class='table-responsive mb-3'><table class='table table-sm table-striped'>";
    echo "<thead><tr><th>User kiểm tra</th><th>Đề xuất cập nhật</th><th>Giữ Location hiện có</th><th>Thiếu dữ liệu</th><th>Nhiều Location</th></tr></thead><tbody><tr>";
    foreach (['checked', 'changed', 'keep_existing', 'incomplete', 'multiple_locations'] as $key) {
        echo '<td>' . (int) (isset($summary['users'][$key]) ? $summary['users'][$key] : 0) . '</td>';
    }
    echo "</tr></tbody></table></div>";

    echo "<h4>Thiết bị liên quan</h4><div class='table-responsive mb-3'><table class='table table-sm table-striped'>";
    echo "<thead><tr><th>Loại</th><th>Kiểm tra</th><th>Thay đổi</th><th>Đã phù hợp</th><th>Chưa xác định</th><th>Bỏ qua máy in ảo</th></tr></thead><tbody>";
    $assetSummary = isset($summary['assets']['by_type']) ? $summary['assets']['by_type'] : [];
    foreach ($assetSummary as $type => $counts) {
        echo '<tr><td>' . plugin_locationreapply_h($type) . '</td>';
        foreach (['checked', 'changed', 'unchanged', 'unresolved', 'skipped_virtual_printer'] as $key) {
            echo '<td>' . (int) (isset($counts[$key]) ? $counts[$key] : 0) . '</td>';
        }
        echo '</tr>';
    }
    echo "</tbody></table></div>";

    if (isset($plan['rules']) && count($plan['rules']) > 0) {
        echo "<h4>Location Rules được dùng trong lần Preview</h4><div class='table-responsive mb-3'><table class='table table-sm table-striped'>";
        echo "<thead><tr><th>Ranking</th><th>Rule ID</th><th>Tên Rule</th><th>Criteria</th><th>Location đích</th></tr></thead><tbody>";
        foreach ($plan['rules'] as $rule) {
            $criteria = [];
            foreach ($rule['criteria'] as $criterion) {
                $criteria[] = $criterion['field'] . ' / condition ' . $criterion['condition'] . ' / ' . $criterion['pattern'];
            }
            echo '<tr><td>' . (int) $rule['ranking'] . '</td>';
            echo '<td>' . (int) $rule['id'] . '</td>';
            echo '<td>' . plugin_locationreapply_h($rule['name']) . '</td>';
            echo '<td>' . plugin_locationreapply_h(implode(' AND ', $criteria)) . '</td>';
            echo '<td>' . plugin_locationreapply_h($rule['location']) . '</td></tr>';
        }
        echo "</tbody></table></div>";
    }

    if ($isLegacyPreview && $run['status'] === 'preview') {
        echo "<div class='alert alert-warning'>Preview này được tạo bởi phiên bản trước. Chỉ xem/CSV; hãy chạy Preview mới để sử dụng Apply chọn lọc.</div>";
    }
    echo "<div class='d-flex gap-2 flex-wrap mb-3 align-items-center'>";
    echo "<a class='btn btn-outline-primary' href='" . plugin_locationreapply_h(Plugin::getWebDir('locationreapply', true) . '/front/export.php?run_id=' . (int) $run['id']) . "'><i class='ti ti-download me-1'></i> Xuất CSV Preview</a>";
    if ($run['status'] === 'preview' && count($pendingUpdates) > 0) {
        echo "<span class='text-muted'>Đang chờ Apply: " . count($pendingUpdates) . " dòng</span>";
    } elseif ($run['status'] !== 'preview') {
        echo "<span class='text-success align-self-center'>Preview đã hoàn tất Apply.</span>";
    }
    echo "</div>";

    // Selection controls and selective-Apply form wrap the report table.
    $updatesByKey = [];
    foreach ($updates as $update) {
        $key = isset($update['selection_key']) ? $update['selection_key'] : ($update['itemtype'] . ':' . (int) $update['items_id']);
        $updatesByKey[$key] = $update;
    }
    $canSelect = ($run['status'] === 'preview' && isset($plan['preview_version']) && $plan['preview_version'] === '0.3.0' && count($pendingUpdates) > 0);
        if ($canSelect) {
        echo "<form id='locationreapply-apply-form' method='post' action='" . plugin_locationreapply_h($baseUrl) . "' onsubmit=\"var n=this.querySelectorAll('.locationreapply-select-update:checked').length; if(!n){alert('Vui lòng chọn ít nhất một thay đổi.');return false;} if(!confirm('Apply '+n+' thay đổi Location đã chọn?'))return false; var b=this.querySelector('button[type=submit]'); if(b){b.disabled=true;b.innerHTML='Đang Apply…';} return true;\">";
        echo "<input type='hidden' name='action' value='apply'><input type='hidden' name='run_id' value='" . (int) $run['id'] . "'><input type='hidden' name='_glpi_csrf_token' value='" . plugin_locationreapply_h(Session::getNewCSRFToken(true)) . "'>";
        echo "<div class='locationreapply-toolbar'>";
        echo "<div class='locationreapply-toolbar-group'>";
        echo "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"locationreapplySelectAll(true)\">Chọn tất cả</button>";
        echo "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"locationreapplySelectAll(false)\">Bỏ chọn tất cả</button>";
        echo "</div>";
        foreach (['Computer', 'User', 'Monitor', 'Printer', 'Peripheral'] as $selectType) {
            echo "<div class='locationreapply-toolbar-group'>";
            echo "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"locationreapplySelectType('" . plugin_locationreapply_h($selectType) . "',true)\">Chọn " . plugin_locationreapply_h($selectType) . "</button>";
            echo "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"locationreapplySelectType('" . plugin_locationreapply_h($selectType) . "',false)\">Bỏ chọn " . plugin_locationreapply_h($selectType) . "</button>";
            echo "</div>";
        }
        echo "<div class='locationreapply-toolbar-group'>";
        echo "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"locationreapplySelectType('',false)\">Bỏ chọn theo loại</button>";
        echo "<button id='locationreapply-apply-button' type='submit' class='btn btn-danger' disabled><i class='ti ti-map-pin-check me-1'></i> Apply đã chọn</button>";
        echo "</div>";
        echo "<span class='text-muted small locationreapply-toolbar-help'>Các dòng đã Apply sẽ không còn checkbox; dòng lỗi có thể chọn lại để thử.</span>";
        echo "</div>";
    }

    // Show the complete report in the page. The CSV export contains the same
    // full dataset when the user needs to work with it in a spreadsheet.
    $displayRows = $rows;

    echo "<h4>Toàn bộ kết quả kiểm kê dự kiến</h4>";
    echo "<div class='locationreapply-filterbar' id='locationreapply-filterbar'>";
    echo "<input type='search' class='form-control form-control-lg locationreapply-search' id='locationreapply-search' placeholder='Tìm tên, ID, IP, User, phòng ban…'>";
    echo "<select class='form-select form-select-lg' id='locationreapply-filter-type'><option value=''>Loại: Tất cả</option></select>";
    echo "<select class='form-select form-select-lg' id='locationreapply-filter-status'><option value=''>Kết quả: Tất cả</option></select>";
    echo "<select class='form-select form-select-lg' id='locationreapply-filter-old'><option value=''>Location hiện tại: Tất cả</option></select>";
    echo "<select class='form-select form-select-lg' id='locationreapply-filter-new'><option value=''>Location đề xuất: Tất cả</option></select>";
    echo "<button type='button' class='btn btn-lg btn-outline-secondary' id='locationreapply-filter-reset'>Xóa bộ lọc</button>";
    echo "<span class='locationreapply-results-count' id='locationreapply-results-count'></span></div>";
    echo "<div class='table-responsive locationreapply-results-wrap apply-log-scroll' style='max-width: 1200px; max-height: 550px; overflow: auto;'><table class='table table-sm table-hover table-striped align-middle locationreapply-results-table' id='locationreapply-results-table'>";
    echo "<thead><tr>";
    $headers = ['Apply', 'Loại', 'ID', 'Tên', 'IP OCS', 'User', 'Phòng ban của User', 'Location hiện tại', 'Location đề xuất', 'Nguồn', 'Kết quả', 'Ghi chú'];
    foreach ($headers as $columnIndex => $header) {
        if ($columnIndex === 0) {
            echo '<th>' . plugin_locationreapply_h($header) . '</th>';
        } else {
            echo '<th class="locationreapply-sortable" data-column="' . (int) ($columnIndex - 1) . '" tabindex="0" role="button" aria-label="Sắp xếp theo ' . plugin_locationreapply_h($header) . '">' . plugin_locationreapply_h($header) . '<span class="locationreapply-sort-indicator"></span></th>';
        }
    }
    echo "</tr></thead><tbody>";

    if (count($displayRows) === 0) {
        echo "<tr><td colspan='12' class='text-center text-muted'>Không có thay đổi hoặc trường hợp cần xem.</td></tr>";
    } else {
        foreach ($displayRows as $row) {
            $oldLoc = isset($row['old_location']) ? $row['old_location'] : '';
            $newLoc = isset($row['new_location']) && $row['new_location'] !== null
                ? $row['new_location']
                : (isset($row['proposed_location_id']) && $row['proposed_location_id'] ? '[' . (int) $row['proposed_location_id'] . ']' : '');
            $rowApplyState = isset($row['apply_state']) ? $row['apply_state'] : 'pending';
            $rowStatus = isset($row['status']) ? $row['status'] : '';
            echo '<tr data-type="' . plugin_locationreapply_h($row['itemtype']) . '" data-status="' . plugin_locationreapply_h($rowStatus) . '" data-apply-state="' . plugin_locationreapply_h($rowApplyState) . '">';
            $rowKey = isset($row['selection_key']) ? (string) $row['selection_key'] : ($row['itemtype'] . ':' . (int) $row['items_id']);
            $rowUpdate = isset($updatesByKey[$rowKey]) ? $updatesByKey[$rowKey] : null;
            $rowState = isset($row['apply_state']) ? $row['apply_state'] : (isset($rowUpdate['apply_state']) ? $rowUpdate['apply_state'] : 'pending');
            if ($canSelect && $rowUpdate && $rowState !== 'applied') {
                echo '<td><input class="locationreapply-select-update" type="checkbox" name="selected_updates[]" value="' . plugin_locationreapply_h($rowKey) . '" data-type="' . plugin_locationreapply_h($row['itemtype']) . '"></td>';
            } else {
                echo '<td>' . (($rowState === 'applied') ? '<span class="badge bg-success">Đã Apply</span>' : '') . '</td>';
            }
            echo '<td>' . plugin_locationreapply_h($row['itemtype']) . '</td>';
            echo '<td>' . (int) $row['items_id'] . '</td>';
            echo '<td>' . plugin_locationreapply_h($row['name']) . '</td>';
            echo '<td>' . plugin_locationreapply_h(isset($row['ip']) ? $row['ip'] : '') . '</td>';
            echo '<td>' . plugin_locationreapply_h(isset($row['user_name']) ? $row['user_name'] : '') . '</td>';
            echo '<td>' . plugin_locationreapply_h(isset($row['department']) ? $row['department'] : '') . '</td>';
            echo '<td>' . plugin_locationreapply_h($oldLoc) . '</td>';
            echo '<td>' . plugin_locationreapply_h($newLoc) . '</td>';
            echo '<td>' . plugin_locationreapply_h(isset($row['source']) ? $row['source'] : '') . '</td>';
            $resultLabel = plugin_locationreapply_status_label($row['status']);
            if ($row['status'] === 'change') {
                $resultLabel .= ($rowState === 'applied') ? ' · Đã Apply' : (($rowState === 'failed') ? ' · Apply lỗi' : ' · Chờ Apply');
            }
            echo '<td><span class=' . "'" . plugin_locationreapply_status_class($row['status']) . "'" . '>'
                . plugin_locationreapply_h($resultLabel) . '</span></td>';
            echo '<td class="locationreapply-note">'
                . plugin_locationreapply_h(trim((isset($row['note']) ? $row['note'] : '') . (isset($row['apply_message']) && $row['apply_message'] !== '' ? ' | Apply: ' . $row['apply_message'] : '')))
                . '</td></tr>';
        }
    }
    echo "</tbody></table></div>";
    if ($canSelect) { echo '</form>'; }

    if (count($run['apply_log']) > 0) {
//        echo "<h4 class='mt-4'>Nhật ký Apply</h4><div class='table-responsive'><table class='table table-sm table-striped'>";
//        echo "<thead><tr><th>Loại</th><th>ID</th><th>Tên</th><th>Location cũ</th><th>Location mới</th><th>Kết quả</th><th>Thông tin</th></tr></thead><tbody>";
//        foreach ($run['apply_log'] as $log) {
//            echo '<tr><td>' . plugin_locationreapply_h($log['itemtype']) . '</td>';
//            echo '<td>' . (int) $log['items_id'] . '</td>';
//            echo '<td>' . plugin_locationreapply_h($log['name']) . '</td>';
//            echo '<td>' . (int) $log['old'] . '</td>';
//            echo '<td>' . (int) $log['new'] . '</td>';
//            echo '<td>' . plugin_locationreapply_h($log['status']) . '</td>';
//            echo '<td>' . plugin_locationreapply_h($log['message']) . '</td></tr>';
//        }
//        echo "</tbody></table></div>";

echo "<h4 class='mt-4'>Nhật ký Apply</h4>";
echo "<div class='table-responsive apply-log-scroll' style='max-width: 600px; max-height: 250px; overflow: auto;'>";
echo "<table class='table table-sm table-striped mb-0'>";
echo "<thead><tr><th>Loại</th><th>ID</th><th>Tên</th><th>Location cũ</th><th>Location mới</th><th>Kết quả</th><th>Thông tin</th></tr></thead><tbody>";
foreach ($run['apply_log'] as $log) {
    echo '<tr><td>' . plugin_locationreapply_h($log['itemtype']) . '</td>';
    echo '<td>' . (int) $log['items_id'] . '</td>';
    echo '<td>' . plugin_locationreapply_h($log['name']) . '</td>';
    echo '<td>' . (int) $log['old'] . '</td>';
    echo '<td>' . (int) $log['new'] . '</td>';
    echo '<td>' . plugin_locationreapply_h($log['status']) . '</td>';
    echo '<td>' . plugin_locationreapply_h($log['message']) . '</td></tr>';
}
echo "</tbody></table></div>";

    }

    echo "</div></div>";
}

echo "<div class='text-muted mt-3' style='display:block;width:auto!important;max-width:100%;white-space:normal;word-break:normal;overflow-wrap:break-word;'>Location Rule Reapply 0.3.3 · Chỉ lưu Preview gần nhất. Apply theo lựa chọn; các dòng đã Apply được giữ trạng thái trong Preview hiện tại.</div>";
echo "</div>";


echo '<script>
function locationreapplySelectAll(checked){document.querySelectorAll(".locationreapply-select-update").forEach(function(c){c.checked=!!checked;});locationreapplyUpdateButton();locationreapplyUpdateSelectedCount();}
function locationreapplySelectType(type,checked){document.querySelectorAll(".locationreapply-select-update").forEach(function(c){if(!type||c.dataset.type===type)c.checked=!!checked;});locationreapplyUpdateButton();locationreapplyUpdateSelectedCount();}
function locationreapplyUpdateButton(){var b=document.getElementById("locationreapply-apply-button");if(b){b.disabled=document.querySelectorAll(".locationreapply-select-update:checked").length===0;}}
function locationreapplyUpdateSelectedCount(){var el=document.getElementById("locationreapply-results-count");if(!el)return;var base=el.textContent.replace(/ · Đã chọn \d+$/,"");var n=document.querySelectorAll(".locationreapply-select-update:checked").length;el.textContent=base+(n?" · Đã chọn "+n:"");}
(function(){
 var table=document.getElementById("locationreapply-results-table"); if(!table)return;
 var tbody=table.querySelector("tbody"), rows=Array.prototype.slice.call(tbody.querySelectorAll("tr[data-type]"));
 var search=document.getElementById("locationreapply-search"), typeSel=document.getElementById("locationreapply-filter-type"), statusSel=document.getElementById("locationreapply-filter-status"), oldSel=document.getElementById("locationreapply-filter-old"), newSel=document.getElementById("locationreapply-filter-new"), countEl=document.getElementById("locationreapply-results-count");
 function cellText(row,index){var c=row.cells[index];return c?c.textContent.trim():"";}
 function addOptions(sel,values,firstLabel){var uniq=Array.from(new Set(values.filter(function(v){return v!=="";}))).sort(function(a,b){return a.localeCompare(b,"vi",{numeric:true,sensitivity:"base"});});uniq.forEach(function(v){var o=document.createElement("option");o.value=v;o.textContent=v;sel.appendChild(o);});}
 ["Computer","User","Monitor","Printer","Peripheral"].forEach(function(v){var o=document.createElement("option");o.value=v;o.textContent=v;typeSel.appendChild(o);});
 var statusValues={change:"Sẽ cập nhật",unchanged:"Đã phù hợp",no_rule_match:"Không khớp Rule",ocs_unresolved:"Thiếu OCS/IP",entity_scope_review:"Cần kiểm tra Entity",keep_existing:"Giữ Location User",incomplete:"Chưa đủ dữ liệu",multiple_locations:"Nhiều Location",skipped_virtual_printer:"Bỏ qua máy in ảo",unresolved:"Chưa xác định"};
 Object.keys(statusValues).forEach(function(k){if(rows.some(function(r){return r.dataset.status===k;})){var o=document.createElement("option");o.value=k;o.textContent=statusValues[k];statusSel.appendChild(o);}});
 var applyOpts=[{v:"applied",t:"Đã Apply"},{v:"pending",t:"Chờ Apply"},{v:"failed",t:"Apply lỗi"}]; applyOpts.forEach(function(x){if(rows.some(function(r){return r.dataset.applyState===x.v;})){var o=document.createElement("option");o.value="apply:"+x.v;o.textContent=x.t;statusSel.appendChild(o);}});
 addOptions(oldSel,rows.map(function(r){return cellText(r,7);})); addOptions(newSel,rows.map(function(r){return cellText(r,8);}));
 function filterRows(){var q=(search.value||"").trim().toLocaleLowerCase();var type=typeSel.value,status=statusSel.value,old=oldSel.value,ne=newSel.value,visible=0;
 rows.forEach(function(r){var matchQ=!q||r.textContent.toLocaleLowerCase().indexOf(q)>=0;var matchType=!type||r.dataset.type===type;var matchStatus=!status||(status.indexOf("apply:")===0?r.dataset.applyState===status.slice(6):r.dataset.status===status);var matchOld=!old||cellText(r,7)===old;var matchNew=!ne||cellText(r,8)===ne;var show=matchQ&&matchType&&matchStatus&&matchOld&&matchNew;r.style.display=show?"":"none";if(show)visible++;});
 countEl.textContent="Hiển thị "+visible+" / "+rows.length+" dòng";locationreapplyUpdateSelectedCount();
 }
 [search,typeSel,statusSel,oldSel,newSel].forEach(function(el){el.addEventListener("input",filterRows);el.addEventListener("change",filterRows);});
 document.getElementById("locationreapply-filter-reset").addEventListener("click",function(){search.value="";typeSel.value="";statusSel.value="";oldSel.value="";newSel.value="";filterRows();});
 var sortState={col:-1,dir:1};function sortBy(col){var th=Array.prototype.filter.call(table.querySelectorAll("th[data-column]"),function(h){return parseInt(h.dataset.column,10)===col;})[0];var nextDir=(sortState.col===col?-sortState.dir:1);sortState={col:col,dir:nextDir};rows.sort(function(a,b){var av=cellText(a,col+1),bv=cellText(b,col+1);if(col===1){var an=parseInt(av,10),bn=parseInt(bv,10);if(!isNaN(an)&&!isNaN(bn))return (an-bn)*nextDir;}if(col===3){var ipA=av.split(".").map(Number),ipB=bv.split(".").map(Number);if(ipA.length===4&&ipB.length===4&&ipA.every(Number.isFinite)&&ipB.every(Number.isFinite)){for(var i=0;i<4;i++){if(ipA[i]!==ipB[i])return (ipA[i]-ipB[i])*nextDir;}return 0;}}return av.localeCompare(bv,"vi",{numeric:true,sensitivity:"base"})*nextDir;});rows.forEach(function(r){tbody.appendChild(r);});table.querySelectorAll("th[data-column]").forEach(function(h){h.querySelector(".locationreapply-sort-indicator").textContent="";});th.querySelector(".locationreapply-sort-indicator").textContent=nextDir===1?"▲":"▼";filterRows();}
 table.querySelectorAll("th[data-column]").forEach(function(th){th.addEventListener("click",function(){sortBy(parseInt(th.dataset.column,10));});th.addEventListener("keydown",function(e){if(e.key==="Enter"||e.key===" "){e.preventDefault();sortBy(parseInt(th.dataset.column,10));}});});filterRows();
})();
document.addEventListener("change",function(e){if(e.target&&e.target.classList.contains("locationreapply-select-update")){locationreapplyUpdateButton();locationreapplyUpdateSelectedCount();}});
</script>';

Html::footer();
