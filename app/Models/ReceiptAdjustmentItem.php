<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Một dòng phiếu điều chỉnh nhập: 1 chậu trả NCC / bớt vì nhập thừa, hoặc sửa giá nhập của 1 dòng phiếu nhập.
 *
 * @property int $id
 * @property int $receipt_adjustment_id
 * @property int $goods_receipt_item_id
 * @property int $plant_id
 * @property string $kind return | excess | price
 * @property int|null $plant_unit_id
 * @property int $old_unit_cost
 * @property int|null $new_unit_cost
 * @property int|null $applied_qty
 * @property int|null $avg_cost_before
 * @property int|null $avg_cost_after
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ReceiptAdjustment $adjustment
 * @property-read GoodsReceiptItem $receiptItem
 * @property-read PlantUnit|null $unit
 * @property-read Plant $plant
 */
class ReceiptAdjustmentItem extends Model
{
    /** Loại dòng (thứ tự = thứ tự trong ô chọn khi quét chậu; "price" nhập ở bảng giá). */
    public const KINDS = [
        'return' => 'Trả nhà cung cấp',
        'excess' => 'Nhập thừa (chậu không có thật)',
        'price' => 'Sửa giá nhập',
    ];

    protected $fillable = ['goods_receipt_item_id', 'plant_id', 'kind', 'plant_unit_id', 'old_unit_cost', 'new_unit_cost', 'note'];

    protected function casts(): array
    {
        return ['old_unit_cost' => 'integer', 'new_unit_cost' => 'integer', 'applied_qty' => 'integer',
            'avg_cost_before' => 'integer', 'avg_cost_after' => 'integer'];
    }

    /** @return BelongsTo<ReceiptAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(ReceiptAdjustment::class, 'receipt_adjustment_id');
    }

    /** @return BelongsTo<GoodsReceiptItem, $this> */
    public function receiptItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceiptItem::class, 'goods_receipt_item_id');
    }

    /** @return BelongsTo<PlantUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(PlantUnit::class, 'plant_unit_id');
    }

    /** @return BelongsTo<Plant, $this> */
    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class)->withTrashed();
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
