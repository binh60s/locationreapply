<?php

include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/ocsdata.class.php';
require_once __DIR__ . '/../inc/service.class.php';

Session::checkRight('config', UPDATE);

$runId = isset($_GET['run_id']) ? (int) $_GET['run_id'] : 0;
$service = new PluginLocationreapplyService();
$run = $service->getRun($runId);

if (!$run || !isset($run['plan']['rows'])) {
    Html::displayErrorAndDie('Không tìm thấy dữ liệu báo cáo.');
}

$filename = 'location-reapply-run-' . $runId . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

echo "\xEF\xBB\xBF";
$output = fopen('php://output', 'w');
fputcsv($output, [
    'Loại tài sản',
    'ID',
    'Tên tài sản/User',
    'IP OCS',
    'User liên quan',
    'Phòng ban của User',
    'Location hiện tại',
    'Location đề xuất',
    'Rule ID',
    'Nguồn xác định',
    'Trạng thái',
    'Ghi chú',
    'Trạng thái Apply',
    'Thông tin Apply',
]);


function plugin_locationreapply_csv_apply_state($state)
{
    $labels = ['pending' => 'Chờ Apply', 'applied' => 'Đã Apply', 'failed' => 'Apply lỗi'];
    return isset($labels[$state]) ? $labels[$state] : (string) $state;
}

function plugin_locationreapply_csv_safe($value)
{
    $value = (string) $value;
    if (preg_match('/^[\s]*[=+@-]/u', $value)) {
        return "'" . $value;
    }
    return $value;
}

$statusLabels = [
    'change' => 'Sẽ cập nhật',
    'unchanged' => 'Đã phù hợp',
    'no_rule_match' => 'Không khớp Rule',
    'ocs_unresolved' => 'Thiếu OCS/IP',
    'entity_scope_review' => 'Cần kiểm tra Entity',
    'keep_existing' => 'Giữ Location User',
    'incomplete' => 'Chưa đủ dữ liệu',
    'multiple_locations' => 'Nhiều Location',
    'skipped_virtual_printer' => 'Bỏ qua máy in ảo',
    'unresolved' => 'Chưa xác định',
];

foreach ($run['plan']['rows'] as $row) {
    $newLocation = isset($row['new_location']) && $row['new_location'] !== null
        ? $row['new_location']
        : (isset($row['proposed_location_id']) && $row['proposed_location_id'] ? '[' . (int) $row['proposed_location_id'] . ']' : '');
    $csvRow = [
        $row['itemtype'],
        $row['items_id'],
        $row['name'],
        isset($row['ip']) ? $row['ip'] : '',
        isset($row['user_name']) ? $row['user_name'] : '',
        isset($row['department']) ? $row['department'] : '',
        isset($row['old_location']) ? $row['old_location'] : '',
        $newLocation,
        isset($row['rule_id']) ? $row['rule_id'] : '',
        isset($row['source']) ? $row['source'] : '',
        isset($statusLabels[$row['status']]) ? $statusLabels[$row['status']] : $row['status'],
        isset($row['note']) ? $row['note'] : '',
        isset($row['apply_state']) ? plugin_locationreapply_csv_apply_state($row['apply_state']) : '',
        isset($row['apply_message']) ? $row['apply_message'] : '',
    ];
    fputcsv($output, array_map('plugin_locationreapply_csv_safe', $csvRow));
}

fclose($output);
exit;
