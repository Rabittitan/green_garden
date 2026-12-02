<?php

namespace Tests\Feature\Services;

use App\Enums\OrderStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus as PR;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\PurchaseRequest;
use App\Models\ReceiptAdjustment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DefectReportService;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\ReceiptAdjustmentService;
use App\Services\StockCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Phiếu điều chỉnh nhập / trả NCC (30/11): trả chậu cho NCC, bớt chậu ghi thừa, sửa giá nhập, sửa NCC;
 * quản trị viên khác người lập duyệt; chậu trong phiếu chờ duyệt bị giữ như phiếu báo lỗi.
 */
class ReceiptAdjustmentTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private PurchaseService $purchases;

    private ReceiptAdjustmentService $adjust;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchases = app(PurchaseService::class);
        $this->adjust = app(ReceiptAdjustmentService::class);
        $this->staff = User::factory()->warehouse()->create();
    }

    private function supplier(string $code = 'NCC-001'): Supplier
    {
        return Supplier::where('code', $code)->firstOrFail();
    }

    /** Phiếu nhập đã nhập kho cho cây 1, theo yêu cầu nhập giá $cost (02/12: mọi phiếu nhập đều theo yêu cầu). */
    private function receipt(int $qty, int $cost): GoodsReceipt
    {
        return $this->receiveGoods([1 => [$qty, $cost]], $this->supplier(), $this->staff);
    }

    /** Phiếu nhập lẻ lập trước 02/12 (không theo yêu cầu), quản trị viên khác người lập đã nhập kho. */
    private function legacyReceipt(int $qty, int $cost): GoodsReceipt
    {
        $r = $this->legacyAdHocDraft($this->staff, $this->supplier(), [1 => [$qty, $cost]]);
        $this->purchases->completeReceipt($r, $this->admin());

        return $r->refresh();
    }

    /** Phiếu nhập theo yêu cầu (đã duyệt + đặt NCC) cho cây 1. */
    private function receiptFromRequest(int $requested, int $received, int $cost): GoodsReceipt
    {
        $pr = $this->purchases->createRequest($this->staff, [1 => ['quantity' => $requested, 'estimated_unit_cost' => $cost]]);
        $this->purchases->transition($pr, PR::Submitted, $this->staff);
        $this->purchases->approve($pr, $this->admin());
        $this->purchases->markOrdered($pr->refresh(), $this->supplier(), $this->staff);
        $r = $this->purchases->createReceipt($this->staff, $pr->refresh(), [1 => ['quantity_received' => $received]]);
        $this->purchases->completeReceipt($r, $this->staff);

        return $r->refresh();
    }

    /** @return list<string> mã $n chậu đầu tiên của phiếu nhập đang trong kho */
    private function pots(GoodsReceipt $r, int $n): array
    {
        return PlantUnit::whereIn('goods_receipt_item_id', $r->items()->pluck('id'))->where('status', 'in_stock')->orderBy('id')->limit($n)->pluck('code')->all();
    }

    public function test_supplier_return_holds_pots_then_another_admin_approves_at_the_lot_cost(): void
    {
        $r = $this->receipt(5, 100000);
        $plant = Plant::findOrFail(1);
        [$stock, $cost] = [$plant->stock, $plant->cost_price];
        [$p1, $p2] = $this->pots($r, 2);
        $boss = $this->kho();                                                           // 01/12: NV kho lập, quản trị viên duyệt
        $adj = $this->adjust->create($boss, $r, [$p1 => ['kind' => 'return', 'note' => 'Úng rễ'], $p2 => ['kind' => 'return']], [], null, 'Trả NCC 2 chậu úng rễ');
        $this->assertSame('submitted', $adj->status->value);
        $this->assertSame([$stock, $cost], [$plant->refresh()->stock, $plant->cost_price]);       // chưa duyệt: chưa đổi kho

        // Chậu đang bị phiếu giữ: không giao được, không lập phiếu báo lỗi được
        $order = app(OrderService::class)->confirm($this->place(cart: [1 => 1]), $this->admin());
        try {
            app(OrderService::class)->ship($order->refresh(), 'GHN', 'X1', $this->admin(), [$p1]);
            $this->fail('Chậu đang chờ trả NCC không được giao cho khách.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString($adj->code, $e->getMessage());
        }
        try {
            app(DefectReportService::class)->create($this->staff, [$p2 => ['type' => 'dead']], null);
            $this->fail('Chậu đang nằm trong phiếu điều chỉnh không được đưa vào phiếu báo lỗi.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString($adj->code, $e->getMessage());
        }
        try {
            $this->adjust->approve($adj, $boss);
            $this->fail('Người lập phiếu không được tự duyệt.');
        } catch (BusinessException) {
        }

        [$stock, $cost] = [$plant->refresh()->stock, $plant->cost_price];             // mốc ngay trước khi duyệt (đơn vừa đặt đã giữ 1 chậu)
        $this->adjust->approve($adj, $this->admin());
        $plant->refresh();
        $expect = $cost;
        foreach ([1, 2] as $i) {                                                    // rút từng chậu theo giá nhập của lô
            $expect = intdiv(max(0, ($stock - $i + 1) * $expect - 100000), $stock - $i);
        }
        $this->assertSame([$stock - 2, $expect], [$plant->stock, $plant->cost_price]);
        $this->assertSame(['to_supplier', 'to_supplier'], PlantUnit::whereIn('code', [$p1, $p2])->pluck('status')->map->value->all());
        $moves = StockMovement::where('type', StockMovementType::SupplierReturn->value)->get();
        $this->assertSame([2, -2, 200000], [$moves->count(), (int) $moves->sum('quantity'), (int) $moves->sum(fn ($m) => -$m->quantity * $m->unit_cost)]);
        $this->assertSame([5, 0, 500000], [$r->items()->sole()->quantity_received, $r->items()->sole()->quantity_corrected, $r->refresh()->total_cost]);  // hàng đã về rồi mới trả: phiếu nhập giữ nguyên
        $this->assertLedgerConsistent();
    }

    public function test_excess_voids_codes_reduces_receipt_and_request_and_is_not_counted_lost(): void
    {
        $r = $this->receiptFromRequest(10, 10, 90000);
        $pr = PurchaseRequest::findOrFail($r->purchase_request_id);
        $this->assertSame(PR::Received, $pr->status);
        $stock = $this->stock(1);
        $ghost = $this->pots($r, 3);                                                // phiếu ghi 10, thực về 7
        $adj = $this->adjust->create($this->staff, $r, array_fill_keys($ghost, ['kind' => 'excess']), [], null, 'Ghi nhầm 10, NCC chỉ giao 7');
        $this->adjust->approve($adj, $this->admin());

        $this->assertSame($stock - 3, $this->stock(1));
        $this->assertSame(['void'], PlantUnit::whereIn('code', $ghost)->pluck('status')->map->value->unique()->values()->all());
        $line = $r->items()->sole();
        $this->assertSame([10, 3, 7, 630000], [$line->quantity_received, $line->quantity_corrected, $line->netReceived(), $r->refresh()->total_cost]);
        $pr->refresh();
        $this->assertSame([7, PR::PartiallyReceived], [$pr->items()->sole()->quantity_received, $pr->status]);   // còn 3: nhận nốt hoặc đóng yêu cầu
        $this->assertSame(3, StockMovement::where('type', 'receipt_correction')->where('unit_cost', 90000)->count());
        $this->assertSame(0, StockMovement::where('type', 'damage')->count() + StockMovement::where('type', 'adjustment')->count());

        // Kiểm kê sau đó: chậu hủy mã không còn "trong kho" nên không bị ghi thất lạc
        $counts = app(StockCountService::class);
        $count = $counts->create($this->kho(), Plant::findOrFail(1)->category_id, null);
        foreach (PlantUnit::whereIn('plant_id', $count->items()->pluck('plant_id'))->where('status', 'in_stock')->pluck('code') as $c) {
            $counts->scan($count, $this->admin(), $c);
        }
        $counts->complete($count, $this->admin());
        $this->assertSame(0, PlantUnit::where('status', PlantUnitStatus::Lost->value)->count());
        $this->assertLedgerConsistent();

        // Nhận nốt 3 chậu theo yêu cầu: yêu cầu về "đã nhận đủ"
        $more = $this->purchases->createReceipt($this->staff, $pr, [1 => ['quantity_received' => 3]]);
        $this->purchases->completeReceipt($more, $this->staff);
        $this->assertSame(PR::Received, $pr->refresh()->status);
    }

    public function test_price_fix_revalues_pots_still_on_hand_and_later_returns_use_the_fixed_cost(): void
    {
        $r = $this->receipt(10, 120000);                                            // hóa đơn thật 100.000đ / chậu
        $plant = Plant::findOrFail(1);
        [$stock, $cost] = [$plant->stock, $plant->cost_price];
        $line = $r->items()->sole();
        $moves = StockMovement::count();
        $adj = $this->adjust->create($this->staff, $r, [], [$line->id => 100000], null, 'Hóa đơn ghi 100.000đ');
        $this->adjust->approve($adj, $this->admin());

        $this->assertSame(intdiv($stock * $cost + 10 * -20000, $stock), $plant->refresh()->cost_price);
        $this->assertSame($stock, $plant->stock);
        $this->assertSame($moves, StockMovement::count());                          // sửa giá không ghi sổ kho (tồn không đổi)
        $this->assertSame([100000, 1000000], [$line->refresh()->unit_cost, $r->refresh()->total_cost]);
        $item = $adj->items()->sole();
        $this->assertSame([120000, 100000, 10, $cost, $plant->cost_price], [$item->old_unit_cost, $item->new_unit_cost, $item->applied_qty, $item->avg_cost_before, $item->avg_cost_after]);

        $back = $this->adjust->create($this->staff, $r, [$this->pots($r, 1)[0] => ['kind' => 'return']], [], null, 'Trả 1 chậu');
        $this->adjust->approve($back, $this->admin());
        $this->assertSame(100000, StockMovement::where('type', 'supplier_return')->sole()->unit_cost);
        $this->assertLedgerConsistent();
    }

    public function test_supplier_fix_only_for_receipts_without_a_request(): void
    {
        $r = $this->legacyReceipt(2, 50000);                                         // chỉ còn ở phiếu lẻ cũ (trước 02/12)
        $adj = $this->adjust->create($this->staff, $r, [], [], $this->supplier('NCC-002')->id, 'Chọn nhầm nhà cung cấp');
        $this->adjust->approve($adj, $this->admin());
        $this->assertSame($this->supplier('NCC-002')->id, $r->refresh()->supplier_id);
        $this->assertSame([$this->supplier()->id, $this->supplier('NCC-002')->id], [$adj->refresh()->old_supplier_id, $adj->new_supplier_id]);

        $fromRequest = $this->receiptFromRequest(2, 2, 50000);
        $this->expectExceptionMessage('Đã đặt hàng với NCC');
        $this->adjust->create($this->staff, $fromRequest, [], [], $this->supplier('NCC-002')->id, 'Đổi NCC');
    }

    public function test_guards_and_rejection_releases_pots(): void
    {
        $r = $this->receipt(3, 80000);
        $other = $this->receipt(1, 80000);
        $fail = function (callable $fn, string $needle) {
            try {
                $fn();
                $this->fail("Phải chặn: {$needle}");
            } catch (BusinessException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };
        $fail(fn () => $this->adjust->create($this->staff, $r, [$this->pots($other, 1)[0] => ['kind' => 'return']], [], null, 'Sai phiếu'), 'không thuộc phiếu nhập');
        $fail(fn () => $this->adjust->create($this->staff, $r, [], [], null, 'Không đổi gì'), 'chưa có thay đổi');
        $draft = $this->receiveGoods([1 => [1, 1000]], $this->supplier(), $this->staff, complete: false);
        $fail(fn () => $this->adjust->create($this->staff, $draft, [], [], null, 'Nháp'), 'chưa nhập kho');

        $defect = app(DefectReportService::class)->create($this->staff, [$this->pots($r, 1)[0] => ['type' => 'dead']], null);
        $fail(fn () => $this->adjust->create($this->staff, $r, [$this->pots($r, 1)[0] => ['kind' => 'return']], [], null, 'Trả'), $defect->code);

        [, $pot] = $this->pots($r, 2);
        $adj = $this->adjust->create($this->staff, $r, [$pot => ['kind' => 'excess']], [], null, 'Ghi thừa 1');
        $fail(fn () => $this->adjust->create($this->staff, $r, [], [$r->items()->sole()->id => 70000], null, 'Phiếu thứ hai'), $adj->code);   // 1 phiếu chờ duyệt / phiếu nhập

        $this->adjust->reject($adj, $this->admin(), 'Đếm lại thấy đủ');
        $order = app(OrderService::class)->confirm($this->place(cart: [1 => 1]), $this->admin());
        app(OrderService::class)->ship($order->refresh(), 'GHN', 'X2', $this->admin(), [$pot]);           // từ chối: chậu được thả ra
        $this->assertSame(OrderStatus::Shipping, $order->refresh()->status);
        $this->assertSame([3, 0], [$r->items()->sole()->quantity_received, $r->items()->sole()->quantity_corrected]);
        $fail(fn () => $this->adjust->approve($adj, $this->admin()), 'đã được xử lý');
        $this->assertLedgerConsistent();
    }

    public function test_staff_creates_from_the_receipt_page_and_admin_approves_over_http(): void
    {
        $r = $this->receiptFromRequest(4, 4, 60000);
        $staff = User::factory()->warehouse()->create(['permissions' => ['purchasing']]);
        [$a, $b] = $this->pots($r, 2);
        $this->actingAs($staff)->get(route('admin.goods-receipts.show', $r))->assertOk()->assertSee(route('admin.receipt-adjustments.create', $r), false);
        $this->get(route('admin.receipt-adjustments.create', $r))->assertOk()->assertSee('data-testid="adjust-prices"', false);
        $this->post(route('admin.receipt-adjustments.store', $r), ['reason' => 'NCC giao thiếu 1, 1 chậu dập trả lại',
            'pots' => [$a => ['kind' => 'excess'], $b => ['kind' => 'return', 'note' => 'Dập lá']]])->assertRedirect();
        $adj = ReceiptAdjustment::sole();
        $this->get(route('admin.receipt-adjustments.show', $adj))->assertOk()->assertSeeText('Chờ duyệt')->assertDontSee('Duyệt phiếu');
        $this->get(route('admin.receipt-adjustments.index'))->assertOk()->assertSeeText($adj->code);
        $this->get(route('admin.receipt-adjustments.create', $r))->assertRedirect(route('admin.receipt-adjustments.show', $adj));
        $this->post(route('admin.receipt-adjustments.approve', $adj))->assertNoAccess();   // nhân viên không duyệt được (admin:admin)

        $this->actingAs($this->admin())->post(route('admin.receipt-adjustments.approve', $adj))->assertRedirect()->assertSessionHas('success');
        $this->assertSame('approved', $adj->refresh()->status->value);
        $this->get(route('admin.goods-receipts.show', $r))->assertOk()->assertSee('data-testid="receipt-corrected"', false);
        $this->get(route('admin.inventory.show', 1))->assertOk()->assertSeeText('Trả nhà cung cấp')->assertSeeText('Bớt nhập thừa');
        $this->get(route('admin.units.index', ['ma' => $b]))->assertOk()->assertSeeText('Đã trả NCC');
        $this->assertLedgerConsistent();
    }
}
