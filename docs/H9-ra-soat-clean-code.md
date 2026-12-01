# H9. Rà soát clean code theo luồng nghiệp vụ (01/12/2026)

Chủ shop yêu cầu "kiểm tra lại toàn bộ logic của từng tính năng theo luồng, theo quy ước clean code".
Tài liệu này ghi cách rà, những gì tìm được, đã sửa gì và còn đề xuất gì.

## Cách rà

- **Theo 8 luồng** trong [docs/nghiep-vu](nghiep-vu/README.md): đọc service + controller của từng luồng (đặt hàng, xử lý đơn, trả hàng,
  kho và chậu, nhập hàng, voucher / flash sale / hạng, đánh giá và nội dung, việc cần làm / thông báo / tìm nhanh).
  Đối chiếu code với tài liệu nghiệp vụ và quy ước trong [`CLAUDE.md`](../CLAUDE.md).
- **Tiêu chí clean code**:
  - mỗi quy tắc chỉ viết ở một chỗ (không chép tay);
  - hàm ngắn, làm một việc; tên nói đúng ý; không dùng số / chuỗi "ma thuật";
  - phụ thuộc khai báo rõ (tiêm qua constructor);
  - đúng tầng: controller chỉ kiểm dữ liệu, service ghi DB;
  - câu báo cho người dùng đúng với quy trình hiện tại.
- **Quét tự động toàn bộ `app/`**:

  | Kiểm tra | Kết quả |
  |---|---|
  | Mọi `DB::transaction` có thử lại 3 lần khi deadlock | ✓ 100% |
  | Không gửi mail thẳng (đều qua `Notifier`) | ✓ |
  | Controller chỉ ghi DB ở luồng đăng ký / hồ sơ / đặt lại mật khẩu (đúng quy ước) | ✓ |
  | Ô tìm có thoát ký tự `%` `_` | Còn 1 chỗ (xóa ảnh bài viết), **đã sửa** |
  | Hàm dài trên 45 dòng | 14 hàm |
  | Hàm từ 7 tham số trở lên (không tính constructor / DTO) | 6 hàm |

- **Chấm ưu tiên** (khung tech-debt): mỗi điểm chấm **Ảnh hưởng** (làm chậm / dễ gây lỗi khi sửa, 1–5), **Rủi ro** (hậu quả nếu để nguyên, 1–5)
  và **Công sửa** (1–5, càng ít càng ưu tiên). Điểm ưu tiên = (Ảnh hưởng + Rủi ro) × (6 − Công sửa).

Kết luận chung: **không tìm thấy lỗi nghiệp vụ** trong 8 luồng; thứ tự khóa, sổ kho, tiền và phân quyền đúng như tài liệu.
Các điểm dưới đây là "nợ kỹ thuật": code đúng hôm nay nhưng khó sửa an toàn về sau.

## Đã sửa trong đợt này (giữ nguyên nghiệp vụ)

| # | Luồng | Loại | Vấn đề | Đã làm | Ảnh hưởng / Rủi ro / Công | Ưu tiên |
|---|---|---|---|---|---|---|
| 1 | 8, 5 | Trùng lặp | Trang Việc cần làm chép tay danh sách "yêu cầu nhập đang mở". Nếu sau này đổi ở `PurchaseService`, số việc "Cây dưới ngưỡng chưa có yêu cầu nhập" sẽ lệch với nút "Lập từ cây dưới ngưỡng" | SQL của trang lấy từ `PurchaseService::OPEN_REQUEST_STATUSES`; trạng thái đơn chuyển khoản lấy từ enum | 3 / 4 / 1 | 35 |
| 2 | 2, 4 | Trùng lặp | Danh sách "đơn chưa giao, chậu còn trên kệ" chép ở kiểm kê và đối soát #10 | Một nguồn: `OrderStatus::beforeShipping()` (hủy đơn, kiểm kê, đối soát cùng dùng) | 2 / 4 / 1 | 30 |
| 3 | 6 | Không nhất quán | Duyệt flash sale tự khóa bảng cây, không qua hàm khóa chuẩn `InventoryService::lockPlants` (thứ tự khóa, ADR 003) | Dùng `lockPlants` | 2 / 3 / 1 | 25 |
| 4 | 5 | Câu báo lỗi thời | Hủy phiếu nhập đã nhập kho báo "điều chỉnh bằng kiểm kê"; từ 30/11 phải dùng phiếu "Điều chỉnh nhập / trả NCC" | Sửa câu báo, có test | 3 / 2 / 1 | 25 |
| 5 | 4, 5 | Sai chỗ (SRP) | Sinh mã chứng từ nằm trong `PurchaseService`, nên phiếu lỗi, kiểm kê, điều chỉnh nhập phải phụ thuộc service nhập hàng chỉ để lấy mã | Tách ra `DocumentCodeService` dùng chung | 3 / 2 / 2 | 20 |
| 6 | 4, 5, 6 | Phụ thuộc ẩn | 11 chỗ gọi `app(StaffNoticeService::class)` bên trong service | Tiêm qua constructor (FlashSale, ReceiptAdjustment, DefectReport, StockCount, Purchase) | 2 / 2 / 2 | 16 |
| 7 | 4 | Hàm dài | `InventoryService::move` (cửa duy nhất đổi tồn) dài khoảng 110 dòng | Tách 4 bước: kiểm chứng từ gốc, giá vốn, kiểm chậu, cho chậu đi theo bút toán. Thứ tự kiểm giữ nguyên | 3 / 2 / 3 | 15 |
| 8 | 1, 3 | Hàm dài | `OrderService::place` (khoảng 90 dòng) và `receiveReturn` (khoảng 80 dòng) | Tách hàm khóa giỏ, ghi dòng hàng, nhận từng dòng hàng hoàn, đề xuất hoàn tiền | 3 / 2 / 3 | 15 |
| 9 | 2 | Tham số thừa | `PlantUnitService::setStatus` có 8 tham số, trong đó 2 tham số luôn cùng giá trị | Gộp làm 1 | 2 / 1 / 1 | 15 |
| 10 | 4 | Tên sai ý | Kiểm kê đặt tên người làm là `$admin`, trong khi người lập / quét là NV kho (quản trị viên bị từ chối) | Đổi thành `$by`; riêng hàm chốt phiếu giữ `$admin` | 2 / 1 / 1 | 15 |
| 11 | 1, 3 | Trùng lặp, số ma thuật | `PaymentService` lặp 9 lần cùng một truy vấn; độ dài ghi chú 255 viết thẳng 4 chỗ; đánh dấu "thu thành công" lặp 2 chỗ | Scope `Payment::ofOrder()`, hằng `Payment::NOTE_MAX`, hàm `markSucceeded()` | 2 / 1 / 2 | 12 |
| 12 | 1 | Tổ chức code | `OrderService`: chú thích lạc chỗ, hằng khai báo giữa class, độ dài ghi chú 1000 lặp ở controller | Hằng `NOTE_EDITABLE` / `NOTE_MAX` lên đầu class, controller dùng chung; thêm mục "Ghi chú của khách" | 1 / 1 / 1 | 10 |
| 13 | 1 | Trùng lặp | Trang đặt hàng lặp luật kiểm "tỉnh" 3 lần; dùng `app(AddressService::class)` | Hằng `PROVINCE_RULE`; tiêm `AddressService` | 1 / 1 / 1 | 10 |
| 14 | 7 | Thoát ký tự | Xóa ảnh bài viết so khớp đường dẫn bằng LIKE chưa thoát `_` | `Search::contains` | 1 / 1 / 1 | 10 |
| 15 | 1, 7 | Dễ đọc | Chọn "thông báo cuối" bằng biểu thức khó đọc; `awaitingReview` thiếu kiểu trả về | `Arr::last`; thêm kiểu | 1 / 1 / 1 | 10 |

