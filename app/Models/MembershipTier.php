<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** Hạng thành viên. Xét đồng thời (AND) theo tổng chi tiêu trọn đời, số đơn hoàn thành và thời gian gắn bó; chỉ đi lên.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property int $rank
 * @property int $min_spend
 * @property int $min_orders
 * @property int $min_customer_days
 * @property int $discount_percent
 * @property int|null $max_discount_per_order
 * @property int|null $free_shipping_min_order
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class MembershipTier extends Model
{
    protected $fillable = [
        'code', 'name', 'rank', 'min_spend', 'min_orders', 'min_customer_days', 'discount_percent',
        'max_discount_per_order', 'free_shipping_min_order', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'rank' => 'integer', 'min_spend' => 'integer', 'min_orders' => 'integer', 'min_customer_days' => 'integer',
            'discount_percent' => 'integer', 'max_discount_per_order' => 'integer', 'free_shipping_min_order' => 'integer', 'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @param  Builder<static>  $q
     * @return Builder<static>
     */
    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $q
     * @return Builder<static>
     */
    public function scopeOrdered(Builder $q): Builder
    {
        return $q->orderBy('rank');
    }

    /** Hạng cơ bản (rank 0) — mọi tài khoản mới nhận hạng này. */
    public static function base(): self
    {
        return static::where('rank', 0)->firstOrFail();
    }

    /** Hạng cao nhất (đang mở) mà mức chi tiêu này đạt được (khi không xét số đơn / thời gian). */
    public static function forSpend(int $spend): self
    {
        return static::forMetrics($spend, PHP_INT_MAX, PHP_INT_MAX);
    }

    /** Hạng cao nhất (đang mở) thỏa đồng thời 3 điều kiện: chi tiêu >= min_spend VÀ số đơn >= min_orders VÀ ngày gắn bó >= min_customer_days. */
    public static function forMetrics(int $spend, int $ordersCount, int $customerDays): self
    {
        return static::active()
            ->where('min_spend', '<=', $spend)
            ->where('min_orders', '<=', $ordersCount)
            ->where('min_customer_days', '<=', $customerDays)
            ->orderByDesc('rank')
            ->firstOrFail();
    }

    /** Hạng kế tiếp để hiển thị "còn X đ nữa lên hạng". */
    public function next(): ?self
    {
        return static::active()->where('rank', '>', $this->rank)->orderBy('rank')->first();
    }

    public function isHigherThan(self $other): bool
    {
        return $this->rank > $other->rank;
    }
}
