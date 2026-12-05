<?php

namespace App\Services;

use App\Enums\ActorType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PlantUnitStatus;
use App\Enums\StockMovementType;
use App\Exceptions\BusinessException;
use App\Exceptions\PriceChangedException;
use App\Models\FlashSaleItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\PlantUnit;
use App\Models\PlantUnitEvent;
use App\Models\User;
use App\Notifications\OrderCancelled;
use App\Notifications\OrderCompleted;
use App\Notifications\OrderShipped;
use App\Notifications\ReturnInstructions;
use App\Services\Orders\OrderStateWriter;
use App\Services\Orders\PlaceOrderData;
use App\Services\Pricing\Quote;
use App\Support\Notifier;
use App\Support\UnitCode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Đặt hàng + vòng đời đơn.
 *
 * THỨ TỰ KHÓA (mọi luồng): users -> orders -> plants (id tăng dần) -> flash_sale_items (id tăng dần) -> coupons -> payments.
 * Từng chậu (plant_units) khóa sau orders / plants: giao hàng (orders -> plant_units), nhận hoàn (orders -> plants -> plant_units).
 * Mọi transaction dùng attempts = 3 để tự thử lại khi MySQL báo deadlock.
 * Kết nối chạy READ COMMITTED (config/database.php) nên không có gap lock.
 */
class OrderService
{
    /** Trạng thái còn cho khách sửa ghi chú (shop chưa xác nhận đơn). */
    public const NOTE_EDITABLE = [OrderStatus::PendingPayment, OrderStatus::Pending];

    /** Ghi chú cho shop tối đa (ký tự), khớp luật kiểm tra của form. */
    public const NOTE_MAX = 1000;

    public function __construct(
        private PricingService $pricing,
        private CouponService $coupons,
        private InventoryService $inventory,
        private PaymentService $payments,
        private OrderStateWriter $state,
        private FlashSaleService $flashSales,
        private PlantUnitService $units,
        private DefectReportService $defects,
        private BankTransferAlertService $transferAlerts,
    ) {}

    // ================================================================ ĐẶT HÀNG