Kiểm tra sau khi sửa:

- `tests/Feature/Regression/CleanCodeReview0112Test.php`: trang Việc cần làm đi theo đúng danh sách trạng thái của nhập hàng
  (lặp qua mọi trạng thái); câu báo khi hủy phiếu nhập; mã chứng từ đánh số riêng theo loại; danh sách đơn chưa giao + đối soát.
- Toàn bộ test cũ vẫn chạy nguyên, gồm ma trận trạng thái đơn, 25 kịch bản đua tiến trình thật và đối soát sau mỗi thao tác.
  Đây là lưới an toàn cho các bước tách hàm.

## Đề xuất các đợt sau (chưa làm, không đổi nghiệp vụ)

| # | Loại | Vấn đề | Đề xuất | Ảnh hưởng / Rủi ro / Công | Ưu tiên |
|---|---|---|---|---|---|
| A | Hạ tầng | Kịch bản trình duyệt 23 bước chỉ chạy tay, không có trong CI | Chạy trên CI bằng Chromium (job riêng, giả lập CDN như khi chạy tay) | 3 / 3 / 3 | 18 |
| B | Trùng lặp, chuỗi ma thuật | Trạng thái phiếu báo lỗi, điều chỉnh nhập, kiểm kê là chuỗi viết thẳng (khoảng 24 chỗ `'submitted'`...). Trong khi đó yêu cầu nhập, phiếu nhập, flash sale đã dùng enum. Loại sự kiện chậu (`lost`, `found`...) cũng là chuỗi | Thêm enum `DefectReportStatus`, `ReceiptAdjustmentStatus`, `StockCountStatus`, `PlantUnitEventType` + cast trên model. Giá trị trong DB giữ nguyên, không đổi schema | 3 / 3 / 4 | 12 |
| C | Hàm dài | Còn dài: `ReceiptAdjustmentService::create` (khoảng 100 dòng) / `approve` (khoảng 85), `StockCountService::complete` (khoảng 60), `PurchaseService::createReceipt` (khoảng 65), `DefectReportService::create` (khoảng 60) | Tách bước như đã làm với `InventoryService::move` | 3 / 2 / 3 | 15 |
| D | Kiến trúc | `DashboardController` khoảng 320 dòng, chứa SQL báo cáo | Chuyển sang lớp truy vấn `DashboardReport` (dễ test riêng). Controller chỉ chọn kỳ và trả view | 2 / 1 / 3 | 9 |
| E | Không nhất quán | `PurchaseService::completeReceipt(?int $by)` nhận id, các hàm khác nhận `User`; `CouponGiftService::make` có 10 tham số | Đổi sang `User` (khoảng 18 chỗ gọi, chủ yếu trong test); gói tham số tặng mã thành 1 đối tượng | 1 / 1 / 2 | 8 |
| F | Trùng lặp | 5 controller quản trị tự viết hàm `run()` (bắt lỗi nghiệp vụ, hiện thông báo), mỗi hàm quay về một trang khác nhau | Gộp vào `Controller` cơ sở khi sửa tới các controller đó | 2 / 1 / 2 | 12 |

Đề xuất **A** và **B** nên làm trước. A cho phép CI tự chạy kịch bản 4 vai trò mỗi lần đẩy code. B chặn lỗi gõ sai chuỗi trạng thái
(sai một chữ là truy vấn trả rỗng mà không báo lỗi). Cả hai không đổi nghiệp vụ, không đổi schema.
