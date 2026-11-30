<?php

namespace Tests\Feature\Services;

use App\Exceptions\PriceChangedException;
use App\Models\Plant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\PricingService;
use App\Services\ShippingZoneService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Phí ship theo TỪNG CÂY + SỐ LƯỢNG + VÙNG (chủ shop duyệt 30/11, thay phí theo vùng + khối lượng):
 * phí gốc cao nhất trong đơn (1 lần) + phí "mỗi cây thêm" của các cây còn lại, × hệ số % của vùng, làm tròn lên 1.000đ.
 */
class ShippingZoneTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private const HCM = 'Thành phố Hồ Chí Minh';

    private const HN = 'Thành phố Hà Nội';

    private function zones(): void
    {
        $svc = app(ShippingZoneService::class);
        $svc->save(null, ['name' => 'Nội thành', 'fee_percent' => 100, 'is_default' => false, 'sort_order' => 1], [self::HCM]);
        $svc->save(null, ['name' => 'Còn lại', 'fee_percent' => 150, 'is_default' => true, 'sort_order' => 2], []);
    }

    /** Đặt phí ship của cây (cây A = #5 Sen Đá 45.000đ, cây B = #8 Xương Rồng 60.000đ: đơn 10 cây vẫn dưới ngưỡng miễn ship). */
    private function shipFees(int $plantId, int $base, int $extra): void
    {
        DB::table('plants')->where('id', $plantId)->update(['ship_base_fee' => $base, 'ship_extra_fee' => $extra]);
    }

    /** @param array<int,int> $cart */
    private function fee(array $cart, ?string $province, ?User $user = null): int
    {
        return app(PricingService::class)->quoteCart($user ?? $this->customer(), $cart, null, $province)->shippingFee;
    }

    public function test_without_zones_every_province_is_100_percent_and_quantity_adds_the_extra_fee(): void
    {
        // Mặc định của cây: gốc 30.000đ, mỗi cây thêm 5.000đ
        $this->assertSame([30000, 5000], [Plant::find(5)->ship_base_fee, Plant::find(5)->ship_extra_fee]);
        $this->assertSame(30000, $this->fee([5 => 1], self::HN));
        $this->assertSame(30000 + 2 * 5000, $this->fee([5 => 3], null));
    }

    public function test_owner_examples_progressive_per_plant_and_zone_percent(): void
    {
        $this->zones();
        $this->shipFees(5, 32000, 4000);                                                   // cây A
        $this->shipFees(8, 50000, 8000);                                                   // cây B
        $this->assertSame(32000, $this->fee([5 => 1], self::HCM));                         // 1 cây A, nội thành 100%
        $this->assertSame(32000 + 9 * 4000, $this->fee([5 => 10], self::HCM));            // 10 cây A: lũy tiến, không nhân 10
        // 3 A + 2 B, tỉnh xa 150%: gốc cao nhất (B) 1 lần + 1 B thêm + 3 A thêm
        $this->assertSame((50000 + 8000 + 3 * 4000) * 150 / 100, $this->fee([5 => 3, 8 => 2], self::HN));
        $this->assertSame(48000, $this->fee([5 => 1], null));                               // chưa có địa chỉ -> vùng mặc định: 32.000 × 150%

        $this->shipFees(5, 32100, 0);
        $this->assertSame(49000, $this->fee([5 => 1], self::HN));                           // 48.150 -> làm tròn lên 49.000
        $this->assertSame(0, $this->fee([1 => 2], self::HN));                               // 500.000đ: vẫn miễn ship theo ngưỡng
    }

    public function test_order_uses_the_delivery_province_and_checkout_requotes(): void
    {
        $this->zones();
        $order = $this->place(cart: [5 => 1]);                                             // địa chỉ test ở TP.HCM: 30.000 × 100%
        $this->assertSame(30000, $order->shipping_fee);

        $this->actingAs($this->customer());
        session(['cart' => [5 => 1]]);
        $this->get(route('checkout.form'))->assertOk()->assertSee('theo cây, số lượng và tỉnh nhận hàng');
        $q = $this->getJson(route('checkout.shipping-quote', ['province' => self::HN]))->assertOk()->json();
        $this->assertSame([45000, '45.000đ', 45000 + 45000], [$q['shipping_fee'], $q['shipping_fee_text'], $q['total']]);

        $this->expectException(PriceChangedException::class);                             // khách thấy giá HCM nhưng giao Hà Nội
        $this->place(cart: [5 => 1], expectedTotal: 45000 + 45000);
    }

    public function test_admin_configures_zone_percent_and_provinces_move_between_zones(): void
    {
        $this->zones();
        $this->actingAs($this->admin())->get(route('admin.shipping-zones.index'))->assertOk()->assertSee('Nội thành')->assertSee('Mặc định')
            ->assertSee('data-testid="shipping-formula"', false)->assertSeeText('150%');
        $this->post(route('admin.shipping-zones.store'), ['name' => 'Miền Bắc', 'fee_percent' => 120,
            'is_default' => 1, 'provinces' => [self::HN, self::HCM, 'Tỉnh không có']])->assertRedirect(route('admin.shipping-zones.index'));
        $north = ShippingZone::where('name', 'Miền Bắc')->sole();
        $this->assertSame([120, true], [$north->fee_percent, $north->is_default]);
        $this->assertEqualsCanonicalizing([self::HCM, self::HN], $north->provinces()->pluck('province')->all());   // HCM rời vùng cũ, tên lạ bị bỏ
        $this->assertSame(1, ShippingZone::where('is_default', true)->count());             // chỉ 1 vùng mặc định
        $this->assertSame(0, ShippingZone::where('name', 'Nội thành')->sole()->provinces()->count());
        $this->post(route('admin.shipping-zones.store'), ['name' => 'Sai', 'fee_percent' => 0])->assertSessionHasErrors('fee_percent');

        $this->delete(route('admin.shipping-zones.destroy', $north))->assertRedirect();
        $this->assertSame(1, ShippingZone::where('is_default', true)->count());             // vùng khác thành mặc định
        $this->actingAs(User::factory()->staff()->create())->get(route('admin.shipping-zones.index'))->assertNoAccess();
    }

    public function test_admin_sets_plant_shipping_fees_and_extra_cannot_exceed_base(): void
    {
        $base = ['category_id' => 1, 'name' => 'Cây Ship', 'price' => 99000, 'reorder_point' => 3, 'light' => 'ua_bong', 'element' => 'moc',
            'opening_stock' => 0, 'cost_price' => 0, 'is_active' => 1];
        $this->actingAs($this->admin());
        $this->get(route('admin.plants.create'))->assertOk()->assertSee('name="ship_base_fee"', false)->assertSee('value="30000"', false);
        $this->post(route('admin.plants.store'), $base + ['ship_base_fee' => 20000, 'ship_extra_fee' => 25000])->assertSessionHasErrors('ship_extra_fee');
        $this->post(route('admin.plants.store'), $base + ['ship_base_fee' => 40000, 'ship_extra_fee' => 6000])->assertSessionHasNoErrors();
        $plant = Plant::where('name', 'Cây Ship')->sole();
        $this->assertSame([40000, 6000], [$plant->ship_base_fee, $plant->ship_extra_fee]);
    }
}
