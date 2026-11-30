<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Vùng phí ship: nhóm tỉnh/thành + hệ số % nhân lên phí kiện (phí theo từng cây, xem ShippingFeeCalculator).
 *
 * @property int $id
 * @property string $name
 * @property int $fee_percent
 * @property bool $is_default
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShippingZone extends Model
{
    protected $fillable = ['name', 'fee_percent', 'is_default', 'sort_order'];

    protected function casts(): array
    {
        return ['fee_percent' => 'integer', 'is_default' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return HasMany<ShippingZoneProvince, $this> */
    public function provinces(): HasMany
    {
        return $this->hasMany(ShippingZoneProvince::class);
    }
}
