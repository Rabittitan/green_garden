<?php

namespace Tests\Feature\Http;

use App\Enums\OrderStatus;
use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/** Đợt 2: quản trị viên tạo nhân viên + cấp nhóm quyền; nhân viên chỉ thấy / dùng mục được cấp. */
class StaffPermissionsTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_admin_creates_staff_with_limited_permissions(): void
    {
        $this->actingAs($this->admin())->get(route('admin.staff.index'))->assertOk()->assertSee('Thêm nhân viên');
        $this->post(route('admin.staff.store'), ['name' => 'Bé Na', 'email' => 'NA@shop.vn', 'password' => 'MatKhau2026', 'password_confirmation' => 'MatKhau2026',
            'permissions' => ['orders', 'content', 'khong-co-quyen-nay']])->assertSessionHasErrors('permissions.2');
        $this->post(route('admin.staff.store'), ['name' => 'Bé Na', 'email' => 'NA@shop.vn', 'password' => 'MatKhau2026', 'password_confirmation' => 'MatKhau2026',
            'permissions' => ['content', 'orders']])->assertRedirect(route('admin.staff.index'));

        $na = User::where('email', 'na@shop.vn')->sole();
        $this->assertSame([UserRole::Staff, ['orders', 'content'], true], [$na->role, $na->permissions, $na->is_active]);
        $this->assertNotNull($na->tier);                                                     // bất biến: tài khoản nào cũng có hạng
        $this->assertTrue(Hash::check('MatKhau2026', $na->password));

        $this->actingAs($na);
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.tasks'));           // không có "Thống kê": trang Việc cần làm
        $menu = $this->get(route('admin.orders.index'))->assertOk()->getContent();
        foreach (['Đơn hàng', 'Tin tức', 'Slide trang chủ'] as $seen) {
            $this->assertStringContainsString($seen.'</a>', $menu);
        }
        foreach (['Thống kê</a>', 'Cây cảnh</a>', 'Kho</a>', 'Yêu cầu nhập</a>', 'Đánh giá</a>', 'Nhân viên</a>', 'Mã giảm giá</a>'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $menu);
        }
        $this->assertStringNotContainsString('Kho &amp; nhập hàng', $menu);                // nhóm rỗng: ẩn cả tiêu đề
        $this->get(route('admin.articles.index'))->assertOk();
        $this->get(route('admin.plants.index'))->assertNoAccess();
        $this->get(route('admin.inventory.show', 1))->assertNoAccess();
        $this->get(route('admin.staff.index'))->assertNoAccess();
    }

    public function test_staff_without_any_permission_sees_a_friendly_page(): void
    {
        $none = User::factory()->staff()->create(['permissions' => []]);
        $this->actingAs($none)->get(route('admin.dashboard'))->assertRedirect(route('admin.tasks'));
        $this->get(route('admin.tasks'))->assertOk()->assertSee('chưa được cấp quyền dùng mục nào');
        $this->get(route('admin.orders.index'))->assertNoAccess();
    }

    public function test_existing_staff_keep_full_staff_access_but_never_admin_only(): void
    {
        $old = User::factory()->staff()->create();                                          // permissions = NULL: đủ quyền NV bán hàng
        $this->assertNull($old->permissions);
        foreach (StaffPermission::cases() as $p) {
            $this->assertSame(in_array($p, UserRole::Staff->allowedPermissions(), true), $old->hasPermission($p), $p->value);
        }
        $this->actingAs($old)->get(route('admin.dashboard'))->assertOk()->assertSee('Thống kê kinh doanh');
        $this->get(route('admin.coupons.index'))->assertNoAccess();
        $this->assertFalse($this->customer()->hasPermission(StaffPermission::Orders));
    }

    public function test_admin_edits_permissions_locks_and_resets_password(): void
    {
        $s = User::factory()->staff()->create(['permissions' => ['orders']]);
        $this->actingAs($this->admin())->get(route('admin.staff.edit', $s))->assertOk()->assertSee('Được dùng các mục');
        $this->put(route('admin.staff.update', $s), ['name' => 'Đổi tên', 'permissions' => ['inventory', 'orders'], 'is_active' => 1])
            ->assertRedirect(route('admin.staff.index'));
        $this->assertSame(['orders'], $s->refresh()->permissions);                         // NV bán hàng: không cấp chéo quyền Kho
        $this->put(route('admin.staff.update', $s), ['name' => 'Đổi tên', 'role' => 'warehouse', 'permissions' => ['inventory', 'orders'], 'is_active' => 1,
            'password' => 'MoiMoi20261', 'password_confirmation' => 'MoiMoi20261'])->assertRedirect(route('admin.staff.index'));
        $s->refresh();
        $this->assertSame(['Đổi tên', UserRole::Warehouse, ['inventory']], [$s->name, $s->role, $s->permissions]);
        $this->assertTrue(Hash::check('MoiMoi20261', $s->password));

        $this->put(route('admin.staff.update', $s), ['name' => 'Đổi tên', 'is_active' => 0]);    // khóa + bỏ hết quyền
        $s->refresh();
        $this->assertSame([false, []], [$s->is_active, $s->permissions]);
        $this->actingAs($s)->get(route('admin.inventory.index'))->assertRedirect(route('login'));   // bị đăng xuất ngay

        // Không sửa tài khoản quản trị viên qua trang này
        $this->actingAs($this->admin())->get(route('admin.staff.edit', $this->admin()))->assertRedirect(route('admin.staff.index'));
        $this->put(route('admin.staff.update', $this->admin()), ['name' => 'x', 'is_active' => 0])->assertSessionHas('error');
        $this->assertTrue($this->admin()->refresh()->is_active);
    }

    /** 30/11: NV kho: vào thẳng danh sách đơn, đóng gói / giao được nhưng không xác nhận / hủy đơn; menu chỉ có việc kho. */
    public function test_warehouse_staff_pack_and_ship_but_do_not_sell(): void
    {
        $this->actingAs($this->admin())->post(route('admin.staff.store'), ['name' => 'Kho A', 'email' => 'kho@shop.vn', 'password' => 'MatKhau2026',
            'password_confirmation' => 'MatKhau2026', 'role' => 'warehouse', 'permissions' => ['fulfillment', 'inventory', 'content']])
            ->assertRedirect(route('admin.staff.index'));
        $kho = User::where('email', 'kho@shop.vn')->sole();
        $this->assertSame([UserRole::Warehouse, ['fulfillment', 'inventory']], [$kho->role, $kho->permissions]);
        $this->get(route('admin.staff.index'))->assertSeeText('NV kho');

        $order = $this->place();
        $this->actingAs($kho)->get(route('admin.dashboard'))->assertRedirect(route('admin.tasks'));
        $menu = $this->get(route('admin.orders.index'))->assertOk()->getContent();
        foreach (['Đơn hàng</a>', 'Kho</a>', 'Phiếu báo lỗi</a>', 'Báo cáo hàng lỗi</a>'] as $seen) {
            $this->assertStringContainsString($seen, $menu);
        }
        foreach (['Tin tức</a>', 'Đánh giá</a>', 'Yêu cầu nhập</a>', 'Thống kê</a>'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $menu);
        }
        $this->get(route('admin.orders.show', $order))->assertOk()->assertDontSee(route('admin.orders.confirm', $order))
            ->assertSee('data-testid="wait-sales"', false);
        $this->post(route('admin.orders.confirm', $order))->assertNoAccess('admin.tasks');

        $sales = User::factory()->staff()->create();
        $this->actingAs($sales)->post(route('admin.orders.confirm', $order))->assertSessionHas('success');
        $this->get(route('admin.orders.show', $order))->assertSee('data-testid="wait-warehouse"', false)->assertDontSee('id="dong-goi"', false);
        $this->post(route('admin.orders.ship', $order), ['shipping_carrier' => 'GHN', 'tracking_code' => 'X', 'unit_codes' => $this->packCodes($order)])
            ->assertNoAccess('admin.tasks');

        $this->actingAs($kho)->get(route('admin.orders.show', $order))->assertSee('id="dong-goi"', false);
        $this->post(route('admin.orders.ship', $order), ['shipping_carrier' => 'GHN', 'tracking_code' => 'X', 'unit_codes' => $this->packCodes($order)])
            ->assertSessionHas('success');
        $this->assertSame(OrderStatus::Shipping, $order->refresh()->status);
    }
}
