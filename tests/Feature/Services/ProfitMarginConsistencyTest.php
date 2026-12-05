<?php

namespace Tests\Feature\Services;

use App\Enums\ActorType;
use App\Enums\FlashSaleStatus;
use App\Models\DefectReport;
use App\Models\FlashSale;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\StaffNoticeRecipient;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DefectReportService;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\ReceiptAdjustmentService;
use App\Services\WorkQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Kiểm chứng tính nhất quán của Giá nhập -> Giá vốn bình quân -> Giá vốn hàng bán (COGS) -> Biên lợi nhuận (%)
 * khi giá nhập thay đổi qua các đợt nhập kho, hủy đơn, trả hàng, sửa giá nhập và báo cáo thống kê.
 */
class ProfitMarginConsistencyTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newPlant(int $price, int $openingStock, int $openingCost): Plant
    {
        $plant = Plant::create([
            'category_id' => 1, 'sku' => 'MGN-'.uniqid(), 'name' => 'Cây Kiểm Toán Biên LN',
            'slug' => 'cay-kiem-toan-'.uniqid(), 'price' => $price, 'reorder_point' => 2,
            'ship_base_fee' => 30000, 'ship_extra_fee' => 5000, 'light' => 'ua_bong', 'element' => 'moc', 'is_active' => true,
        ]);
        app(InventoryService::class)->opening($plant, $openingStock, $openingCost, $this->admin()->id);

        return $plant->refresh();
    }

    private function receiveLot(Plant $plant, int $qty, int $unitCost): GoodsReceipt
    {
        $purchases = app(PurchaseService::class);
        $kho = $this->kho();
        $receipt = $purchases->createReceipt($kho, Supplier::firstOrFail(), null, [
            $plant->id => ['quantity_received' => $qty, 'unit_cost' => $unitCost],
        ]);
        $purchases->completeReceipt($receipt, $this->admin());

        return $receipt->refresh();
    }

    public function test_cancelling_order_after_new_purchase_lot_reblends_original_cost_price(): void
    {
        // Lô 1: 5 chậu giá vốn 100.000đ -> tổng vốn 500.000đ
        $plant = $this->newPlant(price: 300000, openingStock: 5, openingCost: 100000);
        $this->assertSame([5, 100000], [$plant->stock, $plant->cost_price]);

        // Khách A đặt hết 5 chậu -> tồn về 0, dòng đơn chốt cứng unit_cost = 100.000đ
        $firstOrder = $this->place(cart: [$plant->id => 5]);
        $this->assertSame(100000, $firstOrder->items()->sole()->unit_cost);
        $this->assertSame(0, $plant->refresh()->stock);

        // Lô 2: NCC tăng giá lên 200.000đ, nhập thêm 5 chậu -> tồn = 5, giá vốn = 200.000đ
        $this->receiveLot($plant, 5, 200000);
        $this->assertSame([5, 200000], [$plant->refresh()->stock, $plant->cost_price]);

        // Đơn của Khách A bị hủy -> 5 chậu giá 100.000đ hòa lại với 5 chậu giá 200.000đ => bình quân ĐÚNG = 150.000đ
        app(OrderService::class)->cancel($firstOrder, ActorType::Customer, $this->customer(), 'Đổi ý');
        $plant->refresh();
        $this->assertSame([10, 150000], [$plant->stock, $plant->cost_price]);

        // Đơn mới đặt sau đó nhận đúng giá vốn bình quân 150.000đ, đơn cũ không đổi
        $nextOrder = $this->place(cart: [$plant->id => 2]);
        $this->assertSame(150000, $nextOrder->items()->sole()->unit_cost);
        $this->assertSame(100000, $firstOrder->fresh()->items()->sole()->unit_cost);
        $this->assertLedgerConsistent();
    }

    public function test_good_return_reblends_cost_while_damaged_return_writeoff_keeps_shelf_cost_exact(): void
    {
        $orders = app(OrderService::class);
        $defects = app(DefectReportService::class);
        $plant = $this->newPlant(price: 350000, openingStock: 4, openingCost: 100000);

        // Giao xong 4 chậu lô 100.000đ
        $order = $orders->confirm($this->place(cart: [$plant->id => 4]), $this->admin());
        $shippedCodes = PlantUnit::where('plant_id', $plant->id)->where('status', 'in_stock')->pluck('code')->all();
        $orders->ship($order, 'GHN', 'TRK-1', $this->kho(), $shippedCodes);
        $orders->complete($order->refresh(), $this->kho());

        // Nhập lô mới 5 chậu giá 200.000đ -> tồn trên kệ = 5, giá vốn kệ = 200.000đ
        $this->receiveLot($plant, 5, 200000);
        $this->assertSame([5, 200000], [$plant->refresh()->stock, $plant->cost_price]);

        // Khách trả hàng: 3 chậu tốt (về kệ ngay) + 1 chậu báo hỏng (vào phiếu báo lỗi)
        $orders->markReturning($order->refresh(), ActorType::Customer, $this->customer(), 'Đổi cây');
        $line = $order->items()->sole();
        $orders->receiveReturn($order->refresh(), [$line->id => ['good' => 3, 'damaged' => 1]], $this->kho(), '1 chậu gãy ngọn', [$shippedCodes[0]]);

        // 5 chậu @ 200.000đ + 3 chậu tốt @ 100.000đ = 1.300.000đ / 8 chậu = 162.500đ
        $this->assertSame([8, 162500], [$plant->refresh()->stock, $plant->cost_price]);

        // Quản trị viên duyệt xuất hủy chậu hỏng: cặp SaleReturn +1 / Damage -1 KHÔNG được làm lệch 162.500đ của 8 chậu trên kệ
        $report = DefectReport::where('status', 'submitted')->sole();
        $defects->approve($report, $this->admin());
        $this->assertSame([8, 162500], [$plant->refresh()->stock, $plant->cost_price]);
        $this->assertSame(100000, $report->fresh()->items()->sole()->unit_cost);
        $this->assertLedgerConsistent();
    }

    public function test_returning_high_cost_lot_after_mixed_sales_never_drops_cost_price_to_zero(): void
    {
        $plant = $this->newPlant(price: 900000, openingStock: 0, openingCost: 0);
        $this->receiveLot($plant, 10, 100000);                  // 10 chậu @ 100.000đ
        $highReceipt = $this->receiveLot($plant, 2, 800000);    // 2 chậu @ 800.000đ -> 12 chậu, BQ = 216.666đ

        // Khách đặt 10 chậu -> còn 2 chậu tồn (sổ sách 2 × 216.666 = 433.332đ)
        $this->place(cart: [$plant->id => 10]);
        $this->assertSame(2, $plant->refresh()->stock);

        // Trả NCC 1 chậu thuộc lô 800.000đ: 433.332 − 800.000 < 0, nhưng kho còn 1 chậu nên giá vốn KHÔNG ĐƯỢC rơi về 0đ
        $highPot = PlantUnit::whereIn('goods_receipt_item_id', $highReceipt->items()->pluck('id'))
            ->where('status', 'in_stock')->firstOrFail()->code;
        $adj = app(ReceiptAdjustmentService::class)->create($this->kho(), $highReceipt, [$highPot => ['kind' => 'return']], [], null, 'Trả NCC 1 chậu lỗi');
        app(ReceiptAdjustmentService::class)->approve($adj, $this->admin());

        $plant->refresh();
        $this->assertSame(1, $plant->stock);
        $this->assertGreaterThan(0, $plant->cost_price);
        $this->assertLedgerConsistent();
    }

    public function test_dashboard_margins_and_partial_refund_are_consistent_across_cards_and_tables(): void
    {
        $orders = app(OrderService::class);
        $payments = app(PaymentService::class);
        $plant = $this->newPlant(price: 500000, openingStock: 10, openingCost: 300000);

        // Kỳ trước: 1 đơn hoàn thành (doanh thu 500k, giá vốn 300k -> lãi 200k, biên LN 40,0%)
        Carbon::setTestNow(Carbon::parse('2026-10-20 03:00:00', 'UTC'));
        $prevOrder = $orders->confirm($this->place(cart: [$plant->id => 1]), $this->admin());
        $orders->ship($prevOrder, 'GHN', 'P1', $this->kho());
        $orders->complete($prevOrder->refresh(), $this->kho());

        // Kỳ này: 1 đơn 2 cây (doanh thu gốc 1.000k, giá vốn 600k), sau đó hoàn tiền khiếu nại 200k -> doanh thu thuần 800k, lãi 200k, biên LN 25,0%
        Carbon::setTestNow(Carbon::parse('2026-11-20 03:00:00', 'UTC'));
        $curOrder = $orders->confirm($this->place(cart: [$plant->id => 2]), $this->admin());
        $orders->ship($curOrder, 'GHN', 'C1', $this->kho());
        $orders->complete($curOrder->refresh(), $this->kho());
        $refund = $payments->requestRefund($curOrder->refresh(), 200000, $this->admin(), 'Héo lá 1 cành');
        $payments->confirmRefund($refund, $this->admin(), 'RF-MGN');

        // Xuất hủy 1 chậu lỗi trên kệ (thiệt hại 300k)
        $shelfCode = PlantUnit::where('plant_id', $plant->id)->where('status', 'in_stock')->firstOrFail()->code;
        $dr = app(DefectReportService::class)->create($this->kho(), [$shelfCode => ['type' => 'dead']], null);
        app(DefectReportService::class)->approve($dr, $this->admin());

        Carbon::setTestNow(Carbon::parse('2026-11-22 03:00:00', 'UTC'));
        $res = $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk();
        $stats = $res->viewData('stats');
        $margins = $res->viewData('margins');
        $byCategory = $res->viewData('byCategory');
        $topPlants = $res->viewData('topPlants');

        $this->assertSame([800000, 600000, 200000], [$stats['cur']['revenue'], $stats['cur']['cogs'], $stats['cur']['profit']]);
        $this->assertSame([25.0, 40.0, -15.0, 300000, -100000], [
            $margins['cur_pct'], $margins['prev_pct'], $margins['point_diff'], $margins['damage_loss'], $margins['net_after_damage'],
        ]);

        // Tổng doanh thu theo danh mục & lãi gộp trên bảng Top cây phải khớp thẻ tổng quan sau khi đã trừ hoàn tiền 200k
        $this->assertSame($stats['cur']['revenue'], array_sum(array_column($byCategory, 'revenue')));
        $row = collect($topPlants)->firstWhere('name', $plant->name);
        $this->assertNotNull($row);
        $this->assertSame([800000, 600000, 200000, 25.0], [$row['revenue'], $row['cogs'], $row['profit'], $row['margin_pct']]);
        $res->assertSee('data-testid="gross-margin"', false)->assertSee('Biên LN 25,0%');
    }

    public function test_rising_import_cost_alerts_admin_and_surfaces_in_work_queue_and_views(): void
    {
        // Cây đang bán giá 200.000đ, tồn 2 chậu @ 100.000đ
        $plant = $this->newPlant(price: 200000, openingStock: 2, openingCost: 100000);

        // Cây thứ 2 đang có Flash Sale duyệt ở mức 180.000đ (giá gốc 250.000đ, giá vốn 150.000đ)
        $salePlant = Plant::findOrFail(1);
        $staff = User::factory()->staff()->create();
        $sale = new FlashSale(['name' => 'Sale Cuối Tuần', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(4)]);
        $sale->forceFill(['created_by' => $staff->id, 'status' => FlashSaleStatus::Approved, 'approved_by' => $this->admin()->id, 'approved_at' => now()])->save();
        $sale->items()->create(['plant_id' => $salePlant->id, 'sale_price' => 180000, 'quantity_limit' => 5]);

        // Nhập kho lô mới giá cao: đẩy giá vốn $plant lên > 200.000đ và giá vốn $salePlant lên > 180.000đ
        $purchases = app(PurchaseService::class);
        $receipt = $purchases->createReceipt($this->kho(), Supplier::firstOrFail(), null, [
            $plant->id => ['quantity_received' => 4, 'unit_cost' => 260000],        // BQ = (200k + 1.040k) / 6 = 206.666đ > 200.000đ
            $salePlant->id => ['quantity_received' => 30, 'unit_cost' => 230000],   // BQ = (30×150k + 30×230k) / 60 = 190.000đ > 180.000đ sale
        ]);
        $purchases->completeReceipt($receipt, $this->admin());

        // Quản trị viên nhận được thông báo chuông tự động
        $notices = StaffNoticeRecipient::with('notice')->where('user_id', $this->admin()->id)->get();
        $this->assertTrue($notices->contains(fn ($r) => str_contains($r->notice->title, 'Cảnh báo biên lợi nhuận âm')
            && str_contains((string) $r->notice->body, $plant->name)
            && str_contains((string) $r->notice->body, 'Sale Cuối Tuần')));

        // Trang Việc cần làm của quản trị viên nổi mục "Cây đang bán có giá bán ≤ giá vốn"
        $items = collect(app(WorkQueueService::class)->items($this->admin(), ['admin'], rows: false))->keyBy('key');
        $this->assertSame(1, $items['unprofitable_plants']->count);

        // Bộ lọc ?bien-ln=lo trên trang Quản lý cây cảnh chỉ hiện đúng cây đang bán lỗ cho quản trị viên
        $this->actingAs($this->admin())->get(route('admin.plants.index', ['bien-ln' => 'lo']))
            ->assertOk()->assertSee($plant->name)->assertDontSee('Cây Lưỡi Hổ');

        // Trang chi tiết Flash Sale hiện cảnh báo biên lợi nhuận âm
        $this->actingAs($this->admin())->get(route('admin.flash-sales.show', $sale))
            ->assertOk()->assertSee('data-testid="flash-sale-loss-warning"', false);
    }
}
