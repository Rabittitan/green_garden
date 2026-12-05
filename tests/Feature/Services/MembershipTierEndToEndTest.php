<?php

namespace Tests\Feature\Services;

use App\Enums\ActorType;
use App\Enums\TierChangeReason;
use App\Models\Coupon;
use App\Models\MembershipTier;
use App\Models\Order;
use App\Models\User;
use App\Notifications\TierUpgraded;
use App\Services\MembershipService;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện A–Z Hạng thành viên đa chiều (Chi tiêu + Số lần mua + Thời gian gắn bó)
 * và quyền lợi thực tế trên trang Đặt hàng (/dat-hang) & trang Tài khoản (/tai-khoan/hang-thanh-vien).
 */
class MembershipTierEndToEndTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function deliverOrder(User $user, array $cart): Order
    {
        $orders = app(OrderService::class);
        $order = $this->place($user, $cart);
        $orders->confirm($order, $this->admin());
        $orders->ship($order, 'GHN', 'GHN-'.$order->id, $this->admin());

        return $orders->complete($order, $this->admin())->refresh();
    }

    public function test_admin_tier_controller_saves_multi_criteria_validates_monotonicity_and_upgrades_eligible_users(): void
    {
        $admin = $this->admin();
        $tiers = MembershipTier::ordered()->get()->keyBy('code');

        // Tạo sẵn 1 khách đã gắn bó 40 ngày và có 2 đơn hoàn thành trị giá 3.500.000đ (nhưng giả sử ngưỡng Bạc lúc đầu đang cao hơn)
        $veteran = User::factory()->create(['created_at' => now()->subDays(40)]);
        MembershipTier::where('code', 'silver')->update(['min_spend' => 5_000_000]);
        $this->deliverOrder($veteran, [1 => 7]); // 1.750.000đ
        $this->deliverOrder($veteran, [1 => 7]); // 1.750.000đ -> tổng 3.500.000đ, 2 đơn
        $this->travel(8)->days();
        app(MembershipService::class)->recordDueSpend();
        $this->assertSame('member', $veteran->refresh()->tier->code);

        // 1. Cấu hình lỗi: Hạng Vàng có min_orders nhỏ hơn Hạng Bạc -> bị chặn
        $badPayload = [];
        foreach ($tiers as $code => $t) {
            $badPayload[$t->id] = [
                'name' => $t->name,
                'min_spend' => $t->rank === 0 ? 0 : $t->rank * 3_000_000,
                'min_orders' => match ($code) {
                    'silver' => 5,
                    'gold' => 2, // lỗi: nhỏ hơn Bạc (5 đơn)
                    'diamond' => 10,
                    default => 0,
                },
                'min_customer_days' => $t->rank * 30,
                'discount_percent' => $t->discount_percent,
                'max_discount_per_order' => $t->max_discount_per_order,
                'free_shipping_min_order' => $t->free_shipping_min_order,
            ];
        }
        $this->actingAs($admin)->put(route('admin.tiers.update'), ['tiers' => $badPayload])
            ->assertSessionHas('error');

        // 2. Cấu hình hợp lệ cả 3 tiêu chí: Bạc (3tr + 2 đơn + 30 ngày), Vàng (10tr + 5 đơn + 90 ngày), Kim cương (25tr + 10 đơn + 180 ngày)
        $validPayload = [
            $tiers['member']->id => ['name' => 'Thành viên', 'min_spend' => 0, 'min_orders' => 0, 'min_customer_days' => 0, 'discount_percent' => 0, 'max_discount_per_order' => null, 'free_shipping_min_order' => null],
            $tiers['silver']->id => ['name' => 'Hạng Bạc', 'min_spend' => 3_000_000, 'min_orders' => 2, 'min_customer_days' => 30, 'discount_percent' => 4, 'max_discount_per_order' => 120_000, 'free_shipping_min_order' => 350_000],
            $tiers['gold']->id => ['name' => 'Hạng Vàng', 'min_spend' => 10_000_000, 'min_orders' => 5, 'min_customer_days' => 90, 'discount_percent' => 7, 'max_discount_per_order' => 300_000, 'free_shipping_min_order' => 200_000],
            $tiers['diamond']->id => ['name' => 'Kim Cương', 'min_spend' => 25_000_000, 'min_orders' => 10, 'min_customer_days' => 180, 'discount_percent' => 10, 'max_discount_per_order' => 600_000, 'free_shipping_min_order' => 0],
        ];

        $this->actingAs($admin)->put(route('admin.tiers.update'), ['tiers' => $validPayload])
            ->assertSessionHas('success');

        $silver = MembershipTier::where('code', 'silver')->sole();
        $this->assertSame([3_000_000, 2, 30, 4, 120_000, 350_000], [
            $silver->min_spend, $silver->min_orders, $silver->min_customer_days,
            $silver->discount_percent, $silver->max_discount_per_order, $silver->free_shipping_min_order,
        ]);

        // Khách $veteran (3.5tr, 2 đơn, > 40 ngày) được nâng lên Hạng Bạc ngay khi Admin lưu cấu hình!
        $this->assertSame('silver', $veteran->refresh()->tier->code);
    }

    public function test_and_criteria_anti_fraud_and_scheduled_tenure_upgrade(): void
    {
        Notification::fake();
        MembershipTier::where('code', 'silver')->update([
            'min_spend' => 3_000_000,
            'min_orders' => 2,
            'min_customer_days' => 30,
        ]);

        // Khách mới tạo tài khoản hôm nay (0 ngày gắn bó)
        $user = User::factory()->create(['created_at' => now()]);
        $membership = app(MembershipService::class);
        $orders = app(OrderService::class);
        $payments = app(PaymentService::class);

        // Bước 1: Mua 1 đơn lớn 3.250.000đ (13 cây #1) -> chưa qua 7 ngày đổi trả: chưa tính
        $this->deliverOrder($user, [1 => 13]);
        $this->assertSame(0, $membership->recordDueSpend());
        $this->assertSame('member', $user->refresh()->tier->code);

        // Bước 2: Qua 8 ngày -> đủ tiền (3.25tr >= 3tr), NHƯNG mới 1 đơn (< 2) và mới 8 ngày (< 30) -> chưa lên hạng
        $this->travel(8)->days();
        $this->assertSame(1, $membership->recordDueSpend());
        $this->assertSame(3_250_000, $user->refresh()->lifetime_spend);
        $this->assertSame(1, $membership->qualifyingOrdersOf($user->id));
        $this->assertSame('member', $user->tier->code);

        // Bước 3: Chống gian lận "cày số đơn": đơn hủy + đơn hoàn tiền 100% không được đếm vào count buy
        $cancelled = $this->place($user, [3 => 1]);
        $orders->cancel($cancelled, ActorType::Customer, $user, 'Đổi ý');

        $refundedOrder = $this->deliverOrder($user, [3 => 1]); // 120k + 30k ship = 150k
        $this->travel(8)->days(); // tổng tuổi tài khoản = 16 ngày
        $membership->recordDueSpend();
        $rf = $payments->requestRefund($refundedOrder->refresh(), $refundedOrder->paid_amount, $this->admin(), 'Hoàn toàn bộ');
        $payments->confirmRefund($rf, $this->admin(), 'RF-FULL');
        $this->assertSame(1, $membership->qualifyingOrdersOf($user->id), 'Đơn hoàn 100% không được tính vào số đơn mua.');

        // Bước 4: Mua đơn hợp lệ thứ 2 (1 cây #1 = 250k), qua hạn đổi trả ở ngày thứ 24 (< 30 ngày)
        $this->deliverOrder($user, [1 => 1]);
        $this->travel(8)->days(); // tuổi tài khoản = 24 ngày
        $membership->recordDueSpend();
        $this->assertSame(3_500_000, $user->refresh()->lifetime_spend);
        $this->assertSame(2, $membership->qualifyingOrdersOf($user->id));
        $this->assertSame('member', $user->tier->code, 'Đủ tiền + đủ số đơn nhưng mới 24/30 ngày gắn bó thì chưa lên hạng.');

        // Bước 5: Tới ngày thứ 31, khách không cần đặt thêm đơn mới — lệnh định kỳ tự nâng lên Bạc & gửi thông báo!
        $this->travel(7)->days(); // tuổi tài khoản = 31 ngày >= 30
        $this->artisan('orders:after-return-window')->assertSuccessful();

        $user->refresh();
        $this->assertSame('silver', $user->tier->code);
        Notification::assertSentTo($user, TierUpgraded::class);

        // Bước 6: Admin hạ hạng thủ công kèm lý do -> không bị tự nâng ngược lại khi chưa vượt mốc cao hơn (Vàng)
        $memberTier = MembershipTier::where('code', 'member')->sole();
        $membership->setManual($user, $memberTier, $this->admin(), 'Phát hiện lạm dụng chính sách');
        $this->assertSame('member', $user->refresh()->tier->code);
        $membership->refreshUser($user->id);
        $this->assertSame('member', $user->refresh()->tier->code);
        $this->assertSame(TierChangeReason::Manual, $user->tierHistories()->first()->reason);
    }

    public function test_tier_benefits_apply_accurately_at_checkout_and_membership_page_renders_progress(): void
    {
        // Cấu hình Hạng Vàng: giảm 10%, trần tối đa 80.000đ/đơn, miễn phí ship cho đơn từ 200.000đ
        $gold = MembershipTier::where('code', 'gold')->sole();
        $gold->update([
            'min_spend' => 10_000_000,
            'min_orders' => 5,
            'min_customer_days' => 60,
            'discount_percent' => 10,
            'max_discount_per_order' => 80_000,
            'free_shipping_min_order' => 200_000,
        ]);

        // 1. Kiểm tra trang /tai-khoan/hang-thanh-vien hiển thị tiến độ 3 tiêu chí cho khách Hạng Bạc
        $silverUser = $this->withTier(User::factory()->create(['created_at' => now()->subDays(20)]), 'silver');
        $this->actingAs($silverUser)->get(route('account.membership'))
            ->assertOk()
            ->assertSee('Số đơn đã hoàn thành')
            ->assertSee('Thời gian đồng hành')
            ->assertSee('20 ngày')
            ->assertSee('Còn')
            ->assertSee('40 ngày');

        // 2. Kiểm tra quyền lợi thực tế trên Checkout cho khách Hạng Vàng:
        // Giỏ hàng: 1 cây #1 (250.000đ). Giảm hạng 10% = 25.000đ (< trần 80k). Tiền sau giảm = 225.000đ >= ngưỡng miễn ship 200.000đ -> Miễn ship!
        // (Nếu khách thường thì đơn 250k < 500k phải chịu 30.000đ phí ship)
        $goldUser = $this->withTier(User::factory()->create(), 'gold');
        $this->openCheckout($goldUser, [1 => 1])
            ->assertOk()
            ->assertSee('225.000đ');

        $smallOrder = $this->place($goldUser, [1 => 1]);
        $this->assertSame([250_000, 10, 25_000, 0, 225_000], [
            $smallOrder->subtotal,
            $smallOrder->member_discount_percent,
            $smallOrder->member_discount,
            $smallOrder->shipping_fee - $smallOrder->shipping_discount,
            $smallOrder->total,
        ]);

        // 3. Kiểm tra trần giảm tối đa mỗi đơn (max_discount_per_order = 80.000đ):
        // Giỏ 5 cây #1 = 1.250.000đ -> 10% lẽ ra là 125.000đ nhưng bị chặn đúng ở trần 80.000đ -> còn 1.170.000đ
        $cappedOrder = $this->place($goldUser, [1 => 5]);
        $this->assertSame([1_250_000, 80_000, 1_170_000], [
            $cappedOrder->subtotal,
            $cappedOrder->member_discount,
            $cappedOrder->total,
        ]);

        // 4. Tương tác với mã giảm giá KHÔNG cộng dồn: hệ thống tự chọn bên có lợi hơn cho khách
        Coupon::create([
            'code' => 'SMALL30K', 'name' => 'Giảm 30k không cộng dồn',
            'type' => 'fixed', 'value' => 30_000, 'min_order_amount' => 0,
            'scope' => 'order', 'combinable_with_tier' => false, 'is_active' => true, 'usage_limit_per_user' => 5,
        ]);
        // Trên đơn 1.250.000đ: ưu đãi Hạng Vàng (80.000đ) > mã SMALL30K (30.000đ) -> giữ ưu đãi Hạng 80.000đ!
        $betterTierOrder = $this->place($goldUser, [1 => 5], coupon: 'SMALL30K');
        $this->assertSame([80_000, 0], [$betterTierOrder->member_discount, $betterTierOrder->coupon_discount]);

        // Trên đơn 250.000đ: mã SMALL30K (30.000đ) > ưu đãi Hạng Vàng (25.000đ) -> áp mã 30.000đ!
        $betterCouponOrder = $this->place($goldUser, [1 => 1], coupon: 'SMALL30K');
        $this->assertSame([0, 30_000], [$betterCouponOrder->member_discount, $betterCouponOrder->coupon_discount]);
    }
}
