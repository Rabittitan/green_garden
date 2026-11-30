<?php

namespace Tests\Feature\Services;

use App\Enums\PurchaseRequestStatus as PR;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\Admin\LowStockDigest;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * 30/11 mục 7: email nhắc hàng sắp hết (trước chỉ tô màu trong danh sách Kho) và đánh dấu chậu đã in tem
 * (chậu không có tem thì không quét giao / kiểm kê được, nên phải biết chậu nào còn sót tem).
 */
class LowStockAndLabelsTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_low_stock_digest_goes_to_admins_and_purchasing_staff_only_when_needed(): void
    {
        Notification::fake();
        Plant::query()->update(['reorder_point' => 0]);
        $this->artisan('inventory:low-stock-digest')->assertSuccessful();
        Notification::assertNothingSent();                                          // không cây nào dưới ngưỡng: không gửi

        $plant = Plant::findOrFail(1);
        Plant::whereKey(1)->update(['reorder_point' => $plant->stock + 5]);
        $buyer = User::factory()->warehouse()->create(['permissions' => ['purchasing']]);
        $allGroups = User::factory()->warehouse()->create(['permissions' => null]);     // NV kho đủ mọi nhóm của vai trò (có Nhập hàng)
        $cashier = User::factory()->staff()->create(['permissions' => ['orders']]);
        $offAdmin = User::factory()->admin()->create(['is_active' => false]);
        $this->artisan('inventory:low-stock-digest')->assertSuccessful();

        foreach ([$this->admin(), $buyer, $allGroups] as $u) {
            Notification::assertSentTo($u, LowStockDigest::class, function (LowStockDigest $n) use ($u, $plant) {
                $text = implode("\n", $n->toMail($u)->introLines);

                return count($n->rows) === 1 && str_contains($text, $plant->name) && str_contains($text, 'chưa có yêu cầu nhập');
            });
        }
        foreach ([$cashier, $offAdmin, $this->customer()] as $u) {
            Notification::assertNotSentTo($u, LowStockDigest::class);
        }

        // Đã có yêu cầu nhập đang mở cho cây đó: email ghi mã yêu cầu để không lập trùng
        $pr = app(PurchaseService::class)->createRequest($buyer, [1 => ['quantity' => 10, 'estimated_unit_cost' => 50000]]);
        $this->assertSame([$pr->code], app(PurchaseService::class)->lowStockReport()[0]['requests']);
        app(PurchaseService::class)->transition($pr, PR::Cancelled, $buyer, 'Không cần nữa');
        $this->assertSame([], app(PurchaseService::class)->lowStockReport()[0]['requests']);
    }

    public function test_label_page_marks_pots_printed_and_pages_show_what_is_left(): void
    {
        $purchases = app(PurchaseService::class);
        $staff = User::factory()->warehouse()->create();
        $receipt = $purchases->createReceipt($staff, Supplier::firstOrFail(), null, [1 => ['quantity_received' => 3, 'unit_cost' => 70000]]);
        $purchases->completeReceipt($receipt, $this->admin()->id);
        $ids = PlantUnit::whereIn('goods_receipt_item_id', $receipt->items()->pluck('id'))->orderBy('id')->pluck('id')->all();

        $this->actingAs($staff)->get(route('admin.goods-receipts.show', $receipt))->assertOk()->assertSee('data-testid="receipt-unlabeled"', false);
        $this->get(route('admin.units.labels', ['receipt' => $receipt->id]))->assertOk()
            ->assertSee('data-testid="labels-mark-printed"', false)->assertSee('value="'.implode(',', $ids).'"', false);
        $this->assertSame(3, PlantUnit::whereIn('id', $ids)->whereNull('label_printed_at')->count());   // trang in tem chỉ đọc

        $this->post(route('admin.units.labels-printed'), ['ids' => implode(',', $ids)])->assertRedirect()->assertSessionHas('success', 'Đã đánh dấu 3 chậu đã in tem.');
        $this->assertSame(0, PlantUnit::whereIn('id', $ids)->whereNull('label_printed_at')->count());
        $first = PlantUnit::findOrFail($ids[0])->label_printed_at;
        $this->travel(1)->hours();
        $this->post(route('admin.units.labels-printed'), ['ids' => (string) $ids[0]])->assertSessionHas('success', 'Đã đánh dấu 0 chậu đã in tem.');
        $this->assertEquals($first, PlantUnit::findOrFail($ids[0])->label_printed_at);                // in lại không đổi mốc in đầu
        $this->get(route('admin.goods-receipts.show', $receipt))->assertOk()->assertDontSee('data-testid="receipt-unlabeled"', false);
        $this->get(route('admin.units.labels', ['receipt' => $receipt->id, 'unprinted' => 1]))->assertOk()
            ->assertSeeText('Không có chậu nào để in')->assertDontSee('data-testid="labels-mark-printed"', false);
        $this->get(route('admin.units.index', ['ma' => PlantUnit::findOrFail($ids[0])->code]))->assertOk()->assertSee('data-testid="unit-label"', false)->assertSeeText('Đã in');

        // Kho: cây 1 còn chậu cũ chưa đánh dấu (phát mã trước khi có cột này) -> trang Kho báo số chậu chưa in tem
        $left = PlantUnit::where('plant_id', 1)->where('status', 'in_stock')->whereNull('label_printed_at')->count();
        $this->assertGreaterThan(0, $left);
        $this->actingAs($this->admin())->get(route('admin.inventory.show', 1))->assertOk()->assertSee('data-testid="units-unlabeled"', false)->assertSeeText((string) $left);

        $this->post(route('admin.units.labels-printed'), ['ids' => '1,x'])->assertSessionHasErrors('ids');
        $this->actingAs($this->customer())->post(route('admin.units.labels-printed'), ['ids' => (string) $ids[0]])->assertNoAccess('home');
        $this->assertTrue(GoodsReceipt::findOrFail($receipt->id)->exists);
    }
}
