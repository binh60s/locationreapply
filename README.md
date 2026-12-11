# Location Rule Reapply 0.3.2 — Cài đặt cho GLPI 10.0.28

## Phạm vi tương thích

- GLPI: nhánh 10.0.x, đã đối chiếu API với GLPI 10.0.28.
- PHP: 7.4 trở lên; code được viết theo cú pháp tương thích PHP 7.4.
- OCS Inventory NG: cần có bảng `glpi_plugin_ocsinventoryng_ocslinks`.
- Đường dẫn plugin: `plugins/locationreapply`.

## Chức năng

Plugin cung cấp trang **Tools → Chuẩn bị kiểm kê** với các chức năng:

1. Mỗi lần Preview/Apply đều tải mới các Location Rules active bằng `RuleLocationCollection::getCollectionPart()`; không lưu bản sao Rule và không hardcode Rule ID, pattern IP hoặc Location ID.
2. Chỉ chấp nhận Rule có criteria `ip` và đúng một action `locations_id` / `assign`. Các rule dùng criteria khác hoặc action khác (bao gồm `regex_result`) sẽ làm Preview dừng và báo rõ, không tự diễn giải.
3. Lấy IP duy nhất từ OCS Link `ip_src`; bỏ qua máy không có OCS Link, IP thiếu/sai định dạng hoặc nhiều địa chỉ trong một giá trị.
4. Dùng thứ tự/ranking GLPI và dừng tại Rule đầu tiên match.
5. Computer: Rule match thì đề xuất Location theo action; không match thì giữ Location hiện tại.
6. User: nếu chưa có Location, chỉ đề xuất khi **tất cả Computer đang hoạt động được giao cho User** đều có IP, match Rule và cùng một Location. Nếu User có Location do quản trị viên thiết lập thì giữ nguyên. Location User do plugin đã ghi được theo dõi riêng; khi Rule/Computer đổi, plugin có thể tính lại Location đó. Nếu nguồn mới không đủ chắc chắn, plugin giữ Location đã được plugin xác định trước đó và báo trạng thái chưa đủ dữ liệu.
7. Monitor/Peripheral: ưu tiên Computer đang liên kết trong `glpi_computers_items`; nếu không có Computer liên kết thì theo User được giao. Nếu Monitor/Peripheral liên kết một Computer nhưng Computer chưa xác định được Location thì không tự chuyển sang nguồn User.
8. Printer: theo User quản lý trong trường `users_id`; nếu người quản lý thay đổi, Location được tính lại theo User mới. Tên máy in có dấu hiệu máy in ảo (PDF, Snagit, XPS, OneNote, Fax, Virtual, Adobe, Foxit, Bullzip, Nitro, BAOCAONOIBO...) được bỏ qua. Danh sách nhận diện này là heuristic theo tên và có thể cần điều chỉnh theo tên máy in thực tế.
9. Phone, Network Equipment và Generic Object đã đăng ký trong GLPI (`location_types`) được đưa vào phạm vi khi class/table có trường cần thiết.
10. Cột **Phòng ban của User** lấy từ tên Entity (`glpi_users.entities_id` → `glpi_entities.name`). Không dùng Group hoặc Entity của tài sản thay thế.

## Các nguyên tắc dữ liệu

- `users_id` chỉ là người sử dụng/người quản lý thực tế được gán. Plugin không tự gán người dùng cho tài sản.
- Không sử dụng hoặc cập nhật `users_id_tech` / Technician in Charge.
- Tài sản không có User cụ thể vẫn để `users_id` trống; trách nhiệm nghiệp vụ mặc định thuộc Trưởng phòng HC-NS nhưng không ghi người này vào User/Technician in Charge và không có cột “Người chịu trách nhiệm” trong báo cáo.
- Location và Phòng ban là hai chiều riêng biệt.
- Location chỉ được cập nhật nếu ID đề xuất khác ID hiện tại; Location đích phải tồn tại và có phạm vi Entity hợp lệ (cùng Entity hoặc Location recursive ở Entity cha).
- Không tạo Location mới; không thay đổi Entity, Group, OCS IP, người được giao, quan hệ Computer–Peripheral/Monitor hoặc Technician in Charge.
- Preview không cập nhật tài sản. Plugin chỉ lưu một Preview hiện hành trong bảng riêng; Preview mới thay thế Preview cũ. Bảng không còn lưu lịch sử các lần Preview trước.

