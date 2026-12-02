# Báo cáo tổng kết: GreenGarden Shop

**Ngày:** 01/12/2026, cập nhật 02/12/2026 (mục 8) · **Phiên bản:** nhánh `main` sau đợt rà soát clean code (H9) · **Dành cho:** chủ shop, nhân viên, người tiếp quản dự án

Báo cáo này tổng hợp **hệ thống đang có gì**: tính năng theo vai trò, luồng nghiệp vụ, mức độ kiểm thử.
Cuối báo cáo là **đề xuất cải tiến**, xếp theo ưu tiên. Chi tiết từng phần nằm ở các tài liệu được dẫn link.

## 1. Tóm tắt

GreenGarden Shop là website bán cây cảnh gồm hai phần:

- **cửa hàng** cho khách;
- **khu quản trị** cho 3 vai trò nội bộ: NV bán hàng, NV kho, quản trị viên (chủ shop).

Hệ thống bao trọn vòng đời một chậu cây: nhập hàng từ nhà cung cấp, phát mã + in tem QR cho **từng chậu**, bán, thanh toán,
đóng gói bằng quét tem, giao, trả hàng, hoàn tiền, kiểm kê, xuất hủy hàng lỗi.

| Chỉ số | Giá trị |
|---|---|
| Vai trò | 4: khách, NV bán hàng, NV kho, quản trị viên |
| Trang / đường dẫn | 207 route; 148 thuộc khu quản trị, mỗi route được kiểm quyền tự động |
| Dữ liệu | 52 bảng MySQL; quy tắc quan trọng khóa thêm ở tầng DB (CHECK, UNIQUE trên cột sinh) |
| Email tự động | 15 loại (12 gửi khách, 3 gửi quản trị viên / nhân viên) |
| Tác vụ chạy nền | 7 lệnh định kỳ (hủy đơn quá hạn, nhắc chuyển khoản, cộng chi tiêu, tặng mã, báo hàng sắp hết, đối soát, dọn nhật ký) |
| Kiểm thử tự động | 623 test trên MySQL thật; 25 kịch bản đua bằng nhiều tiến trình thật; kịch bản trình duyệt 4 vai trò 24 bước chạy trên CI |
| Chất lượng code | Larastan level 6: 0 lỗi; Pint sạch; đối soát 10 bất biến: 10/10 |

**Kết luận:**
- **Nghiệp vụ:** các luồng chạy đúng theo tài liệu. Đợt rà soát 01/12 không tìm thấy lỗi nghiệp vụ, chỉ dọn code (H9).
- **Chưa kiểm trên môi trường thật** (mục 6): cổng VNPay thật, gửi mail SMTP thật, CDN thật, máy chủ production.

## 2. Vai trò và nguyên tắc vận hành

| Vai trò | Làm gì | Vào trang nào khi đăng nhập |
|---|---|---|
| **Khách hàng** | Mua cây, thanh toán, theo dõi đơn, trả hàng trong 7 ngày, đánh giá, hỏi đáp, dùng voucher | Trang chủ |
| **NV bán hàng** | Xác nhận / hủy đơn, khách trả hàng, tặng mã (có hạn mức), sửa mô tả cây, đánh giá & hỏi đáp, tin tức, slide, flash sale | Việc cần làm |
| **NV kho** | Đóng gói quét tem, giao, nhận hàng hoàn, phiếu báo lỗi, kiểm kê, in tem, yêu cầu nhập, phiếu nhập, điều chỉnh nhập / trả NCC | Việc cần làm |
| **Quản trị viên** | Duyệt chứng từ; tiền (xác nhận chuyển khoản, chốt hoàn tiền); chính sách (mã giảm giá, hạng, phí ship, ngưỡng tồn, giá bán); nhân viên; giao việc | Thống kê |

Năm nguyên tắc xuyên suốt (chi tiết: [luồng nghiệp vụ](nghiep-vu/README.md)):

