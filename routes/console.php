<?php

use App\Enums\OrderStatus;
use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Models\PaymentWebhookLog;
use App\Models\User;
use App\Notifications\Admin\LowStockDigest;
use App\Notifications\Admin\ReconcileFailed;
use App\Services\BankTransferAlertService;
use App\Services\CouponGiftService;
use App\Services\MembershipService;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\ReviewService;
use App\Support\Notifier;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Tác vụ nền. Production cần cron:  * * * * * php /đường-dẫn/artisan schedule:run
 * và 1 tiến trình queue worker (mail): xem deploy/ và docs/H7-van-hanh.md
 * Dev: chạy  php artisan schedule:work  +  php artisan queue:work
 */

Artisan::command('orders:expire-unpaid', function (OrderService $orders) {
    $this->info('Đã hủy '.$orders->expireOverdue().' đơn quá hạn thanh toán.');
})->purpose('Hủy đơn chờ thanh toán đã quá hạn, trả hàng về kho');

// Đơn chuyển khoản sắp tự hủy mà quản trị viên chưa xác nhận đã nhận tiền (01/12): nhắc 1 lần mỗi đơn.
Artisan::command('orders:remind-bank-transfers', function (BankTransferAlertService $alerts) {
    $this->info('Đã nhắc quản trị viên '.$alerts->remindExpiring().' đơn chuyển khoản sắp tự hủy.');
})->purpose('Email nhắc quản trị viên các đơn chuyển khoản chưa xác nhận sắp tới giờ tự hủy');

// Một việc duy nhất cho đơn vừa qua hạn đổi trả (gộp 30/11, trước là membership:record-spend + coupons:issue-gifts):
// cộng chi tiêu xét hạng rồi tặng mã theo luật, cùng một giá trị đơn (Order::NET_GOODS_PAID_SQL). Mỗi bước tự chống chạy trùng.
Artisan::command('orders:after-return-window', function (MembershipService $membership, CouponGiftService $gifts) {
    $this->info('Đã chốt chi tiêu cho '.$membership->recordDueSpend(1000).' đơn, tặng '.$gifts->issueDueGifts(500).' mã giảm giá theo luật tặng.');
})->purpose('Đơn đã qua hạn đổi trả: cộng tổng chi tiêu (tự lên hạng) rồi tặng mã theo luật');

// Nhắc hàng sắp hết (30/11): trước chỉ tô màu trong danh sách Kho, không ai được báo. Không có cây dưới ngưỡng thì không gửi.
Artisan::command('inventory:low-stock-digest', function (PurchaseService $purchases) {
    $rows = $purchases->lowStockReport();
    if ($rows === []) {
        $this->info('Không có cây nào dưới ngưỡng đặt hàng lại.');

        return 0;
    }
    $to = User::whereIn('role', [UserRole::Admin->value, UserRole::Staff->value, UserRole::Warehouse->value])->where('is_active', true)->orderBy('id')->get()
        ->filter(fn (User $u) => $u->hasPermission(StaffPermission::Purchasing));
    foreach ($to as $user) {
        Notifier::send($user, new LowStockDigest($rows, now()));
    }
    $this->info('Đã nhắc '.count($rows).' cây dưới ngưỡng cho '.$to->count().' người (quản trị viên + nhân viên nhóm Nhập hàng).');

    return 0;
})->purpose('Email nhắc cây đang bán có tồn <= ngưỡng đặt hàng lại, kèm yêu cầu nhập đang mở');

Artisan::command('membership:recalculate-all', function (MembershipService $membership) {
    $this->info('Đã nâng hạng '.$membership->recalculateAll().' khách.');
})->purpose('Tính lại tổng chi tiêu + hạng cho mọi khách (sau khi đổi ngưỡng hạng)');

Artisan::command('payments:prune-webhook-logs {--days=180}', function () {
    $n = PaymentWebhookLog::where('created_at', '<', now()->subDays((int) $this->option('days')))->delete();
    $this->info("Đã xóa {$n} log callback thanh toán cũ.");
})->purpose('Dọn log callback thanh toán cũ');

