<?php

namespace Tests\Feature\Regression;

use App\Enums\ActorType;
use App\Enums\CouponType;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseRequestStatus;
use App\Models\Coupon;
use App\Models\User;
use App\Notifications\Admin\BankTransferWaiting;
use App\Services\OrderService;
use App\Services\PurchaseService;
use App\Services\ShippingZoneService;
use App\Services\WorkQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Rà soát quy trình 01/12 (4 đề xuất chủ shop chọn):
 *  1. Trang "Việc cần làm" cho NV bán hàng, NV kho và quản trị viên; nhân viên đăng nhập là vào trang này.
 *  2. NV kho không quyết số tiền hoàn: nhận hàng hoàn luôn đề xuất hoàn toàn bộ, quản trị viên chốt khi chuyển.
 *  3. Đơn chuyển khoản: email quản trị viên ngay khi khách đặt + nhắc 1 lần trước giờ tự hủy.
 *  4. Đổi tỉnh ở trang đặt hàng: chọn lại mã tốt nhất theo phí ship mới (trừ khi khách đã tự chọn mã).
 * Mỗi test đỏ trên code trước 01/12.
 */
class FlowReview01Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    private const HCM = 'Thành phố Hồ Chí Minh';

    private const HN = 'Thành phố Hà Nội';

    public function test_each_role_gets_its_own_work_queue_and_employees_land_there(): void
    {
        $transfer = $this->place(method: PaymentMethod::BankTransfer);                  // chờ quản trị viên xác nhận tiền
        $toConfirm = $this->place();                                                    // chờ NV bán hàng xác nhận
        $toPack = $this->place();
        app(OrderService::class)->confirm($toPack, $this->admin());                     // chờ NV kho đóng gói
        $pr = app(PurchaseService::class)->createRequest($this->kho(), [3 => ['quantity' => 5, 'estimated_unit_cost' => 50000]]);
        app(PurchaseService::class)->transition($pr, PurchaseRequestStatus::Submitted, $this->kho());   // chờ quản trị viên duyệt

        $sales = User::factory()->staff()->create();
        $page = $this->actingAs($sales)->get(route('admin.tasks'))->assertOk()
            ->assertSee('data-testid="tasks-orders"', false)->assertDontSee('data-testid="tasks-admin"', false)
            ->assertDontSee('data-testid="tasks-fulfillment"', false)->assertSee($toConfirm->code)->assertDontSee($transfer->code);
        $this->assertSame(1, $this->taskCount($page->getContent(), 'confirm'));
        $this->assertSame(app(WorkQueueService::class)->badge($sales), $this->menuCount($page->getContent()));   // số trên menu = tổng việc

        $kho = $this->kho();
        $page = $this->actingAs($kho)->get(route('admin.tasks'))->assertOk()
            ->assertSee('data-testid="tasks-fulfillment"', false)->assertSee('data-testid="tasks-purchasing"', false)
            ->assertDontSee('data-testid="tasks-orders"', false)->assertSee($toPack->code)->assertDontSee($toConfirm->code);
        $this->assertSame(1, $this->taskCount($page->getContent(), 'pack'));
        $unprinted = $this->taskCount($page->getContent(), 'unprinted');                 // chậu mẫu chưa in tem: nhiều chậu nhưng là 1 việc
        $this->assertGreaterThan(1, $unprinted);
        $this->assertLessThan($unprinted, $this->menuCount($page->getContent()));

        $admin = $this->admin();
        $page = $this->actingAs($admin)->get(route('admin.tasks'))->assertOk()->assertSee('data-testid="tasks-admin"', false)
            ->assertSee($transfer->code)->assertSee('Yêu cầu nhập chờ duyệt');
        $this->assertSame([1, 1], [$this->taskCount($page->getContent(), 'transfers'), $this->taskCount($page->getContent(), 'pr_approve')]);
        $approvals = collect(app(WorkQueueService::class)->items($admin, ['admin'], rows: false))->sum('count');
        $this->assertSame($approvals, $this->menuCount($page->getContent()));           // quản trị viên: menu chỉ đếm việc chờ duyệt
        $this->assertSame(0, $this->taskCount($page->getContent(), 'counts_scan'));      // việc nhân viên lập: không hiện cho quản trị viên
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('data-testid="dashboard-approvals"', false)
            ->assertSee('Chuyển khoản chờ xác nhận');
        $this->get(route('admin.orders.index', ['status' => 'pending_payment', 'payment_method' => 'bank_transfer']))->assertOk()
            ->assertSee($transfer->code)->assertDontSee($toConfirm->code);              // link của việc mở đúng danh sách

        $this->travel(22)->hours();                                                     // còn < 3 giờ là đơn chuyển khoản tự hủy
        $this->get(route('admin.tasks'))->assertOk()->assertSee('data-testid="task-urgent"', false);

        // Đăng nhập: nhân viên vào Việc cần làm, quản trị viên vào Thống kê
        auth()->logout();
        $this->post(route('login.post'), ['email' => $kho->email, 'password' => 'password'])->assertRedirect(route('admin.tasks'));
        auth()->logout();
        $this->post(route('login.post'), ['email' => 'admin@greenlife.test', 'password' => '123456'])->assertRedirect(route('admin.dashboard'));
    }

    public function test_warehouse_no_longer_decides_the_refund_amount(): void
    {
        $order = $this->place(cart: [1 => 2], method: PaymentMethod::Vnpay);           // 500.000đ trả trước
        $this->ipn($order->payments()->sole());
        $orders = app(OrderService::class);
        $orders->confirm($order->refresh(), $this->admin());
        $orders->ship($order->refresh(), 'GHN', 'H1', $this->kho());
        $orders->markReturning($order->refresh(), ActorType::Staff, User::factory()->staff()->create(), 'Khách không nhận');

        $form = $this->actingAs($this->kho())->get(route('admin.orders.show', $order))->assertOk()->getContent();
        $this->assertStringNotContainsString('name="refund_amount"', $form);           // không còn ô nhập tiền hoàn
        $this->assertStringContainsString('data-testid="refund-auto"', $form);
        $item = $order->items()->sole();
        $this->post(route('admin.orders.receive-return', $order), ['items' => [$item->id => ['good' => 2, 'damaged' => 0]], 'scanned' => 1,
            'refund_amount' => 1, 'note' => 'Hộp móp'])->assertSessionHas('success');  // gửi kèm ô tiền cũ: bị bỏ qua

        $refund = $order->refunds()->sole();
        $this->assertSame([500000, 'pending'], [$refund->amount, $refund->status->value]);   // trước 01/12: đề xuất 1đ
        $this->assertStringContainsString('2 chậu tốt, 0 chậu hỏng', (string) $refund->note);
        $this->assertStringContainsString('Ghi chú kho: Hộp móp', (string) $refund->note);
        $this->actingAs($this->admin())->get(route('admin.orders.show', $order))->assertOk()->assertSee('data-testid="refund-decide"', false);
    }

    public function test_admins_are_emailed_for_new_bank_transfers_and_reminded_once_before_auto_cancel(): void
    {
        Notification::fake();
        $other = User::factory()->admin()->create();
        $locked = User::factory()->admin()->create(['is_active' => false]);
        $order = $this->place(method: PaymentMethod::BankTransfer);
        $this->place();                                                                 // COD: không báo

        Notification::assertSentTo([$this->admin(), $other], BankTransferWaiting::class, fn (BankTransferWaiting $n) => ! $n->reminder && $n->code === $order->code);
        Notification::assertNotSentTo([$locked, $this->kho(), $this->customer()], BankTransferWaiting::class);
        Notification::assertSentToTimes($this->admin(), BankTransferWaiting::class, 1);
        $mail = (new BankTransferWaiting($order->id, $order->code, $order->total, 'Khách A', $order->payment_expires_at))->toMail($this->admin());
        $this->assertStringContainsString($order->code, $mail->subject);
        $this->assertStringContainsString('Xác nhận chuyển khoản', implode(' ', $mail->introLines));

        $this->artisan('orders:remind-bank-transfers')->assertSuccessful();             // còn ~24 giờ: chưa nhắc
        Notification::assertSentToTimes($this->admin(), BankTransferWaiting::class, 1);

        $this->travel(21 * 60 + 5)->minutes();                                          // còn < 3 giờ trước giờ tự hủy
        $this->artisan('orders:remind-bank-transfers')->assertSuccessful();
        $this->artisan('orders:remind-bank-transfers')->assertSuccessful();             // chạy lại: không nhắc lần 2
        Notification::assertSentToTimes($this->admin(), BankTransferWaiting::class, 2);
        Notification::assertSentTo($other, BankTransferWaiting::class, fn (BankTransferWaiting $n) => $n->reminder && $n->code === $order->code);

        // Hàng đợi chậm: tới lúc gửi mà quản trị viên đã xác nhận tiền thì thôi không gửi
        $this->actingAs($this->admin())->post(route('admin.orders.confirm-transfer', $order), ['amount' => $order->total, 'bank_ref' => 'FT1'])
            ->assertSessionHas('success');
        $this->assertFalse(BankTransferWaiting::for($order->refresh(), 'Khách A', reminder: true)->shouldSend($this->admin(), 'mail'));
    }

    public function test_changing_province_repicks_the_best_voucher_unless_the_customer_chose(): void
    {
        $zones = app(ShippingZoneService::class);
        $zones->save(null, ['name' => 'Nội thành', 'fee_percent' => 50, 'is_default' => false, 'sort_order' => 1], [self::HCM]);     // ship 15.000đ
        $zones->save(null, ['name' => 'Còn lại', 'fee_percent' => 200, 'is_default' => true, 'sort_order' => 2], []);              // ship 60.000đ
        Coupon::query()->update(['is_public' => false]);
        $this->coupon('MIENSHIP', CouponType::FreeShipping, 0);
        $this->coupon('GIAM20', CouponType::Fixed, 20000);

        $this->actingAs($this->customer())->withSession(['cart' => [5 => 1]]);
        $this->get(route('checkout.form'))->assertOk()->assertSee('data-checkout-summary', false)->assertSee('data-summary-form', false);

        $hn = $this->getJson(route('checkout.shipping-quote', ['province' => self::HN]))->assertOk();
        $this->assertSame('MIENSHIP', $hn->json('coupon'));                             // ship 60.000đ: miễn ship lợi hơn giảm 20.000đ
        $this->assertSame('MIENSHIP', session('checkout.coupon'));
        $this->assertStringContainsString('Đang dùng mã <strong>MIENSHIP</strong>', $hn->json('summary_html'));
        $this->assertStringContainsString('Đã tự áp mã tốt nhất MIENSHIP', $hn->json('messages.0.text'));

        $hcm = $this->getJson(route('checkout.shipping-quote', ['province' => self::HCM]))->assertOk();
        $this->assertSame('GIAM20', $hcm->json('coupon'));                              // ship 15.000đ: giảm 20.000đ lợi hơn
        $this->assertSame(45000 + 15000 - 20000, $hcm->json('total'));

        // Khách tự chọn mã (tại chỗ, không tải lại trang): đổi tỉnh không tự đổi mã nữa
        $this->postJson(route('checkout.coupon.apply'), ['coupon_code' => 'GIAM20', 'province' => self::HN])->assertOk()
            ->assertJsonPath('coupon', 'GIAM20')->assertJsonPath('messages.0.text', 'Đã áp dụng mã GIAM20: giảm 20.000đ.');
        $this->assertSame('GIAM20', $this->getJson(route('checkout.shipping-quote', ['province' => self::HN]))->json('coupon'));
        $this->postJson(route('checkout.coupon.remove'), ['province' => self::HN])->assertOk()->assertJsonPath('coupon', null);
        $this->assertNull($this->getJson(route('checkout.shipping-quote', ['province' => self::HN]))->json('coupon'));
        $this->postJson(route('checkout.coupon.apply'), ['coupon_code' => 'KHONGCO', 'province' => self::HN])->assertStatus(422);
    }

    private function coupon(string $code, CouponType $type, int $value): void
    {
        (new Coupon(['code' => $code, 'name' => 'Mã '.$code, 'type' => $type, 'value' => $value, 'min_order_amount' => 0, 'scope' => 'order',
            'combinable_with_tier' => true, 'usage_limit_per_user' => 1, 'is_active' => true, 'is_public' => true]))->save();
    }

    /** Số của một việc trên trang (0 khi việc không có hoặc đang trống). */
    private function taskCount(string $html, string $key): int
    {
        return preg_match('/data-task="'.$key.'".*?data-task-count>(\d+)</s', $html, $m) ? (int) $m[1] : 0;
    }

    /** Số trên mục "Việc cần làm" của menu (0 khi không hiện số). */
    private function menuCount(string $html): int
    {
        return preg_match('/data-testid="menu-tasks-count">(\d+)</', $html, $m) ? (int) $m[1] : 0;
    }
}
