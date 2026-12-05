<?php

namespace App\Services;

use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Models\StaffNotice;
use App\Models\StaffNoticeRecipient;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Thông báo cho nhân viên (chủ shop duyệt 01/12, "giao việc + báo tự động"):
 *  - assign(): quản trị viên giao việc (ra lệnh kiểm kê, yêu cầu tạo flash sale...) cho 1 nhân viên hoặc cả nhóm;
 *    nhân viên thấy chuông + thông báo nổi, bấm "Đã xong"; quản trị viên theo dõi ai đã xem / đã xong.
 *  - notify(): hệ thống tự báo người lập khi chứng từ của họ được duyệt / từ chối. Ghi SAU khi giao dịch nghiệp vụ commit
 *    (không kéo dài khóa của luồng duyệt), lỗi chỉ ghi log: thông báo hỏng không làm hỏng việc duyệt.
 * Mỗi người chỉ đánh dấu đã xem / đã xong dòng của chính mình.
 */
class StaffNoticeService
{
    /**
     * Loại việc => nhóm quyền cần có để làm (1 nhóm, danh sách có 1-trong-các nhóm, hoặc null = ai cũng làm được) + trang đích.
     *
     * @var array<string, array{0: StaffPermission|list<StaffPermission>|null, 1: string|null}>
     */
    public const CATEGORY_TARGETS = [
        'stock_count' => [StaffPermission::Inventory, 'admin.stock-counts.index'],
        'flash_sale' => [StaffPermission::FlashSales, 'admin.flash-sales.create'],
        'purchase' => [StaffPermission::Purchasing, 'admin.purchase-requests.index'],
        'receipt' => [StaffPermission::Purchasing, 'admin.goods-receipts.index'],
        'defect' => [StaffPermission::Inventory, 'admin.defect-reports.create'],
        'adjustment' => [StaffPermission::Purchasing, 'admin.receipt-adjustments.index'],
        'catalog' => [StaffPermission::Catalog, 'admin.plants.index'],
        'order' => [[StaffPermission::Orders, StaffPermission::Fulfillment], 'admin.orders.index'],
        'other' => [null, null],
    ];

    /**
     * Quản trị viên giao việc. Nhóm người nhận chỉ gồm nhân viên đang hoạt động có quyền làm loại việc đó.
     *
     * @param  array{audience: string, user_id?: int|null, category: string, title: string, body?: string|null, due_at?: Carbon|null}  $data
     */
    public function assign(User $admin, array $data): StaffNotice
    {
        if (! $admin->isAdmin()) {
            throw new BusinessException('Chỉ quản trị viên giao việc cho nhân viên.');
        }
        $category = $data['category'];
        if (! array_key_exists($category, self::CATEGORY_TARGETS) || ! array_key_exists($data['audience'], StaffNotice::AUDIENCES)) {
            throw new BusinessException('Loại việc hoặc người nhận không hợp lệ.');
        }
        [$permission, $route] = self::CATEGORY_TARGETS[$category];
        $recipients = $this->recipients($data['audience'], $data['user_id'] ?? null);
        if ($data['audience'] === 'user' && $recipients->isEmpty()) {
            throw new BusinessException('Người nhận phải là nhân viên đang hoạt động.');
        }
        if ($permission !== null) {
            $perms = is_array($permission) ? $permission : [$permission];
            $permValues = array_map(fn (StaffPermission $p) => $p->value, $perms);
            $able = $recipients->filter(fn (User $u) => $u->hasAnyPermission(...$permValues));
            if ($data['audience'] === 'user' && $able->isEmpty()) {
                $labels = implode(' / ', array_map(fn (StaffPermission $p) => '"'.$p->label().'"', $perms));
                throw new BusinessException("{$recipients->first()?->name} không có quyền {$labels} nên không làm được việc này.");
            }
            $recipients = $able;
        }
        if ($recipients->isEmpty()) {
            throw new BusinessException('Không có nhân viên đang hoạt động nào có quyền làm loại việc này.');
        }

        return DB::transaction(function () use ($admin, $data, $category, $route, $recipients) {
            $notice = new StaffNotice([
                'category' => $category, 'title' => mb_substr(trim($data['title']), 0, 150), 'body' => $data['body'] ?? null,
                'url' => $route !== null ? route($route, absolute: false) : null, 'audience' => $data['audience'], 'due_at' => $data['due_at'] ?? null,
            ]);
            $notice->kind = 'assignment';
            $notice->sender_id = $admin->id;
            $notice->save();
            $now = now();
            StaffNoticeRecipient::insert($recipients->map(fn (User $u) => ['staff_notice_id' => $notice->id, 'user_id' => $u->id,
                'created_at' => $now, 'updated_at' => $now])->values()->all());

            return $notice;
        }, 3);
    }

