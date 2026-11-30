<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Phiếu điều chỉnh nhập / trả hàng nhà cung cấp, gắn 1 phiếu nhập đã nhập kho (ReceiptAdjustmentService).
 * Nhân viên nhóm Nhập hàng lập, quản trị viên KHÁC người lập duyệt thì mới đổi kho / giá vốn / phiếu nhập.
 *
 * @property int $id
 * @property string $code
 * @property int $goods_receipt_id
 * @property string $status submitted | approved | rejected
 * @property string $reason
 * @property int|null $old_supplier_id
 * @property int|null $new_supplier_id
 * @property int $created_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $reject_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GoodsReceipt $receipt
 * @property-read Supplier|null $oldSupplier
 * @property-read Supplier|null $newSupplier
 * @property-read User $creator
 * @property-read User|null $decider
 * @property-read Collection<int, ReceiptAdjustmentItem> $items
 */
class ReceiptAdjustment extends Model
{
    public const STATUSES = ['submitted' => ['Chờ duyệt', 'bg-warning text-dark'], 'approved' => ['Đã duyệt', 'bg-success'], 'rejected' => ['Từ chối', 'bg-secondary']];

    protected $fillable = ['code', 'goods_receipt_id', 'reason', 'old_supplier_id', 'new_supplier_id'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** @return BelongsTo<GoodsReceipt, $this> */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    /** @return HasMany<ReceiptAdjustmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReceiptAdjustmentItem::class)->orderBy('id');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function oldSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'old_supplier_id')->withTrashed();
    }

    /** @return BelongsTo<Supplier, $this> */
    public function newSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'new_supplier_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    public function statusBadge(): string
    {
        return self::STATUSES[$this->status][1] ?? 'bg-secondary';
    }
}
