<?php

namespace Tests\Feature\Regression;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Exceptions\BusinessException;
use App\Models\Coupon;
use App\Models\CouponGiftRule;
use App\Models\DefectReport;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DefectReportService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\StockCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Gom các luồng chồng chéo (chủ shop duyệt 30/11, "làm hết 1–7"). Mỗi test đỏ trên code trước ngày 30/11.
 *  1. Chậu nằm trong phiếu báo lỗi chờ duyệt không được giao cho khách (lỗi đã tái hiện: cây báo chết vẫn giao được).
 *  2. Một cửa xóa chậu: hàng hoàn hỏng thành phiếu báo lỗi chờ QTV khác duyệt; kiểm kê mất nhiều cần QTV khác chốt.
 *  3. Nhà cung cấp chọn 1 lần ở bước "Đặt hàng nhà cung cấp" (bắt buộc), phiếu nhập theo yêu cầu dùng đúng NCC đó.
 *  4. Một việc sau hạn đổi trả: ghi chi tiêu rồi tặng mã, cùng một giá trị đơn (tiền hàng thực trả sau hoàn, không ship).
 *  5. Số tiền hoàn nhập khi nhận hàng hoàn chỉ là đề xuất: QTV chốt số thực chuyển khi xác nhận đã hoàn.
 */