Artisan::command('shop:create-admin {email} {--name=Quản trị viên} {--staff : Tạo NV bán hàng thay vì admin} {--warehouse : Tạo NV kho thay vì admin}', function () {
    $email = mb_strtolower(trim((string) $this->argument('email')));
    $role = $this->option('warehouse') ? UserRole::Warehouse : ($this->option('staff') ? UserRole::Staff : UserRole::Admin);
    $password = (string) $this->secret('Mật khẩu (ít nhất 10 ký tự, có chữ và số)');
    $v = Validator::make(
        ['email' => $email, 'password' => $password, 'password_confirmation' => (string) $this->secret('Nhập lại mật khẩu')],
        ['email' => 'required|email', 'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()]],
    );
    if ($v->fails()) {
        foreach ($v->errors()->all() as $msg) {
            $this->error($msg);
        }

        return 1;
    }

    $user = User::where('email', $email)->first();
    if ($user && ! $this->confirm("Email {$email} đã có tài khoản ({$user->role->value}). Đổi thành {$role->value} và đặt lại mật khẩu?")) {
        return 1;
    }
    // Tạo mới qua User::create để model tự gán hạng cơ bản + ghi lịch sử hạng như khách đăng ký
    $user ??= User::create(['name' => (string) $this->option('name'), 'email' => $email, 'password' => Hash::make($password)]);
    $user->forceFill(['role' => $role, 'is_active' => true, 'password' => Hash::make($password),
        'email_verified_at' => $user->email_verified_at ?? now()])->save();
    $this->info("Đã tạo/cập nhật {$role->value}: {$email}");

    return 0;
})->purpose('Tạo tài khoản quản trị (production không chạy seeder mẫu)');

Artisan::command('reviews:rebuild', function (ReviewService $reviews) {
    $reviews->rebuild();
    $this->info('Đã dựng lại điểm sao và lượt hữu ích từ dữ liệu gốc.');
})->purpose('Sửa lệch điểm đánh giá khi shop:reconcile báo lỗi');

Artisan::command('shop:reconcile', function () {
    // Đơn chưa giao (chậu còn trên kệ): cùng danh sách với kiểm kê (OrderStatus::beforeShipping)
    $beforeShipping = implode(',', array_map(fn (OrderStatus $s) => "'{$s->value}'", OrderStatus::beforeShipping()));
    $checks = [
        'Tồn kho lệch sổ kho' => 'SELECT p.id FROM plants p WHERE p.stock <> (SELECT COALESCE(SUM(s.quantity),0) FROM stock_movements s WHERE s.plant_id = p.id)',
        'Giảm giá dòng lệch đơn' => 'SELECT o.id FROM orders o JOIN order_items i ON i.order_id = o.id GROUP BY o.id, o.member_discount, o.coupon_discount, o.subtotal
                                      HAVING SUM(i.member_discount) <> o.member_discount OR SUM(i.coupon_discount) <> o.coupon_discount OR SUM(i.line_subtotal) <> o.subtotal',
        'Tiền đã thu / đã hoàn lệch payments' => "SELECT o.id FROM orders o WHERE o.paid_amount <> (SELECT COALESCE(SUM(amount),0) FROM payments p WHERE p.order_id = o.id AND p.type = 'charge' AND p.status = 'succeeded')
                                      OR o.refunded_amount <> (SELECT COALESCE(SUM(amount),0) FROM payments p WHERE p.order_id = o.id AND p.type = 'refund' AND p.status = 'succeeded')",
        'Lượt dùng mã lệch' => "SELECT c.id FROM coupons c WHERE c.used_count <> (SELECT COUNT(*) FROM coupon_redemptions r WHERE r.coupon_id = c.id AND r.status = 'applied')",
        'Điểm đánh giá lệch' => "SELECT p.id FROM plants p LEFT JOIN (SELECT plant_id, SUM(rating) s, COUNT(*) c FROM plant_reviews
                                      WHERE status = 'approved' AND deleted_at IS NULL GROUP BY plant_id) r ON r.plant_id = p.id
                                      WHERE p.rating_sum <> COALESCE(r.s, 0) OR p.rating_count <> COALESCE(r.c, 0)",
        'Lượt "hữu ích" lệch' => 'SELECT r.id FROM plant_reviews r WHERE r.helpful_count <> (SELECT COUNT(*) FROM review_votes v WHERE v.plant_review_id = r.id)',
        'Đơn chờ thanh toán quá hạn > 10 phút' => "SELECT id FROM orders WHERE status = 'pending_payment' AND payment_expires_at < NOW() - INTERVAL 10 MINUTE",
        'Tổng chi tiêu khách lệch' => 'SELECT u.id FROM users u WHERE u.lifetime_spend <> (SELECT COALESCE(SUM(GREATEST(0, CAST(o.paid_amount AS SIGNED) - CAST(o.refunded_amount AS SIGNED)
                                      - (CAST(o.shipping_fee AS SIGNED) - CAST(o.shipping_discount AS SIGNED)))),0) FROM orders o WHERE o.user_id = u.id AND o.spend_recorded_at IS NOT NULL)',
        'Suất flash sale đã bán lệch đơn hàng' => "SELECT f.id FROM flash_sale_items f WHERE f.sold_count <> (SELECT COALESCE(SUM(i.quantity),0) FROM order_items i
                                      JOIN orders o ON o.id = i.order_id WHERE i.flash_sale_item_id = f.id AND o.status <> 'cancelled')",
        // Chậu trên kệ = tồn + số đã đặt mà chưa quét giao (tồn trừ lúc đặt, chậu chỉ rời kho lúc giao)
        'Số chậu trong kho lệch tồn' => "SELECT p.id FROM plants p WHERE (SELECT COUNT(*) FROM plant_units u WHERE u.plant_id = p.id AND u.status = 'in_stock')
                                      <> p.stock + (SELECT COALESCE(SUM(i.quantity),0) FROM order_items i JOIN orders o ON o.id = i.order_id
                                      WHERE i.plant_id = p.id AND o.status IN ({$beforeShipping}))",
    ];
    $failures = [];
    foreach ($checks as $label => $sql) {
        $ids = array_column(DB::select($sql), 'id');
        if ($ids) {
            $failures[$label] = array_slice($ids, 0, 20);
            $this->error("✗ {$label}: ".implode(', ', $failures[$label]));
            Log::error("Đối soát thất bại: {$label}", ['ids' => $ids]);
        } else {
            $this->info("✓ {$label}");
        }
    }
    // Lệch thì báo ngay mọi quản trị viên đang hoạt động (trước đây chỉ ghi log, phải tự mở log mới biết)
    if ($failures !== []) {
        foreach (User::where('role', UserRole::Admin->value)->where('is_active', true)->get() as $admin) {
            Notifier::send($admin, new ReconcileFailed($failures, now()));
        }
    }

    return $failures === [] ? 0 : 1;
})->purpose('Đối soát bất biến dữ liệu (kho, tiền, mã, hạng)');

Schedule::command('orders:expire-unpaid')->everyMinute()->withoutOverlapping();
Schedule::command('orders:after-return-window')->hourly()->withoutOverlapping();
Schedule::command('orders:remind-bank-transfers')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('inventory:low-stock-digest')->dailyAt('07:47')->timezone('Asia/Ho_Chi_Minh');
Schedule::command('payments:prune-webhook-logs')->dailyAt('03:23')->timezone('Asia/Ho_Chi_Minh');
Schedule::command('shop:reconcile')->dailyAt('02:17')->timezone('Asia/Ho_Chi_Minh');
// Job lỗi (mail gửi hỏng 3 lần) giữ 30 ngày để còn queue:retry, sau đó dọn
Schedule::command('queue:prune-failed --hours=720')->dailyAt('03:41')->timezone('Asia/Ho_Chi_Minh');