1. **Nhân viên lập, quản trị viên duyệt.** Người duyệt luôn khác người lập, có ràng buộc ở cả code lẫn DB.
2. **Người làm hàng không quyết tiền.** Hệ thống đề xuất số hoàn, quản trị viên chốt số tiền.
3. **Kho là sổ cái, mỗi chậu có mã.** Không ai sửa tay con số tồn; muốn sửa tồn thì kiểm kê.
4. **Một cửa cho mỗi việc.** Chậu chỉ rời kho qua: quét giao, phiếu lỗi được duyệt, kiểm kê, điều chỉnh nhập được duyệt.
5. **Hệ thống nhắc việc.** Trang Việc cần làm, chuông thông báo, email tự động.

## 3. Tính năng hiện có

### 3.1. Cửa hàng (khách)

| Nhóm | Tính năng |
|---|---|
| Xem và tìm cây | Lọc theo danh mục, khoảng giá, ánh sáng, mệnh; ô tìm gợi ý ngay khi gõ; trang cây có thông số, cách chăm sóc, đánh giá, hỏi đáp; trang chủ có slide và "Sản phẩm hot" |
| Giỏ hàng & đặt hàng | Thêm giỏ không mất chỗ đang xem; địa chỉ theo địa giới mới (tỉnh → phường, 34 tỉnh); sổ địa chỉ; phí ship theo cây và theo vùng; giá đổi khi đang đặt thì báo lại, không tạo đơn sai số |
| Voucher | Hệ thống tự áp mã lợi nhất; "Mã của tôi" liệt kê mã dùng được (mã tốt nhất đứng đầu) và lý do mã chưa dùng được; đổi tỉnh thì tự tính lại |
| Thanh toán | COD, VNPay (giữ hàng 15 phút, trả lại được), chuyển khoản (giữ 24 giờ, **mã QR VietQR** điền sẵn số tiền + nội dung từ 02/12); quá hạn thì tự hủy, trả hàng về kho |
| Sau mua | Đơn hàng của tôi: tự cập nhật, không cần tải lại; tìm theo mã / tên cây; ghi chú cho shop; hủy đơn chưa xác nhận; in hóa đơn; yêu cầu trả hàng trong 7 ngày; tab "Chờ đánh giá" |
| Ưu đãi | Hạng thành viên (Thành viên → Bạc → Vàng → Kim cương) theo chi tiêu trọn đời, chỉ lên không xuống; ví mã quà tặng; flash sale |
| Khác | Tin tức có tìm kiếm; bong bóng Zalo / Facebook / TikTok; email ở mỗi mốc của đơn |

### 3.2. Khu quản trị: dùng chung

- **Việc cần làm**: mọi việc đang chờ của từng người theo nhóm quyền, kèm số trên menu. Một câu SQL cho toàn bộ số đếm.
- **Chuông + thông báo nổi**: quản trị viên giao việc (vd "kiểm kê cuối tháng"). Chứng từ được duyệt / từ chối thì người lập được báo tự động.
- **Ô tìm nhanh trên đầu mọi trang**: đơn (mã, SĐT, tên người nhận), cây, mã chậu (quét tem được), mã phiếu. Mỗi người chỉ thấy phần thuộc quyền mình.
- **Giao diện**: thông báo nổi không làm xô trang; dùng tốt trên điện thoại (390px); vẫn dùng được khi CDN lỗi.

### 3.3. Khu quản trị theo vai trò

