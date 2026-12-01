# H8 — Báo cáo nghiệm thu GreenGarden Shop

**Ngày:** 17/11/2026, cập nhật số liệu 01/12/2026 · **Nhánh:** `claude/sweet-archimedes-sb7rwp` · **Môi trường chuẩn:** PHP 8.4 + MySQL 8.0 (CI GitHub Actions) · Laravel 12.71

## Kết luận

**Đạt cả 9 tiêu chí C1–C9.** Trong lúc nghiệm thu tìm thêm **5 lỗi**: 4 lỗi trong code và 1 lỗi trong script kiểm thử. Cả 5 đã sửa, mỗi lỗi có test **đỏ trên code cũ → xanh sau khi sửa**. Các phần **chưa kiểm được** trong môi trường này được liệt kê riêng ở cuối, chưa có phần nào được tính là "đạt".

| Chỉ số | Kết quả |
|---|---|
| Test tự động (MySQL thật) | **587 test qua**, 48.474 assertion, ~5–6 phút (lúc nghiệm thu 17/11: 370 test) |
| Larastan level 6 | 0 lỗi |
| Pint (định dạng) | sạch |
| `composer audit` | 0 lỗ hổng |
| Kịch bản trình duyệt 4 vai trò | **22/22 bước đạt** (lúc nghiệm thu: 12 bước, 3 vai trò; nay thêm NV kho, quét tem đóng gói, phiếu báo lỗi, in tem QR, trang Việc cần làm, áp mã tại chỗ và đổi tỉnh, quản trị trên điện thoại); không có lỗi JS, lỗi 5xx hay vi phạm CSP |
| `shop:reconcile` sau kịch bản trình duyệt | **10/10 ✓** (gồm suất flash sale và số chậu trên kệ) |

---

## Đối chiếu từng tiêu chí