## Quy trình vận hành

1. Vào **Setup → Plugins**, cài đặt `Location Rule Reapply`.
2. Kích hoạt plugin.
3. Vào **Tools → Chuẩn bị kiểm kê**.
4. Nhấn **Chuẩn bị kiểm kê / Preview**. Plugin hiển thị tổng hợp Computer, User, thiết bị liên quan, Rules đang áp dụng và toàn bộ dòng báo cáo; có thể xuất CSV.
5. Kiểm tra kết quả trước khi Apply.
6. Dùng checkbox để chọn từng thay đổi hoặc các nút Chọn/Bỏ chọn tất cả, Chọn/Bỏ chọn theo loại tài sản.
7. **Apply đã chọn** chỉ cập nhật các dòng đang chọn. Dòng đã Apply được ghi trạng thái trong Preview và không còn checkbox. Apply có thể thực hiện nhiều đợt trên cùng Preview; dòng lỗi vẫn có thể chọn lại.
8. Trước mỗi đợt Apply, plugin kiểm tra Rules hash hiện tại có còn giống lúc Preview không và kiểm tra Location hiện tại của từng dòng chọn có còn bằng giá trị cũ dự kiến không. Nếu Rules đã thay đổi, plugin yêu cầu tạo Preview mới. Không so sánh plan hash toàn bộ vì Apply theo từng đợt làm dữ liệu/plan thay đổi có chủ ý.

Preview và Apply dùng chung khóa operation (`operation.lock`), vì vậy không thể chạy đồng thời. Nút Preview và Apply cũng bị vô hiệu hóa ngay khi gửi request để hạn chế nhấn đúp.

Không có cron, không sửa GLPI core và không thay đổi cấu hình/cron OCS.

## Yêu cầu quyền

- Người dùng mở trang plugin cần quyền `Config: Update`.
- Khi Apply, GLPI vẫn kiểm tra quyền Update của từng loại đối tượng (Computer, User, Monitor, Printer, Peripheral, ...). Nếu thiếu quyền với một loại, đối tượng đó sẽ xuất hiện lỗi trong nhật ký Apply.
- Apache/PHP cần quyền ghi vào `GLPI_VAR_DIR/_plugins/locationreapply` để tạo file khóa Preview/Apply (`operation.lock`).

## Cài lên máy `cs`

**Sao lưu trước khi thay thế thư mục plugin hiện tại.** Gói ZIP có cấu trúc chứa thư mục `locationreapply` ở cấp đầu. Không cần cài tiện ích `zip` trên server; ZIP được tạo ở máy người dùng và chép lên server qua SFTP/WinSCP.

Ví dụ sau khi chép ZIP lên `/tmp/locationreapply-0.3.0.zip`:

```bash
cd /var/www/html/glpi

# Giữ bản skeleton hiện tại để có thể quay lui
mv plugins/locationreapply "plugins/locationreapply.pre-0.3.0-$(date +%Y%m%d-%H%M%S)"

# Giải nén phiên bản mới
unzip /tmp/locationreapply-0.3.0.zip -d plugins

# Quyền thư mục và file
chown -R www-data:www-data plugins/locationreapply
find plugins/locationreapply -type d -exec chmod 755 {} \;
find plugins/locationreapply -type f -exec chmod 644 {} \;

# Kiểm tra cú pháp bằng PHP CLI của server
find plugins/locationreapply -type f -name '*.php' -print0 | xargs -0 -n1 php -l
```

Sau đó:

