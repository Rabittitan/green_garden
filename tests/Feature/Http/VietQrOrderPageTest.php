<?php

namespace Tests\Feature\Http;

use App\Enums\PaymentMethod;
use App\Services\PaymentService;
use App\Support\VietQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

/** 02/12 (chủ shop: "thanh toán thêm cái QR nữa"): đơn chuyển khoản chờ thanh toán hiện mã QR VietQR cạnh thông tin chữ. */
class VietQrOrderPageTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shop.bank_transfer.account_no' => '0011012345678', 'shop.bank_transfer.bank_bin' => '970436']);
    }

    public function test_pending_bank_transfer_order_shows_the_qr_with_amount_and_code(): void
    {
        $order = $this->place(method: PaymentMethod::BankTransfer);
        $qr = VietQr::payload('970436', '0011012345678', $order->total, $order->code);

        $this->actingAs($this->customer())->get(route('orders.show', $order))->assertOk()
            ->assertSee('data-testid="vietqr"', false)->assertSee('data-vietqr="'.$qr.'"', false)
            ->assertSee('js/vendor/qrcode-generator-2.0.4.js', false)->assertSee('js/vietqr.js', false);
    }

    public function test_no_qr_without_bin_for_other_methods_or_once_paid(): void
    {
        $order = $this->place(method: PaymentMethod::BankTransfer);
        config(['shop.bank_transfer.bank_bin' => '']);                                   // chưa khai mã ngân hàng: chỉ thông tin chữ
        $this->actingAs($this->customer())->get(route('orders.show', $order))->assertOk()
            ->assertSee('data-testid="bank-transfer-info"', false)->assertDontSee('data-testid="vietqr"', false)
            ->assertDontSee('js/vietqr.js', false);

        config(['shop.bank_transfer.bank_bin' => '970436']);
        $cod = $this->place();
        $this->get(route('orders.show', $cod))->assertOk()->assertDontSee('data-testid="vietqr"', false);

        app(PaymentService::class)->confirmBankTransfer($order->refresh(), $order->total, 'VCB-123', $this->admin());   // shop đã nhận tiền
        $this->get(route('orders.show', $order))->assertOk()->assertDontSee('data-testid="vietqr"', false);
    }
}
