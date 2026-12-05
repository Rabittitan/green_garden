<?php

namespace Tests\Feature\Regression;

use App\Enums\FlashSaleStatus;
use App\Enums\PaymentMethod;
use App\Enums\PlantUnitStatus;
use App\Enums\PurchaseRequestStatus as PR;
use App\Enums\ReviewStatus;
use App\Exceptions\BusinessException;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\PlantReview;
use App\Models\PlantUnit;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DefectReportService;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\ReceiptAdjustmentService;
use App\Services\StaffNoticeService;
use App\Services\WorkQueueService;
use App\Support\VietQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Kiểm thử hồi quy đợt rà soát toàn diện UI -> Backend & Chồng chéo nghiệp vụ (04/12):
 *  1. Hiển thị bảng chậu / bảng giá trên trang Điều chỉnh nhập & ẩn nút lập điều chỉnh khi đã có phiếu chờ duyệt (lỗi BackedEnum trên Collection).
 *  2. Ẩn liên kết chéo vai trò tránh văng 403; siết middleware nhóm quyền cho route kiểm/in tem chậu & giao việc Đơn hàng.
 *  3. Khớp nối 1–1 bộ lọc giữa Việc cần làm (WorkQueueService) và các trang danh sách đích.
 *  4. Phân vai Yêu cầu nhập & Phiếu nhập kho đồng bộ nguyên tắc 1 Quản trị viên chỉ duyệt; Phiếu nhập lẻ nháp được trừ vào gợi ý tồn thấp.
 *  5. Báo cáo hàng lỗi tổng hợp Chất lượng giao hàng NCC qua cả 3 cửa; bỏ nút Xóa đánh giá quản trị; khóa nhân viên không treo việc đã giao.
 */