| Vai trò | Tính năng |
|---|---|
| NV bán hàng | Xác nhận / hủy đơn (ghi lý do); chuyển giao thất bại sang hoàn hàng; hủy yêu cầu trả hàng; tặng mã cho khách (≤ 50.000đ, ≤ 30 ngày, ≤ 20 mã / tháng); sửa thông tin mô tả cây; kiểm duyệt đánh giá, trả lời hỏi đáp; tin tức (Markdown, ảnh, hẹn giờ đăng), slide, kênh liên hệ; tạo flash sale và gửi duyệt |
| NV kho | Đóng gói: quét tem từng chậu, nút giao chỉ mở khi đủ chậu; giao thành công; nhận hàng hoàn: chỉ quét chậu hỏng, chậu hỏng tự vào phiếu báo lỗi; in tem QR 50×30 mm, đánh dấu đã in; tra cứu chậu (lịch sử từng chậu); phiếu báo lỗi kèm ảnh; kiểm kê bằng quét tem; yêu cầu nhập (lập từ cây dưới ngưỡng, không trùng hàng đang đặt); đặt NCC; phiếu nhập (phát mã chậu); phiếu nhập lẻ; điều chỉnh nhập / trả NCC; nhà cung cấp |
| Quản trị viên | Duyệt: yêu cầu nhập (kèm giá nhập), chốt kiểm kê, phiếu báo lỗi, điều chỉnh nhập, flash sale. Tiền: xác nhận chuyển khoản (khớp tuyệt đối), chốt hoàn tiền ("Đề xuất X, chốt Y"). Chính sách: mã giảm giá (lọc, nhân bản, xem đơn đã dùng), luật tặng mã tự động, hạng thành viên, phí ship theo vùng, ngưỡng tồn, thêm / xóa cây và giá. Người: nhân viên (vai trò + nhóm quyền), khách hàng (đổi hạng, khóa, tặng mã), giao việc. Thống kê: 7 ngày / 1 tháng / năm / tự chọn ngày, so kỳ trước; doanh thu, giá vốn, lãi gộp; theo danh mục, theo cách thanh toán; top cây, top khách; báo cáo hàng lỗi |

### 3.4. Tự động phía sau

| Loại | Nội dung |
|---|---|
| Email khách | Đặt hàng, đã thanh toán, đã hủy, đang giao, giao thành công, hướng dẫn trả hàng, đã hoàn tiền, tiền đến sau khi đơn đã hủy, lên hạng, được tặng mã, đổi mật khẩu, đổi email |
| Email nội bộ | Đơn chuyển khoản mới + nhắc trước giờ tự hủy; hàng sắp hết (07:47); đối soát phát hiện lệch |
| Lịch chạy | Mỗi phút: hủy đơn quá hạn. 15 phút: nhắc chuyển khoản. Mỗi giờ: cộng chi tiêu sau 7 ngày đổi trả rồi tặng mã theo luật. Hằng ngày: hàng sắp hết, đối soát, dọn nhật ký |
| Đối soát 10 bất biến | Ví dụ: tồn = sổ kho; tiền trên đơn = bảng thanh toán; số chậu trên kệ = tồn + hàng đã đặt chưa giao. Lệch thì email quản trị viên |

## 4. Luồng nghiệp vụ hiện tại

```mermaid
stateDiagram-v2
    state "Chờ thanh toán" as PP
    state "Chờ xác nhận" as P
    state "Đã xác nhận" as C
    state "Đang giao" as S
    state "Hoàn thành" as D
    state "Đang hoàn về" as R
    state "Đã hoàn" as RD
    state "Đã hủy" as X
    [*] --> PP: VNPay / chuyển khoản
    [*] --> P: COD
    PP --> P: Đã thanh toán
    PP --> X: Quá hạn / khách hủy
    P --> C: NV bán hàng xác nhận
    P --> X: Khách / nhân viên hủy
    C --> S: NV kho quét đủ tem, giao
    C --> X: Nhân viên hủy
    S --> D: Giao thành công
    S --> R: Giao thất bại
    D --> R: Khách trả trong 7 ngày
    R --> D: Khách đổi ý
    R --> RD: NV kho nhận hàng hoàn
```