    public function place(User $user, PlaceOrderData $data): Order
    {
        if ($data->cart === []) {
            throw new BusinessException('Giỏ hàng đang trống!');
        }
        if (! $data->paymentMethod->isAvailable()) {
            throw new BusinessException('Phương thức thanh toán này hiện không khả dụng.');
        }

        try {
            return DB::transaction(function () use ($user, $data) {
                // 1. Khóa khách: tuần tự hóa các đơn của CÙNG 1 khách (chống bấm đúp, giới hạn đơn chờ, mã đơn đầu)
                $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                // 2. Bấm đúp / F5: token đã có đơn -> trả lại đơn đó
                if ($existing = $this->findByToken($user->id, $data->checkoutToken)) {
                    return $existing;
                }

                // 3. Giới hạn số đơn đang giữ hàng chờ thanh toán
                if ($data->paymentMethod->isPrepaid()) {
                    $pending = Order::where('user_id', $user->id)->status(OrderStatus::PendingPayment)->count();
                    if ($pending >= (int) config('shop.payment.max_pending_orders_per_user')) {
                        throw new BusinessException('Bạn đang có quá nhiều đơn chờ thanh toán. Vui lòng thanh toán hoặc hủy bớt trước khi đặt thêm.');
                    }
                }

                // 4. Khóa cây (id tăng dần) rồi suất flash sale đang chạy; kiểm còn bán + đủ hàng (plants -> flash -> coupons)
                $items = $this->lockCartLines($data->cart);

                // 5. Khóa mã + báo giá THẬT (cùng công thức với trang xem trước)
                $coupon = $data->couponCode !== null && trim($data->couponCode) !== ''
                    ? $this->coupons->find($data->couponCode, lock: true) : null;
                $quote = $this->pricing->quote($user, $items, $coupon, $data->shipping['province']);   // phí ship theo vùng của tỉnh nhận hàng

                // 6. Khách phải đồng ý đúng con số sẽ trả
                if ($data->expectedTotal !== null && $quote->total() !== $data->expectedTotal) {
                    throw new PriceChangedException($quote);
                }

                // 7-11. Ghi đơn, dòng hàng (chưa trừ kho vật lý — chỉ trừ khi đóng gói giao ĐVVC), lượt mã, khoản thu, lịch sử
                $order = $this->createOrderRow($user, $data, $quote);
                $this->writeOrderLines($order, $quote);
                if ($quote->coupon) {
                    $this->coupons->redeem($quote->coupon, $order, $quote->couponBenefit());
                }
                if ($quote->total() > 0) {
                    $this->payments->openCharge($order, $data->clientIp);
                }
                $this->state->record($order, null, $order->status, ActorType::Customer, $user->id);
                $this->transferAlerts->orderPlaced($order, $user);           // chuyển khoản: báo quản trị viên ngay (sau commit)

                return $order;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Lưới an toàn: 2 request cùng token lọt qua (khóa user đã chặn gần như mọi trường hợp)
            if (str_contains($e->getMessage(), 'uq_orders_checkout') && ($existing = $this->findByToken($user->id, $data->checkoutToken))) {
                return $existing;
            }
            throw $e;
        }
    }

    /**
     * Khóa cây trong giỏ theo id tăng dần rồi suất flash sale đang chạy của chúng; kiểm cây còn bán, số lượng, đủ hàng.
     *
     * @param  array<int, int>  $cart  plant_id => số lượng
     * @return list<array{plant: Plant, quantity: int, flash: FlashSaleItem|null}>
     */
    private function lockCartLines(array $cart): array
    {
        $plants = $this->inventory->lockPlants(array_keys($cart));
        $reserved = InventoryService::reservedQuantities($plants->keys()->all());
        $flash = $this->flashSales->activeItems(array_map('intval', array_keys($cart)), lock: true);
        $items = [];
        foreach ($cart as $plantId => $qty) {
            $plant = $plants->get((int) $plantId);
            if (! $plant || ! $plant->is_active || $plant->trashed()) {
                throw new BusinessException('Có cây trong giỏ đã ngừng bán, vui lòng kiểm tra lại giỏ hàng.');
            }
            if ((int) $qty < 1) {
                throw new BusinessException('Số lượng phải lớn hơn 0.');
            }
            $available = max(0, $plant->stock - ($reserved[$plant->id] ?? 0));
            if ($available < (int) $qty) {
                throw new BusinessException("Cây \"{$plant->name}\" chỉ còn {$available} cây trong kho.");
            }
            $items[] = ['plant' => $plant, 'quantity' => (int) $qty, 'flash' => $flash->get((int) $plantId)];
        }

        return $items;
    }

    /** Dòng hàng của đơn mới theo báo giá: ăn suất flash sale, chụp giá / giá vốn tạm tính (KHÔNG trừ kho lúc đặt / thanh toán). */
    private function writeOrderLines(Order $order, Quote $quote): void
    {
        foreach ($quote->lines as $line) {
            if ($line->flashItem) {
                $this->flashSales->consume($line->flashItem, $line->quantity);
            }
            $order->items()->create([
                'plant_id' => $line->plant->id, 'flash_sale_item_id' => $line->flashItem?->id,
                'plant_name' => $line->plant->name, 'plant_sku' => $line->plant->sku,
                'unit_price' => $line->unitPrice, 'quantity' => $line->quantity,
                'member_discount' => $line->memberDiscount, 'coupon_discount' => $line->couponDiscount,
                'unit_cost' => $line->plant->cost_price,
            ]);
        }
    }

    private function findByToken(int $userId, string $token): ?Order
    {
        return Order::where('user_id', $userId)->where('checkout_token', $token)->first();
    }

    private function createOrderRow(User $user, PlaceOrderData $data, Quote $quote): Order
    {
        $prepaid = $data->paymentMethod->isPrepaid() && $quote->total() > 0;
        $status = $prepaid ? OrderStatus::PendingPayment : OrderStatus::Pending;
        $attrs = [
            'user_id' => $user->id, 'checkout_token' => $data->checkoutToken, 'status' => $status,
            'recipient_name' => $data->shipping['recipient_name'], 'phone' => $data->shipping['phone'],
            'province' => $data->shipping['province'], 'district' => $data->shipping['district'],
            'ward' => $data->shipping['ward'], 'address_line' => $data->shipping['address_line'], 'note' => $data->note,
            'membership_tier_id' => $quote->tier->id, 'member_discount_percent' => $quote->memberDiscountPercent,
            'coupon_id' => $quote->coupon?->id, 'coupon_code' => $quote->coupon?->code,
            'subtotal' => $quote->subtotal(), 'member_discount' => $quote->memberDiscount(), 'coupon_discount' => $quote->couponDiscount(),
            'shipping_fee' => $quote->shippingFee, 'shipping_discount' => $quote->shippingDiscount, 'total' => $quote->total(),
            'payment_method' => $data->paymentMethod,
            'payment_status' => PaymentStatus::derive($quote->total(), 0, 0, false),
            'payment_expires_at' => $prepaid ? now()->addMinutes($data->paymentMethod->holdMinutes()) : null,
            'placed_at' => now(),
        ];

        for ($attempt = 1; ; $attempt++) {
            try {
                return Order::create($attrs + ['code' => Order::newCode()]);
            } catch (UniqueConstraintViolationException $e) {
                // Trùng mã đơn ngẫu nhiên -> sinh mã khác (MySQL chỉ rollback câu lệnh lỗi, transaction vẫn tiếp tục)
                if ($attempt >= 5 || ! str_contains($e->getMessage(), 'orders_code_unique')) {
                    throw $e;
                }
            }
        }
    }

    // ================================================================ XỬ LÝ ĐƠN (admin)

    public function confirm(Order $order, User $by): Order
    {
        return $this->locked($order, fn (Order $o) => $this->state->transition($o, OrderStatus::Confirmed, ActorType::Staff, $by->id));
    }

    /**
     * Giao cho đơn vị vận chuyển. $unitCodes = mã các chậu nhân viên quét khi đóng gói: phải đủ số lượng và đúng cây
     * của từng dòng (màn hình giao hàng luôn gửi). null = tự lấy chậu nhập trước (chỉ cho lệnh nội bộ / test).
     *
     * @param  list<string>|null  $unitCodes
     */
    public function ship(Order $order, string $carrier, string $trackingCode, User $by, ?array $unitCodes = null): Order
    {
        if (trim($carrier) === '' || trim($trackingCode) === '') {
            throw new BusinessException('Phải nhập đơn vị vận chuyển và mã vận đơn.');
        }

        return $this->locked($order, function (Order $o) use ($carrier, $trackingCode, $by, $unitCodes) {
            $this->state->transition($o, OrderStatus::Shipping, ActorType::Staff, $by->id, null,
                ['shipping_carrier' => trim($carrier), 'tracking_code' => trim($trackingCode)]);
            $items = $o->items()->orderBy('id')->get();
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());
            $assignedUnits = $this->units->prepareShipUnits($items, $unitCodes);
            foreach ($items->sortBy('plant_id') as $item) {
                $plant = $plants[$item->plant_id];
                $unitCost = $plant->cost_price > 0 ? $plant->cost_price : $item->unit_cost;
                if ($unitCost !== $item->unit_cost) {
                    $item->update(['unit_cost' => $unitCost]);
                }
                $movement = $this->inventory->move($plant, StockMovementType::Sale, -$item->quantity,
                    orderItem: $item, unitCost: $unitCost, note: "Bán đơn {$o->code}", by: $by->id);
                $this->units->commitShippedUnits($assignedUnits[$item->id], $item, $movement->id, $by->id);
            }
            Notifier::send($o->user, new OrderShipped($o));

            return $o;
        });
    }

    /** Giao thành công. COD: shipper đã thu tiền -> charge thành công. */
    public function complete(Order $order, User $by): Order
    {
        return $this->locked($order, function (Order $o) use ($by) {
            if ($o->status !== OrderStatus::Shipping) {                     // Returning -> Completed là "hủy trả hàng", không phải giao thành công
                throw new BusinessException("Đơn {$o->code} không ở trạng thái đang giao.");
            }
            $this->payments->settleCod($o);
            $o = $this->state->transition($o, OrderStatus::Completed, ActorType::Staff, $by->id, null,
                ['completed_at' => now()] + $this->payments->paymentAttributes($o, OrderStatus::Completed));
            Notifier::send($o->user, new OrderCompleted($o));                // COD: mốc thu tiền; mọi đơn: mốc bắt đầu hạn đổi trả

            return $o;
        });
    }

    // ================================================================ HỦY ĐƠN

    /**
     * Khách: khi đơn chờ thanh toán / chờ xác nhận và là đơn của chính họ.
     * Nhân viên: mọi trạng thái trước khi giao.  Hệ thống: chỉ đơn chờ thanh toán đã quá hạn.
     */
    public function cancel(Order $order, ActorType $actor, ?User $by, string $reason): Order
    {
        return $this->locked($order, function (Order $o) use ($actor, $by, $reason) {
            $this->authorizeCancel($o, $actor, $by);

            return $this->cancelLocked($o, $actor, $by?->id, $reason);
        });
    }

    private function authorizeCancel(Order $o, ActorType $actor, ?User $by): void
    {
        $allowed = match ($actor) {
            ActorType::Customer => $by !== null && $by->id === $o->user_id && $o->status->isCustomerCancellable(),
            ActorType::Staff => $by !== null && $by->isBackOffice() && $o->status->canTransitionTo(OrderStatus::Cancelled),
            ActorType::System => $o->isPaymentExpired(),
            ActorType::Gateway => false,
        };
        if (! $allowed) {
            throw new BusinessException("Không thể hủy đơn {$o->code} ở trạng thái \"{$o->status->label()}\".");
        }
    }

    /** Đơn đã khóa (chỉ hủy trước khi giao ĐVVC nên kho chưa bị trừ). Trả suất sale, trả lượt mã, hủy khoản thu chờ, hoàn tiền nếu đã thu. */
    private function cancelLocked(Order $o, ActorType $actor, ?int $by, string $reason): Order
    {
        $items = $o->items()->get();
        $this->inventory->lockPlants($items->pluck('plant_id')->all());
        $this->flashSales->release($o);                                       // trả suất flash sale (khóa sau plants, trước coupons)
        $this->coupons->release($o);
        $this->payments->cancelPendingCharges($o);
        $refundable = $this->payments->refundableAmount($o);
        if ($refundable > 0) {
            $this->payments->createRefund($o, $refundable, $by, "Hủy đơn: {$reason}");
        }

        $this->state->transition($o, OrderStatus::Cancelled, $actor, $by, $reason,
            ['cancel_reason' => mb_substr($reason, 0, 255)] + $this->payments->paymentAttributes($o, OrderStatus::Cancelled));
        Notifier::send($o->user, new OrderCancelled($o));

        return $o;
    }

    /** Hủy các đơn chờ thanh toán đã quá hạn (lệnh chạy mỗi phút). Trả số đơn đã hủy. */
    public function expireOverdue(int $limit = 100): int
    {
        $ids = Order::status(OrderStatus::PendingPayment)
            ->where('payment_expires_at', '<', now()->subMinutes((int) config('shop.payment.expire_grace_minutes')))
            ->orderBy('id')->limit($limit)->pluck('id');

        $count = 0;
        foreach ($ids as $id) {
            try {
                $count += $this->expireIfOverdue(Order::findOrFail($id)) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);                                                   // 1 đơn lỗi không chặn các đơn khác
            }
        }

        return $count;
    }