| Mã | Tiêu chí | Bằng chứng | Kết quả |
|---|---|---|---|
| **C1** | Đúng nghiệp vụ; mỗi lỗi có test đỏ → xanh | 564 test xanh trên MySQL. Mọi lỗi tìm ra ở H1–H8 đều có test hồi quy (`tests/Feature/Regression/*`, cùng các test mang tên lỗi trong từng nhóm). Ở H8, độ đỏ-trước được kiểm lại bằng cách chạy test trên code cũ | ✅ |
| **C2** | Toàn vẹn dữ liệu | `shop:reconcile` (10 bất biến: kho = sổ kho, tiền thu/hoàn = payments, giảm giá dòng = đơn, lượt mã, điểm đánh giá, lượt hữu ích, đơn quá hạn, chi tiêu hạng, suất flash sale đã bán = dòng hàng chưa hủy, chậu trên kệ = tồn + đã đặt chưa giao) chạy ở 3 chỗ: trong ma trận trạng thái (sau mỗi ô), trên CI (DB mới + seed), và sau kịch bản trình duyệt. Schema đổi 2 lần sau khi chốt, đều theo yêu cầu của chủ shop và chỉ THÊM: K8 (22/11/2026) thêm 6 cột thông tin chi tiết vào `plants` (cho phép trống, CHECK `chk_plants_growth_rate`); 23/11/2026 thêm bảng `home_slides` (slide trang chủ, không khóa ngoại); 25/11/2026 thêm cột `users.permissions` (phân quyền nhân viên, NULL = đủ quyền như cũ) và ví mã (bảng `coupon_gift_rules`, cột `coupons.owner_user_id / gift_rule_id / source_order_id`), flash sale (bảng `flash_sales`, `flash_sale_items`, cột `order_items.flash_sale_item_id`), phiếu kiểm kê (bảng `stock_counts`, `stock_count_items`, cột `stock_movements.stock_count_item_id`), phí ship theo vùng (bảng `shipping_zones`, `shipping_zone_provinces`, cột `plants.weight_grams`); 26/11/2026 thêm kênh liên hệ (bảng `contact_channels`), mã từng chậu (bảng `plant_units`, `plant_unit_events`; migration phát mã cho hàng đang tồn), phiếu báo lỗi (bảng `defect_reports`, `defect_report_items`, cột `stock_movements.defect_report_item_id`), kiểm kê quét mã (bảng `stock_count_scans`, cột `stock_counts.unit_event_mark`). Không sửa cột cũ. **30/11/2026** (chủ shop duyệt, lần đầu có XÓA): phí ship theo từng cây (thêm `plants.ship_base_fee / ship_extra_fee` + CHECK `chk_plants_ship_fee`, `shipping_zones.fee_percent` + CHECK `chk_sz_fee_percent`; xóa `plants.weight_grams`, `shipping_zones.base_fee / base_weight_grams / extra_fee_per_kg`); rà toàn bộ CSDL rồi xóa cột / bảng chỉ-ghi trùng với bảng lịch sử (`orders.confirmed_at / shipped_at / returned_at / cancelled_at` cùng 3 CHECK của chúng, `users.tier_achieved_at`, bảng `job_batches`). Cột chỉ-ghi làm bằng chứng (log VNPay, IP hỏi đáp, người ẩn đánh giá…) được giữ. Cũng 30/11 (chủ shop duyệt "làm hết 1–7", chỉ THÊM): phiếu điều chỉnh nhập / trả NCC (bảng `receipt_adjustments`, `receipt_adjustment_items` với CHECK 4 mắt + UNIQUE "1 phiếu chờ duyệt / phiếu nhập", cột `stock_movements.receipt_adjustment_item_id`, `goods_receipt_items.quantity_corrected`; 3 CHECK sổ kho và 2 CHECK của chậu được định nghĩa lại chỉ để nhận giá trị mới `supplier_return / receipt_correction`, `to_supplier / void`, `to_supplier / voided`), đánh dấu chậu đã in tem (`plant_units.label_printed_at`); tách vai trò NV kho (CHECK `chk_users_role` thêm `warehouse`, tài khoản nhân viên cũ tự xếp theo quyền) và cờ `coupons.is_public` (voucher hiện ở trang thanh toán). **01/12/2026** (chủ shop duyệt "Giao việc + báo tự động", chỉ THÊM 2 bảng): `staff_notices` (giao việc / báo tự động, CHECK loại, nhóm việc, người nhận, link chỉ trong `/admin`) và `staff_notice_recipients` (người nhận, đã xem / đã xong, UNIQUE 1 dòng mỗi người mỗi thông báo, CHECK đã xong thì đã xem) | ✅ |
| **C3** | Đồng thời | 12 kịch bản đua bằng **tiến trình PHP thật**, gồm: tranh cây cuối, bấm đúp nhiều tab, IPN đua với hết hạn, hủy đua với đặt mới, mã chứng từ, nhập kho đua với đặt hàng, đánh giá trùng, nhân viên hủy đua với IPN, giao đua với hủy, 2 admin cùng xác nhận hoàn tiền, 3 admin cùng xác nhận đơn, **admin sửa phạm vi mã giảm giá đúng lúc khách đặt hàng bằng mã đó (nhóm B, 11/2026)**. Kết quả: không tồn âm, không thu tiền 2 lần, không deadlock | ✅ |
| **C4** | Luồng khép kín | `OrderStateMatrixTest`: 12 hành động × 9 trạng thái = 108 ô. Ô được phép phải chạy xong và đối soát sạch; ô bị cấm phải không để lại tác dụng phụ. Mọi trạng thái đều tới được, và mọi trạng thái chưa kết thúc đều có lối ra. Kịch bản trình duyệt đi qua đủ các nút bấm thật của cả 3 vai trò | ✅ |
| **C5** | Phân quyền & bảo mật | Phân quyền: `RoutePermissionMatrixTest` tự đọc **71 route admin** và thử từng route với 4 vai trò; 404 và 403 không làm lộ id có tồn tại hay không. **Mới ở H8:** `AcceptanceCrawlTest` mở **mọi route GET × 4 vai trò** và chứng minh không route GET nào ghi DB. Test này đã được kiểm ngược: cài thử một lệnh ghi DB vào trang chủ thì test đỏ. IPN sai chữ ký không thay đổi gì. Khi `APP_DEBUG=false`, trang lỗi không lộ chi tiết. Có header bảo mật, CSP, giới hạn tần suất đăng nhập, chặn open redirect | ✅ |
| **C6** | Hiệu năng | `QueryBudgetTest`: 20 trang chính, mỗi trang ≤ 15 câu SQL, và số câu **không tăng** khi dữ liệu tăng. Ngoài production bật `preventLazyLoading` (cả bộ test không vướng lần nào). Mọi trang danh sách có thể phình đều đã phân trang; các danh sách không phân trang đều có giới hạn: 4 hạng, giỏ hàng, danh mục, và **sổ địa chỉ (mới đặt trần 10 ở H8)** | ✅ |
| **C7** | Vận hành | `docs/H7-van-hanh.md` + `deploy/`: cron `schedule:run`, queue worker (supervisor), sao lưu/khôi phục kèm diễn tập, deploy/rollback, checklist `.env`, IPN VNPay. Mọi callback thanh toán được ghi vào `payment_webhook_logs` (chữ ký, mã kết quả, IP thật) | ✅ (*) |
| **C8** | Chất lượng code | Pint sạch · Larastan level 6: 0 lỗi · CI GitHub (Test + Larastan) xanh, chặn merge khi đỏ · `composer audit` trong CI (đã bắt được 7 lỗ hổng Symfony ở H7) | ✅ |
| **C9** | Trải nghiệm | Crawler: **không trang nào trả 500**, với mọi route GET × 4 vai trò. Trang lỗi 403/404/419/429/500/503 bằng tiếng Việt. Email ở **mọi mốc tiền**: đặt hàng, đã thanh toán, **giao thành công/đã thu COD (mới)**, hủy (kèm số tiền sẽ hoàn), **tiền đến sau khi đơn đã hủy (mới)**, đã hoàn tiền; cùng với hướng dẫn trả hàng và lên hạng. Email chỉ gửi sau khi commit, gửi lỗi không làm hỏng giao dịch | ✅ |

