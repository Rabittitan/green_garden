<?php

namespace Tests\Feature\Regression;

use App\Models\User;
use App\Services\StaffService;
use App\Services\WorkQueueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/**
 * Kiểm thử hồi quy cho đợt đánh giá dự án 04/12/2026 (Gói 1–4):
 *  - Thu hồi phiên khác khi khách đổi mật khẩu hoặc quản trị viên đặt lại mật khẩu nhân viên.
 *  - Chuẩn hóa chữ thường email (không mất xác thực khi chỉ đổi hoa/thường) + bọc lỗi SMTP khi gửi xác thực.
 *  - Header / footer cửa hàng đọc cấu hình liên hệ, có link "Mã của tôi", gắn SRI cho CDN (tắt khi E2E_STUB_CDN).
 *  - Giới hạn tần suất IPN, tối ưu đếm gọn WorkQueueService khi poll, robots.txt, OpenGraph và /sitemap.xml.
 */
class ProjectEvaluation0412Test extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_changing_password_or_resetting_staff_password_revokes_other_sessions(): void
    {
        config(['session.driver' => 'database']);
        $customer = $this->customer();
        DB::table('sessions')->insert([
            ['id' => 'stolen-session-1', 'user_id' => $customer->id, 'ip_address' => '1.2.3.4', 'user_agent' => 'Evil', 'payload' => 'x', 'last_activity' => time()],
            ['id' => 'other-user-session', 'user_id' => $this->admin()->id, 'ip_address' => '1.2.3.5', 'user_agent' => 'Admin', 'payload' => 'y', 'last_activity' => time()],
        ]);

        $this->actingAs($customer)->put(route('profile.password'), [
            'current_password' => '123456',
            'password' => 'MatKhauMoi99',
            'password_confirmation' => 'MatKhauMoi99',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertFalse(DB::table('sessions')->where('id', 'stolen-session-1')->exists(), 'Phiên khác của khách phải bị xóa khi đổi mật khẩu');
        $this->assertTrue(DB::table('sessions')->where('id', 'other-user-session')->exists(), 'Không được xóa nhầm phiên người khác');

        // Quản trị viên đặt lại mật khẩu nhân viên -> thu hồi ngay phiên đang mở của nhân viên đó
        $staff = User::factory()->staff()->create();
        DB::table('sessions')->insert([
            'id' => 'staff-old-session', 'user_id' => $staff->id, 'ip_address' => '1.2.3.6', 'user_agent' => 'StaffPC', 'payload' => 'z', 'last_activity' => time(),
        ]);
        app(StaffService::class)->update($staff, $staff->name, ['orders'], true, 'MatKhauNV888');
        $this->assertFalse(DB::table('sessions')->where('id', 'staff-old-session')->exists(), 'Phiên nhân viên cũ phải bị thu hồi khi đặt lại mật khẩu');
    }

    public function test_case_only_email_edit_keeps_verification_and_smtp_failure_never_500s(): void
    {
        Notification::fake();
        $customer = $this->customer();
        $this->assertTrue($customer->hasVerifiedEmail());

        // Gửi cùng email nhưng viết hoa: không được coi là đổi email, không xóa email_verified_at
        $this->actingAs($customer)->put(route('profile.update'), [
            'name' => $customer->name,
            'email' => '  KHACH@GREENLIFE.TEST  ',
            'phone' => $customer->phone,
        ])->assertRedirect()->assertSessionHas('success', 'Đã cập nhật thông tin cá nhân.');

        $customer->refresh();
        $this->assertSame('khach@greenlife.test', $customer->email);
        $this->assertTrue($customer->hasVerifiedEmail());
        Notification::assertNothingSent();

        // Khi SMTP ném lỗi lúc đổi sang email mới thật sự: vẫn lưu tài khoản và chuyển hướng 302, không nổ HTTP 500
        Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP connection refused'));
        $res = $this->actingAs($customer)->put(route('profile.update'), [
            'name' => $customer->name,
            'email' => 'Moi@Example.com',
            'phone' => $customer->phone,
        ]);
        $res->assertRedirect(route('verification.notice'));
        $this->assertSame('moi@example.com', $customer->refresh()->email);
        unset($res);
        Mail::clearResolvedInstances();
    }

    public function test_storefront_contact_config_coupon_menu_sri_and_seo_endpoints(): void
    {
        config([
            'shop.seller.phone' => '0988 123 456',
            'shop.seller.email' => 'cskh@greengarden.vn',
            'shop.cdn_sri' => true,
        ]);

        $home = $this->actingAs($this->customer())->get(route('home'))->assertOk()->getContent();
        $this->assertStringContainsString('0988 123 456', $home);
        $this->assertStringContainsString('tel:0988123456', $home);
        $this->assertStringContainsString('mailto:cskh@greengarden.vn', $home);
        $this->assertStringNotContainsString('lienhe@GreenGarden.test', $home);
        $this->assertStringContainsString(route('account.coupons'), $home);
        $this->assertStringContainsString('integrity="sha384-', $home);

        // Chế độ giả lập CDN E2E: tự bỏ thuộc tính integrity để trình duyệt không chặn stub rỗng
        config(['shop.cdn_sri' => false]);
        $this->assertStringNotContainsString('integrity="sha384-', $this->get(route('home'))->assertOk()->getContent());

        // Trang chi tiết cây có OpenGraph + canonical; /sitemap.xml trả XML hợp lệ; robots.txt chặn /admin
        $plantHtml = $this->get(route('plants.show', 1))->assertOk()->getContent();
        $this->assertStringContainsString('property="og:type" content="product"', $plantHtml);
        $this->assertStringContainsString('rel="canonical"', $plantHtml);

        $sitemap = $this->get(route('sitemap'))->assertOk();
        $this->assertStringContainsString('application/xml', (string) $sitemap->headers->get('Content-Type'));
        $this->assertStringContainsString(route('plants.show', 1), $sitemap->getContent());

        $robots = (string) file_get_contents(public_path('robots.txt'));
        $this->assertStringContainsString('Disallow: /admin', $robots);
    }

    public function test_work_queue_slim_poll_matches_full_badge(): void
    {
        $admin = $this->admin();
        $kho = $this->kho();
        $this->place();

        $queue = app(WorkQueueService::class);
        // Request mới: poll gọi badge() trước (chế độ slim EXISTS), kết quả phải khớp tuyệt đối với khi gọi items() (chế độ full)
        $slimAdmin = $queue->badge($admin);
        $slimKho = $queue->badge($kho);

        request()->attributes->remove("work_queue.counts.{$admin->id}.slim");
        request()->attributes->remove("work_queue.counts.{$kho->id}.slim");
        $queue->items($admin);
        $queue->items($kho);

        $this->assertSame($slimAdmin, $queue->badge($admin));
        $this->assertSame($slimKho, $queue->badge($kho));
    }
}