    /** Kiểm tra hạn NGAY lúc truy cập (không phụ thuộc scheduler). */
    public function expireIfOverdue(Order $order): bool
    {
        if (! $order->isPaymentExpired()) {
            return false;
        }

        return (bool) $this->locked($order, function (Order $o) {
            if (! $o->isPaymentExpired()) {
                return null;                                                  // IPN vừa thanh toán xong
            }

            return $this->cancelLocked($o, ActorType::System, null, 'Hết hạn thanh toán');
        });
    }

    // ================================================================ HOÀN HÀNG

    /** Bắt đầu hoàn: từ đang giao (giao thất bại / khách từ chối) hoặc đơn đã nhận còn trong hạn đổi trả. */
    public function markReturning(Order $order, ActorType $actor, ?User $by, string $reason): Order
    {
        return $this->locked($order, function (Order $o) use ($actor, $by, $reason) {
            $ok = match ($o->status) {
                OrderStatus::Shipping => $actor === ActorType::Staff,
                OrderStatus::Completed => $o->isWithinReturnWindow()
                    && ($actor === ActorType::Staff || ($actor === ActorType::Customer && $by?->id === $o->user_id)),
                default => false,
            };
            if (! $ok) {
                throw new BusinessException("Đơn {$o->code} không thể chuyển sang hoàn hàng (đã quá hạn đổi trả hoặc sai trạng thái).");
            }

            $wasDelivered = $o->status === OrderStatus::Completed;
            $this->state->transition($o, OrderStatus::Returning, $actor, $by?->id, $reason);
            if ($wasDelivered) {                                            // khách đang giữ cây: gửi hướng dẫn gửi trả
                Notifier::send($o->user, new ReturnInstructions($o));
            }

            return $o;
        });
    }

