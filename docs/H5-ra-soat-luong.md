# H5 — Rà soát toàn diện luồng & logic

Mọi mục dưới đây là **test tự động** (chạy trong CI), không phải kiểm tra tay một lần.

## 1. Ma trận trạng thái đơn × hành động — `tests/Feature/Audit/OrderStateMatrixTest.php`
12 hành động × 9 trạng thái = 108 ô. Ô được phép: chạy xong và `shop:reconcile` toàn ✓.
Ô bị cấm: phải là lỗi nghiệp vụ và KHÔNG để lại tác dụng phụ (trạng thái, tiền, kho, giao dịch, lịch sử).

| Hành động | Được phép ở |
|---|---|
| Xác nhận | Chờ xác nhận |
| Giao | Đã xác nhận |
| Giao thành công | Đang giao |
| Nhân viên hủy | Chờ thanh toán, Chờ xác nhận, Đã xác nhận |
| Khách hủy | Chờ thanh toán, Chờ xác nhận |
| Hệ thống hủy | (chỉ khi quá hạn thanh toán) |
| Chuyển hoàn hàng (nhân viên) | Đang giao, Hoàn thành (trong hạn đổi trả) |
| Yêu cầu trả hàng (khách) | Hoàn thành (trong hạn đổi trả) |
| Hủy yêu cầu trả hàng | Đang hoàn về (đơn đã từng nhận) |
| Nhận hàng hoàn | Đang hoàn về |
| Thanh toán online | Chờ thanh toán |
| Hoàn tiền một phần | Chờ xác nhận, Đã xác nhận, Đang giao, Hoàn thành |

## 2. Phân quyền — `tests/Feature/Audit/RoutePermissionMatrixTest.php`
Tự đọc mọi route `admin.*` từ router (route mới thêm tự được kiểm): khách vãng lai → đăng nhập,
khách → bị chặn, nhân viên → chỉ vào được route thuộc nhóm quyền của **vai trò** mình (NV bán hàng / NV kho, 30/11),
bị chặn ở route tiền / mã / hạng / duyệt chứng từ (`admin:admin`), quản trị → được.
Tài nguyên của khách (đơn, địa chỉ, bình luận): người khác → bị chặn / 404.
Từ 26/11/2026 "bị chặn" trên trang web = chuyển về trang đầu của vai trò kèm thông báo (App\Support\NoAccessRedirect);
gọi JSON vẫn nhận 403. Từ 01/12 trang đầu của nhân viên là **Việc cần làm**, của quản trị viên là **Thống kê**.
Ô tìm nhanh trên đầu trang (01/12) mở cho mọi nhân viên nhưng lọc **kết quả** theo đúng quyền của trang đích (đơn, cây, chậu, từng loại
phiếu): `AdminQuickSearchTest` kiểm từng vai trò và từng nhóm quyền bị bớt, cả gợi ý (JSON) lẫn trang kết quả.

Luật "người duyệt khác người lập" (shop chỉ có 1 quản trị viên, 01/12): service từ chối quản trị viên lập phiếu kiểm kê,
phiếu báo lỗi, phiếu điều chỉnh nhập, yêu cầu nhập, flash sale; CHECK ở tầng DB chặn tự duyệt
(`chk_dr_four_eyes`, `chk_ra_four_eyes`). Các test: `StockCountTest`, `DefectReportTest`, `ReceiptAdjustmentTest`, `PurchasingTest`.
Từ 02/12 không lập được phiếu nhập lẻ nữa (mọi phiếu nhập theo yêu cầu nhập đã duyệt + đặt NCC, giá lấy từ yêu cầu): form không còn
đường lập phiếu lẻ, `POST` không có `purchase_request_id` bị từ chối; phiếu nháp lẻ cũ vẫn cần quản trị viên khác người lập
(`PurchasingTest::test_no_more_ad_hoc_receipts_and_low_stock_draft`, `InventoryReview30Test`, `ReceiptByCodeTest`).

## 3. Gây lỗi giữa chừng — `tests/Feature/Audit/FailureInjectionTest.php`
Đặt hàng, hủy đơn, IPN, nhập kho, chốt chi tiêu, xác nhận hoàn tiền: nổ ở bước cuối → rollback sạch, chạy lại được.

