<?php

namespace Tests\Concerns;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseRequestStatus;
use App\Models\GoodsReceipt;
use App\Models\MembershipTier;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\PurchaseRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Services\DocumentCodeService;
use App\Services\Orders\PlaceOrderData;
use App\Services\OrderService;
use App\Services\Payments\PaymentGateway;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait BuildsOrders
{
    protected function customer(): User
    {
        return User::where('email', 'khach@greenlife.test')->firstOrFail();
    }

    protected function admin(): User
    {
        return User::where('email', 'admin@greenlife.test')->firstOrFail();
    }

    /** NV kho dùng chung trong 1 test (01/12: kiểm kê, phiếu báo lỗi, phiếu điều chỉnh, phiếu nhập lẻ, nhận hàng hoàn có chậu hỏng do NV kho làm). */
    protected function kho(): User
    {
        return User::where('email', 'kho-test@greenlife.test')->first()
            ?? User::factory()->warehouse()->create(['email' => 'kho-test@greenlife.test', 'name' => 'NV kho test']);
    }

    protected function withTier(User $user, string $code): User
    {
        $user->forceFill(['membership_tier_id' => MembershipTier::where('code', $code)->value('id')])->save();

        return $user->refresh();
    }

    protected function shipping(): array
    {
        // Địa giới từ 01/07/2025: Tỉnh -> Phường (district = tên tỉnh, server tự ghi)
        return ['recipient_name' => 'Nguyễn Văn Khách', 'phone' => '0900000002', 'province' => 'Thành phố Hồ Chí Minh',
            'district' => 'Thành phố Hồ Chí Minh', 'ward' => 'Phường Sài Gòn', 'address_line' => '12 Nguyễn Huệ'];
    }

    /** @param array<int,int> $cart */
    protected function place(?User $user = null, array $cart = [1 => 1], PaymentMethod $method = PaymentMethod::Cod,
        ?string $coupon = null, ?string $token = null, ?int $expectedTotal = null): Order
    {
        return app(OrderService::class)->place($user ?? $this->customer(), new PlaceOrderData(
            cart: $cart, shipping: $this->shipping(), paymentMethod: $method, checkoutToken: $token ?? (string) Str::uuid(),
            couponCode: $coupon, expectedTotal: $expectedTotal, note: null, clientIp: '127.0.0.1',
        ))->refresh();
    }

    /** Gửi IPN đã ký đúng (trừ khi $tamper) cho 1 charge. */
    protected function ipn(Payment $payment, bool $success = true, ?int $amount = null, bool $tamper = false): string
    {
        $params = [
            'vnp_TmnCode' => 'FAKE', 'vnp_TxnRef' => $payment->txn_ref, 'vnp_Amount' => (string) (($amount ?? $payment->amount) * 100),
            'vnp_ResponseCode' => $success ? '00' : '24', 'vnp_TransactionStatus' => $success ? '00' : '02',
            'vnp_TransactionNo' => (string) random_int(10000000, 99999999), 'vnp_BankCode' => 'NCB',
        ];
        parse_str(app(PaymentGateway::class)->sign($params), $query);
        if ($tamper) {
            $query['vnp_Amount'] = '100';
        }

        return app(PaymentService::class)->handleCallback($query, '127.0.0.1');
    }

    /**
     * Yêu cầu nhập đã "Đặt hàng nhà cung cấp", sẵn để lập phiếu nhập: NV kho lập (có giá) -> gửi duyệt -> quản trị viên duyệt
     * -> đặt NCC. Từ 02/12 đây là đường duy nhất để hàng vào kho (không còn phiếu nhập lẻ).
     *
     * @param  array<int, array{0: int, 1: int}>  $lines  plant_id => [số lượng, giá nhập]
     */
    protected function orderedRequest(array $lines, ?Supplier $supplier = null, ?User $by = null): PurchaseRequest
    {
        $by ??= $this->kho();
        $purchases = app(PurchaseService::class);
        $pr = $purchases->createRequest($by, array_map(fn (array $l) => ['quantity' => $l[0], 'estimated_unit_cost' => $l[1]], $lines));
        $purchases->transition($pr, PurchaseRequestStatus::Submitted, $by);
        $purchases->approve($pr, $this->admin());
        $purchases->markOrdered($pr->refresh(), $supplier ?? Supplier::where('code', 'NCC-001')->firstOrFail(), $by);

        return $pr->refresh();
    }

    /**
     * Hàng về theo yêu cầu nhập: lập phiếu nhập cho đủ số đã đặt, $complete = true thì bấm "Nhập kho" luôn (chậu được phát mã).
     *
     * @param  array<int, array{0: int, 1: int}>  $lines  plant_id => [số lượng, giá nhập]
     */
    protected function receiveGoods(array $lines, ?Supplier $supplier = null, ?User $by = null, bool $complete = true, ?string $invoiceNo = null): GoodsReceipt
    {
        $by ??= $this->kho();
        $purchases = app(PurchaseService::class);
        $receipt = $purchases->createReceipt($by, $this->orderedRequest($lines, $supplier, $by),
            array_map(fn (array $l) => ['quantity_received' => $l[0]], $lines), $invoiceNo);
        if ($complete) {
            $purchases->completeReceipt($receipt, $by);
        }

        return $receipt->refresh();
    }

    /**
     * Phiếu nhập lẻ NHÁP lập trước 02/12 (không theo yêu cầu nhập): dữ liệu cũ vẫn có trong DB, nay không lập mới được nữa
     * nên test dựng thẳng bằng model. Quản trị viên khác người lập vẫn nhập kho được, hoặc hủy.
     *
     * @param  array<int, array{0: int, 1: int}>  $lines  plant_id => [số lượng, giá nhập]
     */
    protected function legacyAdHocDraft(User $by, Supplier $supplier, array $lines): GoodsReceipt
    {
        $receipt = GoodsReceipt::create(['code' => app(DocumentCodeService::class)->next('PN', 'goods_receipts'), 'supplier_id' => $supplier->id,
            'status' => GoodsReceiptStatus::Draft, 'received_by' => $by->id]);
        foreach ($lines as $plantId => [$qty, $cost]) {
            $receipt->items()->create(['plant_id' => $plantId, 'quantity_received' => $qty, 'unit_cost' => $cost]);
        }
        $receipt->update(['total_cost' => array_sum(array_map(fn (array $l) => $l[0] * $l[1], $lines))]);

        return $receipt->refresh();
    }

    protected function stock(int $plantId): int
    {
        return Plant::withTrashed()->findOrFail($plantId)->stock;
    }

    /**
     * Mã các chậu "trong kho" đủ cho mọi dòng của đơn (như nhân viên quét khi đóng gói), chậu nhập trước lấy trước.
     *
     * @return list<string>
     */
    protected function packCodes(Order $order): array
    {
        $codes = [];
        foreach ($order->items()->get() as $item) {
            array_push($codes, ...PlantUnit::where('plant_id', $item->plant_id)->where('status', 'in_stock')
                ->whereNotIn('code', $codes)->orderBy('id')->limit($item->quantity)->pluck('code')->all());
        }

        return $codes;
    }

    /** Bất biến kho: plants.stock = SUM(stock_movements), và số chậu trên kệ khớp tồn, cho mọi cây. */
    protected function assertLedgerConsistent(): void
    {
        $drift = DB::table('plants as p')
            ->whereRaw('p.stock <> (SELECT COALESCE(SUM(quantity),0) FROM stock_movements s WHERE s.plant_id = p.id)')
            ->pluck('id')->all();
        $this->assertSame([], $drift, 'plants.stock lệch sổ kho');
        // Từng chậu: chậu trên kệ = tồn + số đã đặt chưa giao (shop:reconcile #10)
        $units = DB::table('plants as p')->whereRaw("(SELECT COUNT(*) FROM plant_units u WHERE u.plant_id = p.id AND u.status = 'in_stock')
            <> p.stock + (SELECT COALESCE(SUM(i.quantity),0) FROM order_items i JOIN orders o ON o.id = i.order_id
            WHERE i.plant_id = p.id AND o.status IN ('pending_payment','pending','confirmed'))")->pluck('id')->all();
        $this->assertSame([], $units, 'số chậu trong kho lệch tồn');
    }
}