    /** Khách đổi ý không trả nữa (hàng chưa gửi về): đơn đã nhận quay lại "Hoàn thành". Chỉ áp cho đơn đi từ Hoàn thành. */
    public function cancelReturn(Order $order, User $by, string $note): Order
    {
        return $this->locked($order, function (Order $o) use ($by, $note) {
            if ($o->status !== OrderStatus::Returning || $o->completed_at === null) {
                throw new BusinessException("Đơn {$o->code} không có yêu cầu trả hàng nào có thể hủy (đơn giao thất bại phải nhận hàng hoàn về kho).");
            }

            return $this->state->transition($o, OrderStatus::Completed, ActorType::Staff, $by->id, "Hủy yêu cầu trả hàng: {$note}");
        });
    }

    /**
     * Nhận hàng hoàn về kho. Toàn bộ số lượng mỗi dòng phải được khai báo: tốt + hỏng = số đã bán.
     * Hàng tốt nhập lại kho. Hàng HỎNG không xuất hủy ngay (góp ý 30/11, "một cửa xóa chậu"): hệ thống tự lập phiếu báo lỗi
     * loại "Hỏng khi vận chuyển" chờ một quản trị viên khác duyệt; chậu hỏng bị giữ ngoài tồn bán được tới khi phiếu được xử lý.
     * Đã thu tiền -> tạo khoản hoàn ĐỀ XUẤT = toàn bộ phần còn hoàn được (người nhận hàng không nhập tiền, 01/12);
     * quản trị viên xem số chậu tốt / hỏng và chốt số tiền thực chuyển khi xác nhận đã hoàn.
     *
     * Chậu hỏng: $damagedCodes = mã các chậu hỏng nhân viên quét (màn hình nhận hoàn luôn gửi); null = lấy các chậu đầu tiên.
     * Đơn giao trước khi có mã từng chậu: phần chưa có mã được phát mã mới (chậu hỏng mới phát mã vẫn bị giữ chờ duyệt).
     *
     * @param  array<int, array{good:int, damaged:int}>  $quantities  order_item_id => số lượng
     * @param  list<string>|null  $damagedCodes
     */
    public function receiveReturn(Order $order, array $quantities, User $by, ?string $note = null, ?array $damagedCodes = null): Order
    {
        // Chậu hỏng tự vào phiếu báo lỗi đứng tên người nhận, quản trị viên khác người đó duyệt. Shop chỉ có 1 quản trị viên (01/12):
        // quản trị viên tự nhận hàng hoàn có chậu hỏng thì không ai duyệt được -> để NV kho nhận.
        if ($by->isAdmin() && array_sum(array_column($quantities, 'damaged')) > 0) {
            throw new BusinessException('Có chậu hỏng: để NV kho nhận hàng hoàn (phiếu báo lỗi tự lập cần quản trị viên duyệt, người duyệt phải khác người nhận).');
        }

        return $this->locked($order, function (Order $o) use ($quantities, $by, $note, $damagedCodes) {
            if ($o->status !== OrderStatus::Returning) {
                throw new BusinessException("Đơn {$o->code} không ở trạng thái đang hoàn về.");
            }
            $items = $o->items()->get();
            $plants = $this->inventory->lockPlants($items->pluck('plant_id')->all());

            $wanted = $damagedCodes === null ? null : $this->normalizeCodes($damagedCodes);
            /** @var list<PlantUnit> $held chậu hỏng: vào phiếu báo lỗi chờ duyệt */
            $held = [];
            foreach ($items->sortBy('id') as $item) {
                $row = $quantities[$item->id] ?? [];
                $broken = $this->receiveReturnLine($o, $item, $plants[$item->plant_id], (int) ($row['good'] ?? -1), (int) ($row['damaged'] ?? -1), $wanted, $by);
                array_push($held, ...$broken->values()->all());
            }

            if ($wanted !== null) {
                $stray = array_diff($wanted, array_map(fn (PlantUnit $u) => $u->code, $held));
                if ($stray !== []) {
                    throw new BusinessException('Mã '.implode(', ', array_map([UnitCode::class, 'format'], $stray)).' không phải chậu của đơn này.');
                }
            }
            if ($held !== []) {
                $this->defects->holdFromReturn($o, new Collection($held), $by);
            }

            $this->payments->cancelPendingCharges($o);                       // COD chưa thu -> không phải thu nữa
            $this->proposeReturnRefund($o, $items, $by, $note);

            return $this->state->transition($o, OrderStatus::Returned, ActorType::Staff, $by->id, $note,
                $this->payments->paymentAttributes($o, OrderStatus::Returned));
        });
    }

