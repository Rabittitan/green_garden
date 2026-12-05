<?php

namespace App\Services;

use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Quản trị viên quản lý tài khoản nhân viên: tạo, chọn vai trò (NV bán hàng / NV kho), cấp nhóm quyền trong phạm vi
 * vai trò, khóa / mở, đặt lại mật khẩu.
 */
class StaffService
{
    /** @param list<string> $permissions */
    public function create(string $name, string $email, string $password, array $permissions, UserRole $role = UserRole::Staff): User
    {
        $this->assertEmployee($role);

        return DB::transaction(function () use ($name, $email, $password, $permissions, $role) {
            // Tạo qua User::create để model tự gán hạng cơ bản + lịch sử hạng (bất biến của mọi tài khoản)
            $user = User::create(['name' => $name, 'email' => mb_strtolower(trim($email)), 'password' => Hash::make($password)]);
            $user->forceFill(['role' => $role, 'is_active' => true, 'permissions' => $this->clean($permissions, $role),
                'email_verified_at' => now()])->save();

            return $user;
        }, 3);
    }

    /**
     * @param  list<string>  $permissions
     * @param  UserRole|null  $role  null = giữ vai trò hiện tại
     */
    public function update(User $staff, string $name, array $permissions, bool $active, ?string $newPassword, ?UserRole $role = null): User
    {
        return DB::transaction(function () use ($staff, $name, $permissions, $active, $newPassword, $role) {
            $staff = User::whereKey($staff->id)->lockForUpdate()->firstOrFail();
            if (! $staff->role->isEmployee()) {
                throw new BusinessException('Chỉ sửa được tài khoản nhân viên ở đây.');
            }
            $role ??= $staff->role;
            $this->assertEmployee($role);
            $attrs = ['name' => $name, 'role' => $role, 'permissions' => $this->clean($permissions, $role), 'is_active' => $active];
            $revokeSessions = ! $active;
            if ($newPassword !== null && $newPassword !== '') {
                $attrs['password'] = Hash::make($newPassword);
                $attrs['remember_token'] = null;                             // đăng xuất "ghi nhớ đăng nhập" cũ
                $revokeSessions = true;
            }
            $staff->forceFill($attrs)->save();
            if ($revokeSessions && config('session.driver') === 'database') {
                DB::table((string) config('session.table', 'sessions'))->where('user_id', $staff->id)->delete();
            }

            return $staff;
        }, 3);
    }

    /**
     * Chỉ giữ nhóm quyền hợp lệ CỦA VAI TRÒ (không cấp chéo sang vai trò kia), không trùng, theo thứ tự cố định.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function clean(array $permissions, UserRole $role): array
    {
        $allowed = $role->allowedPermissionValues();

        return array_values(array_filter(StaffPermission::values(), fn ($p) => in_array($p, $permissions, true) && in_array($p, $allowed, true)));
    }

    private function assertEmployee(UserRole $role): void
    {
        if (! $role->isEmployee()) {
            throw new BusinessException('Vai trò nhân viên chỉ có NV bán hàng hoặc NV kho.');
        }
    }
}