class UiAndWorkflowOverlap0412Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_receipt_adjustment_show_renders_enum_collections_and_hides_duplicate_button(): void
    {
        $purchases = app(PurchaseService::class);
        $adjustments = app(ReceiptAdjustmentService::class);
        $kho = $this->kho();
        $supplier = Supplier::where('code', 'NCC-001')->firstOrFail();

        $receipt = $purchases->createReceipt($kho, $supplier, null, [1 => ['quantity_received' => 4, 'unit_cost' => 100000]]);
        $purchases->completeReceipt($receipt, $this->admin());
        $line = $receipt->items()->sole();
        [$potReturn, $potExcess] = PlantUnit::where('goods_receipt_item_id', $line->id)
            ->where('status', PlantUnitStatus::InStock->value)->orderBy('id')->take(2)->pluck('code')->all();

        $adj = $adjustments->create($kho, $receipt->refresh(), [
            $potReturn => ['kind' => 'return', 'note' => 'Úng rễ'],
            $potExcess => ['kind' => 'excess', 'note' => 'Ghi dư'],
        ], [$line->id => 90000], null, 'Trả 1 chậu úng, bớt 1 ghi thừa, sửa giá HĐ');

        // Trên trang phiếu nhập: đang có phiếu điều chỉnh chờ duyệt -> nút "Lập phiếu điều chỉnh" phải ẩn
        $this->actingAs($kho)->get(route('admin.goods-receipts.show', $receipt))
            ->assertOk()
            ->assertDontSee(route('admin.receipt-adjustments.create', $receipt), false);

        // Trang chi tiết phiếu điều chỉnh: thấy đủ bảng chậu (adjust-pots), bảng sửa giá (adjust-price-lines) và tóm tắt ở khung duyệt
        $this->actingAs($this->admin())->get(route('admin.receipt-adjustments.show', $adj))
            ->assertOk()
            ->assertSee('data-testid="adjust-pots"', false)
            ->assertSee('data-testid="adjust-price-lines"', false)
            ->assertSeeText('Trừ kho 1 chậu trả NCC')
            ->assertSeeText('Hủy mã 1 chậu ghi thừa')
            ->assertSeeText('Sửa giá nhập 1 dòng');
    }

    public function test_cross_role_links_are_guarded_and_label_routes_enforce_warehouse_permissions(): void
    {
        $orders = app(OrderService::class);
        $order = $orders->confirm($this->place(cart: [1 => 1]), $this->admin());
        $pot = PlantUnit::where('plant_id', 1)->where('status', 'in_stock')->orderBy('id')->firstOrFail();
        $orders->ship($order->refresh(), 'GHN', 'GHN-99', $this->kho(), [$pot->code]);

        // NV bán hàng chỉ có quyền orders: thấy mã chậu trên đơn nhưng không gắn link sang admin.units.index (403)
        $salesOrders = User::factory()->staff()->create(['permissions' => ['orders']]);
        $this->actingAs($salesOrders)->get(route('admin.orders.show', $order))
            ->assertOk()
            ->assertSeeText($pot->displayCode())
            ->assertDontSee(route('admin.units.index', ['ma' => $pot->code]), false);

        // NV bán hàng chỉ có quyền catalog: không gắn link Sổ kho sang admin.inventory.show
        $catalogOnly = User::factory()->staff()->create(['permissions' => ['catalog']]);
        $this->actingAs($catalogOnly)->get(route('admin.plants.index'))
            ->assertOk()
            ->assertDontSee(route('admin.inventory.show', 1), false);
        $this->get(route('admin.plants.edit', 1))
            ->assertOk()
            ->assertDontSee(route('admin.inventory.show', 1), false);

        // NV bán hàng chỉ có quyền reports: xem Báo cáo hàng lỗi không thấy link "Xem phiếu" sang admin.defect-reports.index
        $freePot = PlantUnit::where('plant_id', 1)->where('status', 'in_stock')->orderBy('id')->firstOrFail();
        app(DefectReportService::class)->create($this->kho(), [$freePot->code => ['type' => 'dead']], null);
        $reportsOnly = User::factory()->staff()->create(['permissions' => ['reports']]);
        $this->actingAs($reportsOnly)->get(route('admin.defects.report'))
            ->assertOk()
            ->assertDontSee(route('admin.defect-reports.index'), false);

        // Nhân viên chỉ có quyền content (Tin tức) không gọi được route kiểm mã / in tem / đánh dấu đã in tem
        $contentOnly = User::factory()->staff()->create(['permissions' => ['content']]);
        $this->actingAs($contentOnly)->getJson(route('admin.units.check', ['code' => $pot->code]))->assertForbidden();
        $this->actingAs($contentOnly)->get(route('admin.units.labels', ['unprinted' => 1]))->assertNoAccess('admin.tasks');
        $this->actingAs($contentOnly)->post(route('admin.units.labels-printed'), ['ids' => (string) $pot->id])->assertNoAccess('admin.tasks');

        // Giao việc loại "order" cho tất cả nhân viên: chỉ giao cho người có quyền orders hoặc fulfillment, không giao cho contentOnly
        $notice = app(StaffNoticeService::class)->assign($this->admin(), [
            'audience' => 'all', 'category' => 'order', 'title' => 'Rà đơn tồn cuối ngày',
        ]);
        $recipientIds = $notice->recipients()->pluck('user_id')->all();
        $this->assertContains($salesOrders->id, $recipientIds);
        $this->assertNotContains($contentOnly->id, $recipientIds);
    }

    public function test_free_shipping_coupon_form_and_old_input_preservation(): void
    {
        $this->actingAs($this->admin())
            ->post(route('admin.coupons.store'), [
                'code' => 'FREESHIP0412', 'name' => 'Miễn ship 0đ', 'type' => 'free_shipping',
                'value' => '', 'min_order_amount' => 100000, 'scope' => 'order', 'usage_limit_per_user' => 1, 'is_active' => 1,
            ])
            ->assertRedirect(route('admin.coupons.index'));
        $coupon = Coupon::where('code', 'FREESHIP0412')->sole();
        $this->assertSame(0, $coupon->value);

        // Admin mở trang sửa Flash sale bị chặn ngay từ đầu thay vì nhập xong mới báo lỗi
        $staff = User::factory()->staff()->create(['permissions' => ['flash_sales']]);
        $sale = new FlashSale(['name' => 'Sale thử', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(5)]);
        $sale->forceFill(['created_by' => $staff->id, 'status' => FlashSaleStatus::Draft->value])->save();
        $this->actingAs($this->admin())->get(route('admin.flash-sales.edit', $sale))
            ->assertRedirect(route('admin.flash-sales.show', $sale))
            ->assertSessionHas('error');

        // Bỏ chọn hết quyền nhân viên nhưng mật khẩu lỗi -> không tự tick lại quyền cũ
        $emp = User::factory()->staff()->create(['permissions' => ['orders', 'reviews']]);
        $resp = $this->from(route('admin.staff.edit', $emp))
            ->put(route('admin.staff.update', $emp), ['name' => $emp->name, 'role' => 'staff', 'password' => 'ngan', 'password_confirmation' => 'ngan'])
            ->assertRedirect(route('admin.staff.edit', $emp));
        $this->followRedirects($resp)->assertDontSee('value="orders" id="perm-staff-orders" checked', false);
    }

    public function test_work_queue_urls_match_destination_filters(): void
    {
        $purchases = app(PurchaseService::class);
        $kho = $this->kho();
        $supplier = Supplier::where('code', 'NCC-001')->firstOrFail();

        // 1. Yêu cầu nhập nhận một phần -> mục pr_receive (?status=cho-hang) phải hiện đúng yêu cầu đó
        $pr = $purchases->createRequest($kho, [1 => ['quantity' => 5, 'estimated_unit_cost' => 100000]]);
        $purchases->transition($pr, PR::Submitted, $kho);
        $purchases->approve($pr, $this->admin());
        $purchases->markOrdered($pr->refresh(), $supplier, $kho);
        $r1 = $purchases->createReceipt($kho, $supplier, $pr->refresh(), [1 => ['quantity_received' => 2, 'unit_cost' => 100000]]);
        $purchases->completeReceipt($r1, $kho);
        $this->assertSame(PR::PartiallyReceived, $pr->refresh()->status);

        $this->actingAs($kho)->get(route('admin.purchase-requests.index', ['status' => 'cho-hang']))
            ->assertOk()->assertSeeText($pr->code);

        // 2. Tách lọc phiếu nhập nháp lẻ (?loai=le) và nháp theo YCN (?loai=yeu-cau)
        $adhocDraft = $purchases->createReceipt($kho, $supplier, null, [3 => ['quantity_received' => 2, 'unit_cost' => 60000]]);
        $prDraft = $purchases->createReceipt($kho, $supplier, $pr->refresh(), [1 => ['quantity_received' => 1, 'unit_cost' => 100000]]);

        $this->actingAs($this->admin())->get(route('admin.goods-receipts.index', ['status' => 'draft', 'loai' => 'le']))
            ->assertOk()->assertSeeText($adhocDraft->code)->assertDontSeeText($prDraft->code);
        $this->actingAs($kho)->get(route('admin.goods-receipts.index', ['status' => 'draft', 'loai' => 'yeu-cau']))
            ->assertOk()->assertSeeText($prDraft->code)->assertDontSeeText($adhocDraft->code);

        // 3. Lọc đánh giá 1-2 sao chưa trả lời (?status=approved&loc=sao-thap) không bị lẫn đánh giá 5 sao
        $orders = app(OrderService::class);
        $o1 = $orders->confirm($this->place(cart: [1 => 1, 3 => 1]), $this->admin());
        $orders->ship($o1, 'GHN', 'R-1', $this->admin());
        $orders->complete($o1->refresh(), $this->admin());
        $items = $o1->items()->orderBy('plant_id')->get();
        $fiveStar = new PlantReview(['plant_id' => $items[0]->plant_id, 'user_id' => $this->customer()->id, 'order_item_id' => $items[0]->id, 'rating' => 5, 'content' => 'Rất ưng ý 5 sao']);
        $fiveStar->forceFill(['status' => ReviewStatus::Approved->value])->save();
        $oneStar = new PlantReview(['plant_id' => $items[1]->plant_id, 'user_id' => $this->customer()->id, 'order_item_id' => $items[1]->id, 'rating' => 1, 'content' => 'Cây héo 1 sao']);
        $oneStar->forceFill(['status' => ReviewStatus::Approved->value])->save();

        $this->actingAs($this->admin())->get(route('admin.reviews.index', ['status' => 'approved', 'loc' => 'sao-thap']))
            ->assertOk()->assertSeeText('Cây héo 1 sao')->assertDontSeeText('Rất ưng ý 5 sao');

        // 4. Lọc trạng thái phiếu kiểm kê & flash sale
        $sc = new StockCount(['code' => 'KK-0412-01']);
        $sc->forceFill(['created_by' => $kho->id, 'status' => 'draft'])->save();
        $this->actingAs($this->admin())->get(route('admin.stock-counts.index', ['status' => 'draft']))->assertOk()->assertSeeText($sc->code);
        $this->get(route('admin.stock-counts.index', ['status' => 'completed']))->assertOk()->assertDontSeeText($sc->code);
    }

    public function test_purchasing_strict_role_separation_and_adhoc_draft_covers_low_stock(): void
    {
        $purchases = app(PurchaseService::class);
        $kho = $this->kho();
        $admin = $this->admin();
        $supplier = Supplier::where('code', 'NCC-001')->firstOrFail();

        $pr = $purchases->createRequest($kho, [1 => ['quantity' => 5, 'estimated_unit_cost' => 100000]]);

        // Admin bị chặn sửa nháp và gửi duyệt hộ (tránh sửa số lượng rồi tự duyệt)
        $this->actingAs($admin)->get(route('admin.purchase-requests.edit', $pr))
            ->assertRedirect(route('admin.purchase-requests.show', $pr))->assertSessionHas('error');
        $this->expectBusiness(fn () => $purchases->updateDraft($pr, [1 => ['quantity' => 99, 'estimated_unit_cost' => 1000]], [], $admin), 'chỉ duyệt');
        $this->expectBusiness(fn () => $purchases->transition($pr, PR::Submitted, $admin), 'chỉ duyệt');

        // NV kho gửi duyệt -> Admin duyệt -> Admin bị chặn Đặt NCC & Lập phiếu nhập theo YCN
        $purchases->transition($pr, PR::Submitted, $kho);
        $purchases->approve($pr->refresh(), $admin);
        $this->expectBusiness(fn () => $purchases->markOrdered($pr->refresh(), $supplier, $admin), 'NV kho');

        $purchases->markOrdered($pr->refresh(), $supplier, $kho);
        $this->actingAs($admin)->get(route('admin.goods-receipts.create', ['purchase_request' => $pr->id]))
            ->assertRedirect(route('admin.purchase-requests.show', $pr))->assertSessionHas('error');
        $this->expectBusiness(fn () => $purchases->createReceipt($admin, $supplier, $pr->refresh(), [1 => ['quantity_received' => 5, 'unit_cost' => 100000]]), 'NV kho');

        $gr = $purchases->createReceipt($kho, $supplier, $pr->refresh(), [1 => ['quantity_received' => 5, 'unit_cost' => 100000]]);
        $this->expectBusiness(fn () => $purchases->completeReceipt($gr, $admin), 'NV kho');
        $purchases->completeReceipt($gr, $kho);

        // Cây #16 đang dưới ngưỡng (tồn 1 <= ngưỡng 5, mục tiêu 15 -> thiếu 14): đã có Phiếu nhập lẻ nháp 14 chậu thì không gợi ý lập YCN trùng
        $adhoc = $purchases->createReceipt($kho, $supplier, null, [16 => ['quantity_received' => 14, 'unit_cost' => 500000]]);
        $queue = collect(app(WorkQueueService::class)->items($kho))->keyBy('key');
        $this->assertSame(0, $queue['low_no_request']->count);
        $this->expectBusiness(fn () => $purchases->draftFromLowStock($kho), $adhoc->code);
        $this->assertLedgerConsistent();
    }

    public function test_supplier_quality_combines_three_doors_and_review_delete_removed_and_locked_staff_assignments_clear(): void
    {
        // 1. Không còn route DELETE đánh giá phía quản trị; giao diện chỉ còn Từ chối (có lý do)
        $this->assertFalse(Route::has('admin.reviews.destroy'));

        // 2. Báo cáo hàng lỗi tổng hợp đủ 3 luồng lỗi theo NCC mà không làm lệch KPI xuất hủy của shop
        $purchases = app(PurchaseService::class);
        $adjustments = app(ReceiptAdjustmentService::class);
        $defects = app(DefectReportService::class);
        $kho = $this->kho();
        $supplier = Supplier::where('code', 'NCC-002')->firstOrFail();

        $receipt = $purchases->createReceipt($kho, $supplier, null, [
            5 => ['quantity_received' => 5, 'quantity_rejected' => 3, 'unit_cost' => 50000],
        ]);
        $purchases->completeReceipt($receipt, $this->admin());
        $pots = PlantUnit::where('goods_receipt_item_id', $receipt->items()->sole()->id)->orderBy('id')->pluck('code')->all();

        // Cửa 2: trả lại NCC 2 chậu
        $adj = $adjustments->create($kho, $receipt->refresh(), [
            $pots[0] => ['kind' => 'return'], $pots[1] => ['kind' => 'return'],
        ], [], null, 'Trả 2 chậu dập lá');
        $adjustments->approve($adj, $this->admin());

        // Cửa 3: xuất hủy tại shop 1 chậu lỗi từ NCC
        $dr = $defects->create($kho, [$pots[2] => ['type' => 'supplier']], null);
        $defects->approve($dr, $this->admin());

        $resp = $this->actingAs($this->admin())->get(route('admin.defects.report'))
            ->assertOk()->assertSee('data-testid="supplier-quality"', false);
        $summary = $resp->viewData('summary');
        $this->assertSame(1, $summary['qty']);                                  // KPI thiệt hại shop chỉ tính 1 chậu xuất hủy
        $row = collect($summary['supplierQuality'])->firstWhere('name', $supplier->name);
        $this->assertNotNull($row);
        $this->assertSame([3, 2, 100000, 1, 6], [$row['rejected'], $row['returned'], $row['return_amount'], $row['written_off'], $row['total']]);

        // 3. Khóa tài khoản nhân viên đang nhận việc chưa xong -> không còn kẹt trong assigned_open
        $leaver = User::factory()->warehouse()->create(['permissions' => ['inventory']]);
        $notice = app(StaffNoticeService::class)->assign($this->admin(), [
            'audience' => 'user', 'user_id' => $leaver->id, 'category' => 'stock_count', 'title' => 'Kiểm kê cuối kỳ',
        ]);
        $leaver->forceFill(['is_active' => false])->save();
        request()->attributes->remove('work_queue.counts.'.$this->admin()->id);
        $adminQueue = collect(app(WorkQueueService::class)->items($this->admin()))->keyBy('key');
        $this->assertSame(0, $adminQueue['assigned_open']->count);
        $this->get(route('admin.assignments.show', $notice))->assertOk()->assertSeeText('Đã khóa TK');
        $this->assertLedgerConsistent();
    }

    public function test_vnpay_order_and_gateway_render_emvco_qr_with_order_code_as_ndck(): void
    {
        config(['shop.bank_transfer.bank_name' => 'MBBank', 'shop.bank_transfer.account_no' => '0987654321']);
        $order = $this->place(method: PaymentMethod::Vnpay);
        $qr = VietQr::payload($order->total, $order->code);

        $this->assertStringStartsWith('00020101021238', $qr);
        $this->assertStringContainsString('A000000727', $qr);
        $this->assertStringContainsString('970422', $qr);                       // BIN MBBank
        $this->assertStringContainsString('0987654321', $qr);
        $this->assertStringContainsString('08'.str_pad((string) strlen($order->code), 2, '0', STR_PAD_LEFT).$order->code, $qr);
        $this->assertSame(VietQr::crc16(substr($qr, 0, -4)), substr($qr, -4));

        // Trang chi tiết đơn hàng của khách hiện khung mã QR kèm NDCK = mã đơn hàng
        $this->actingAs($this->customer())->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('data-testid="order-payment-qr"', false)
            ->assertSee('data-payment-qr="'.$qr.'"', false)
            ->assertSee('<span class="gg-pay-ndck" data-testid="payment-ndck">'.$order->code.'</span>', false)
            ->assertSee('js/payment-qr.js');

        // Cổng thanh toán VNPay (giả lập dev) cũng gửi vnp_OrderInfo = mã đơn hàng và hiện khung VNPAY-QR + NDCK
        $gatewayUrl = $this->post(route('orders.pay', $order))->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('vnp_OrderInfo='.urlencode($order->code), (string) $gatewayUrl);
        $this->get((string) $gatewayUrl)
            ->assertOk()
            ->assertSee('data-testid="vnpay-qr-checkout"', false)
            ->assertSee('data-payment-qr="'.$qr.'"', false)
            ->assertSee('<span class="gg-pay-ndck" data-testid="vnpay-ndck">'.$order->code.'</span>', false);
    }

    private function expectBusiness(callable $fn, string $expectedSubstring): void
    {
        try {
            $fn();
            $this->fail("Phải ném BusinessException chứa '{$expectedSubstring}'.");
        } catch (BusinessException $e) {
            $this->assertStringContainsString($expectedSubstring, $e->getMessage());
        }
    }
}