    /**
     * Nhận về 1 dòng đơn (đơn, cây đã khóa): kiểm số tốt + hỏng, chậu TỐT về kho (thiếu mã thì phát mã mới),
     * trả về các chậu HỎNG đã khóa để giữ lại chờ duyệt phiếu báo lỗi (chậu hỏng chưa có mã được phát mã trước).
     *
     * @param  list<string>|null  $wanted  mã chậu hỏng đã quét; null = lấy các chậu đầu tiên
     * @return Collection<int, PlantUnit>
     */
    private function receiveReturnLine(Order $o, OrderItem $item, Plant $plant, int $good, int $damaged, ?array $wanted, User $by): Collection
    {
        if ($good < 0 || $damaged < 0 || $good + $damaged !== $item->quantity) {
            throw new BusinessException("Dòng \"{$item->plant_name}\": số tốt + số hỏng phải bằng {$item->quantity}.");
        }
        $sold = PlantUnit::where('order_item_id', $item->id)->where('status', PlantUnitStatus::Sold->value)
            ->orderBy('id')->lockForUpdate()->get();
        $broken = $wanted === null ? $sold->take($damaged) : $sold->filter(fn (PlantUnit $u) => in_array($u->code, $wanted, true));
        $noCode = $item->quantity - $sold->count();                        // giao trước khi có mã từng chậu
        $brokenNoCode = $damaged - $broken->count();
        if ($brokenNoCode < 0 || $brokenNoCode > $noCode) {
            throw new BusinessException("Dòng \"{$item->plant_name}\": khai {$damaged} chậu hỏng nhưng quét {$broken->count()} mã chậu hỏng của dòng này.");
        }
        if ($good > 0) {                                                  // chỉ chậu TỐT về kho; thiếu mã thì phát mã mới
            $this->inventory->move($plant, StockMovementType::SaleReturn, $good, orderItem: $item, unitCost: $item->unit_cost,
                note: "Hoàn hàng đơn {$o->code}", by: $by->id, units: new Collection($sold->diff($broken)->values()->all()));
        }
        if ($brokenNoCode > 0) {                                          // chậu hỏng chưa có mã: phát mã để giữ lại chờ duyệt
            $back = $this->inventory->move($plant, StockMovementType::SaleReturn, $brokenNoCode, orderItem: $item, unitCost: $item->unit_cost,
                note: "Hoàn hàng đơn {$o->code}: chậu hỏng (phát mã mới, chờ duyệt phiếu lỗi)", by: $by->id, units: new Collection);
            $broken = $broken->merge(PlantUnit::whereIn('id', PlantUnitEvent::where('stock_movement_id', $back->id)->select('plant_unit_id'))
                ->orderBy('id')->lockForUpdate()->get());
        }
        $item->update(['returned_good_qty' => $good, 'returned_damaged_qty' => $damaged]);

        return $broken;
    }

