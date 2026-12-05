@extends('layouts.app')
@section('title', 'Thanh toán VNPAY-QR · ' . $payment->order->code)

@section('content')
@php
    $bank = config('shop.bank_transfer');
    $order = $payment->order;
    $qrPayload = \App\Support\VietQr::payload($payment->amount, $order->code, $bank['bank_name'] ?? null, $bank['account_no'] ?? null);
    $returnUrl = $query['vnp_ReturnUrl'] ?? route('payment.vnpay.return');
@endphp
<div class="row justify-content-center">
    <div class="col-lg-8">
        <div class="gg-pay-qr-card" data-testid="vnpay-qr-checkout">
            <div class="gg-pay-qr-head">
                <span class="gg-pay-qr-badge"><i class="fa fa-qrcode"></i> VNPAY<em>QR</em> · Cổng thanh toán trực tuyến</span>
                @if($order->payment_expires_at)
                    <span class="gg-pay-qr-timer"><i class="fa fa-clock"></i> Hết hạn sau
                        <span data-pay-countdown="{{ $order->payment_expires_at->toIso8601String() }}">15:00</span></span>
                @endif
            </div>

            <div class="p-3 p-md-4">
                <div class="row g-4 align-items-center">
                    <div class="col-md-5 text-center">
                        <div class="gg-pay-qr-box">
                            <div class="small fw-bold text-uppercase text-primary mb-2">Quét mã để thanh toán</div>
                            <div class="gg-pay-qr-svg" data-payment-qr="{{ $qrPayload }}" aria-label="Mã VNPAY-QR đơn {{ $order->code }}"></div>
                            <div class="small text-muted mt-2">Hỗ trợ hơn 40 ứng dụng Ngân hàng &amp; Ví VNPAY</div>
                        </div>
                    </div>

                    <div class="col-md-7">
                        <h5 class="fw-bold mb-3">Chi tiết giao dịch</h5>
                        <div class="gg-pay-meta-row">
                            <span class="text-muted">Đơn vị chấp nhận thanh toán</span>
                            <strong>{{ $bank['account_name'] ?: 'GREENGARDEN SHOP' }}</strong>
                        </div>
                        <div class="gg-pay-meta-row">
                            <span class="text-muted">Mã đơn hàng</span>
                            <strong>{{ $order->code }}</strong>
                        </div>
                        <div class="gg-pay-meta-row">
                            <span class="text-muted">Mã tham chiếu giao dịch</span>
                            <code>{{ $payment->txn_ref }}</code>
                        </div>
                        <div class="gg-pay-meta-row">
                            <span class="text-muted">Số tiền thanh toán</span>
                            <span>
                                <strong class="text-danger fs-4">@money($payment->amount)</strong>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 ms-1" data-copy-value="{{ $payment->amount }}"><i class="fa fa-copy"></i> Chép</button>
                            </span>
                        </div>
                        <div class="gg-pay-meta-row">
                            <span class="text-muted">Nội dung chuyển khoản (NDCK)</span>
                            <span class="d-inline-flex flex-wrap align-items-center gap-2">
                                <span class="gg-pay-ndck" data-testid="vnpay-ndck">{{ $order->code }}</span>
                                <button type="button" class="btn btn-sm btn-outline-green py-0 px-2" data-copy-value="{{ $order->code }}"><i class="fa fa-copy"></i> Sao chép</button>
                            </span>
                        </div>

                        <div class="alert alert-light border small mt-3 mb-0">
                            <div class="fw-semibold mb-2"><i class="fa fa-flask text-warning"></i> Xác nhận giao dịch (môi trường phát triển · giả lập IPN có chữ ký):</div>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach(['success' => ['btn-green', 'fa-circle-check', 'Đã quét mã · Thanh toán thành công'], 'fail' => ['btn-outline-danger', 'fa-xmark', 'Hủy / thất bại']] as $outcome => [$cls, $icon, $label])
                                    <form action="{{ route('payment.fake.submit') }}" method="POST">
                                        @csrf
                                        <input type="hidden" name="vnp_TxnRef" value="{{ $payment->txn_ref }}">
                                        <input type="hidden" name="return_url" value="{{ $returnUrl }}">
                                        <input type="hidden" name="outcome" value="{{ $outcome }}">
                                        <button class="btn {{ $cls }}"><i class="fa {{ $icon }} me-1"></i> {{ $label }}</button>
                                    </form>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/vendor/qrcode-generator-2.0.4.js') }}"></script>
<script src="{{ asset('js/payment-qr.js') }}?v={{ @filemtime(public_path('js/payment-qr.js')) }}"></script>
@endpush
