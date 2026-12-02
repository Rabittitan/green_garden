<?php

namespace Tests\Feature\Http;

use App\Models\Coupon;
use App\Services\CouponService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Form mã giảm giá làm lại 02/12 (chủ shop: "sửa UI tạo mã"): chọn loại / phạm vi bằng thẻ, tích cây và danh mục thay vì danh sách
 * chọn nhiều, khung xem trước. Tên trường và luật của máy chủ giữ nguyên.
 */
class CouponFormTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function plantsCoupon(): Coupon
    {
        return app(CouponService::class)->create(['code' => 'CAY15', 'name' => 'Giảm 15% cây chọn', 'type' => 'percent', 'value' => 15,
            'max_discount_amount' => 40000, 'min_order_amount' => 0, 'scope' => 'plants', 'usage_limit_per_user' => 1, 'is_active' => true], [3, 5], [], $this->admin());
    }

    public function test_create_page_uses_cards_checkboxes_and_a_preview(): void
    {
        $this->actingAs($this->admin())->get(route('admin.coupons.create'))->assertOk()
            ->assertSee('id="type-percent" value="percent" autocomplete="off" checked', false)
            ->assertSee('id="scope-order" value="order" autocomplete="off" checked', false)
            ->assertSee('type="checkbox" name="plant_ids[]" value="1"', false)
            ->assertSee('name="category_ids[]"', false)
            ->assertSee('data-coupon-preview', false)->assertSee('js/coupon-form.js', false)
            ->assertDontSee('<select name="type"', false)->assertDontSee('multiple size="4"', false);
    }

    public function test_copy_keeps_the_picked_plants_and_saves_over_http(): void
    {
        $from = $this->plantsCoupon();
        $page = $this->actingAs($this->admin())->get(route('admin.coupons.create', ['tu' => $from->id]))->assertOk()->getContent();
        foreach ([3, 5] as $id) {
            $this->assertMatchesRegularExpression('/name="plant_ids\[\]" value="'.$id.'"\s+checked/', $page, "Cây {$id} phải được tích sẵn");
        }
        $this->assertDoesNotMatchRegularExpression('/name="plant_ids\[\]" value="1"\s+checked/', $page);

        // Đổi sang giảm số tiền: ô "giảm tối đa" bị ẩn (JS tắt nên không gửi) -> mã lưu không còn trần
        $this->post(route('admin.coupons.store'), ['code' => 'TIEN20', 'name' => 'Giảm 20k', 'type' => 'fixed', 'value' => 20000, 'min_order_amount' => 0,
            'scope' => 'plants', 'plant_ids' => [3, 5], 'usage_limit_per_user' => 1, 'is_active' => 1, 'is_public' => 1])->assertRedirect(route('admin.coupons.index'));
        $saved = Coupon::where('code', 'TIEN20')->sole();
        $this->assertSame(['fixed', 20000, null, [3, 5], true], [$saved->type->value, $saved->value, $saved->max_discount_amount,
            $saved->plants()->pluck('plants.id')->sort()->values()->all(), $saved->is_public]);
    }

    public function test_used_coupon_locks_type_scope_and_plants_but_keeps_them_posted(): void
    {
        $coupon = $this->plantsCoupon();
        $this->place(cart: [3 => 1], coupon: 'CAY15');                                   // đã có lượt dùng -> khóa luật giảm giá

        $page = $this->actingAs($this->admin())->get(route('admin.coupons.edit', $coupon))->assertOk()->assertSee('chỉ đổi được')
            ->assertSee('<input type="hidden" name="type" value="percent">', false)->assertSee('<input type="hidden" name="scope" value="plants">', false)
            ->assertDontSee('data-coupon-random', false)->getContent();
        $this->assertMatchesRegularExpression('/id="type-fixed" value="fixed" autocomplete="off"\s+disabled/', $page);
        $this->assertMatchesRegularExpression('/name="plant_ids\[\]" value="3"\s+checked\s+disabled/', $page);
        $this->assertStringContainsString('data-locked', $page);
    }
}