class FlowOverlap30Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private function firstPot(int $plantId): PlantUnit
    {
        return PlantUnit::where('plant_id', $plantId)->where('status', 'in_stock')->orderBy('id')->firstOrFail();
    }

    private function report(PlantUnit $pot): string
    {
        return app(DefectReportService::class)->create(User::factory()->warehouse()->create(), [$pot->code => ['type' => 'dead', 'note' => 'Cây chết']], null)->code;
    }

    public function test_pot_held_by_a_pending_defect_report_cannot_be_packed(): void
    {
        $pot = $this->firstPot(1);
        $code = $this->report($pot);
        $order = $this->place(cart: [1 => 1]);
        app(OrderService::class)->confirm($order, $this->admin());

        try {
            app(OrderService::class)->ship($order->refresh(), 'GHN', 'X1', $this->admin(), [$pot->code]);
            $this->fail('Chậu đang chờ duyệt phiếu lỗi không được giao.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString($code, $e->getMessage());
        }
        $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
        $this->assertSame(PlantUnitStatus::InStock, $pot->refresh()->status);

        // Máy quét và trang tra mã báo rõ chậu đang bị giữ
        $this->actingAs($this->admin())->getJson(route('admin.units.check', ['code' => $pot->code]))->assertOk()->assertJson(['held_by' => $code]);
        $this->get(route('admin.units.index', ['ma' => $pot->code]))->assertOk()->assertSee('data-testid="unit-held"', false)->assertSeeText($code);

        // Quét chậu khác thì giao được
        $other = PlantUnit::where('plant_id', 1)->where('status', 'in_stock')->where('id', '<>', $pot->id)->orderBy('id')->firstOrFail();
        app(OrderService::class)->ship($order->refresh(), 'GHN', 'X1', $this->admin(), [$other->code]);
        $this->assertSame(OrderStatus::Shipping, $order->refresh()->status);
        $this->assertLedgerConsistent();
    }

    public function test_auto_pick_skips_held_pots_and_count_does_not_call_them_lost(): void
    {
        $pot = $this->firstPot(1);                                                       // chậu nhập trước nhất: tự chọn sẽ lấy nó
        $code = $this->report($pot);
        $order = $this->place(cart: [1 => 1]);
        app(OrderService::class)->confirm($order, $this->admin());
        app(OrderService::class)->ship($order->refresh(), 'GHN', 'X2', $this->admin());   // tự chọn chậu (lệnh nội bộ)
        $this->assertSame(PlantUnitStatus::InStock, $pot->refresh()->status);

        // Kiểm kê: chậu đang chờ xử lý lỗi để riêng, không quét -> không bị ghi thất lạc; quét nhầm thì báo rõ
        $counts = app(StockCountService::class);
        $count = $counts->create($this->kho(), Plant::find(1)->category_id, null);
        foreach (PlantUnit::whereIn('plant_id', $count->items()->pluck('plant_id'))->where('status', 'in_stock')->where('id', '<>', $pot->id)->pluck('code') as $c) {
            $counts->scan($count, $this->admin(), $c);
        }
        try {
            $counts->scan($count, $this->admin(), $pot->code);
            $this->fail('Quét chậu đang chờ xử lý lỗi phải báo rõ.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString($code, $e->getMessage());
        }
        $counts->complete($count, $this->admin());
        $this->assertSame(PlantUnitStatus::InStock, $pot->refresh()->status);
        $this->assertSame(0, PlantUnit::where('status', PlantUnitStatus::Lost->value)->count());
        $this->assertLedgerConsistent();
    }

    public function test_damaged_return_is_held_in_a_defect_report_until_another_admin_decides(): void
    {
        $orders = app(OrderService::class);
        $receiver = $this->kho();                                                        // 01/12: NV kho nhận hàng hoàn
        $order = $orders->confirm($this->place(cart: [1 => 2]), $this->admin());
        $orders->ship($order, 'GHN', 'R1', $this->admin());
        $orders->markReturning($order, ActorType::Staff, $this->admin(), 'Khách không nhận');
        $item = $order->items()->sole();
        $pots = PlantUnit::where('order_item_id', $item->id)->orderBy('id')->get();
        $orders->receiveReturn($order->refresh(), [$item->id => ['good' => 1, 'damaged' => 1]], $receiver, damagedCodes: [$pots[1]->code]);

        $this->assertSame(0, StockMovement::where('type', 'damage')->count());          // không xuất hủy ngay
        $this->assertSame(29, $this->stock(1));                                         // 30 − 2 + 1 chậu tốt; chậu hỏng chưa cộng (không bán được)
        $this->assertSame(PlantUnitStatus::Sold, $pots[1]->refresh()->status);
        $report = DefectReport::where('status', 'submitted')->sole();
        $this->assertSame([$receiver->id, ['shipping']], [$report->created_by, $report->items()->pluck('defect_type')->all()]);

        $defects = app(DefectReportService::class);
        try {
            $defects->approve($report, $receiver);                                     // người nhận hàng không tự duyệt
            $this->fail('Người lập phiếu không được tự duyệt.');
        } catch (BusinessException) {
        }
        $defects->reject($report, $this->admin(), 'Kiểm lại: cây vẫn tốt');           // QTV khác từ chối -> chậu về kho, bán tiếp
        $this->assertSame([PlantUnitStatus::InStock, 30], [$pots[1]->refresh()->status, $this->stock(1)]);
        $this->assertSame(0, StockMovement::where('type', 'damage')->count());
        $this->assertLedgerConsistent();
    }

    public function test_receipt_needs_the_order_step_and_keeps_the_ordered_supplier(): void
    {
        $purchases = app(PurchaseService::class);
        $staff = User::factory()->warehouse()->create();
        [$ordered, $other] = [Supplier::where('code', 'NCC-001')->firstOrFail(), Supplier::where('code', 'NCC-002')->firstOrFail()];
        $pr = $purchases->createRequest($staff, [1 => ['quantity' => 5, 'estimated_unit_cost' => 100000]]);
        $purchases->transition($pr, PurchaseRequestStatus::Submitted, $staff);
        $purchases->approve($pr, $this->admin());

        try {                                                                            // đã duyệt nhưng chưa đặt NCC
            $purchases->createReceipt($staff, $ordered, $pr->refresh(), [1 => ['quantity_received' => 5, 'unit_cost' => 90000]]);
            $this->fail('Phải "Đặt hàng nhà cung cấp" trước khi lập phiếu nhập.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('Đã đặt hàng với NCC', $e->getMessage());
        }
        $this->actingAs($staff)->get(route('admin.goods-receipts.create', ['purchase_request' => $pr->id]))->assertRedirect()->assertSessionHas('error');
        $this->get(route('admin.purchase-requests.show', $pr))->assertSee('data-testid="pr-order-first"', false);

        $purchases->markOrdered($pr->refresh(), $ordered, $staff);
        try {                                                                            // đổi NCC ở phiếu nhập: chặn
            $purchases->createReceipt($staff, $other, $pr->refresh(), [1 => ['quantity_received' => 5, 'unit_cost' => 90000]]);
            $this->fail('Phiếu nhập theo yêu cầu phải đúng NCC đã đặt.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('nhà cung cấp đã đặt', $e->getMessage());
        }
        $this->get(route('admin.goods-receipts.create', ['purchase_request' => $pr->id]))->assertOk()
            ->assertSee('data-testid="receipt-supplier-fixed"', false)->assertSeeText($ordered->name);
        $this->post(route('admin.goods-receipts.store'), ['supplier_id' => $other->id, 'purchase_request_id' => $pr->id,
            'lines' => [1 => ['quantity_received' => 5, 'unit_cost' => 90000]]])->assertRedirect();
        $this->assertSame($ordered->id, GoodsReceipt::sole()->supplier_id);              // form gửi NCC khác cũng không đổi được
    }

    public function test_gift_rule_uses_the_same_order_value_as_membership_in_one_job(): void
    {
        Notification::fake();
        $rule = CouponGiftRule::create(['name' => 'Quà 300k', 'min_order_total' => 300000, 'type' => 'fixed', 'value' => 20000, 'valid_days' => 30]);
        $this->travel(1)->minutes();
        $orders = app(OrderService::class);
        $order = $orders->confirm($this->place(cart: [1 => 2]), $this->admin());       // 500.000đ: đủ ngưỡng miễn ship
        $orders->ship($order, 'GHN', 'G1', $this->admin());
        $orders->complete($order->refresh(), $this->admin());                          // COD: thu 500.000đ
        $payments = app(PaymentService::class);
        $refund = $payments->requestRefund($order->refresh(), 300000, $this->admin(), 'Cây dập, hoàn một phần');
        $payments->confirmRefund($refund, User::factory()->admin()->create(), 'RF1');
        $this->assertSame(200000, $order->refresh()->netGoodsPaid());

        $this->travel((int) config('shop.return_window_days') + 1)->days();
        $this->artisan('orders:after-return-window')->assertSuccessful();            // một việc: ghi chi tiêu rồi xét tặng mã
        $this->assertSame(200000, User::findOrFail($order->user_id)->lifetime_spend);
        $this->assertSame(0, Coupon::where('gift_rule_id', $rule->id)->count());       // 200.000đ < 300.000đ (trước đây xét tổng 500.000đ: vẫn tặng)
    }

    public function test_refund_at_receive_return_is_a_proposal_the_admin_finalises(): void
    {
        Notification::fake();
        $orders = app(OrderService::class);
        $order = $this->place(cart: [1 => 2], method: PaymentMethod::Vnpay);
        $this->ipn($order->payments()->sole());                                         // khách trả trước 500.000đ
        $orders->confirm($order->refresh(), $this->admin());
        $orders->ship($order->refresh(), 'GHN', 'H1', $this->admin());
        $orders->markReturning($order->refresh(), ActorType::Staff, $this->admin(), 'Khách không nhận');
        $item = $order->items()->sole();
        $orders->receiveReturn($order->refresh(), [$item->id => ['good' => 2, 'damaged' => 0]], User::factory()->warehouse()->create());
        $refund = $order->refunds()->sole();
        $this->assertSame(500000, $refund->amount);                                     // đề xuất hoàn toàn bộ (01/12: kho không nhập tiền)

        $boss = User::factory()->admin()->create();
        $this->actingAs($boss)->post(route('admin.payments.confirm-refund', $refund), ['provider_ref' => 'RF-X', 'amount' => 500001])
            ->assertRedirect()->assertSessionHas('error');                              // vượt số đã thu: chặn, khoản hoàn vẫn chờ
        $this->assertSame([500000, 'pending'], [$refund->refresh()->amount, $refund->status->value]);
        $this->get(route('admin.orders.show', $order))->assertOk()->assertSee('data-testid="confirm-refund"', false)
            ->assertSee('data-testid="refund-decide"', false)->assertSee('2 chậu tốt, 0 chậu hỏng');

        $this->post(route('admin.payments.confirm-refund', $refund), ['provider_ref' => 'RF-1', 'amount' => 470000])
            ->assertRedirect()->assertSessionHas('success');                            // QTV chốt: trừ 30.000đ phí ship
        $order->refresh();
        $this->assertSame([470000, PaymentStatus::PartiallyRefunded], [$order->refunded_amount, $order->payment_status]);
        $this->assertSame(470000, $refund->refresh()->amount);
        $this->assertStringContainsString('Đề xuất 500.000đ, chốt 470.000đ', (string) $refund->note);
        $this->assertSame(30000, app(PaymentService::class)->refundableAmount($order));
    }

    public function test_large_stock_count_loss_needs_another_admin_to_complete(): void
    {
        $counts = app(StockCountService::class);
        $scanAllBut = function ($count, int $skip) use ($counts) {
            $all = PlantUnit::whereIn('plant_id', $count->items()->pluck('plant_id'))->where('status', 'in_stock')->orderBy('id')->pluck('code');
            foreach ($all->slice($skip) as $c) {
                $counts->scan($count, $this->admin(), $c);
            }
        };
        $cat = Plant::find(1)->category_id;

        $small = $counts->create($this->kho(), $cat, null);
        $scanAllBut($small, 1);
        $counts->complete($small, $this->admin());

        // Phiếu do chính quản trị viên lập (dữ liệu trước 01/12; nay quản trị viên không lập phiếu nữa) mà mất 3 chậu: vượt mức 2 chậu
        $big = $counts->create($this->kho(), $cat, null);
        $big->forceFill(['created_by' => $this->admin()->id])->save();
        $scanAllBut($big, 3);
        try {
            $counts->complete($big, $this->admin());
            $this->fail('Thất lạc vượt mức: người tạo phiếu không được tự chốt.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('quản trị viên khác', $e->getMessage());
        }
        $this->assertSame('draft', $big->refresh()->status->value);
        $counts->complete($big, User::factory()->admin()->create());
        $this->assertSame(4, PlantUnit::where('status', PlantUnitStatus::Lost->value)->count());
        $this->assertLedgerConsistent();
    }
}