| # | Luồng | Tóm tắt | Chi tiết |
|---|---|---|---|
| 1 | Đặt hàng và thanh toán | Một công thức báo giá duy nhất cho xem trước và đặt hàng. Giảm hạng và mã không cộng dồn thì chọn phương án lợi hơn cho khách. Ship theo cây và vùng. Đặt hàng khóa theo thứ tự cố định. VNPay kiểm chữ ký, xử lý 1 lần; tiền đến sau khi hủy thì hoàn | [01](nghiep-vu/01-dat-hang-va-thanh-toan.md) |
| 2 | Xử lý đơn và giao hàng | NV bán hàng xác nhận, NV kho quét tem từng chậu rồi giao. Mọi đổi trạng thái đều có lịch sử. Ai được hủy ở bước nào được quy định rõ | [02](nghiep-vu/02-xu-ly-don-va-giao-hang.md) |
| 3 | Trả hàng và hoàn tiền | Chậu tốt về kệ; chậu hỏng vào phiếu báo lỗi chờ duyệt. Hệ thống đề xuất hoàn toàn bộ, quản trị viên chốt số tiền thực chuyển | [03](nghiep-vu/03-tra-hang-va-hoan-tien.md) |
| 4 | Kho, từng chậu, kiểm kê, hàng lỗi | Sổ kho chỉ ghi thêm, mỗi chậu có mã và lịch sử. Chậu nằm trong phiếu chờ duyệt bị giữ lại. Kiểm kê bằng quét tem, không tính oan chậu đang di chuyển. Thất lạc vượt mức thì cần người khác chốt | [04](nghiep-vu/04-kho-tung-chau-kiem-ke-hang-loi.md) |
| 5 | Nhập hàng và nhà cung cấp | Yêu cầu nhập có giá (4 mắt) → đặt NCC → phiếu nhập gõ / quét mã yêu cầu là tự điền, NV kho chỉ đếm (không nhập giá, không còn phiếu lẻ, 02/12) → phát mã chậu, giá vốn bình quân. Hàng lỗi của phiếu: trả NCC (điều chỉnh nhập) hoặc báo hủy (phiếu báo lỗi theo phiếu nhập); đều phải được duyệt | [05](nghiep-vu/05-nhap-hang-va-nha-cung-cap.md) |
| 6 | Voucher, flash sale, hạng thành viên | Mã chung / mã riêng trong ví, tặng mã theo luật sau 7 ngày, tặng tay có hạn mức. Flash sale cần duyệt, không trùng giờ, chỉ áp khi rẻ hơn giá thường. Hạng theo chi tiêu thực trả | [06](nghiep-vu/06-voucher-flash-sale-hang-thanh-vien.md) |
| 7 | Đánh giá, hỏi đáp, nội dung | Chỉ khách đã nhận cây mới được đánh giá; đánh giá hiện ngay, nhân viên gỡ được. Hỏi đáp có câu trả lời ghim. Tin tức Markdown an toàn, ảnh tự dọn | [07](nghiep-vu/07-danh-gia-hoi-dap-noi-dung.md) |
| 8 | Việc cần làm, tìm nhanh, thông báo, email, tác vụ nền | Hàng việc theo quyền, giao việc, chuông, ô tìm nhanh, email sau khi dữ liệu đã lưu, đối soát hằng đêm | [08](nghiep-vu/08-viec-can-lam-email-tac-vu-nen.md) |

Sổ tay thao tác từng vai trò: [quản trị viên](so-tay/quan-tri-vien.md) · [NV bán hàng](so-tay/nv-ban-hang.md) ·
[NV kho](so-tay/nv-kho.md) · [khách hàng](so-tay/khach-hang.md).

## 5. Chất lượng và kiểm thử

| Lớp kiểm tra | Nội dung | Kết quả |
|---|---|---|
| Test tự động | 623 test trên MySQL thật: nghiệp vụ, phân quyền, chống ghi DB ở trang xem, giới hạn số câu SQL | Đạt hết (CI mỗi lần đẩy code) |
| Ma trận trạng thái đơn | Mọi cặp trạng thái × mọi thao tác: thao tác được phép giữ đối soát sạch; thao tác bị cấm không để lại dấu vết | Đạt |
| Đua tiến trình thật | 25 kịch bản: tranh cây cuối, bấm đúp, IPN vs hết hạn, 2 quản trị viên duyệt cùng lúc, quét cùng chậu cho 2 đơn... | Đạt |
| Phân quyền | Tự đọc mọi route quản trị, thử với từng vai trò và từng nhóm quyền bị bớt | Đạt |
| Trình duyệt 4 vai trò | 24 bước trên Chromium, kiểm cả lỗi JS / 5xx / CSP và giao diện điện thoại. **Từ 01/12 chạy trên CI** | 24/24 |
| Phân tích tĩnh / định dạng | Larastan level 6, Pint | 0 lỗi / sạch |
| Đối soát dữ liệu | 10 bất biến sau test, sau kịch bản trình duyệt và hằng đêm | 10/10 |
| Code | Rà soát clean code theo 8 luồng ([H9](H9-ra-soat-clean-code.md)): đã sửa 15 điểm và làm hết 6 đề xuất | Hoàn tất |