(*) Phần tài liệu và script đã xong và đã kiểm cú pháp. Chưa chạy được trên máy chủ thật (xem mục cuối).

---

## Lỗi tìm ra trong H8 (đã sửa)

| # | Tiêu chí | Lỗi | Sửa | Test |
|---|---|---|---|---|
| 1 | C5 | `GET /don-hang/{mã}/thanh-toan` **ghi DB**: tạo giao dịch thanh toán, có thể chuyển đơn sang hết hạn. Trình duyệt prefetch link, hoặc site khác nhúng link, đều có thể kích hoạt | Đổi thành **POST + CSRF**. Nút trên trang đơn đổi thành form. Đặt đơn VNPay xong thì chuyển **thẳng** sang cổng thanh toán | `test_opening_a_payment_requires_post_with_csrf` (đỏ trên code cũ: 302 thay vì 405) |
| 2 | C6 | Sổ địa chỉ **không giới hạn**, và hiện ra cả ở trang đặt hàng | Trần 10 địa chỉ/khách; sổ đầy thì đặt hàng vẫn được nhưng không lưu thêm | `H8FindingsTest` (đỏ trên code cũ) |
| 3 | C3 | Thêm địa chỉ **không khóa theo user**: 2 lần thêm đồng thời có thể cùng thành "mặc định", đụng UNIQUE và gây lỗi 500. Checkout lưu địa chỉ cũng gặp rủi ro tương tự, dù đơn đã đặt thành công | Khóa dòng user khi thêm; lưu địa chỉ ở checkout chuyển thành việc phụ, đụng UNIQUE thì bỏ qua | `H8FindingsTest` |
| 4 | C9 | **Tiền đến sau khi đơn đã hủy** (IPN trễ, chuyển khoản muộn): hệ thống thu tiền và tạo yêu cầu hoàn đúng, nhưng **khách không được báo gì** | Email `LatePaymentRefund`: đã nhận X, đơn đã hủy, sẽ hoàn toàn bộ | `test_late_payment_on_cancelled_order_tells_customer_about_refund` (đỏ khi gỡ dòng gửi) |
| 5 | C9 | **Giao COD thành công** (shipper thu tiền mặt) không có email; đây cũng là lúc bắt đầu hạn đổi trả 7 ngày | Email `OrderCompleted`: số tiền mặt đã trả và hạn yêu cầu trả hàng | `test_completed_cod_order_emails_cash_receipt_and_return_deadline` |
| 6 | Kiểm thử | Script trình duyệt `roles.e2e.js` **không chạy được** theo đúng lệnh ghi trong file, vì `package.json` khai báo `"type": "module"`. Ở H5 script được chạy từ một bản sao nằm ngoài repo nên lỗi không lộ ra | Đổi tên thành `roles.e2e.cjs`; thêm chế độ `E2E_STUB_CDN=1` để vẫn kiểm được CSP trên máy không có internet | Chạy 12/12 bước đạt |

