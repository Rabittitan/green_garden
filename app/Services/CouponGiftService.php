<?php

namespace App\Services;

use App\Enums\CouponScope;
use App\Enums\CouponType;
use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Models\Coupon;
use App\Models\CouponGiftRule;
use App\Models\Order;
use App\Models\User;
use App\Notifications\Account\CouponGifted;
use App\Services\Coupons\GiftTerms;
use App\Support\Format;
use App\Support\Notifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Tặng mã giảm giá vào ví khách: tự động theo luật (CouponGiftRule) hoặc quản trị viên tặng tay.
 * Mã tặng là mã RIÊNG (coupons.owner_user_id): 1 lượt, chỉ chủ ví dùng được, mọi kiểm tra / phân bổ / trả lượt
 * khi hủy đơn đi qua CouponService như mã thường.
 */
class CouponGiftService
{
    /**
     * Chạy định kỳ (lệnh orders:after-return-window, ngay sau khi ghi chi tiêu): tặng mã cho đơn đủ điều kiện mà chưa được tặng.
     * Đơn phải HOÀN THÀNH và đã qua hạn đổi trả (khách trả hàng thì không được quà), hoàn thành sau khi luật được tạo
     * (bật luật mới không tặng ngược cho đơn cũ), và GIÁ TRỊ ĐƠN (Order::NET_GOODS_PAID_SQL: tiền hàng thực trả sau hoàn,
     * không tính ship — cùng con số xét hạng) đạt mức của luật. UNIQUE(gift_rule_id, source_order_id): chạy trùng không tặng 2 lần.
     */
    /**
     * Thêm (rule = null) hoặc sửa luật tặng mã. Mã đã tặng trước đó giữ nguyên; luật mới chỉ áp cho đơn hoàn thành từ lúc tạo.
     *
     * @param  array<string, mixed>  $fields
     */
    public function saveRule(?CouponGiftRule $rule, array $fields, User $by): CouponGiftRule
    {
        return DB::transaction(function () use ($rule, $fields, $by) {
            $rule ??= tap(new CouponGiftRule, fn (CouponGiftRule $r) => $r->created_by = $by->id);
            $rule->fill($fields)->save();

            return $rule;
        }, 3);
    }

    public function issueDueGifts(int $limit = 200): int
    {
        $issued = 0;
        $dueBefore = now()->subDays((int) config('shop.return_window_days'));
        foreach (CouponGiftRule::where('is_active', true)->orderBy('id')->get() as $rule) {
            $orders = Order::with('user')->status(OrderStatus::Completed)
                ->where('completed_at', '<=', $dueBefore)->where('completed_at', '>=', $rule->created_at)
                ->whereRaw(Order::NET_GOODS_PAID_SQL.' >= ?', [$rule->min_order_total])
                ->whereNotExists(fn ($q) => $q->from('coupons')->whereColumn('coupons.source_order_id', 'orders.id')->where('coupons.gift_rule_id', $rule->id))
                ->orderBy('id')->limit($limit)->get();
            foreach ($orders as $order) {
                try {
                    $coupon = DB::transaction(fn () => $this->make($order->user_id, GiftTerms::fromRule($rule), null,
                        ['gift_rule_id' => $rule->id, 'source_order_id' => $order->id]), 3);
                    Notifier::send($order->user, new CouponGifted($coupon, "Cảm ơn bạn đã mua đơn {$order->code}."));
                    $issued++;
                } catch (UniqueConstraintViolationException) {
                    // tiến trình khác vừa tặng cho đơn này: bỏ qua
                }
            }
        }

        return $issued;
    }