## 4. Đua song song (tiến trình thật) — `tests/Feature/Concurrency/ConcurrencyTest.php`
25 kịch bản, mỗi kịch bản là nhiều tiến trình PHP thật (`tests/Concurrency/worker.php`) chạy cùng lúc:
tranh cây cuối · bấm đúp nhiều tab · IPN vs hết hạn · hủy vs đặt mới (không deadlock) · mã chứng từ không trùng ·
nhập kho vs đặt hàng · sửa phạm vi mã vs khách đang thanh toán · tạo mã theo cây vs đặt hàng · tặng mã theo luật chạy song song ·
tranh suất flash sale cuối · 2 quản trị viên duyệt 2 đợt sale trùng giờ · chốt kiểm kê vs khách đặt hàng · gửi đánh giá trùng ·
nhân viên hủy vs IPN · giao vs hủy · cùng một chậu quét cho 2 đơn · duyệt phiếu lỗi vs đóng gói cùng chậu ·
lập phiếu lỗi vs đóng gói cùng chậu · duyệt vs từ chối phiếu lỗi hàng hoàn · trả NCC vs đóng gói cùng chậu ·
duyệt bớt nhập thừa vs phiếu nhập khác của cùng yêu cầu · NV bán hàng tặng mã ở sát hạn mức tháng ·
2 quản trị viên xác nhận cùng khoản hoàn · 3 quản trị viên xác nhận cùng đơn · 3 người cùng bấm "Lập từ cây dưới ngưỡng" (chỉ ra 1 yêu cầu).

## 5. Trình duyệt 4 vai trò — `tests/Browser/roles.e2e.cjs`
24 bước, chạy trên CI mỗi lần đẩy code (job `e2e`, từ 01/12) và chạy tay được (hướng dẫn ở đầu file). Khách (COD, VNPay, thanh toán lại, hủy, ghi chú, hóa đơn, sổ địa chỉ, đánh giá, hỏi đáp,
áp mã tại chỗ, đổi tỉnh tính lại tiền) · NV bán hàng (xác nhận đơn, gỡ đánh giá, trả lời hỏi đáp, slide, tin tức có ảnh,
không vào được chức năng quản trị, tìm đơn ở ô tìm nhanh, không thấy mã chậu) · NV kho (đăng nhập vào Việc cần làm, quét tem đóng gói,
phiếu báo lỗi, in tem QR, yêu cầu nhập, đặt NCC, nhập kho, gõ / quét mã chậu vào ô tìm nhanh) · quản trị (duyệt phiếu lỗi, duyệt nhập,
hoàn tiền, tạo mã, trang quản trị và ô tìm nhanh trên điện thoại 390px).
Kiểm cả lỗi JS, lỗi 5xx và vi phạm CSP. Kết thúc `shop:reconcile` 10/10 ✓.

## Lỗi tìm được và đã sửa (mỗi lỗi có test đỏ -> xanh)
| # | Mức | Lỗi | Sửa |
|---|---|---|---|
| F1 | Trung bình | Tạo được hoàn tiền khi đơn đang hoàn về (chưa kiểm hàng) → dễ hoàn trùng | Chặn ở service; hoàn tại bước nhận hàng hoàn |
| F2 | Trung bình (bảo mật) | Route admin trả 404 cho id không tồn tại, 403 cho id tồn tại → dò được số đơn / phiếu | Kiểm quyền trước khi nạp model từ URL |
| F3 | Cao | 1 đơn lỗi làm dừng cả lô chốt chi tiêu (job mỗi giờ kẹt mãi) | Xử lý từng đơn / từng khách độc lập, lỗi chỉ ghi log |
| F4 | Thấp | (do sửa F2) nhân viên bị khóa nhận 403 thay vì bị đăng xuất | Kiểm "tài khoản bị khóa" trước kiểm quyền |
| T1 | Hạ tầng test | Test đua commit dữ liệu thật làm bẩn DB của lớp test sau | Đánh dấu dựng lại DB sau lớp test đua |

## 6. Phân tích tĩnh — Larastan level 6 (CI, chặn merge)
Lần chạy đầu trên CI: **498 lỗi** → sau khi sửa: **0 lỗi**.
- ~350 lỗi do model thiếu khai báo kiểu: thêm `@property` sinh từ schema DB thật + casts, relation có kiểu + generics.
- 113 action controller thiếu kiểu trả về; ~70 kiểu mảng / generics.
- Lỗi thật tìm được nhờ phân tích tĩnh:

| # | Lỗi | Sửa |
|---|---|---|
| S1 | `PaymentController` gọi `sign()` trên interface `PaymentGateway` (interface không có hàm này) | Kiểm tra `instanceof VnpayGateway` trước khi ký |
| S2 | User vừa `create()` chưa có `role` / `is_active` mặc định của DB trong bộ nhớ → gọi `isBackOffice()` lỗi | Thêm `$attributes` khớp giá trị mặc định của DB |
