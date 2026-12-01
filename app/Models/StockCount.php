<?php

namespace App\Models;

use App\Enums\StockCountStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Phiếu kiểm kê: draft (đang đếm) -> completed (đã chốt, kho đã điều chỉnh) | cancelled.
 *
 * @property int $id
 * @property string $code
 * @property StockCountStatus $status
 * @property int|null $category_id
 * @property int|null $unit_event_mark id lớn nhất của plant_unit_events lúc mở phiếu
 * @property string|null $note
 * @property int $created_by
 * @property int|null $completed_by
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class StockCount extends Model
{
    protected $fillable = ['code', 'category_id', 'note'];

    protected function casts(): array
    {
        return ['status' => StockCountStatus::class, 'completed_at' => 'datetime', 'unit_event_mark' => 'integer'];
    }

    /** @return HasMany<StockCountItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function statusLabel(): string
    {
        return $this->status->label();
    }

    public function statusBadge(): string
    {
        return $this->status->badge();
    }
}