Kiến trúc và lý do thiết kế: [ADR 001–008](adr/README.md). Lịch sử thay đổi sau nghiệm thu: [H8](H8-nghiem-thu.md).

## 6. Chưa kiểm được trên môi trường thật

| Hạng mục | Vì sao chưa | Cần làm trước khi mở bán thật |
|---|---|---|
| Cổng VNPay thật / sandbox | Chưa có mã merchant và khóa | Chạy 3 kịch bản ở [H7](H7-van-hanh.md) mục 4: thành công, khách hủy, quá 15 phút |
| Gửi mail SMTP thật | Test dùng mail giả | Đặt đơn thử trên staging có SMTP thật |
| CDN thật (Bootstrap, Font Awesome, Chart.js) | Máy phát triển bị chặn internet, kịch bản dùng CDN giả | Chạy kịch bản trình duyệt không có `E2E_STUB_CDN` trên máy có internet |
| Máy chủ, nginx, cron, worker, sao lưu | Chưa có máy chủ thật | Chạy `deploy/` trên staging, diễn tập khôi phục sao lưu |

## 7. Đề xuất cải tiến

Mỗi đề xuất có điểm ưu tiên = (Giá trị + Rủi ro nếu không làm) × (6 − Công sửa), mỗi thang 1–5.
Các đề xuất **nghiệp vụ** cần chủ shop quyết, vì đổi cách vận hành hoặc cần tài khoản dịch vụ bên ngoài.
Các đề xuất **kỹ thuật** không đổi nghiệp vụ.

### 7.1. Nghiệp vụ / vận hành

| # | Đề xuất | Lợi ích | Giá trị / Rủi ro / Công | Ưu tiên |
|---|---|---|---|---|
| N1 | **Tự đối soát chuyển khoản** qua dịch vụ đọc biến động số dư (webhook ngân hàng) | Không còn xác nhận tay; đơn chuyển khoản không bị tự hủy oan khi quản trị viên bận. Đây là việc tốn thời gian nhất hiện nay | 5 / 4 / 3 | 27 |
| N2 | **Người duyệt thay thế** khi chủ shop vắng (ủy quyền có thời hạn cho 1 nhân viên tin cậy, vẫn giữ luật người duyệt khác người lập) | Shop có 1 quản trị viên nên mọi chứng từ dừng khi chủ shop đi vắng | 4 / 4 / 3 | 24 |
| N3 | **Nhắc khách thanh toán** trước khi đơn VNPay / chuyển khoản tự hủy (email, sau này thêm Zalo) | Giảm đơn mất vì quên trả tiền | 3 / 2 / 1 | 25 |
| N4 | **Tích hợp đơn vị vận chuyển** (GHN / GHTK): tạo vận đơn, phí ship thực tế, tự cập nhật "giao thành công / thất bại" | NV kho không còn gõ mã vận đơn, không phải bấm "Giao thành công" tay | 4 / 3 / 4 | 14 |
| N5 | **Báo cáo kho nâng cao**: giá trị tồn, vòng quay hàng, gợi ý số lượng nhập theo tốc độ bán (thay ngưỡng cố định) | Nhập đúng lượng, ít hàng chết | 3 / 2 / 3 | 15 |
| N6 | **Thông báo đẩy** (web push / Zalo OA) cho nhân viên và khách thay cho email + kiểm tra 30 giây | Nhận việc nhanh hơn trên điện thoại | 3 / 2 / 3 | 15 |

### 7.2. Kỹ thuật

| # | Đề xuất | Lợi ích | Giá trị / Rủi ro / Công | Ưu tiên |
|---|---|---|---|---|
| K1 | **Giám sát lỗi và thời gian hoạt động** (Sentry hoặc tương đương + kiểm tra uptime) | Biết lỗi production trước khi khách báo | 4 / 4 / 2 | 32 |
| K2 | **Sao lưu tự động ra ngoài máy chủ** + diễn tập khôi phục hằng tháng (script đã có ở `deploy/`, cần lịch và nơi lưu) | Không mất dữ liệu khi hỏng máy | 4 / 5 / 2 | 36 |
| K3 | **Chạy kịch bản trình duyệt với CDN thật** mỗi đêm trên CI (job riêng, không giả lập) | Bắt lỗi CDN / CSP thật | 2 / 3 / 1 | 25 |
| K4 | **Tìm kiếm full-text** (MySQL FULLTEXT) khi số cây / đơn lớn; hiện dùng LIKE quét bảng, đủ nhanh với quy mô shop | Giữ tốc độ tìm khi dữ liệu tăng | 2 / 2 / 2 | 16 |
| K5 | **Cập nhật thời gian thực** (WebSocket, vd Laravel Reverb) thay kiểm tra định kỳ 20–30 giây cho trạng thái đơn và chuông | Bớt tải máy chủ khi nhiều người online | 2 / 1 / 4 | 6 |