    /**
     * Tặng tay 1 mã cho 1 khách (vd xin lỗi giao chậm, chăm sóc khách thân thiết).
     *  - Quản trị viên: không giới hạn (trang khách hàng).
     *  - NV bán hàng (quyền Đơn hàng, từ trang đơn, 30/11): phải ghi lý do; mã giảm tiền / giảm % có mức tối đa
     *    <= shop.gifts.staff_max_value, hạn dùng <= staff_max_valid_days, tối đa staff_monthly_limit mã / tháng (giờ VN).
     *    Khóa dòng users của người tặng trước khi đếm, nên 2 lần tặng cùng lúc không vượt hạn mức.
     *
     * @param  array{name: string, type: string, value: int, max_discount_amount?: int|null, min_order_amount?: int, valid_days: int}  $data
     */
    public function giftManually(User $customer, array $data, User $by, ?string $reason = null, ?Order $order = null): Coupon
    {
        if ($customer->role !== UserRole::Customer) {
            throw new BusinessException('Chỉ tặng mã cho tài khoản khách hàng.');
        }
        $type = CouponType::from($data['type']);
        $value = $type === CouponType::FreeShipping ? 0 : (int) $data['value'];
        $reason = trim((string) $reason);
        if (! $by->isAdmin()) {
            $this->assertStaffMayGift($by, $type, $value, $data, $reason);
        }
        $note = trim(($by->isAdmin() ? 'Quản trị viên' : 'Nhân viên').' '.$by->name.' tặng'.($order ? " (đơn {$order->code})" : '').($reason !== '' ? ': '.$reason : ''));
        $coupon = DB::transaction(function () use ($customer, $data, $by, $type, $value, $note) {
            if (! $by->isAdmin()) {
                User::whereKey($by->id)->lockForUpdate()->firstOrFail();          // khóa người tặng rồi mới đếm hạn mức tháng
                $limit = (int) config('shop.gifts.staff_monthly_limit', 20);
                if ($this->giftedThisMonth($by) >= $limit) {
                    throw new BusinessException("Bạn đã tặng đủ {$limit} mã trong tháng này. Nhờ quản trị viên tặng thêm.");
                }
            }

            $terms = new GiftTerms($data['name'], $type, $value, $data['max_discount_amount'] ?? null,
                (int) ($data['min_order_amount'] ?? 0), (int) $data['valid_days']);

            return $this->make($customer->id, $terms, $by->id, [], mb_substr($note, 0, 1000));
        }, 3);
        Notifier::send($customer, new CouponGifted($coupon, 'GreenGarden gửi tặng bạn một mã giảm giá.'));

        return $coupon;
    }

    /** Số mã nhân viên đã tặng tay trong tháng hiện tại (giờ Việt Nam). */
    public function giftedThisMonth(User $by): int
    {
        $from = now((string) config('shop.display_timezone'))->startOfMonth()->utc();

        return Coupon::withTrashed()->where('created_by', $by->id)->whereNotNull('owner_user_id')->whereNull('gift_rule_id')
            ->where('created_at', '>=', $from)->count();
    }

    /** @param array<string, mixed> $data */
    private function assertStaffMayGift(User $by, CouponType $type, int $value, array $data, string $reason): void
    {
        if (! $by->hasPermission('orders')) {
            throw new BusinessException('Chỉ NV bán hàng (quyền Đơn hàng) hoặc quản trị viên được tặng mã.');
        }
        if ($reason === '') {
            throw new BusinessException('Ghi lý do tặng mã (vd: giao chậm, cây dập nhẹ).');
        }
        $max = (int) config('shop.gifts.staff_max_value', 50000);
        $worth = match ($type) {
            CouponType::Fixed => $value,
            CouponType::Percent => (int) ($data['max_discount_amount'] ?? 0),
            CouponType::FreeShipping => throw new BusinessException('Nhân viên chỉ tặng mã giảm tiền hoặc giảm % (có mức giảm tối đa).'),
        };
        if ($type === CouponType::Percent && $worth < 1) {
            throw new BusinessException('Mã giảm % do nhân viên tặng phải có mức giảm tối đa.');
        }
        if ($worth > $max) {
            throw new BusinessException('Nhân viên tặng tối đa '.Format::money($max).' mỗi mã.');
        }
        $days = (int) config('shop.gifts.staff_max_valid_days', 30);
        if ((int) $data['valid_days'] > $days) {
            throw new BusinessException("Hạn dùng tối đa {$days} ngày cho mã nhân viên tặng.");
        }
    }

    /**
     * Mã riêng trong ví của khách: dùng 1 lần, toàn đơn, cộng dồn với ưu đãi hạng, hết hạn cuối ngày thứ N.
     *
     * @param  array<string, int>  $source  luật tặng + đơn nguồn (tặng tự động)
     */
    private function make(int $ownerId, GiftTerms $terms, ?int $by, array $source = [], ?string $description = null): Coupon
    {
        $coupon = new Coupon([
            'code' => $this->uniqueCode(), 'name' => $terms->name, 'description' => $description, 'type' => $terms->type,
            'value' => $terms->type === CouponType::FreeShipping ? 0 : $terms->value,
            'max_discount_amount' => $terms->type === CouponType::Percent ? $terms->maxDiscount : null, 'min_order_amount' => $terms->minOrder,
            'scope' => CouponScope::Order, 'combinable_with_tier' => true, 'usage_limit' => 1, 'usage_limit_per_user' => 1,
            'starts_at' => now(), 'ends_at' => now()->addDays($terms->validDays)->endOfDay(), 'is_active' => true, 'created_by' => $by,
        ]);
        $coupon->forceFill(['owner_user_id' => $ownerId] + $source)->save();

        return $coupon;
    }

    /** Mã khó đoán, không nhầm ký tự (bỏ 0/O, 1/I/L). */
    private function uniqueCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = 'QUA'.collect(range(1, 8))->map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)])->implode('');
        } while (Coupon::withTrashed()->where('code', $code)->exists());

        return $code;
    }
}
