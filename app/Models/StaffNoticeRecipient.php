<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Một người nhận của một thông báo: đã xem lúc nào, đã xong lúc nào (chỉ việc được giao). Mỗi người chỉ thao tác dòng của mình.
 *
 * @property int $id
 * @property int $staff_notice_id
 * @property int $user_id
 * @property Carbon|null $read_at
 * @property Carbon|null $done_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StaffNotice $notice
 * @property-read User $user
 */
class StaffNoticeRecipient extends Model
{
    protected $fillable = ['user_id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'done_at' => 'datetime'];
    }

    /** @return BelongsTo<StaffNotice, $this> */
    public function notice(): BelongsTo
    {
        return $this->belongsTo(StaffNotice::class, 'staff_notice_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
