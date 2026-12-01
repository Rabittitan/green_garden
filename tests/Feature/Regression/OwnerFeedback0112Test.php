<?php

namespace Tests\Feature\Regression;

use App\Enums\ActorType;
use App\Enums\PurchaseRequestStatus;
use App\Exceptions\BusinessException;
use App\Models\Plant;
use App\Models\PurchaseRequest;
use App\Models\StaffNotice;
use App\Models\StaffNoticeRecipient;
use App\Models\StockCount;
use App\Models\User;
use App\Services\CommentService;
use App\Services\OrderService;
use App\Services\PurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Góp ý chủ shop 01/12 (đợt 2): quyền nhân viên với cây cảnh, thông báo giao việc, trạng thái đơn tự cập nhật,
 * voucher thu gọn ở trang đặt hàng, lọc thời gian thống kê, ô tìm kiếm, rà soát luồng kho.
 */
class OwnerFeedback0112Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    /** @return array<string, mixed> */
    private function plantForm(Plant $plant, array $extra = []): array
    {
        return $extra + ['category_id' => $plant->category_id, 'name' => $plant->name, 'price' => $plant->price, 'reorder_point' => $plant->reorder_point,
            'ship_base_fee' => $plant->ship_base_fee, 'ship_extra_fee' => $plant->ship_extra_fee, 'light' => $plant->light, 'element' => $plant->element,
            'is_active' => 1];
    }

    public function test_staff_only_edit_plant_descriptions_admin_adds_deletes_and_prices(): void
    {
        $staff = User::factory()->staff()->create(['permissions' => ['catalog']]);
        $plant = Plant::findOrFail(1);
        $locked = ['price', 'ship_base_fee', 'ship_extra_fee', 'sku', 'is_active', 'reorder_point'];
        $before = $plant->only($locked);

        $this->actingAs($staff)->get(route('admin.plants.index'))->assertOk()->assertDontSee(route('admin.plants.create'))
            ->assertDontSee('data-confirm="Ngừng bán', false)->assertSee('data-testid="plants-staff-note"', false);   // không có nút xóa
        $this->get(route('admin.plants.edit', $plant))->assertOk()->assertSee('data-testid="price-readonly"', false)
            ->assertDontSee('name="price"', false)->assertDontSee('name="ship_base_fee"', false)->assertDontSee('name="is_active"', false)
            ->assertDontSee('name="sku"', false);
        $this->put(route('admin.plants.update', $plant), $this->plantForm($plant, ['name' => 'Kim Tiền (sửa mô tả)', 'description' => 'Mô tả mới',
            'category_id' => 2, 'price' => 1, 'ship_base_fee' => 1, 'ship_extra_fee' => 0, 'sku' => 'DOI-MA', 'is_active' => 0, 'reorder_point' => 0]))
            ->assertSessionHas('success');
        $plant->refresh();
        $this->assertSame(['Kim Tiền (sửa mô tả)', 'Mô tả mới', 2], [$plant->name, $plant->description, $plant->category_id]);
        $this->assertSame($before, $plant->only($locked));                               // giá, phí ship, mã, trạng thái bán: không đổi

        $this->delete(route('admin.plants.destroy', $plant))->assertNoAccess('admin.tasks');
        $this->get(route('admin.plants.create'))->assertNoAccess('admin.tasks');
        $this->assertFalse($plant->refresh()->trashed());

        // Quản trị viên: đổi giá, xóa được. Tên có dấu nháy không phá hộp xác nhận xóa (tên do nhân viên nhập)
        $this->actingAs($this->admin())->put(route('admin.plants.update', $plant), $this->plantForm($plant, ['price' => 260000, 'name' => "Cây 'nháy\" x"]))
            ->assertSessionHas('success');
        $this->assertSame(260000, $plant->refresh()->price);
        $html = $this->get(route('admin.plants.index', ['q' => 'nháy']))->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm="Ngừng bán và ẩn cây Cây &#039;nháy&quot; x?', $html);
        $this->assertStringNotContainsString("confirm('Ngừng bán và ẩn cây", $html);
        $this->delete(route('admin.plants.destroy', $plant))->assertSessionHas('success');
        $this->assertTrue($plant->refresh()->trashed());
    }

    public function test_admin_assigns_work_staff_get_bell_toast_and_mark_done(): void
    {
        $kho = $this->kho();                                                            // NV kho đủ quyền (có Kho)
        $packer = User::factory()->warehouse()->create(['permissions' => ['fulfillment']]);   // NV kho chỉ đóng gói: không có quyền kiểm kê
        $sales = User::factory()->staff()->create();

        $this->actingAs($sales)->get(route('admin.assignments.index'))->assertNoAccess('admin.tasks');   // chỉ quản trị viên giao việc
        $this->actingAs($this->admin())->post(route('admin.assignments.store'), ['audience' => 'user', 'user_id' => $packer->id,
            'category' => 'stock_count', 'title' => 'Kiểm kê kệ A'])->assertSessionHas('error');      // người này không có quyền Kho
        $this->post(route('admin.assignments.store'), ['audience' => 'warehouse', 'category' => 'stock_count', 'title' => 'Kiểm kê kệ A',
            'body' => 'Quét hết kệ sen đá', 'due_at' => now('Asia/Ho_Chi_Minh')->addDay()->format('Y-m-d\TH:i')])->assertRedirect()->assertSessionHas('success');
        $notice = StaffNotice::where('title', 'Kiểm kê kệ A')->sole();
        $this->assertSame([$kho->id], $notice->recipients()->pluck('user_id')->all());   // nhóm NV kho, chỉ người có quyền Kho

        // NV kho: chuông + mục trong Việc cần làm + JSON cho thông báo nổi
        $page = $this->actingAs($kho)->get(route('admin.tasks'))->assertOk()->assertSee('data-testid="tasks-mine"', false)->assertSee('Kiểm kê kệ A')->getContent();
        $this->assertMatchesRegularExpression('/data-notice-count>1</', $page);
        $poll = $this->getJson(route('admin.notices.poll', ['sau' => 0, 'dau' => 1]))->assertOk();
        $this->assertSame([1, 'Kiểm kê kệ A', 'assignment'], [$poll->json('unread'), $poll->json('items.0.title'), $poll->json('items.0.kind')]);
        $mine = StaffNoticeRecipient::where('user_id', $kho->id)->sole();
        $this->assertSame([], $this->getJson(route('admin.notices.poll', ['sau' => $mine->id]))->json('items'));   // đã hiện rồi: không hiện lại

        $this->actingAs($packer)->post(route('admin.notices.open', $mine))->assertNotFound();        // dòng của người khác
        $this->actingAs($kho)->post(route('admin.notices.open', $mine))->assertRedirect(route('admin.stock-counts.index', absolute: false));
        $this->assertNotNull($mine->refresh()->read_at);
        $this->assertSame(0, $this->getJson(route('admin.notices.poll'))->json('unread'));
        $this->post(route('admin.notices.done', $mine))->assertSessionHas('success');
        $this->assertNotNull($mine->refresh()->done_at);
        $this->actingAs($this->admin())->get(route('admin.assignments.show', $notice))->assertOk()->assertSee($kho->name)->assertDontSee('Chưa xong');
        $this->get(route('admin.assignments.index'))->assertOk()->assertSee('1/1');
    }

    public function test_creators_are_told_automatically_when_their_documents_are_decided(): void
    {
        $kho = $this->kho();
        $purchases = app(PurchaseService::class);
        $approved = $purchases->createRequest($kho, [3 => ['quantity' => 5, 'estimated_unit_cost' => 50000]]);
        $purchases->transition($approved, PurchaseRequestStatus::Submitted, $kho);
        $rejected = $purchases->createRequest($kho, [1 => ['quantity' => 2, 'estimated_unit_cost' => 50000]]);
        $purchases->transition($rejected, PurchaseRequestStatus::Submitted, $kho);

        $this->actingAs($this->admin())->post(route('admin.purchase-requests.approve', $approved))->assertSessionHas('success');
        $this->post(route('admin.purchase-requests.reject', $rejected), ['reason' => 'Chưa cần nhập'])->assertSessionHas('success');

        $titles = StaffNoticeRecipient::with('notice')->where('user_id', $kho->id)->get()->map(fn ($r) => [$r->notice->kind, $r->notice->title])->all();
        $this->assertContains(['auto', "Yêu cầu nhập {$approved->code} đã được duyệt"], $titles);
        $this->assertContains(['auto', "Yêu cầu nhập {$rejected->code} bị từ chối"], $titles);
        $this->actingAs($kho)->get(route('admin.notices.index'))->assertOk()->assertSee('Lý do: Chưa cần nhập');
    }

    public function test_order_pages_learn_about_status_changes_without_reloading(): void
    {
        $order = $this->place();
        $this->actingAs($this->customer());
        $page = $this->get(route('orders.show', $order))->assertOk()->assertSee('data-live-url="'.route('orders.live', $order).'"', false)
            ->assertSee('js/live-status.js')->getContent();
        $token = $this->getJson(route('orders.live', $order))->assertOk()->json('token');
        $this->assertStringContainsString('data-live-token="'.$token.'"', $page);
        $list = $this->getJson(route('orders.live-list'))->assertOk()->json('token');

        $this->travel(2)->seconds();
        app(OrderService::class)->confirm($order->refresh(), $this->admin());         // NV bán hàng xác nhận ở máy khác
        $after = $this->getJson(route('orders.live', $order))->json();
        $this->assertNotSame($token, $after['token']);                                // trang khách thấy dấu khác -> tự tải lại
        $this->assertStringContainsString('Đã xác nhận', $after['message']);
        $this->assertNotSame($list, $this->getJson(route('orders.live-list'))->json('token'));
        $this->actingAs(User::factory()->create())->getJson(route('orders.live', $order))->assertForbidden();   // đơn người khác

        $this->actingAs($this->kho())->get(route('admin.orders.show', $order))->assertOk()->assertSee('data-live-mode="banner"', false);
        $this->getJson(route('admin.orders.live', $order))->assertOk()->assertJsonPath('token', $after['token']);
        $this->get(route('admin.orders.index'))->assertOk()->assertSee('data-live-url="'.route('admin.orders.live-list').'"', false);
    }

    public function test_more_lists_have_a_search_box(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $this->get(route('admin.suppliers.index', ['q' => 'Củ Chi']))->assertOk()->assertSee('Nhà vườn Củ Chi')->assertDontSee('Vườn ươm Đà Lạt Xanh');
        $this->get(route('admin.suppliers.index', ['q' => '%']))->assertOk()->assertDontSee('Nhà vườn Củ Chi');   // ký tự đại diện không khớp tất cả
        $named = User::factory()->staff()->create(['name' => 'Trần Thị Tìm Thấy']);
        User::factory()->warehouse()->create(['name' => 'Lê Văn Không Khớp']);
        $this->get(route('admin.staff.index', ['q' => 'Tìm Thấy']))->assertOk()->assertSee($named->name)->assertDontSee('Lê Văn Không Khớp');
        $comments = app(CommentService::class);
        $comments->post($this->customer(), Plant::find(1), 'Cây này có cần bón phân hữu cơ không?');
        $comments->post($this->customer(), Plant::find(2), 'Bao lâu thì thay chậu một lần?');
        $this->get(route('admin.comments.index', ['q' => 'phân hữu cơ']))->assertOk()->assertSee('bón phân hữu cơ')->assertDontSee('thay chậu một lần');
        foreach (['admin.reviews.index', 'admin.flash-sales.index', 'admin.stock-counts.index', 'admin.notices.index', 'admin.assignments.index'] as $route) {
            $this->get(route($route, ['q' => 'xyz']))->assertOk()->assertSee('data-testid="list-search"', false);
        }

        $this->actingAs($this->customer());
        $a = $this->place(cart: [1 => 1]);
        $b = $this->place(cart: [3 => 1]);
        $this->get(route('orders.index', ['q' => $b->code]))->assertOk()->assertSee($b->code)->assertDontSee($a->code);
        $this->get(route('orders.index', ['q' => 'Lưỡi Hổ']))->assertOk()->assertSee($b->code)->assertDontSee($a->code);   // theo tên cây
        $this->get(route('news.index', ['q' => 'Sen đá']))->assertOk()->assertSee('Sen đá cần nắng')->assertDontSee('Cách tưới nước đúng');
        app(OrderService::class)->cancel($a, ActorType::Customer, $this->customer(), 'thử');
    }

    public function test_low_stock_draft_does_not_order_again_what_is_already_on_order(): void
    {
        $kho = $this->kho();
        $purchases = app(PurchaseService::class);
        $first = $purchases->draftFromLowStock($kho);                                    // cây #16: tồn 1, ngưỡng 5 -> đặt 5×3−1 = 14
        $this->assertSame(14, $first->items()->where('plant_id', 16)->sole()->quantity_requested);
        try {
            $purchases->draftFromLowStock($kho);                                         // trước 01/12: lập thêm 1 yêu cầu 14 cây nữa
            $this->fail('Phải từ chối lập trùng.');
        } catch (BusinessException $e) {
            $this->assertStringContainsString($first->code, $e->getMessage());
        }
        $this->assertSame(1, PurchaseRequest::count());

        // Nhận một phần: chỉ đặt thêm phần còn thiếu so với mục tiêu
        $this->place(cart: [3 => $this->stock(3) - 1]);                                  // cây #3 còn 1 <= ngưỡng 5: cây mới dưới ngưỡng
        $second = $purchases->draftFromLowStock($kho);
        $this->assertSame([3], $second->items()->pluck('plant_id')->all());              // cây #16 đã có yêu cầu đủ: không đặt lại
    }

    public function test_stock_count_page_gives_the_warehouse_no_misleading_completion_advice(): void
    {
        $kho = $this->kho();
        $this->actingAs($kho)->post(route('admin.stock-counts.store'))->assertRedirect()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'Quét tem từng chậu') && ! str_contains($m, 'Nhập số đếm'));
        $count = StockCount::where('status', 'draft')->sole();
        $this->get(route('admin.stock-counts.show', $count))->assertOk()->assertSee('data-testid="table-filter"', false)
            ->assertDontSee('data-testid="count-second-admin"', false)->assertDontSee('data-testid="count-shortfalls"', false)
            ->assertDontSee('Hủy phiếu và để NV kho lập');                                // trước 01/12: khuyên chính NV kho "để NV kho lập lại"
        $this->actingAs($this->admin())->get(route('admin.stock-counts.show', $count))->assertOk()
            ->assertSee('data-testid="count-second-admin"', false)->assertSee('data-testid="count-complete"', false);
        $this->get(route('admin.inventory.index'))->assertOk()->assertSee('Sổ kho &amp; chậu', false)->assertDontSee('Sổ kho / Kiểm kê');
    }
}
