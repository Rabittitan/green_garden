<?php

use App\Support\DbCheck;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tách nhân viên thành 2 vai trò (chủ shop duyệt 30/11/2026): NV bán hàng (giữ giá trị 'staff') và NV kho ('warehouse').
 *  - CHECK chk_users_role nhận thêm 'warehouse' (giá trị cũ giữ nguyên).
 *  - Tài khoản nhân viên đang có được tự xếp theo quyền (lựa chọn của chủ shop): ai CHỈ có quyền Kho / Nhập hàng thành NV kho,
 *    còn lại là NV bán hàng; quyền không thuộc vai trò mới bị bỏ. NULL (tài khoản cũ đủ quyền) giữ NULL = đủ quyền của vai trò.
 *  - Nhóm quyền mới "fulfillment" (đóng gói, giao, nhận hàng hoàn) chỉ có ở NV kho: không tự cấp cho ai, quản trị viên tick.
 */
return new class extends Migration
{
    private const WAREHOUSE = ['fulfillment', 'inventory', 'purchasing'];

    private const SALES = ['reports', 'orders', 'catalog', 'reviews', 'content', 'flash_sales'];

    public function up(): void
    {
        DbCheck::assertSupportedEngine();
        DB::statement('ALTER TABLE `users` DROP CHECK `chk_users_role`, ADD CONSTRAINT `chk_users_role` CHECK ('
            .DbCheck::in('role', ['customer', 'staff', 'warehouse', 'admin']).')');

        foreach (DB::table('users')->where('role', 'staff')->whereNotNull('permissions')->get(['id', 'permissions']) as $u) {
            $perms = json_decode((string) $u->permissions, true);
            $perms = is_array($perms) ? array_values(array_filter($perms, 'is_string')) : [];
            $toWarehouse = $perms !== [] && array_diff($perms, self::WAREHOUSE) === [];
            $keep = array_values(array_intersect($perms, $toWarehouse ? self::WAREHOUSE : self::SALES));
            DB::table('users')->where('id', $u->id)->update(['role' => $toWarehouse ? 'warehouse' : 'staff', 'permissions' => json_encode($keep)]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('users')->where('role', 'warehouse')->get(['id', 'permissions']) as $u) {
            $perms = $u->permissions === null ? self::WAREHOUSE : (json_decode((string) $u->permissions, true) ?: []);
            DB::table('users')->where('id', $u->id)->update(['role' => 'staff',
                'permissions' => json_encode(array_values(array_diff($perms, ['fulfillment'])))]);
        }
        DB::statement('ALTER TABLE `users` DROP CHECK `chk_users_role`, ADD CONSTRAINT `chk_users_role` CHECK ('
            .DbCheck::in('role', ['customer', 'staff', 'admin']).')');
    }
};
