<?php

namespace Tests\Feature\Http;

use App\Enums\CouponType;
use App\Models\Coupon;
use App\Models\Plant;
use App\Models\User;
use App\Services\CouponGiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Chủ shop duyệt 30/11:
 *  - Trang thanh toán có danh sách voucher (mã của khách + mã chung "hiện cho khách"), tự áp mã tốt nhất, khách tự chọn thì giữ nguyên.
 *  - Trang quản lý voucher: lọc trạng thái, tìm, bật / tắt nhanh, nhân bản, chi tiết các đơn đã dùng.
 *  - NV bán hàng tặng mã cho khách từ trang đơn, có hạn mức; quản trị viên không giới hạn.
 *  - Ngưỡng nhập thêm: chỉ quản trị viên đặt, sửa nhanh nhiều cây trên trang Kho.
 */
class VoucherAndThresholdTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function coupon(string $code, array $attrs = []): Coupon
    {
        $c = new Coupon($attrs + ['code' => $code, 'name' => 'Mã '.$code, 'type' => CouponType::Fixed, 'value' => 20000, 'min_order_amount' => 0,
            'scope' => 'order', 'combinable_with_tier' => true, 'usage_limit_per_user' => 1, 'is_active' => true, 'is_public' => true]);
        $c->save();

        return $c;
    }

    private function hideSeededCoupons(): void
    {
        Coupon::query()->update(['is_public' => false]);
    }

    public function test_checkout_lists_vouchers_and_auto_applies_the_best_until_the_customer_chooses(): void
    {
        $this->hideSeededCoupons();
        $small = $this->coupon('NHO20', ['value' => 20000]);
        $big = $this->coupon('LON50', ['value' => 50000]);
        $this->coupon('XA1TRIEU', ['value' => 100000, 'min_order_amount' => 10000000]);   // chưa đủ điều kiện
        $this->coupon('ANMA', ['value' => 90000, 'is_public' => false]);                   // mã chung không hiện: phải gõ tay
        $mine = app(CouponGiftService::class)->giftManually($this->customer(), ['name' => 'Quà riêng', 'type' => 'fixed', 'value' => 30000, 'valid_days' => 7], $this->admin());
        $other = app(CouponGiftService::class)->giftManually(User::factory()->create(), ['name' => 'Quà người khác', 'type' => 'fixed', 'value' => 80000, 'valid_days' => 7], $this->admin());

        $this->actingAs($this->customer())->withSession(['cart' => [1 => 2]]);
        $page = $this->get(route('checkout.form'))->assertOk()->assertSee('data-testid="voucher-list"', false)
            ->assertSee('data-voucher="LON50"', false)->assertSee('data-voucher="NHO20"', false)->assertSee('data-voucher="'.$mine->code.'"', false)
            ->assertSee('data-voucher="XA1TRIEU"', false)->assertDontSee('data-voucher="ANMA"', false)->assertDontSee($other->code)
            ->assertSeeText('Đơn hàng chưa đạt giá trị tối thiểu');
        $this->assertSame('LON50', session('checkout.coupon'));                          // tự áp mã tốt nhất
        $this->assertStringContainsString('Đang dùng mã <strong>LON50</strong>', $page->getContent());

        $this->post(route('checkout.coupon.apply'), ['coupon_code' => $small->code])->assertSessionHas('success');
        $this->get(route('checkout.form'))->assertOk();
        $this->assertSame('NHO20', session('checkout.coupon'));                          // khách tự chọn: không đổi lại
        $this->post(route('checkout.coupon.remove'));
        $this->get(route('checkout.form'))->assertOk();
        $this->assertNull(session('checkout.coupon'));                                   // khách tự bỏ mã: không tự áp lại

        $this->post(route('checkout.coupon.apply'), ['coupon_code' => 'ANMA'])->assertSessionHas('success');   // gõ tay mã không hiện vẫn dùng được
        $this->get(route('checkout.form'))->assertOk()->assertSee('Đang dùng mã <strong>ANMA</strong>', false);
        $this->assertSame($big->id, $big->refresh()->id);
    }

    public function test_admin_filters_toggles_duplicates_and_inspects_vouchers(): void
    {
        $running = $this->coupon('CHAY');
        $this->coupon('SAP', ['starts_at' => now()->addDay()]);
        $this->coupon('HET', ['ends_at' => now()->subDay()]);
        $this->actingAs($this->admin());
        $this->get(route('admin.coupons.index', ['trang-thai' => 'dang-chay']))->assertOk()->assertSee('CHAY')->assertDontSee('>SAP<', false)->assertDontSee('>HET<', false);
        $this->get(route('admin.coupons.index', ['trang-thai' => 'sap-chay']))->assertOk()->assertSee('>SAP<', false)->assertDontSee('>CHAY<', false);
        $this->get(route('admin.coupons.index', ['trang-thai' => 'het-han']))->assertOk()->assertSee('>HET<', false);
        $this->get(route('admin.coupons.index', ['q' => 'cha']))->assertOk()->assertSee('>CHAY<', false)->assertDontSee('>SAP<', false);

        $this->post(route('admin.coupons.toggle', $running))->assertSessionHas('success', 'Đã tắt mã CHAY.');
        $this->assertFalse($running->refresh()->is_active);
        $this->get(route('admin.coupons.index', ['trang-thai' => 'tat']))->assertOk()->assertSee('>CHAY<', false);

        $this->get(route('admin.coupons.create', ['tu' => $running->id]))->assertOk()->assertSee('data-testid="coupon-copied"', false)
            ->assertSee('Mã CHAY (bản sao)');

        $running->update(['is_active' => true]);
        $order = $this->place(cart: [1 => 2], coupon: 'CHAY');
        $this->get(route('admin.coupons.show', $running))->assertOk()->assertSee($order->code)->assertSee('data-testid="coupon-stats"', false)->assertSeeText('20.000đ');

        $this->put(route('admin.coupons.update', $running), ['code' => 'CHAY', 'name' => 'Đổi tên', 'type' => 'fixed', 'value' => 20000, 'min_order_amount' => 0,
            'scope' => 'order', 'usage_limit_per_user' => 1, 'is_active' => 1, 'is_public' => 0])->assertRedirect();
        $this->assertFalse($running->refresh()->is_public);                              // mã đã có người dùng vẫn đổi được "hiện cho khách"
        $this->assertSame('Đổi tên', $running->name);
    }

    public function test_sales_staff_gift_from_the_order_within_limits_admin_without(): void
    {
        Notification::fake();
        $order = $this->place();
        $sales = User::factory()->staff()->create(['permissions' => ['orders']]);
        $base = ['name' => 'Xin lỗi giao chậm', 'type' => 'fixed', 'value' => 30000, 'valid_days' => 14, 'reason' => 'Giao chậm 2 ngày'];

        $this->actingAs($sales)->get(route('admin.orders.show', $order))->assertOk()->assertSee('data-testid="order-gift"', false);
        $this->post(route('admin.orders.gift', $order), ['reason' => ''] + $base)->assertSessionHasErrors('reason');
        $this->post(route('admin.orders.gift', $order), ['value' => 60000] + $base)->assertSessionHas('error');        // vượt 50.000đ / mã
        $this->post(route('admin.orders.gift', $order), ['valid_days' => 60] + $base)->assertSessionHas('error');      // vượt 30 ngày
        $this->post(route('admin.orders.gift', $order), ['type' => 'percent', 'value' => 10] + $base)->assertSessionHas('error');   // % phải có mức tối đa
        $this->post(route('admin.orders.gift', $order), ['type' => 'free_shipping'] + $base)->assertSessionHas('error');
        $this->post(route('admin.orders.gift', $order), $base)->assertSessionHas('success');
        $gift = Coupon::whereNotNull('owner_user_id')->where('created_by', $sales->id)->sole();
        $this->assertSame([$order->user_id, 30000], [$gift->owner_user_id, $gift->value]);
        $this->assertStringContainsString("Nhân viên {$sales->name} tặng (đơn {$order->code}): Giao chậm 2 ngày", (string) $gift->description);

        config(['shop.gifts.staff_monthly_limit' => 1]);
        $this->post(route('admin.orders.gift', $order), $base)->assertSessionHas('error');   // hết hạn mức tháng
        $this->actingAs($this->admin())->post(route('admin.orders.gift', $order), ['value' => 200000, 'valid_days' => 90, 'reason' => ''] + $base)
            ->assertSessionHas('success');                                                   // quản trị viên không giới hạn
        $this->get(route('admin.coupons.index', ['loai' => 'tang']))->assertOk()->assertSeeText('tặng bởi '.$sales->name);

        $kho = User::factory()->warehouse()->create();
        $this->actingAs($kho)->get(route('admin.orders.show', $order))->assertOk()->assertDontSee('data-testid="order-gift"', false);
        $this->post(route('admin.orders.gift', $order), $base)->assertNoAccess('admin.tasks');
    }

    public function test_only_admin_sets_reorder_thresholds_and_can_bulk_edit_them_on_the_stock_page(): void
    {
        $catalog = User::factory()->staff()->create(['permissions' => ['catalog']]);
        $before = Plant::findOrFail(1)->reorder_point;
        $form = ['category_id' => 1, 'name' => 'Cây Thử NV', 'price' => 99000, 'reorder_point' => 77, 'ship_base_fee' => 30000, 'ship_extra_fee' => 5000,
            'light' => 'ua_bong', 'element' => 'moc', 'opening_stock' => 0, 'cost_price' => 0];
        $this->actingAs($catalog)->get(route('admin.plants.edit', 1))->assertOk()->assertSee('data-testid="threshold-readonly"', false);
        $this->put(route('admin.plants.update', 1), ['name' => Plant::find(1)->name, 'reorder_point' => 99] + $form)->assertRedirect();
        $this->assertSame($before, Plant::findOrFail(1)->reorder_point);                   // nhân viên gửi lên cũng không đổi
        $this->actingAs($this->admin())->post(route('admin.plants.store'), ['reorder_point' => '', 'opening_stock' => 0] + $form)
            ->assertSessionHasErrors('reorder_point');                                    // quản trị viên thêm cây: phải tự nhập ngưỡng

        $this->actingAs($this->admin())->get(route('admin.inventory.index'))->assertOk()->assertSee('data-testid="threshold-form"', false);
        $this->post(route('admin.inventory.thresholds'), ['thresholds' => [1 => 12, 3 => Plant::find(3)->reorder_point]])
            ->assertSessionHas('success', 'Đã lưu ngưỡng nhập thêm cho 1 cây.');
        $this->assertSame(12, Plant::findOrFail(1)->reorder_point);
        $this->post(route('admin.inventory.thresholds'), ['thresholds' => [1 => -1]])->assertSessionHasErrors('thresholds.1');

        $kho = User::factory()->warehouse()->create();
        $this->actingAs($kho)->get(route('admin.inventory.index'))->assertOk()->assertDontSee('data-testid="threshold-form"', false);
        $this->post(route('admin.inventory.thresholds'), ['thresholds' => [1 => 3]])->assertNoAccess('admin.tasks');
        $this->assertSame(12, Plant::findOrFail(1)->reorder_point);
    }
}