## Ngoại lệ đã xem xét và chấp nhận

- **GET có ghi DB, đã ghi rõ trong `AcceptanceCrawlTest`:**
  - Link xác thực email (ký số, chuẩn Laravel).
  - IPN VNPay: VNPay chỉ gọi bằng GET; có chữ ký và xử lý idempotent.
  - Mở trang đơn **đã quá hạn thanh toán** thì đơn tự hủy. Đây đúng là việc cron vẫn làm mỗi phút, không ai lợi dụng được để làm gì khác.
- **Quy tắc giữ nguyên:** đơn VNPay bỏ dở vẫn giữ lượt dùng mã "đơn đầu tiên" cho tới khi đơn hết hạn (B9). Mục đích là chống lạm dụng; thông báo lỗi có ghi rõ.

## Thay đổi sau nghiệm thu (18/11–01/12/2026)

Mỗi đợt đều chạy lại đủ: toàn bộ test trên MySQL, Larastan, Pint, kịch bản trình duyệt, `shop:reconcile`; lỗi sửa đều có test đỏ trên code cũ.

| Đợt | Nội dung | Ghi chú kiểm chứng |
|---|---|---|
| Rà soát A, C, U1 | Dùng `Format::money`, enum, `isAdmin()`, scope Payment; test đối chiếu 3 công thức chi tiêu; khoảng giá bộ lọc `100k ≤ p < 300k`… | Không đổi hành vi; `PriceRangeFilterTest` 11 mốc biên |
| Nhóm B | Admin sửa mã giảm giá: khóa `plants → coupons`, xét "đã dùng" sau khi khóa, thử lại khi deadlock | Test đua: logic cũ đỏ 3/3 (đổi được luật của mã đã có người dùng), mới xanh 5/5 |
| M1, L6 | Xóa code chết `Coupon::scopeUsableNow()` (lệch biên với quy tắc thật) và `PlantReview::getIsVerifiedPurchaseAttribute()` (luôn `true`) | Không còn chỗ nào tham chiếu; M2 giữ nguyên theo quyết định chủ shop |
| K1–K3 | Tiếng Việt toàn hệ thống, quên mật khẩu + mail bảo mật, giao diện nền tảng, đổi tên GreenGarden | Chống dò email, link dùng 1 lần, đăng xuất phiên cũ |
| K7 | Giao diện cửa hàng, mua hàng, tài khoản, quản trị | Khung admin không phụ thuộc CDN |
| K8 | Thông tin chi tiết cây (**đổi schema có duyệt**: 6 cột cho phép trống) | Có `down()`, đã thử rollback |
| K9 | Địa chỉ chọn Tỉnh → Phường/xã theo địa giới 01/07/2025 (34 tỉnh, 3.321 xã) | Không đổi schema; dữ liệu đối chiếu 2 nguồn độc lập |
| K10 | Dashboard doanh thu có biểu đồ theo ngày (giờ VN) | Tổng theo ngày = thẻ doanh thu |
| K11 | Đánh giá đăng ngay (chủ shop duyệt), trang đơn hoàn thành mời đánh giá | Bài bị gỡ mà sửa lại thì chờ duyệt |
| Admin điện thoại | 13 trang admin không tràn ngang ở 390px, có/không có CDN | Bước mới trong kịch bản trình duyệt |
| Tin tức | Admin đăng bài, ảnh tải lên, Markdown an toàn, nháp / hẹn giờ | Chặn SVG, HTML, `javascript:`; cần `storage:link` khi triển khai |
| Hóa đơn + ghi chú | In hóa đơn bán lẻ (khách + admin, A4, không phụ thuộc CDN); khách sửa ghi chú cho shop tới khi shop xác nhận đơn | Trang hóa đơn chỉ đọc; PDF xuất thử 1 trang A4 |
| Trang chủ | Slide ảnh admin quản lý (**bảng mới `home_slides`**, tối đa 10, slider tự viết không cần CDN); mục "Sản phẩm hot" = bán chạy 30 ngày | Hot chỉ tính đơn chờ xác nhận / đã xác nhận / đang giao / hoàn thành, cây đang bán |
| Góp ý 24/11 (đợt 1–6) | Thống kê theo kỳ; phân quyền nhân viên; ví mã + tặng mã; flash sale; phiếu kiểm kê; phí ship theo vùng + cân nặng (**5 migration mới, đều chỉ thêm**, xem C2) | Mỗi luồng ghi tiền / kho có test đua; `shop:reconcile` thêm bất biến suất flash sale |
| Góp ý 26/11 | Thống kê: 3 biểu đồ tròn (tình trạng đơn, doanh thu theo danh mục, theo cách thanh toán), màu cố định theo đối tượng, bảng màu đã kiểm tra mù màu, có vòng CSS dự phòng khi CDN lỗi. Trình soạn bài có "Xem trước" + ảnh thu nhỏ. "Sản phẩm hot" thành dải trượt ngang tự chạy; slide luôn tự chạy (cả khi máy bật giảm chuyển động / chuột nằm trên slide), có nút tạm dừng | **Lỗi ảnh bài viết không hiện**: thiếu link `public/storage` thì `/storage/...` rơi vào route ký của disk riêng tư → 403. Sửa `config/filesystems.php`: disk `public` tự phát file khi thiếu link, disk `local` thôi chiếm `/storage`. Test hồi quy đỏ trên code cũ |
| Góp ý 26/11 (đợt 2) | Bong bóng mạng xã hội (Zalo / Facebook / TikTok, admin nhập link). **Mã riêng từng chậu**: phát mã khi nhập / tồn đầu kỳ, in tem QR 50×30 mm cho máy in nhiệt, tra cứu lịch sử chậu; **quét mã khi đóng gói** mới giao được; nhận hoàn quét chậu hỏng. **Phiếu báo lỗi** (nhân viên lập, quản trị viên khác duyệt, kèm ảnh) thay "ghi hư hỏng"; **báo cáo hàng lỗi** theo loại lỗi / cây / nhà cung cấp. **Kiểm kê quét mã** thay gõ số đếm | Bất biến #10 trong `shop:reconcile` và trong mọi test; 3 kịch bản đua mới (2 đơn quét cùng chậu, duyệt phiếu lỗi đua với giao, chốt kiểm kê đua với đặt hàng); camera thử bằng video giả (jsQR đọc đúng mã); PDF tem: mỗi tem 1 trang 50×30 mm. Quét bằng camera cần HTTPS |
| Góp ý 26/11 (đợt 3) | **Lỗi giá flash sale**: hạ giá thường dưới giá sale thì khách bị tính giá sale (đắt hơn). Nay khách luôn trả giá thấp hơn, giỏ hàng dùng chung quy tắc giá, trang không còn quảng cáo "sale" đắt hơn, sửa giá cây đang sale có cảnh báo. **Duyệt trùng**: 2 đợt sale trùng giờ chung cây không còn cùng được duyệt. Vào link **không có quyền** -> về trang đầu của vai trò kèm thông báo; thông báo hiện **nổi**, không đẩy trang; gửi form quay lại cùng trang thì giữ chỗ cuộn | Test hồi quy giá sale đỏ trên code cũ (200.000đ thay vì 125.000đ); test đua duyệt trùng: code cũ duyệt cả 2 đợt (3/3 lần), code mới 1; 38 chỗ kiểm 403 chuyển sang kiểm "bị chuyển về + thông báo" (JSON vẫn 403); E2E thêm bước giữ chỗ cuộn khi thêm vào giỏ |
| Nhóm 1 sau rà soát (27/11) | Ghi DB còn nằm trong controller (cấu hình hạng, tạo / xóa mã giảm giá, cây, nhà cung cấp, khóa khách, luật tặng mã, sổ địa chỉ, nhớ địa chỉ khi đặt hàng) chuyển hết về service; mọi giao dịch trong `app/` có tự thử lại khi deadlock. Đối soát lệch **gửi email** mọi quản trị viên. Mail đặt hàng đi qua `Notifier`; **sửa tiêu đề mail ghi sai thương hiệu "GardenLife"**. Ảnh chèn trong bài bị gỡ / bài bị xóa thì xóa file nếu không bài nào khác dùng | Test hồi quy đỏ trên code cũ (email đối soát, dọn ảnh, tiêu đề mail, kiểm thương hiệu mở rộng bắt cả "GardenLife"); test đua mới: tạo mã có phạm vi cây đúng lúc khách đặt các cây đó |
| Rà soát luồng kho (30/11) | **Sửa lỗi:** kiểm kê thấy thiếu chậu của cây mà mọi chậu còn lại đã có đơn giữ thì chốt phiếu báo "không đủ hàng" và kẹt cả phiếu; nay báo rõ cây nào, đơn nào đang giữ chậu để shop hủy / giảm đơn trước (trang phiếu cảnh báo sẵn). Sửa kèm: "sau kiểm kê" tính từ tồn lúc chốt, không ra số âm khi có đơn bị hủy trong lúc đếm. **Kiểm kê cả cây ngừng bán / đã xóa còn chậu trong kho.** **Đổi chính sách (chủ shop duyệt):** giá nhập phải > 0; phiếu nhập không theo yêu cầu nhập phải do quản trị viên khác người lập nhập kho; tồn đầu kỳ chỉ quản trị viên ghi. Không đổi schema | `InventoryReview30Test`: 5 test đỏ trên code cũ; test kiểm kê cũ cập nhật số "tồn trên sổ" ghi lúc chốt |
| Gom luồng chồng chéo (30/11, "làm hết 1–7") | (1) Chậu nằm trong phiếu báo lỗi / phiếu điều chỉnh nhập chờ duyệt không giao, không tự chọn, không tính thất lạc khi kiểm kê (**sửa lỗi**: cây báo chết vẫn quét giao được). (2) Một cửa xóa chậu: hàng hoàn hỏng thành phiếu báo lỗi "Hỏng khi vận chuyển" chờ quản trị viên khác duyệt; kiểm kê thất lạc > 2 chậu hoặc > 500.000đ cần quản trị viên khác người tạo chốt. (3) Bắt buộc "Đặt hàng nhà cung cấp" trước khi nhập, phiếu nhập theo yêu cầu dùng đúng NCC đã đặt. (4) Một việc hằng giờ `orders:after-return-window` cho chi tiêu + quà tặng, chung giá trị đơn. (5) Tiền hoàn khi nhận hàng hoàn là đề xuất, quản trị viên chốt số thực chuyển. (6) Phiếu điều chỉnh nhập / trả NCC (**2 migration mới**, xem C2). (7) Email nhắc hàng sắp hết mỗi sáng, đánh dấu chậu đã in tem | `FlowOverlap30Test` (7 test, đỏ trên code cũ), `ReceiptAdjustmentTest`, `LowStockAndLabelsTest`; 4 test đua mới (lập phiếu lỗi / phiếu trả NCC đúng lúc quét giao; duyệt / từ chối phiếu hàng hoàn; duyệt bớt nhập thừa đúng lúc nhập kho phiếu khác cùng yêu cầu) |
| Vai trò + voucher (30/11, đợt 2) | 4 vai trò: khách, NV bán hàng, NV kho, quản trị (nhóm quyền theo vai trò, quản trị viên tick bớt; đơn hàng: bán hàng xác nhận / hủy, kho đóng gói / giao / nhận hàng hoàn). Trang thanh toán có danh sách voucher và tự áp mã tốt nhất. Trang quản lý voucher: lọc, tìm, bật / tắt nhanh, nhân bản, chi tiết đơn đã dùng. NV bán hàng tặng mã từ trang đơn có hạn mức. Ngưỡng nhập thêm chỉ quản trị viên đặt, sửa nhanh trên trang Kho (**2 migration mới**, xem C2) | `StaffPermissionsTest`, `RoutePermissionMatrixTest` (ma trận quyền theo vai trò), `VoucherAndThresholdTest`; test đua tặng mã đúng lúc chạm hạn mức tháng |
| Tìm kiếm + 1 quản trị viên (01/12) | Gợi ý khi đang gõ ở ô tìm của khách và trang Kho; bộ lọc trang Kho; ô tìm các danh sách chứng từ kho. Shop chỉ có 1 quản trị viên: NV kho lập + quét phiếu kiểm kê, quản trị viên chỉ chốt; quản trị viên không tự lập phiếu báo lỗi / điều chỉnh nhập / phiếu nhập lẻ, không tự nhận hàng hoàn có chậu hỏng, nên luật "người duyệt khác người lập" không bao giờ kẹt. Không đổi schema | `SearchAndFiltersTest`; các test kiểm kê, phiếu báo lỗi, điều chỉnh nhập, phiếu nhập lẻ cập nhật theo vai trò mới |
| Rà soát quy trình (01/12, "làm hết 1 đến 4") | (1) Trang **Việc cần làm** theo vai trò / nhóm quyền: việc đang chờ, cách xử lý, link mở đúng danh sách, số việc trên menu; nhân viên đăng nhập vào đây, quản trị viên vào Thống kê với dải "Chờ bạn duyệt" (khung "Việc cần làm" cũ bỏ ngày 24/11 không quay lại). (2) NV kho không nhập tiền hoàn: nhận hàng hoàn luôn đề xuất hoàn toàn bộ, quản trị viên xem số chậu tốt / hỏng và chốt số tiền. (3) Đơn chuyển khoản: email quản trị viên ngay khi khách đặt, nhắc 1 lần khi còn ≤ 3 giờ trước giờ tự hủy (`orders:remind-bank-transfers`, tham số mới `shop.payment.bank_transfer_remind_before_minutes`). (4) Đổi tỉnh ở trang đặt hàng thì tính lại voucher và tự đổi sang mã tốt nhất (khách chưa tự chọn); áp / bỏ mã không tải lại trang. Viết lại tài liệu: luồng nghiệp vụ có sơ đồ (`docs/nghiep-vu/`), sổ tay 4 vai trò (`docs/so-tay/`), README, ADR 008. Không đổi schema | `FlowReview01Test` (4 test, đỏ trên code cũ); `QueryBudgetTest` thêm trang Việc cần làm (số câu SQL cố định); kịch bản trình duyệt 22 bước (thêm đăng nhập vào Việc cần làm, áp mã tại chỗ không mất địa chỉ, đổi tỉnh tính lại tổng) |
| Góp ý 01/12 (đợt 2) | (1) Nhân viên chỉ sửa thông tin mô tả cây; thêm / xóa cây, giá bán, phí ship, SKU, bật / tắt bán chỉ quản trị viên (**sửa kèm**: tên cây do nhân viên nhập bị chèn thẳng vào JS hộp xác nhận xóa, tên có dấu nháy chạy được mã trên máy quản trị viên). (2) Giao việc + chuông + thông báo nổi + báo tự động khi chứng từ được duyệt / từ chối (**2 bảng mới**, xem C2). (3) Trang đơn khách tự tải lại khi đơn đổi trạng thái; trang đơn quản trị hiện thanh "Tải lại". (4) Voucher ở trang đặt hàng thu gọn sau nút "Mã của tôi", mã tốt nhất đứng đầu. (5) Thống kê: 7 ngày / 1 tháng / năm / tự chọn ngày, kỳ dài vẽ theo tháng. (6) Ô tìm cho đánh giá, hỏi đáp, flash sale, kiểm kê, nhà cung cấp, nhân viên, đơn của khách, tin tức. (7) Rà soát kho: **sửa lỗi** "Lập từ cây dưới ngưỡng" đặt trùng hàng (nay trừ hàng đang đặt dở, khóa cây chống bấm cùng lúc); phiếu kiểm kê không còn khuyên sai NV kho; ô lọc nhanh bảng dài; khóa nút gửi phiếu báo lỗi khi chưa quét chậu | `OwnerFeedback0112Test` (7 test, đỏ trên code cũ); test đua mới: 3 người cùng lập yêu cầu từ cây dưới ngưỡng chỉ ra 1 yêu cầu |
| Phí ship theo cây + dọn CSDL (30/11) | Phí ship = phí gốc cao nhất trong đơn (1 lần) + phí "mỗi cây thêm" của các cây còn lại, × hệ số % vùng của tỉnh nhận hàng, làm tròn lên 1.000đ; thay cách tính theo vùng + cân nặng. Cây đang có điền sẵn 30.000đ / 5.000đ, vùng đang có 100%. Xóa cột / bảng không dùng (xem C2) | `ShippingZoneTest` viết lại theo các ví dụ chủ shop duyệt (1 cây 32.000đ; 10 cây 68.000đ; đơn 2 loại ở vùng 150% = 105.000đ; làm tròn) |