    /**
     * Đơn đã thu tiền: khoản hoàn ĐỀ XUẤT = toàn bộ số còn hoàn được. Người nhận hàng (NV kho) không quyết tiền (01/12):
     * quản trị viên xem số chậu tốt / hỏng trong ghi chú rồi chốt số tiền thực chuyển ở bước xác nhận hoàn tiền.
     *
     * @param  Collection<int, OrderItem>  $items
     */
    private function proposeReturnRefund(Order $o, Collection $items, User $by, ?string $note): void
    {
        $refundable = $this->payments->refundableAmount($o);
        if ($refundable <= 0) {
            return;
        }
        $good = (int) $items->sum('returned_good_qty');
        $damaged = (int) $items->sum('returned_damaged_qty');
        $this->payments->createRefund($o, $refundable, $by->id,
            "Hoàn hàng: nhận về {$good} chậu tốt, {$damaged} chậu hỏng. Đề xuất hoàn toàn bộ, quản trị viên chốt số tiền khi chuyển"
            .($note ? ". Ghi chú kho: {$note}" : ''));
    }

    // ================================================================ GHI CHÚ CỦA KHÁCH

    /**
     * Khách thêm / sửa ghi chú cho shop (giờ giao, lời nhắn...). Chỉ khi shop CHƯA xác nhận đơn
     * (chờ thanh toán / chờ xác nhận): sau đó shop đã soạn hàng theo ghi chú cũ, đổi nữa dễ bị bỏ sót.
     * Không đụng tiền, kho hay trạng thái. Khóa dòng đơn: không ghi đè lẫn nhau với lúc shop xác nhận.
     */
    public function updateNote(Order $order, User $by, ?string $note): Order
    {
        return $this->locked($order, function (Order $o) use ($by, $note) {
            if ($o->user_id !== $by->id) {
                throw new BusinessException('Bạn chỉ sửa được ghi chú đơn của mình.');
            }
            if (! in_array($o->status, self::NOTE_EDITABLE, true)) {
                throw new BusinessException('Shop đã xác nhận đơn nên không sửa ghi chú được nữa. Vui lòng liên hệ shop nếu cần thay đổi.');
            }
            $note = trim((string) $note);
            if (mb_strlen($note) > self::NOTE_MAX) {
                throw new BusinessException('Ghi chú tối đa '.self::NOTE_MAX.' ký tự.');
            }
            $o->update(['note' => $note === '' ? null : $note]);

            return $o;
        });
    }

    // ================================================================ tiện ích

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function normalizeCodes(array $codes): array
    {
        return array_map(fn ($c) => UnitCode::normalize((string) $c) ?? throw new BusinessException("\"{$c}\" không phải mã chậu hợp lệ."), $codes);
    }

    /** Chạy $fn với đơn đã khóa dòng (đọc lại trong transaction: chặn bấm đúp / 2 admin cùng thao tác). */
    private function locked(Order $order, callable $fn): mixed
    {
        return DB::transaction(function () use ($order, $fn) {
            return $fn(Order::whereKey($order->id)->lockForUpdate()->firstOrFail());
        }, 3);
    }
}
