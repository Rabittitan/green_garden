<?php

namespace Tests\Feature\Regression;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Models\GoodsReceipt;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\PurchaseRequest;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\WorkQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Kiểm thử hồi quy 8 hạng mục cải tổ OMS / Kho / Nhập hàng / Thanh toán VietQR / UI Tạo mã (05/12/2026).
 */
class OmsAndPurchasingOverhaul0512Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_goods_receipt_auto_loads_by_pr_code_blocks_adhoc_and_hides_price_from_warehouse(): void
    {
        $kho = User::factory()->warehouse()->create();
        $admin = $this->admin();
        $supplier = Supplier::where('is_active', true)->firstOrFail();

        // 1. Không còn mục adhoc_receipts trong WorkQueue và không còn nút Phiếu nhập lẻ trên trang danh sách
        $keys = array_map(fn ($i) => $i->key, app(WorkQueueService::class)->items($admin));
        $this->assertNotContains('adhoc_receipts', $keys);

        $this->actingAs($kho)->get(route('admin.goods-receipts.index'))
            ->assertOk()
            ->assertDontSee('Phiếu nhập lẻ')
            ->assertDontSee('Tổng tiền'); // NV kho không thấy tổng tiền nhập

        // 2. Chặn tạo phiếu nhập lẻ không có purchase_request_id qua HTTP
        $this->actingAs($kho)->post(route('admin.goods-receipts.store'), [
            'lines' => [1 => ['quantity_received' => 3]],
        ])->assertSessionHasErrors('purchase_request_id');

        // 3. Lập YCN (form không bắt NV kho gõ giá) -> Admin duyệt chốt đơn giá 135.000đ -> Đặt hàng NCC
        $this->actingAs($kho)->get(route('admin.purchase-requests.create'))
            ->assertOk()
            ->assertDontSee('Đơn giá dự kiến');

        $this->actingAs($kho)->post(route('admin.purchase-requests.store'), [
            'priority' => 'normal',
            'reason' => 'Bổ sung kệ cuối tuần',
            'items' => [1 => ['quantity' => 6]],
        ])->assertRedirect();

        $pr = PurchaseRequest::sole();
        $prItem = $pr->items()->sole();
        $this->actingAs($kho)->post(route('admin.purchase-requests.transition', $pr), ['to' => 'submitted'])->assertSessionHas('success');

        $this->actingAs($admin)->post(route('admin.purchase-requests.approve', $pr), [
            'approved' => [$prItem->id => 5],
            'approved_costs' => [$prItem->id => 135_000],
        ])->assertSessionHas('success');
        $this->assertSame([5, 135_000], [$prItem->refresh()->quantity_approved, $prItem->estimated_unit_cost]);

        $this->actingAs($kho)->post(route('admin.purchase-requests.order', $pr), ['supplier_id' => $supplier->id])
            ->assertSessionHas('success');

        // 4. Nhập mã YCN trên màn hình Lập phiếu nhập -> tự nạp NCC + cây + số còn phải nhận, không có ô nhập giá
        $this->actingAs($kho)->get(route('admin.goods-receipts.create', ['pr_code' => strtolower($pr->code)]))
            ->assertOk()
            ->assertSee($pr->code)
            ->assertSee($supplier->name)
            ->assertSee('Cây Kim Tiền')
            ->assertDontSee('name="lines[1][unit_cost]"', false);

        // 5. NV kho chỉ gửi số lượng Đạt / Loại -> Phiếu nhập tự kế thừa đúng đơn giá 135.000đ từ YCN đã duyệt
        $this->actingAs($kho)->post(route('admin.goods-receipts.store'), [
            'purchase_request_id' => $pr->id,
            'supplier_invoice_no' => 'HD-BLIND-01',
            'lines' => [1 => ['quantity_received' => 5, 'quantity_rejected' => 1]],
        ])->assertRedirect();

        $gr = GoodsReceipt::sole();
        $this->assertSame(135_000, $gr->items()->sole()->unit_cost);
        $this->assertSame(675_000, $gr->total_cost);

        // NV kho mở chi tiết phiếu nhập không thấy cột Đơn giá / Thành tiền, nhưng Admin mở thì thấy đầy đủ
        $this->actingAs($kho)->get(route('admin.goods-receipts.show', $gr))->assertOk()->assertDontSee('675.000đ');
        $this->actingAs($admin)->get(route('admin.goods-receipts.show', $gr))->assertOk()->assertSee('675.000đ');

        $this->actingAs($kho)->post(route('admin.goods-receipts.complete', $gr))->assertSessionHas('success');

        // 6. Nhập nhanh mã PN-... trên trang Điều chỉnh nhập nhảy thẳng vào form điều chỉnh của đúng phiếu nhập đó
        $this->actingAs($kho)->get(route('admin.receipt-adjustments.index', ['receipt_code' => $gr->code]))
            ->assertRedirect(route('admin.receipt-adjustments.create', $gr));
    }

    public function test_stock_is_never_deducted_on_online_or_cod_checkout_and_only_deducted_when_shipped(): void
    {
        $orders = app(OrderService::class);
        $initialStock = $this->stock(1); // 30
        $initialMovements = StockMovement::where('plant_id', 1)->count();

        // 1. Đặt đơn VNPay (PendingPayment): KHÔNG trừ kho, KHÔNG ghi sổ kho, KHÔNG giữ cứng tồn mở bán
        $vnpayOrder = $this->place(User::factory()->create(), [1 => 2], PaymentMethod::Vnpay);
        $this->assertSame(OrderStatus::PendingPayment, $vnpayOrder->status);
        $this->assertSame($initialStock, $this->stock(1));
        $this->assertSame($initialStock, Plant::findOrFail(1)->availableStock());
        $this->assertSame($initialMovements, StockMovement::where('plant_id', 1)->count());

        // 2. Thanh toán VNPay thành công (Pending) -> Xác nhận đơn (Confirmed):
        //    VẪN KHÔNG trừ plants.stock, KHÔNG ghi sổ kho, nhưng trừ vào availableStock() để chống bán lố!
        $this->assertSame('00', $this->ipn($vnpayOrder->payments()->sole()));
        $orders->confirm($vnpayOrder->refresh(), $this->admin());
        $this->assertSame(OrderStatus::Confirmed, $vnpayOrder->refresh()->status);
        $this->assertSame($initialStock, $this->stock(1));
        $this->assertSame($initialStock - 2, Plant::findOrFail(1)->availableStock());
        $this->assertSame($initialMovements, StockMovement::where('plant_id', 1)->count());
        $this->artisan('shop:reconcile')->assertSuccessful();

        // 3. Hủy đơn trước khi giao ĐVVC: không chạm plants.stock, không sinh bút toán SaleCancel rác
        $cancelledCod = $this->place(User::factory()->create(), [1 => 3], PaymentMethod::Cod);
        $this->assertSame($initialStock, $this->stock(1));
        $this->assertSame($initialStock - 5, Plant::findOrFail(1)->availableStock());
        $orders->cancel($cancelledCod, ActorType::Staff, $this->admin(), 'Khách báo hủy trước khi đóng gói');
        $this->assertSame($initialStock, $this->stock(1));
        $this->assertSame($initialStock - 2, Plant::findOrFail(1)->availableStock());
        $this->assertSame(0, StockMovement::where('type', StockMovementType::SaleCancel->value)->count());

        // 4. Khi NV kho đóng gói & giao cho ĐVVC (ship): ĐÚNG LÚC NÀY mới trừ plants.stock, ghi bút toán Sale và đổi chậu sang Sold!
        $orders->ship($vnpayOrder->refresh(), 'GHN', 'GHN-SHIP-01', $this->kho());
        $this->assertSame($initialStock - 2, $this->stock(1));
        $this->assertSame($initialStock - 2, Plant::findOrFail(1)->availableStock());
        $sale = StockMovement::where('order_item_id', $vnpayOrder->items()->sole()->id)->sole();
        $this->assertSame([StockMovementType::Sale, -2, $initialStock - 2], [$sale->type, $sale->quantity, $sale->stock_after]);
        $this->assertSame(2, PlantUnit::where('order_item_id', $vnpayOrder->items()->sole()->id)->where('status', PlantUnitStatus::Sold->value)->count());
        $this->assertLedgerConsistent();
        $this->artisan('shop:reconcile')->assertSuccessful();
    }

    public function test_unpaid_online_order_auto_refunds_if_last_stock_was_bought_before_payment_arrives(): void
    {
        // Cây #16 chỉ còn đúng 1 chậu trong kho
        $this->assertSame(1, $this->stock(16));

        // Khách A đặt VNPay nhưng treo chưa thanh toán -> không khóa hàng của shop
        $slowUser = User::factory()->create();
        $unpaidVnpay = $this->place($slowUser, [16 => 1], PaymentMethod::Vnpay);
        $this->assertSame(1, Plant::findOrFail(16)->availableStock());

        // Khách B vào mua ngay bằng COD -> giữ chỗ hợp lệ chậu cuối cùng (available = 0)
        $fastUser = User::factory()->create();
        $codOrder = $this->place($fastUser, [16 => 1], PaymentMethod::Cod);
        $this->assertSame(OrderStatus::Pending, $codOrder->status);
        $this->assertSame(0, Plant::findOrFail(16)->availableStock());

        // Khách C định đặt tiếp cây #16 -> bị chặn ngay lập tức (không bán lố)
        try {
            $this->place(User::factory()->create(), [16 => 1]);
            $this->fail('Phải chặn đặt hàng khi tồn khả dụng = 0.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('chỉ còn 0', $e->getMessage());
        }

        // 5 phút sau Khách A mới quét thanh toán VNPay -> hệ thống nhận biết hàng vừa hết, tự hủy đơn & tạo khoản hoàn tiền tự động!
        $this->assertSame('00', $this->ipn($unpaidVnpay->payments()->sole()));
        $unpaidVnpay->refresh();
        $this->assertSame(OrderStatus::Cancelled, $unpaidVnpay->status);
        $this->assertSame(PaymentStatus::RefundPending, $unpaidVnpay->payment_status);
        $this->assertSame(1, $unpaidVnpay->refunds()->count());
        $this->artisan('shop:reconcile')->assertSuccessful();
    }

    public function test_supplier_defect_unit_lookup_vietqr_checkout_and_redesigned_coupon_ui(): void
    {
        $kho = User::factory()->warehouse()->create();
        $admin = $this->admin();
        $supplier = Supplier::where('is_active', true)->firstOrFail();
        $purchases = app(PurchaseService::class);

        // 1. Tạo lô nhập chuẩn theo YCN -> quét mã chậu trả về đầy đủ mã lô PN-..., tên NCC và link mở phiếu trả NCC
        $pr = $purchases->createRequest($kho, [1 => ['quantity' => 2, 'estimated_unit_cost' => 120_000]]);
        $purchases->transition($pr, PurchaseRequestStatus::Submitted, $kho);
        $purchases->approve($pr, $admin);
        $purchases->markOrdered($pr->refresh(), $supplier, $kho);
        $gr = $purchases->createReceipt($kho, $supplier, $pr->refresh(), [1 => ['quantity_received' => 2]]);
        $purchases->completeReceipt($gr, $kho);

        $unit = PlantUnit::whereIn('goods_receipt_item_id', $gr->items()->pluck('id'))->firstOrFail();
        $this->actingAs($kho)->getJson(route('admin.units.check', ['code' => $unit->code]))
            ->assertOk()
            ->assertJsonPath('receipt_code', $gr->code)
            ->assertJsonPath('supplier_name', $supplier->name)
            ->assertJsonPath('adjust_url', route('admin.receipt-adjustments.create', $gr));

        $this->actingAs($kho)->get(route('admin.defect-reports.create'))
            ->assertOk()
            ->assertSee('Báo lỗi sản phẩm nhập từ Nhà cung cấp');

        // 2. Thanh toán VietQR hiển thị trên trang Đặt hàng + Admin đổi được STK nhận VietQR trên giao diện quản trị
        $this->actingAs($admin)->put(route('admin.bank-transfer.update'), [
            'bank_name' => 'MBBank',
            'account_no' => '888866669999',
            'account_name' => 'CONG TY GREEN GARDEN',
        ])->assertRedirect(route('admin.bank-transfer.index'))->assertSessionHas('success');

        $customer = User::factory()->create();
        $this->openCheckout($customer, [1 => 1])
            ->assertOk()
            ->assertSee('Chuyển khoản ngân hàng (quét mã VietQR)')
            ->assertSee('888866669999')
            ->assertSee('data-testid="checkout-qr-preview"', false);

        // 3. Giao diện Tạo mã giảm giá mới có khung Xem trước trực tiếp & nút Tự sinh mã
        $this->actingAs($admin)->get(route('admin.coupons.create'))
            ->assertOk()
            ->assertSee('data-testid="coupon-live-preview"', false)
            ->assertSee('id="btn-gen-code"', false);
    }
}
