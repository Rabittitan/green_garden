<?php

namespace App\Enums;

/**
 * Vai trò tài khoản (khớp CHECK chk_users_role). Từ 30/11 nhân viên chia 2 vai trò (chủ shop duyệt):
 *  - staff = NV bán hàng (giữ giá trị cũ 'staff' trong DB, như tên DB green_life): đơn hàng, cây, đánh giá, tin tức, flash sale, thống kê.
 *  - warehouse = NV kho: đóng gói / giao / nhận hàng hoàn, kho, nhập hàng.
 * Mỗi vai trò chỉ được cấp các nhóm quyền của mình (allowedPermissions); quản trị viên tick bớt từng người.
 */
enum UserRole: string
{
    case Customer = 'customer';
    case Staff = 'staff';
    case Warehouse = 'warehouse';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Khách hàng',
            self::Staff => 'NV bán hàng',
            self::Warehouse => 'NV kho',
            self::Admin => 'Quản trị',
        };
    }

    /** Được vào khu quản trị. */
    public function isBackOffice(): bool
    {
        return $this !== self::Customer;
    }

    /** Vai trò nhân viên (được quản trị viên cấp nhóm quyền). */
    public function isEmployee(): bool
    {
        return $this === self::Staff || $this === self::Warehouse;
    }

    /**
     * Nhóm quyền vai trò này được phép có (quản trị viên: tất cả; khách: không có).
     *
     * @return list<StaffPermission>
     */
    public function allowedPermissions(): array
    {
        return match ($this) {
            self::Admin => StaffPermission::cases(),
            self::Staff => [StaffPermission::Reports, StaffPermission::Orders, StaffPermission::Catalog, StaffPermission::Reviews,
                StaffPermission::Content, StaffPermission::FlashSales],
            self::Warehouse => [StaffPermission::Fulfillment, StaffPermission::Inventory, StaffPermission::Purchasing],
            self::Customer => [],
        };
    }

    /** @return list<string> */
    public function allowedPermissionValues(): array
    {
        return array_map(fn (StaffPermission $p) => $p->value, $this->allowedPermissions());
    }

    /** Vai trò nhân viên sở hữu nhóm quyền này. */
    public static function forPermission(StaffPermission|string $permission): self
    {
        $p = $permission instanceof StaffPermission ? $permission : StaffPermission::from($permission);

        return in_array($p, self::Warehouse->allowedPermissions(), true) ? self::Warehouse : self::Staff;
    }

    /** @return list<self> */
    public static function employees(): array
    {
        return [self::Staff, self::Warehouse];
    }
}