**Gợi ý thứ tự:**
1. Trước khi mở bán thật: làm hết mục 6, rồi **K2** và **K1**.
2. Khi vận hành ổn định: **N1** và **N3** (giảm việc tay nhiều nhất), rồi **N2**.
3. Khi đơn tăng: **N4**, **N5**, **K4**.

## 8. Cập nhật 02/12/2026

Đợt yêu cầu ngày 02/12 của chủ shop (chi tiết ở [H8](H8-nghiem-thu.md), mục "Thay đổi sau nghiệm thu"):

| Yêu cầu | Đã làm |
|---|---|
| Lỗi giao diện khung lọc khi tìm ra đúng 1 sản phẩm | Khung lọc bị tụt 96px, đè chân trang (lớp CSS của ô gợi ý tìm kiếm đè kiểu "dính" của khung). Đã sửa; kịch bản trình duyệt có bước kiểm riêng |
| Nhập mã phiếu thì tự cập nhật thông tin phiếu nhập kho | Trang Lập phiếu nhập: gõ / quét / chọn mã yêu cầu nhập là tự điền nhà cung cấp và các cây còn phải nhận |
| Bỏ mục giá | Phiếu nhập không còn ô giá: lấy giá quản trị viên đã duyệt trên yêu cầu nhập; giá trên hóa đơn khác thì sửa qua Điều chỉnh nhập |
| Bỏ nhập lẻ | Không lập phiếu nhập lẻ được nữa; phiếu lẻ cũ vẫn xem / nhập kho / hủy như trước |
| Chỉnh lại UI báo lỗi sản phẩm nhập từ NCC | Trang phiếu nhập có khung "Hàng lỗi / sai lệch" với 2 cách (trả NCC hoặc báo hủy); báo hủy mở danh sách chậu của phiếu để bấm chọn |
| Thanh toán thêm QR | Mã QR VietQR trên trang đơn chuyển khoản (cần khai `SHOP_BANK_BIN`) |
| Sửa UI tạo mã | Form mã giảm giá chia 5 nhóm, chỉ hiện ô cần thiết, tích cây / danh mục, mã ngẫu nhiên, khung xem trước |

Trong lúc làm, tìm thêm **1 lỗi** do đợt chuyển trạng thái sang enum ngày 01/12: trang duyệt phiếu điều chỉnh nhập không hiện chậu /
dòng sửa giá, và trang phiếu nhập vẫn mở nút lập phiếu điều chỉnh thứ hai. Đã sửa, có test đỏ trên code cũ (`EnumViews0212Test`).

**Chờ chủ shop quyết** (chưa làm vì đổi nghiệp vụ lớn hoặc chưa rõ luật):

- **Trừ kho khi nào**: hiện đặt hàng (kể cả thanh toán online) là trừ "tồn bán được" ngay để không bán trùng, còn chậu chỉ rời kệ khi
  quét đóng gói. Chủ shop muốn kho chỉ trừ khi giao cho đơn vị vận chuyển: cần chọn giữa *đổi sổ kho* (ghi xuất kho lúc giao, tồn bán
  được = tồn thực − hàng đang giữ cho đơn) và *chỉ đổi cách hiển thị* (trang Kho tách "Trên kệ / Đang giữ cho đơn / Còn bán được").
- **Hạng thành viên theo số lần mua + thời gian**: cần luật cụ thể (số đơn tối thiểu mỗi hạng, tính trong bao lâu, hạng có hết hạn
  không) và đồng ý thêm cột cấu hình hạng (đổi schema).
