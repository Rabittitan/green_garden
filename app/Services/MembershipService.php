<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\TierChangeReason;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Models\MembershipTier;
use App\Models\MembershipTierHistory;
use App\Models\Order;
use App\Models\User;
use App\Notifications\TierUpgraded;
use App\Support\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * Hạng thành viên CỐ ĐỊNH theo tổng chi tiêu trọn đời.
 *
 *  lifetime_spend = Σ max(0, paid_amount − refunded_amount − (shipping_fee − shipping_discount))
 *                   trên các đơn đã CHỐT chi tiêu (spend_recorded_at NOT NULL).
 *  Đơn được chốt khi đã hoàn thành VÀ qua hạn đổi trả -> không thể "mua để lên hạng rồi trả hàng".
 *  Hạng chỉ tự động đi LÊN; chỉ admin hạ được (có lịch sử, có người chịu trách nhiệm).
 *
 * Thứ tự khóa: users -> orders (giống đặt hàng). Mọi hàm chạy transaction RIÊNG,
 * không gọi lồng trong transaction của đơn hàng.
 */
class MembershipService
{
    /** Chốt chi tiêu cho các đơn đã qua hạn đổi trả. Trả số đơn đã chốt. */
    public function recordDueSpend(int $limit = 200): int
    {
        $due = Order::status(OrderStatus::Completed)
            ->whereNull('spend_recorded_at')
            ->where('completed_at', '<=', now()->subDays((int) config('shop.return_window_days')))
            ->orderBy('id')->limit($limit)->get(['id', 'user_id']);

        $count = 0;
        foreach ($due as $row) {
            try {                                                           // mỗi đơn độc lập: 1 đơn lỗi không chặn cả lô
                $count += $this->recordOne($row->id, $row->user_id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $count;
    }

    private function recordOne(int $orderId, int $userId): int
    {
        return DB::transaction(function () use ($orderId, $userId) {
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();      // khóa users trước orders
            $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();
            if ($order->status !== OrderStatus::Completed || $order->spend_recorded_at !== null || $order->isWithinReturnWindow()) {
                return 0;                                               // đã bị xử lý / trả hàng trong lúc chờ
            }
            $order->update(['spend_recorded_at' => now()]);
            $this->recalculate($user, $order);

            return 1;
        }, 3);
    }

    /** Tính lại tổng chi tiêu (vd sau khi hoàn tiền một đơn đã chốt). Không bao giờ hạ hạng. */
    public function refreshUser(int $userId): User
    {
        return DB::transaction(function () use ($userId) {
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $this->recalculate($user, null);

            return $user;
        }, 3);
    }

    /** Admin đổi hạng tay (lên hoặc xuống), bắt buộc ghi lý do. */
    public function setManual(User $user, MembershipTier $tier, User $by, string $note): User
    {
        if (trim($note) === '') {
            throw new BusinessException('Phải ghi lý do khi đổi hạng thủ công.');
        }

        return DB::transaction(function () use ($user, $tier, $by, $note) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($user->membership_tier_id === $tier->id) {
                return $user;
            }
            $this->changeTier($user, $tier, TierChangeReason::Manual, null, $by->id, $note);

            return $user;
        }, 3);
    }

    public function spendOf(int $userId): int
    {
        return (int) Order::where('user_id', $userId)->whereNotNull('spend_recorded_at')->sum(DB::raw(Order::NET_GOODS_PAID_SQL));
    }

    /** Số đơn mua hợp lệ đã chốt chi tiêu (qua hạn đổi trả và giá trị hàng thực trả sau hoàn > 0đ). */
    public function qualifyingOrdersOf(int $userId): int
    {
        return Order::where('user_id', $userId)
            ->whereNotNull('spend_recorded_at')
            ->whereRaw(Order::NET_GOODS_PAID_SQL.' > 0')
            ->count();
    }

    /** Số ngày gắn bó của khách tính từ lúc mở tài khoản tới hiện tại. */
    public function customerDaysOf(User $user): int
    {
        if (! $user->created_at) {
            return 0;
        }

        return max(0, (int) floor($user->created_at->diffInDays(now())));
    }

    /** User phải đang bị khóa dòng. */
    private function recalculate(User $user, ?Order $trigger): void
    {
        $spend = $this->spendOf($user->id);
        $ordersCount = $this->qualifyingOrdersOf($user->id);
        $customerDays = $this->customerDaysOf($user);
        $user->forceFill(['lifetime_spend' => $spend])->save();

        $target = MembershipTier::forMetrics($spend, $ordersCount, $customerDays);
        if (! $target->isHigherThan($user->tier)) {
            return;
        }

        // Tôn trọng lần đổi hạng thủ công gần nhất: chỉ tự nâng khi chi tiêu VƯỢT sang ngưỡng cao hơn
        // ngưỡng khách đã đạt tại thời điểm admin đổi tay (vd hạ hạng do gian lận không bị tự nâng lại ngay).
        $manual = MembershipTierHistory::where('user_id', $user->id)
            ->where('reason', TierChangeReason::Manual->value)->latest('id')->first();
        if ($manual && ! $target->isHigherThan(MembershipTier::forSpend($manual->spend_total))) {
            return;
        }

        $this->changeTier($user, $target, TierChangeReason::Upgrade, $trigger?->id, null, null);
    }

    /**
     * Quét nâng hạng cho những khách đã đủ chi tiêu & số đơn từ trước nhưng hôm nay mới chạm mốc thời gian gắn bó (min_customer_days).
     */
    public function upgradeDueByTenure(int $limit = 200): int
    {
        $tiers = MembershipTier::active()->ordered()->get();
        $ranks = $tiers->pluck('rank', 'id');
        $candidates = User::where('role', UserRole::Customer->value)
            ->where('is_active', true)
            ->where('lifetime_spend', '>', 0)
            ->orderBy('id')
            ->limit($limit * 3)
            ->get(['id', 'membership_tier_id', 'lifetime_spend', 'created_at']);

        $upgraded = 0;
        foreach ($candidates as $u) {
            if ($upgraded >= $limit) {
                break;
            }
            $currentRank = (int) ($ranks[$u->membership_tier_id] ?? 0);
            $days = $this->customerDaysOf($u);
            $couldUpgrade = $tiers->contains(fn (MembershipTier $t) => $t->rank > $currentRank
                && $u->lifetime_spend >= $t->min_spend
                && $days >= $t->min_customer_days);
            if (! $couldUpgrade) {
                continue;
            }
            try {
                $after = $this->refreshUser($u->id);
                if ($after->membership_tier_id !== $u->membership_tier_id) {
                    $upgraded++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $upgraded;
    }

    /**
     * Admin lưu cấu hình hạng (tên, ngưỡng chi tiêu, số đơn, thời gian gắn bó, % giảm, trần, miễn ship).
     * Ngưỡng phải tăng dần theo rank; hạng cơ bản = 0.
     * Xong thì nâng ngay khách đủ ngưỡng mới (hạng không bao giờ tự hạ). recalculateAll chạy SAU transaction
     * (nó khóa users -> orders, không được lồng trong giao dịch khác).
     *
     * @param  array<int, array<string, mixed>>  $data  tier_id => cột
     * @return int số khách được nâng hạng
     */
    public function saveTierConfig(array $data): int
    {
        DB::transaction(function () use ($data) {
            $tiers = MembershipTier::ordered()->lockForUpdate()->get();          // 2 admin cùng lưu: người sau chờ, không đụng UNIQUE
            $prevSpend = -1;
            $prevOrders = 0;
            $prevDays = 0;
            $normalized = [];
            foreach ($tiers as $t) {
                $row = $data[$t->id] ?? [];
                $minSpend = (int) ($row['min_spend'] ?? -1);
                $minOrders = $t->rank === 0 ? 0 : (int) ($row['min_orders'] ?? $t->min_orders ?? 0);
                $minDays = $t->rank === 0 ? 0 : (int) ($row['min_customer_days'] ?? $t->min_customer_days ?? 0);

                if ($minSpend <= $prevSpend) {
                    throw new BusinessException("Ngưỡng của hạng {$t->name} phải lớn hơn hạng thấp hơn.");
                }
                if ($minOrders < 0 || $minDays < 0) {
                    throw new BusinessException("Số đơn và thời gian gắn bó của hạng {$t->name} không được âm.");
                }
                if ($t->rank > 0 && $minOrders < $prevOrders) {
                    throw new BusinessException("Số đơn mua tối thiểu của hạng {$t->name} không được nhỏ hơn hạng thấp hơn ({$prevOrders} đơn).");
                }
                if ($t->rank > 0 && $minDays < $prevDays) {
                    throw new BusinessException("Thời gian gắn bó tối thiểu của hạng {$t->name} không được nhỏ hơn hạng thấp hơn ({$prevDays} ngày).");
                }
                $prevSpend = $minSpend;
                $prevOrders = $minOrders;
                $prevDays = $minDays;
                $normalized[$t->id] = array_merge($row, [
                    'min_spend' => $minSpend,
                    'min_orders' => $minOrders,
                    'min_customer_days' => $minDays,
                ]);
            }
            // min_spend UNIQUE: tạm đẩy ngưỡng về số rất lớn trước để hoán đổi ngưỡng giữa các hạng không đụng nhau
            foreach ($tiers as $t) {
                if ($t->rank > 0) {
                    $t->update(['min_spend' => 9_000_000_000_000 + $t->rank]);
                }
            }
            foreach ($tiers as $t) {
                $t->update($normalized[$t->id]);
            }
        }, 3);

        return $this->recalculateAll();
    }

    /** Tính lại cho mọi khách (sau khi đổi ngưỡng hạng). Trả số khách được nâng hạng. */
    public function recalculateAll(): int
    {
        $upgraded = 0;
        User::where('role', UserRole::Customer->value)->orderBy('id')->select('id', 'membership_tier_id')
            ->chunkById(200, function ($users) use (&$upgraded) {
                foreach ($users as $u) {
                    try {
                        $upgraded += $this->refreshUser($u->id)->membership_tier_id !== $u->membership_tier_id ? 1 : 0;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $upgraded;
    }

    private function changeTier(User $user, MembershipTier $to, TierChangeReason $reason, ?int $orderId, ?int $by, ?string $note): void
    {
        $from = $user->membership_tier_id;
        $user->forceFill(['membership_tier_id' => $to->id])->save();
        $user->unsetRelation('tier');

        if ($to->rank > MembershipTier::findOrFail($from)->rank) {
            Notifier::send($user, new TierUpgraded($to));
        }

        MembershipTierHistory::create([
            'user_id' => $user->id, 'from_tier_id' => $from, 'to_tier_id' => $to->id, 'reason' => $reason,
            'spend_total' => $user->lifetime_spend, 'order_id' => $orderId, 'changed_by' => $by, 'note' => $note,
        ]);
    }
}