## Chưa kiểm được trong môi trường này (không tính là đạt)

| Hạng mục | Lý do | Cách kiểm khi triển khai |
|---|---|---|
| VNPay sandbox thật | Không có mã merchant/khóa; sandbox không truy cập được từ máy này | `docs/H7-van-hanh.md` mục 4: 3 kịch bản (thành công, khách hủy, quá 15 phút), sau mỗi kịch bản xem `payment_webhook_logs` và chạy `shop:reconcile` |
| Script `deploy/`, nginx, supervisor, cron | Không có máy chủ thật | Chạy `deploy.sh` trên staging (kể cả bước `storage:link` và khối nginx `/storage/` mới); diễn tập `restore-db.sh` |
| Tải CSS/JS/font/ảnh từ CDN thật (Bootstrap, Font Awesome, Chart.js) | Máy này bị chặn internet; kịch bản trình duyệt dùng CDN giả (CSP vẫn được kiểm, và đã kiểm ngược: CSP sai thì bắt được) | Chạy `roles.e2e.cjs` **không** có `E2E_STUB_CDN` trên máy có internet |
| Gửi email qua SMTP thật | Test dùng mail giả | Đặt hàng thử trên staging với SMTP thật |
| Kịch bản trình duyệt trong CI | Hiện chạy tay (cần server + dữ liệu mẫu) | Có thể thêm job CI riêng nếu cần |
| PHP 8.4 ở máy dev | Máy này chỉ có PHP 8.3; kết quả chuẩn là của CI chạy PHP 8.4 | Đã có trên CI |

