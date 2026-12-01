<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Thông báo cho nhân viên (01/12): quản trị viên giao việc (assignment) hoặc hệ thống tự báo (auto, vd chứng từ được duyệt).
 * Người nhận + đã xem / đã xong nằm ở StaffNoticeRecipient. Ghi qua App\Services\StaffNoticeService.
 *
 * @property int $id
 * @property string $kind assignment | auto
 * @property string $category
 * @property string $title
 * @property string|null $body
 * @property string|null $url
 * @property string $audience user | staff | warehouse | all
 * @property Carbon|null $due_at
 * @property int|null $sender_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $sender
 * @property-read Collection<int, StaffNoticeRecipient> $recipients
 */
class StaffNotice extends Model
{
    /** Loại việc / thông báo => [nhãn, icon]. */
    public const CATEGORIES = [
        'stock_count' => ['Kiểm kê', 'fa-clipboard-check'],
        'flash_sale' => ['Flash sale', 'fa-bolt'],
        'purchase' => ['Nhập hàng', 'fa-clipboard-list'],
        'receipt' => ['Phiếu nhập kho', 'fa-truck-ramp-box'],
        'defect' => ['Hàng lỗi', 'fa-triangle-exclamation'],
        'adjustment' => ['Điều chỉnh nhập / trả NCC', 'fa-right-left'],
        'catalog' => ['Cây cảnh', 'fa-leaf'],
        'order' => ['Đơn hàng', 'fa-receipt'],
        'other' => ['Khác', 'fa-bullhorn'],
    ];

    /** Người nhận khi giao việc => nhãn. */
    public const AUDIENCES = ['user' => 'Một nhân viên', 'warehouse' => 'Tất cả NV kho', 'staff' => 'Tất cả NV bán hàng', 'all' => 'Tất cả nhân viên'];

    protected $fillable = ['kind', 'category', 'title', 'body', 'url', 'audience', 'due_at'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    /** @return HasMany<StaffNoticeRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(StaffNoticeRecipient::class)->orderBy('id');
    }

    public function isAssignment(): bool
    {
        return $this->kind === 'assignment';
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category][0] ?? $this->category;
    }

    public function categoryIcon(): string
    {
        return self::CATEGORIES[$this->category][1] ?? 'fa-bell';
    }

    public function isOverdue(): bool
    {
        return $this->due_at !== null && $this->due_at->isPast();
    }
}
