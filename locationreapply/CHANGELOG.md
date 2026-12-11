## 0.3.4

- Increase filter/search control text size and height for easier operation; use larger Bootstrap form controls and reset button.

## 0.3.3

- Remove the 500-row cap from the Preview table; all report rows are rendered so search, filters, sorting, and selection work across the full Preview.
- Populate the Type filter with the fixed five supported types (Computer, User, Monitor, Printer, Peripheral), including types that currently have no rows.
- CSV remains the full Preview export; no schema or Preview data changes.


## 0.3.2

- Added client-side search and filters for item type, result/apply state, current Location, and proposed Location.
- Added sortable table headers with numeric ID and IPv4-aware sorting.
- Filtering and sorting preserve checkbox selection; selected items hidden by filters remain included in Apply.
- CSV export continues to export the full Preview dataset.


## 0.3.1
- Fix selection toolbar layout: grouped controls, wrapping, compact spacing.
- Set explicit widths for report columns; prevent Result column collapsing; keep Notes wrapping and table horizontally scrollable.

# Changelog

## 0.2.0

- Thêm trang Tools → Chuẩn bị kiểm kê, Preview, CSV export và Apply.
- Tải mới active Location Rules trên mỗi lần Preview/Apply.
- Giới hạn an toàn: chỉ criteria `ip` và action `locations_id`/`assign`; không xử lý `regex_result`.
- Tính Location Computer từ OCS Link `ip_src`.
- Tính Location User từ toàn bộ Computer đang được giao; bảo toàn User Location thủ công và theo dõi User Location do plugin cập nhật.
- Kế thừa Location cho Monitor/Peripheral theo Computer liên kết hoặc User; Printer theo User quản lý.
- Hỗ trợ Phone, Network Equipment và Generic Object phù hợp.
- Báo cáo Phòng ban lấy từ Entity của User; không dùng `users_id_tech`.
- Thêm audit log, kiểm tra stale Preview và khóa Apply bằng `flock`.
- Ngăn GLPI tự cascade Location từ Computer trong lúc Apply để plugin áp dụng chính xác quy tắc riêng cho từng thiết bị liên kết; không đổi cấu hình GLPI đã lưu.
- Bỏ qua quan hệ Computer–Item đã xóa khi tính Location kế thừa.

## 0.3.0 - 2026-12-01

- Chỉ lưu một Preview; Preview mới thay thế Preview hiện tại.
- Dùng chung khóa operation để không chạy Preview và Apply đồng thời.
- Vô hiệu hóa nút Preview/Apply trong lúc request đang gửi.
- Thêm checkbox chọn thay đổi, chọn/bỏ chọn tất cả và theo từng loại tài sản.
- Apply theo danh sách chọn; lưu trạng thái từng dòng trong Preview hiện tại để có thể Apply nhiều đợt.
- Xác minh Rules hash trước Apply; không dùng plan hash stale sau khi Apply theo từng đợt.