    /**
     * Báo tự động cho 1 nhân viên (vd người lập yêu cầu nhập khi yêu cầu được duyệt). Gọi trong giao dịch nghiệp vụ được:
     * dòng thông báo chỉ được ghi sau khi giao dịch đó commit; rollback thì không ghi gì.
     */
    public function notify(?int $userId, string $category, string $title, ?string $body = null, ?string $url = null): void
    {
        if ($userId === null) {
            return;
        }
        DB::afterCommit(function () use ($userId, $category, $title, $body, $url) {
            try {
                $user = User::find($userId);
                if ($user === null || ! $user->is_active || ! $user->role->isEmployee()) {
                    return;                                                   // chỉ báo nhân viên đang làm việc
                }
                $this->writeAutoNotice($user, $category, $title, $body, $url);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Báo tự động cho mọi quản trị viên đang hoạt động (vd giá vốn bình quân sau nhập kho tăng vượt giá bán / giá flash sale).
     * Ghi sau khi giao dịch nghiệp vụ commit; lỗi chỉ ghi log.
     */
    public function notifyAdmins(string $category, string $title, ?string $body = null, ?string $url = null): void
    {
        DB::afterCommit(function () use ($category, $title, $body, $url) {
            try {
                $admins = User::where('role', UserRole::Admin->value)->where('is_active', true)->orderBy('id')->get();
                foreach ($admins as $admin) {
                    $this->writeAutoNotice($admin, $category, $title, $body, $url);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function writeAutoNotice(User $user, string $category, string $title, ?string $body, ?string $url): void
    {
        DB::transaction(function () use ($user, $category, $title, $body, $url) {
            $notice = new StaffNotice(['category' => $category, 'title' => mb_substr($title, 0, 150), 'body' => $body,
                'url' => $url !== null && str_starts_with($url, '/admin') ? $url : null, 'audience' => 'user']);
            $notice->kind = 'auto';
            $notice->save();
            $notice->recipients()->create(['user_id' => $user->id]);
        }, 3);
    }

    /** Đánh dấu đã xem (chỉ dòng của chính mình). */
    public function markRead(StaffNoticeRecipient $recipient, User $by): void
    {
        $this->assertOwner($recipient, $by);
        if ($recipient->read_at === null) {
            DB::transaction(fn () => StaffNoticeRecipient::whereKey($recipient->id)->whereNull('read_at')->update(['read_at' => now()]), 3);
        }
    }

    /** Đánh dấu mọi thông báo của mình đã xem. Trả số dòng đổi. */
    public function markAllRead(User $by): int
    {
        return DB::transaction(fn () => StaffNoticeRecipient::where('user_id', $by->id)->whereNull('read_at')->update(['read_at' => now()]), 3);
    }

    /** Nhân viên báo đã làm xong việc được giao (chỉ việc của chính mình). */
    public function markDone(StaffNoticeRecipient $recipient, User $by): void
    {
        $this->assertOwner($recipient, $by);
        $recipient->loadMissing('notice');
        if (! $recipient->notice->isAssignment()) {
            throw new BusinessException('Thông báo này không phải việc được giao.');
        }
        DB::transaction(function () use ($recipient) {
            $row = StaffNoticeRecipient::whereKey($recipient->id)->lockForUpdate()->firstOrFail();
            if ($row->done_at === null) {                                     // bấm 2 lần: giữ mốc lần đầu
                $now = now();
                $row->forceFill(['done_at' => $now, 'read_at' => $row->read_at ?? $now])->save();
            }
        }, 3);
    }

    /**
     * Thông báo chưa xem mới hơn $sinceId (để hiện nổi), mới nhất trước. Chỉ đọc.
     *
     * @return list<array{id: int, title: string, category: string, kind: string, at: string}>
     */
    public function freshFor(User $user, int $sinceId, int $limit = 5): array
    {
        return StaffNoticeRecipient::query()->join('staff_notices', 'staff_notices.id', '=', 'staff_notice_recipients.staff_notice_id')
            ->where('staff_notice_recipients.user_id', $user->id)->whereNull('staff_notice_recipients.read_at')
            ->where('staff_notice_recipients.id', '>', $sinceId)
            ->orderByDesc('staff_notice_recipients.id')->limit($limit)
            ->get(['staff_notice_recipients.id', 'staff_notices.title', 'staff_notices.category', 'staff_notices.kind', 'staff_notices.created_at'])
            ->map(fn (StaffNoticeRecipient $r) => ['id' => $r->id, 'title' => (string) $r->getAttribute('title'),
                'category' => (string) $r->getAttribute('category'), 'kind' => (string) $r->getAttribute('kind'),
                'at' => (string) $r->getAttribute('created_at')])->values()->all();
    }

    /** @return Collection<int, User> */
    private function recipients(string $audience, ?int $userId): Collection
    {
        $roles = match ($audience) {
            'warehouse' => [UserRole::Warehouse->value],
            'staff' => [UserRole::Staff->value],
            default => [UserRole::Staff->value, UserRole::Warehouse->value],
        };

        return User::whereIn('role', $roles)->where('is_active', true)
            ->when($audience === 'user', fn ($q) => $q->whereKey((int) $userId))->orderBy('id')->get();
    }

    private function assertOwner(StaffNoticeRecipient $recipient, User $by): void
    {
        if ($recipient->user_id !== $by->id) {
            throw new BusinessException('Đây không phải thông báo của bạn.');
        }
    }
}