## Để giai đoạn sau (đã thống nhất từ kế hoạch v2)

Trả một phần đơn hàng · API hoàn tiền tự động của VNPay · cổng MoMo · hóa đơn VAT · nhiều kho.

Hạn chế đã biết (ưu tiên thấp): ảnh đã tải lên trong trình soạn nhưng **không lưu vào bài nào** (bỏ dở) không tự xóa; file thừa chỉ tốn dung lượng. (Ảnh bị gỡ khỏi bài / bài bị xóa đã được dọn từ 27/11.)

## Tóm tắt các giai đoạn

| Giai đoạn | Nội dung |
|---|---|
| G1–G7 | Thiết kế lại DB (MySQL, CHECK constraint, sổ kho, máy trạng thái), bán hàng, thanh toán, voucher, hạng thành viên, kho |
| H0 | CI GitHub (MySQL 8), Pint, Larastan, ngân sách câu SQL |
| H1 | Sửa B1–B3, B6–B8 (hạ hạng thủ công bị tự nâng lại, mail thiếu tên, hạ ngưỡng hạng, doanh thu thuần, trùng mã phiếu, log phình) |
| H2 | Email ở các mốc đơn/tiền, hướng dẫn trả hàng |
| H3 | Nhập hàng: nhà cung cấp → đề xuất (4 mắt) → phiếu nhập |
| H4 | Đánh giá & hỏi đáp |
| H5 | Rà luồng toàn diện: ma trận trạng thái, ma trận quyền, gây lỗi giữa chừng, đua song song, trình duyệt; Larastan 498 → 0 lỗi |
| H6 | Bảo mật & hiệu năng: CSP/header, giới hạn đăng nhập, trang lỗi tiếng Việt, chặn N+1 |
| H7 | Vận hành: múi giờ DB, proxy tin cậy, chặn seed ở production, sổ tay vận hành, script deploy/sao lưu, vá lỗ hổng Symfony, sửa yêu cầu PHP ≥ 8.4.1 |
| H8 | Nghiệm thu C1–C9 (báo cáo này) |
