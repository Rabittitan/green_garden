# GreenGarden Shop 🌿

Website bán cây cảnh có đủ quy trình của một cửa hàng thật: đặt hàng, thanh toán (COD / VNPay / chuyển khoản), voucher,
hạng thành viên, kho theo **từng chậu có mã QR**, nhập hàng từ nhà cung cấp, kiểm kê, hàng lỗi, trả hàng và hoàn tiền,
đánh giá và hỏi đáp. Laravel 12 + MySQL 8, giao diện và tài liệu tiếng Việt.

[![CI](https://github.com/Rabittitan/green_garden/actions/workflows/ci.yml/badge.svg)](https://github.com/Rabittitan/green_garden/actions/workflows/ci.yml)

📚 **Tài liệu**: [docs/README.md](docs/README.md): luồng nghiệp vụ có sơ đồ, sổ tay từng vai trò, vận hành, kiến trúc, nghiệm thu.

## Bốn vai trò

| Vai trò | Làm gì |
|---|---|
| **Khách hàng** | Mua cây, thanh toán, theo dõi đơn, trả hàng trong 7 ngày, ví mã giảm giá, đánh giá, hỏi đáp |
| **NV bán hàng** | Xác nhận / hủy đơn, khách trả hàng, tặng mã (có hạn mức), cây cảnh, đánh giá & hỏi đáp, tin tức, flash sale |
| **NV kho** | Đóng gói quét tem từng chậu, giao, nhận hàng hoàn, kiểm kê, phiếu báo lỗi, in tem, nhập hàng |
| **Quản trị viên** | Duyệt mọi chứng từ nhân viên lập, xác nhận chuyển khoản, hoàn tiền, mã giảm giá, hạng, khách hàng, nhân viên, phí ship |

Nguyên tắc: **nhân viên lập, quản trị viên duyệt** (shop có một quản trị viên), **người làm hàng không quyết tiền**.
Nhân viên đăng nhập là vào trang **Việc cần làm** của vai trò mình.

## Tính năng chính

| Mảng | Nội dung |
|---|---|
| Bán hàng | Giỏ hàng, một công thức báo giá cho cả xem trước và lúc đặt, phí ship theo cây + vùng, giữ hàng khi chờ thanh toán, tự hủy đơn quá hạn, chống đặt trùng |
| Voucher | Giảm % / số tiền / miễn ship, phạm vi cả đơn / cây / danh mục, ví "Mã của tôi", danh sách voucher ở trang đặt hàng, **tự áp mã tốt nhất** (chọn lại khi đổi tỉnh), luật tặng mã sau khi mua, nhân viên tặng mã có hạn mức |
| Thanh toán | COD, VNPay (HMAC-SHA512, IPN idempotent), chuyển khoản (**mã QR VietQR** điền sẵn số tiền + mã đơn, quản trị viên xác nhận, **email báo ngay + nhắc trước giờ tự hủy**), hoàn tiền đề xuất → chốt |
| Kho | Sổ kho chỉ ghi thêm; **mỗi chậu một mã**, tem QR 50×30 mm, quét bằng máy quét USB hoặc camera điện thoại; kiểm kê bằng quét tem; phiếu báo lỗi có ảnh; báo cáo hàng lỗi theo nhà cung cấp |
| Nhập hàng | Yêu cầu nhập có giá (4 mắt) → đặt NCC → phiếu nhập **gõ / quét mã yêu cầu là tự điền** (nhận nhiều lần, không nhập lẻ, không ô giá), hàng lỗi của phiếu: trả NCC hoặc báo hủy, điều chỉnh nhập, giá vốn bình quân |
| Khuyến mãi | Flash sale (nhân viên lập, quản trị viên duyệt, giới hạn suất), hạng thành viên Bạc / Vàng / Kim cương theo chi tiêu trọn đời |
| Vận hành | Trang **Việc cần làm** theo vai trò, email nhắc hàng sắp hết, đối soát 10 bất biến mỗi đêm (lệch thì email), thống kê doanh thu / giá vốn / lợi nhuận gộp |
| Nội dung | Đánh giá (chỉ người đã nhận cây), hỏi đáp, tin tức Markdown có ảnh và hẹn giờ, slide trang chủ, bong bóng Zalo / Facebook / TikTok |

## Chạy ở máy dev

Cần **PHP ≥ 8.4.1** (các gói Symfony 8.1 trong `composer.lock` yêu cầu), Composer 2, MySQL ≥ 8.0.16.

```bash
composer install
cp .env.example .env && php artisan key:generate
# sửa DB_USERNAME / DB_PASSWORD trong .env, rồi:
mysql -u root -p -e "CREATE DATABASE green_life CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

Mở http://127.0.0.1:8000. Tài khoản mẫu (chỉ có trong dữ liệu mẫu; seeder bị chặn ở production):

| Vai trò | Email | Mật khẩu |
|---|---|---|
| Quản trị viên | `admin@greenlife.test` | `123456` |
| Khách | `khach@greenlife.test` | `123456` |

Tạo thêm nhân viên ở Quản trị → Nhân viên, hoặc bằng lệnh:

```bash
php artisan shop:create-admin banhang@shop.test --name="NV bán hàng" --staff
php artisan shop:create-admin kho@shop.test --name="NV kho" --warehouse
```

Ở local, VNPay chạy bằng **cổng giả lập** (`PAYMENT_GATEWAY=fake`), không cần tài khoản VNPay. Tác vụ nền (hủy đơn quá hạn, nhắc chuyển khoản,
lên hạng, nhắc hàng sắp hết, đối soát) và gửi mail:

```bash
php artisan schedule:work      # cửa sổ 1
php artisan queue:work         # cửa sổ 2 (MAIL_MAILER=log: mail ghi vào storage/logs)
```

## Kiểm thử

```bash
mysql -u root -p -e "CREATE DATABASE green_life_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan test               # ~580 test, gồm test tranh chấp bằng nhiều tiến trình thật (3–7 phút)
vendor/bin/pint --test         # định dạng code
vendor/bin/phpstan analyse --memory-limit=1G   # Larastan level 6, phải 0 lỗi
php artisan shop:reconcile     # đối soát dữ liệu (kho, từng chậu, tiền, mã, hạng, đánh giá, flash sale)
```

Test chạy trên **MySQL thật** (không SQLite) vì nghiệp vụ dựa vào CHECK constraint, khóa dòng và cột sinh UNIQUE.
CI trên GitHub chạy Pint, toàn bộ test, `migrate:fresh --seed` + đối soát, kiểm cache cấu hình / route / view, `composer audit` và Larastan
ở mỗi lần push, cùng kịch bản trình duyệt 4 vai trò (`tests/Browser/roles.e2e.cjs`, 24 bước; chạy tay được, hướng dẫn ở đầu file).

## Cấu trúc

```
app/Services/          nghiệp vụ: OrderService, PaymentService, PricingService, InventoryService, PlantUnitService,
                       PurchaseService, StockCountService, DefectReportService, ReceiptAdjustmentService,
                       CouponService, FlashSaleService, MembershipService, WorkQueueService...
app/Http/Controllers/  mỏng: kiểm tra đầu vào -> gọi service -> trả view
app/Enums/             máy trạng thái đơn, thanh toán, yêu cầu nhập, vai trò, nhóm quyền...
database/migrations/   schema + CHECK constraint (MySQL)
routes/console.php     lệnh artisan + lịch chạy nền
config/shop.php        tham số nghiệp vụ (phí ship, giữ hàng, hạn đổi trả, hạn mức tặng mã, nhắc chuyển khoản...)
deploy/                script triển khai, sao lưu, khôi phục, cron, supervisor, nginx
tests/                 Unit, Feature (Services, Http, Audit, Security, Ops, Concurrency, Regression), Browser
docs/                  luồng nghiệp vụ, sổ tay vai trò, ADR, rà soát (H5), vận hành (H7), nghiệm thu (H8)
```

## Triển khai production

Xem **[docs/H7-van-hanh.md](docs/H7-van-hanh.md)**: checklist `.env`, cấu hình VNPay (IPN URL), cron + queue worker, sao lưu / khôi phục,
quy trình deploy & rollback, xử lý sự cố khi đối soát báo lệch.

Tóm tắt:

```bash
php artisan migrate --force
php artisan shop:create-admin chu@shop.vn       # tạo quản trị viên (không dùng seeder ở production)
APP_DIR=/var/www/greenlife ./deploy/deploy.sh   # các lần deploy sau
```
