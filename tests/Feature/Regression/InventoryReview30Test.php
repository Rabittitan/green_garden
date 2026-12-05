<?php

namespace Tests\Feature\Regression;

use App\Enums\ActorType;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\StockCount;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlantService;
use App\Services\PurchaseService;
use App\Services\StockCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Rà soát luồng kho 30/11 (chủ shop duyệt):
 *  1. Kiểm kê thấy thiếu chậu của cây mà mọi chậu còn lại đã có đơn giữ: không chốt, báo rõ cây + đơn đang giữ (cách 1).
 *  2. Nhập kho: giá nhập phải > 0; phiếu không theo yêu cầu nhập phải do quản trị viên KHÁC người lập nhập kho;
 *     tồn đầu kỳ chỉ quản trị viên ghi, giá > 0.
 *  3. Kiểm kê cả cây ngừng bán / đã xóa nhưng còn chậu trong kho.
 * Mỗi test đỏ trên code trước ngày 30/11.
 */
class InventoryReview30Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function counts(): StockCountService
    {
        return app(StockCountService::class);
    }

    private function purchases(): PurchaseService
    {
        return app(PurchaseService::class);
    }

    /** Quét mọi chậu trong kho / thất lạc của các cây trong phiếu, trừ $skip. @param list<string> $skip */
    private function scanAll(StockCount $count, array $skip = []): void
    {
        $plants = $count->items()->pluck('plant_id');
        foreach (PlantUnit::whereIn('plant_id', $plants)->whereIn('status', ['in_stock', 'lost'])->whereNotIn('code', $skip)->pluck('code') as $code) {
            $this->counts()->scan($count, $this->admin(), $code);
        }
    }

    public function test_count_missing_a_pot_whose_other_pots_are_all_ordered_names_the_orders_and_writes_nothing(): void
    {
        $plant = Plant::find(1);
        $order = $this->place(cart: [1 => $plant->stock]);                  // đặt hết: tồn mở bán = 0, 30 chậu vẫn trên kệ
        $this->assertSame(30, $this->stock(1));
        $this->assertSame(0, $plant->fresh()->availableStock());
        $count = $this->counts()->create($this->kho(), $plant->category_id, null);
        $lost = PlantUnit::where('plant_id', 1)->where('status', 'in_stock')->orderBy('id')->value('code');
        $this->scanAll($count, [$lost]);

        $this->actingAs($this->admin())->get(route('admin.stock-counts.show', $count))->assertOk()
            ->assertSeeText('Cây Kim Tiền')->assertSee('data-testid="count-shortfalls"', false)->assertSeeText($order->code);

        try {
            $this->counts()->complete($count, $this->admin());
            $this->fail('Phải không chốt được khi chậu thiếu thuộc số đã có đơn giữ.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('Cây Kim Tiền', $e->getMessage());
            $this->assertStringContainsString($order->code, $e->getMessage());
            $this->assertStringContainsString('hủy hoặc giảm 1 cây', $e->getMessage());
        }
        $this->assertSame('draft', $count->fresh()->status->value);
        $this->assertSame(0, StockMovement::where('type', StockMovementType::Adjustment->value)->count());
        $this->assertSame(PlantUnitStatus::InStock, PlantUnit::where('code', $lost)->sole()->status);

        // Shop hủy đơn không giao được -> chốt được, chậu mất ghi thất lạc
        app(OrderService::class)->cancel($order, ActorType::Staff, $this->admin(), 'Thiếu hàng khi kiểm kê');
        $this->counts()->complete($count, $this->admin());
        $this->assertSame(PlantUnitStatus::Lost, PlantUnit::where('code', $lost)->sole()->status);
        $this->assertSame($plant->stock - 1, $this->stock(1));
        $this->assertLedgerConsistent();
    }

    public function test_count_includes_discontinued_and_deleted_plants_that_still_have_pots(): void
    {
        $plants = app(PlantService::class);
        $plants->update(Plant::find(2), ['is_active' => false]);            // ngừng bán, còn chậu
        $plants->delete(Plant::find(3));                                     // đã xóa, còn chậu
        $empty = $plants->create(['category_id' => 1, 'name' => 'Cây Chưa Về', 'price' => 50000, 'reorder_point' => 1,
            'light' => 'ua_bong', 'element' => 'moc'], 0, 0, false, $this->admin()->id);   // ngừng bán, không có chậu

        $count = $this->counts()->create($this->kho(), null, null);
        $ids = $count->items()->pluck('plant_id')->all();
        $this->assertContains(2, $ids);
        $this->assertContains(3, $ids);
        $this->assertNotContains($empty->id, $ids);

        $this->actingAs($this->admin())->get(route('admin.stock-counts.show', $count))->assertOk()->assertSeeText('Ngừng bán');

        $lost = PlantUnit::where('plant_id', 2)->where('status', 'in_stock')->orderBy('id')->value('code');
        $before = $this->stock(2);
        $this->scanAll($count, [$lost]);
        $this->counts()->complete($count, $this->admin());
        $this->assertSame(PlantUnitStatus::Lost, PlantUnit::where('code', $lost)->sole()->status);
        $this->assertSame($before - 1, $this->stock(2));
        $this->assertLedgerConsistent();
    }

    public function test_receipt_lines_need_a_real_unit_cost(): void
    {
        $staff = User::factory()->warehouse()->create();
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        try {
            $this->purchases()->createReceipt($staff, $supplier, null, [3 => ['quantity_received' => 100, 'unit_cost' => 0]]);
            $this->fail('Giá nhập 0 phải bị chặn.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('lớn hơn 0', $e->getMessage());
        }
        // Dòng chỉ có hàng loại (không nhập kho) thì không cần giá
        $this->purchases()->createReceipt($staff, $supplier, null, [3 => ['quantity_received' => 0, 'quantity_rejected' => 2, 'unit_cost' => 0]]);

        // Phiếu nháp lập từ trước với giá 0: không nhập kho được
        $draft = $this->purchases()->createReceipt($staff, $supplier, null, [3 => ['quantity_received' => 5, 'unit_cost' => 1000]]);
        DB::table('goods_receipt_items')->where('goods_receipt_id', $draft->id)->update(['unit_cost' => 0]);
        [$stock, $cost] = [$this->stock(3), Plant::find(3)->cost_price];
        $this->expectBusiness(fn () => $this->purchases()->completeReceipt($draft, $this->admin()), 'giá nhập 0đ');
        $this->assertSame([$stock, $cost], [$this->stock(3), Plant::find(3)->cost_price]);
    }

    public function test_ad_hoc_receipt_must_be_received_by_another_admin(): void
    {
        $staff = User::factory()->warehouse()->create();
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $receipt = $this->purchases()->createReceipt($staff, $supplier, null, [3 => ['quantity_received' => 4, 'unit_cost' => 80000]]);
        $stock = $this->stock(3);

        $this->expectBusiness(fn () => $this->purchases()->completeReceipt($receipt, $staff), 'quản trị viên');
        $this->expectBusiness(fn () => $this->purchases()->completeReceipt($receipt), 'quản trị viên');
        $this->actingAs($staff)->post(route('admin.goods-receipts.complete', $receipt))->assertSessionHas('error');
        $this->actingAs($staff)->get(route('admin.goods-receipts.show', $receipt))->assertOk()
            ->assertSee('data-testid="receipt-needs-admin"', false)->assertDontSee(route('admin.goods-receipts.complete', $receipt), false);
        $this->assertSame($stock, $this->stock(3));

        // Quản trị viên không tự lập phiếu nhập lẻ (01/12: shop chỉ có 1 quản trị viên, người nhập kho phải khác người lập)
        $this->expectBusiness(fn () => $this->purchases()->createReceipt($this->admin(), $supplier, null, [3 => ['quantity_received' => 2, 'unit_cost' => 80000]]), 'NV kho');
        $this->actingAs($this->admin())->get(route('admin.goods-receipts.create'))->assertRedirect(route('admin.goods-receipts.index'))->assertSessionHas('error');

        // Quản trị viên khác người lập: được
        $this->actingAs($this->admin())->get(route('admin.goods-receipts.show', $receipt))->assertSee(route('admin.goods-receipts.complete', $receipt), false);
        $this->actingAs($this->admin())->post(route('admin.goods-receipts.complete', $receipt))->assertSessionHas('success');
        $this->assertSame(GoodsReceiptStatus::Completed, GoodsReceipt::find($receipt->id)->status);
        $this->assertSame($stock + 4, $this->stock(3));
        $this->assertLedgerConsistent();
    }

    public function test_only_admin_adds_plants_and_opening_stock_needs_a_cost(): void
    {
        $base = ['category_id' => 1, 'ship_base_fee' => 30000, 'ship_extra_fee' => 5000, 'price' => 99000, 'reorder_point' => 3, 'light' => 'ua_bong', 'element' => 'moc', 'is_active' => 1];
        $staff = User::factory()->staff()->create();

        // 01/12: nhân viên không thêm cây (trước đó thêm được với tồn đầu kỳ 0)
        $this->actingAs($staff)->get(route('admin.plants.create'))->assertNoAccess('admin.tasks');
        $this->actingAs($staff)->post(route('admin.plants.store'), $base + ['name' => 'Cây NV', 'opening_stock' => 0, 'cost_price' => 0])
            ->assertNoAccess('admin.tasks');
        $this->assertFalse(Plant::where('name', 'Cây NV')->exists());

        $this->actingAs($this->admin())->post(route('admin.plants.store'), $base + ['name' => 'Cây QTV', 'opening_stock' => 5, 'cost_price' => 0])
            ->assertSessionHas('error');
        $this->assertFalse(Plant::where('name', 'Cây QTV')->exists());
        $this->post(route('admin.plants.store'), $base + ['name' => 'Cây QTV', 'opening_stock' => 5, 'cost_price' => 40000])->assertSessionHas('success');
        $this->assertSame(5, Plant::where('name', 'Cây QTV')->sole()->stock);
    }

    private function expectBusiness(callable $fn, string $needle): void
    {
        try {
            $fn();
            $this->fail("Phải báo lỗi chứa \"{$needle}\".");
        } catch (BusinessException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }
}