- Mở **Setup → Plugins**, xác nhận thấy `Location Rule Reapply` phiên bản `0.3.0`.
- Phiên bản này không thay đổi schema bảng; không uninstall plugin. Nếu GLPI hiển thị nút Upgrade, hãy kiểm tra trước khi thao tác.
- Lần Preview mới đầu tiên sẽ xóa các bản ghi Preview cũ trong bảng runs và chỉ giữ Preview hiện hành.
- Hai bảng riêng của plugin đang dùng: `glpi_plugin_locationreapply_runs` và `glpi_plugin_locationreapply_managed`.
- Bấm **Enable/Activate**.
- Mở **Tools → Chuẩn bị kiểm kê** và chạy Preview đầu tiên. Chưa Apply cho tới khi đã kiểm tra báo cáo.

## Bảo toàn và gỡ cài đặt

- Apply chỉ thay đổi trường `locations_id` thông qua API GLPI; không có truy vấn SQL UPDATE trực tiếp lên bảng tài sản/User. Cờ ngăn lan truyền Location tự động chỉ được thay đổi trong bộ nhớ của request khi cập nhật Computer và được khôi phục ngay sau thao tác.
- Uninstall plugin sẽ xóa hai bảng dữ liệu riêng của plugin (Preview hiện hành/Apply và dấu nhận diện Location User do plugin quản lý). Những Location đã được Apply vào Computer/User/tài sản **không tự động bị hoàn tác**.
- Trước khi tạo Preview mới, có thể xuất CSV Preview hiện tại nếu cần lưu bản tham chiếu; Preview mới thay thế Preview trước.

## Kiểm thử đã thực hiện trong quá trình đóng gói

- PHP lint trên tất cả file PHP của gói.
- Kiểm thử riêng bộ xác thực IPv4 với địa chỉ hợp lệ, rỗng, sai octet và chuỗi nhiều IP.
- Đã đối chiếu các API cốt lõi với source tag GLPI 10.0.28: `RuleLocationCollection`, `Rule::checkCriterias()`/`validateCriterias()`, `RuleLocation::executeActions()`, `CommonDBTM::update()` và `DbUtils::getAncestorsOf()`.

**Giới hạn xác minh:** gói được lint tại môi trường đóng gói PHP 8.4; chưa được cài chạy trong GLPI instance của bạn từ đây vì tôi không có kết nối SSH tới máy `cs`. Server của bạn đã xác nhận PHP 7.4.3; do đó cần chạy `php -l` trên server sau khi giải nén như lệnh ở trên, rồi dùng Preview trước Apply.

## Tính năng 0.3.0 - Preview duy nhất và Apply có chọn lọc

- Plugin giữ một Preview hiện hành trong bảng runs. Preview mới thay thế Preview trước.
- Preview và Apply dùng chung operation lock trong GLPI_VAR_DIR/_plugins/locationreapply/operation.lock.
- Bảng kết quả có checkbox cho từng thay đổi; có Chọn tất cả/Bỏ chọn tất cả và chọn/bỏ chọn theo loại Computer, User, Monitor, Printer, Peripheral.
- Apply chỉ cập nhật các dòng được chọn. Dòng đã Apply được ghi trạng thái trong Preview và không còn checkbox; dòng lỗi vẫn có thể chọn lại để thử.
- Apply theo đợt xác minh Rules hash và Location hiện tại của từng dòng trước khi ghi. Vì kế hoạch thay đổi sau mỗi đợt Apply, không so sánh plan hash toàn bộ sau đợt đầu.

## 0.3.1 UI changes
- Selection buttons grouped and wrapped so they no longer form an oversized single row.
- Fixed report column widths, including a readable Result column. Table can scroll horizontally instead of squeezing columns.


## 0.3.2 UI additions

- Search across displayed rows (name, ID, IP, User, department, etc.).
- Filter by item type, Preview result/apply state, current Location, and proposed Location.
- Sort by clickable column headers; IDs and IPv4 addresses use numeric-aware sorting.
- Filters only hide rows. They do not change Preview data, and selected checkboxes remain selected even when their rows are hidden. Apply submits all selected checkboxes, including hidden selected rows.
- CSV export remains full Preview export and is not affected by UI filters.


## 0.3.4

- Enlarged Preview search and filter controls (text and control height) for easier operation.
