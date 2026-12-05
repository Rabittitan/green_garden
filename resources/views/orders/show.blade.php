@extends('layouts.app')
@section('title', 'Đơn hàng ' . $order->code)

@section('content')
{{-- Tự cập nhật khi đơn đổi trạng thái (01/12): js/live-status.js hỏi mỗi 20 giây, khác thì tải lại (trừ khi đang gõ) --}}
<div hidden data-live-url="{{ route('orders.live', $order) }}" data-live-token="{{ \App\Support\LiveToken::order($order) }}" data-live-mode="reload"></div>
@php
    use App\Enums\OrderStatus as OS;
    // Thanh tiến trình: mỗi bước là một MỐC đã đạt, chỉ suy ra từ trạng thái hiện tại (không truy vấn).
    // Không có bước "Thanh toán" (đơn COD trả tiền khi nhận hàng); tình trạng tiền xem ở huy hiệu thanh toán.
    // Tên bước KHÁC nhãn trạng thái để chữ "Chờ xác nhận", "Chờ thanh toán"... chỉ xuất hiện khi đơn thật sự ở trạng thái đó.
    $steps = ['Đặt hàng', 'Xác nhận', 'Giao hàng', 'Nhận hàng'];
    $done = match ($order->status) {
        OS::PendingPayment => 0, OS::Pending => 1, OS::Confirmed => 2, OS::Shipping => 3,
        OS::Completed, OS::Returning, OS::Returned => 4, OS::Cancelled => null,
    };
@endphp
@include('account._nav')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <a href="{{ route('orders.index') }}" class="text-green text-decoration-none small"><i class="fa fa-arrow-left"></i> Đơn hàng của tôi</a>
        <h1 class="h3 fw-bold mt-1 mb-0">Đơn hàng {{ $order->code }}</h1>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="badge rounded-pill bg-{{ $order->status->color() }} fs-6">{{ $order->status->label() }}</span>
        <span class="badge rounded-pill bg-{{ $order->payment_status->color() }} fs-6">{{ $order->payment_status->label() }}</span>
        <a href="{{ route('orders.invoice', $order) }}" class="btn btn-sm btn-outline-green" target="_blank" rel="noopener"><i class="fa fa-print"></i> In hóa đơn</a>
    </div>
</div>

@if($done !== null)
    <div class="gg-panel gg-panel-body mb-3">
        <ol class="gg-progress">
            @foreach($steps as $i => $step)
                <li class="{{ $i < $done ? 'done' : ($i === $done ? 'current' : '') }}">
                    <span>@if($i < $done)<i class="fa fa-check"></i>@else{{ $i + 1 }}@endif</span>{{ $step }}
                </li>
            @endforeach
        </ol>
    </div>
@endif

{{-- ===== VIỆC CẦN LÀM ===== --}}
@if($order->status === OS::Completed && $order->items->contains(fn ($i) => ! isset($myReviews[$i->plant_id]) && $i->plant?->is_active && ! $i->plant->trashed()))
    <div class="alert alert-success"><i class="fa fa-star"></i> Đơn đã giao thành công. Hãy <strong>đánh giá cây bạn đã nhận</strong> để giúp người mua sau. Đánh giá được đăng ngay.</div>
@endif
@if($order->status === \App\Enums\OrderStatus::PendingPayment)
    @php
        $isVnpay = $order->payment_method === \App\Enums\PaymentMethod::Vnpay;
        $qrPayload = \App\Support\VietQr::payload($order->total, $order->code, $bank['bank_name'] ?? null, $bank['account_no'] ?? null);
    @endphp
    <div class="gg-pay-qr-card mb-4" data-testid="order-payment-qr">
        <div class="gg-pay-qr-head">
            <span class="gg-pay-qr-badge"><i class="fa fa-qrcode"></i> {{ $isVnpay ? 'VNPAY' : 'VIET' }}<em>QR</em> · Quét mã thanh toán đơn hàng</span>
            @if($order->payment_expires_at)
                <span class="gg-pay-qr-timer"><i class="fa fa-hourglass-half"></i> Giữ hàng tới @vndt($order->payment_expires_at)
                    (<span data-pay-countdown="{{ $order->payment_expires_at->toIso8601String() }}">--:--</span>)</span>
            @endif
        </div>
        <div class="p-3 p-md-4">
            <div class="row g-4 align-items-center">
                <div class="col-md-4 text-center">
                    <div class="gg-pay-qr-box">
                        <div class="gg-pay-qr-svg" data-payment-qr="{{ $qrPayload }}" aria-label="Mã QR thanh toán đơn {{ $order->code }}"></div>
                        <div class="small fw-semibold text-primary mt-2">{{ $isVnpay ? 'VNPAY-QR · Napas 247' : 'VietQR · Napas 247' }}</div>
                        <div class="small text-muted">Mở App Ngân hàng / Ví điện tử để quét</div>
                    </div>
                </div>
                <div class="col-md-8">
                    <h6 class="fw-bold mb-2"><i class="fa {{ $isVnpay ? 'fa-shield-halved text-primary' : 'fa-building-columns text-green' }}"></i>
                        {{ $isVnpay ? 'Thông tin thanh toán VNPAY-QR' : 'Thông tin chuyển khoản' }}</h6>
                    <div class="gg-pay-meta-row">
                        <span class="text-muted">Đơn vị thụ hưởng</span>
                        <strong>{{ $bank['account_name'] ?: 'GREENGARDEN SHOP' }}</strong>
                    </div>
                    <div class="gg-pay-meta-row">
                        <span class="text-muted">Ngân hàng{{ ! empty($bank['account_no']) ? ' / Số tài khoản' : '' }}</span>
                        <span><strong>{{ $bank['bank_name'] ?: 'Vietcombank' }}</strong>
                            @if(! empty($bank['account_no']))
                                · <code>{{ $bank['account_no'] }}</code>
                                <button type="button" class="btn btn-sm btn-link p-0 ms-1 text-decoration-none" data-copy-value="{{ $bank['account_no'] }}"><i class="fa fa-copy"></i> Chép</button>
                            @endif
                        </span>
                    </div>
                    <div class="gg-pay-meta-row">
                        <span class="text-muted">Số tiền cần thanh toán</span>
                        <span>
                            <strong class="text-danger fs-5">@money($order->total)</strong>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2 ms-1" data-copy-value="{{ $order->total }}"><i class="fa fa-copy"></i> Chép số tiền</button>
                        </span>
                    </div>
                    <div class="gg-pay-meta-row">
                        <span class="text-muted">Nội dung chuyển khoản (NDCK)</span>
                        <span class="d-inline-flex flex-wrap align-items-center gap-2">
                            <span class="gg-pay-ndck" data-testid="payment-ndck">{{ $order->code }}</span>
                            <button type="button" class="btn btn-sm btn-outline-green py-0 px-2" data-copy-value="{{ $order->code }}"><i class="fa fa-copy"></i> Sao chép mã đơn</button>
                        </span>
                    </div>
                    <div class="small text-muted mt-2">
                        Mã QR đã điền sẵn đúng số tiền và nội dung chuyển khoản <strong>{{ $order->code }}</strong>. Quá hạn chưa thanh toán, đơn sẽ tự hủy để trả cây về kệ.
                    </div>
                    @can('pay', $order)
                        {{-- POST + CSRF: mở cổng VNPay xác nhận giao dịch là thao tác ghi, không để link GET kích hoạt --}}
                        <form method="POST" action="{{ route('orders.pay', $order) }}" class="mt-3">
                            @csrf
                            <button class="btn btn-green"><i class="fa fa-arrow-up-right-from-square me-1"></i> Mở cổng VNPay / Xác nhận đã thanh toán @money($order->total)</button>
                        </form>
                    @endcan
                </div>
            </div>
        </div>
    </div>
@endif
@if($order->status === \App\Enums\OrderStatus::Returning && $order->completed_at)
    <div class="alert alert-secondary">
        <i class="fa fa-box"></i> <strong>Hướng dẫn trả hàng:</strong> gửi cây về <strong>{{ config('shop.return_address') }}</strong>,
        ghi mã đơn <strong>{{ $order->code }}</strong> bên ngoài gói hàng. Shop kiểm tra khi nhận và hoàn tiền theo tình trạng thực tế.
    </div>
@endif
@if($order->payment_status === \App\Enums\PaymentStatus::RefundPending)
    <div class="alert alert-info"><i class="fa fa-rotate-left"></i> Shop đang hoàn @money($order->payments->where('type', \App\Enums\PaymentType::Refund)->where('status', \App\Enums\PaymentState::Pending)->sum('amount')) cho bạn.</div>
@endif

<div class="row g-4 mt-1">
    <div class="col-md-4">
        <div class="gg-panel gg-panel-body mb-3">
            <h2 class="h6 fw-bold">Thông tin giao hàng</h2>
            <div>{{ $order->recipient_name }} · {{ $order->phone }}</div>
            <div>{{ $order->full_address }}</div>
            <div class="text-muted mt-2">Ngày đặt: @vndt($order->placed_at)</div>
            <div class="text-muted">Thanh toán: {{ $order->payment_method->label() }}</div>
            @if($order->tracking_code)
                <div class="mt-2">Vận chuyển: <strong>{{ $order->shipping_carrier }}</strong> · Mã vận đơn <strong>{{ $order->tracking_code }}</strong></div>
            @endif
        </div>

        {{-- Ghi chú cho shop: sửa được tới khi shop xác nhận đơn --}}
        <div class="gg-panel gg-panel-body mb-3" id="ghi-chu">
            <h2 class="h6 fw-bold"><i class="fa fa-note-sticky text-green"></i> Ghi chú cho shop</h2>
            @can('updateNote', $order)
                <form action="{{ route('orders.note', $order) }}" method="POST">
                    @csrf
                    <label class="visually-hidden" for="order-note">Ghi chú cho shop</label>
                    <textarea id="order-note" name="note" rows="3" maxlength="1000" class="form-control mb-2 @error('note') is-invalid @enderror"
                              placeholder="VD: giao giờ hành chính, gọi trước khi giao, gói làm quà...">{{ old('note', $order->note) }}</textarea>
                    @error('note') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    <button class="btn btn-sm btn-green">Lưu ghi chú</button>
                    <span class="small text-muted ms-1">Sửa được tới khi shop xác nhận đơn.</span>
                </form>
            @else
                <div class="{{ $order->note ? '' : 'text-muted' }}" style="white-space: pre-line">{{ $order->note ?: 'Không có ghi chú.' }}</div>
            @endcan
        </div>

        <div class="gg-panel gg-panel-body mb-3">
            <h2 class="h6 fw-bold mb-3">Tiến trình</h2>
            <ul class="gg-timeline mb-0">
                @foreach($order->histories as $h)
                    <li><span class="text-muted">@vndt($h->created_at)</span> — {{ $h->to_status->label() }}
                        @if($h->note) <span class="text-muted">({{ $h->note }})</span> @endif</li>
                @endforeach
            </ul>
        </div>

        @can('cancel', $order)
            <form action="{{ route('orders.cancel', $order) }}" method="POST" class="gg-panel gg-panel-body mb-3"
                  onsubmit="return confirm('Hủy đơn {{ $order->code }}?')">
                @csrf
                <label class="form-label fw-bold">Hủy đơn</label>
                <input name="reason" class="form-control mb-2 @error('reason') is-invalid @enderror" placeholder="Lý do hủy" required maxlength="255">
                <button class="btn btn-outline-danger btn-sm">Hủy đơn hàng</button>
            </form>
        @endcan
        @can('requestReturn', $order)
            <form action="{{ route('orders.return', $order) }}" method="POST" class="gg-panel gg-panel-body"
                  onsubmit="return confirm('Gửi yêu cầu trả hàng cho đơn {{ $order->code }}?')">
                @csrf
                <label class="form-label fw-bold">Trả hàng (trong {{ config('shop.return_window_days') }} ngày sau khi nhận)</label>
                <input name="reason" class="form-control mb-2" placeholder="Lý do: cây héo, gãy, sai mẫu..." required maxlength="255">
                <button class="btn btn-outline-secondary btn-sm">Yêu cầu trả hàng</button>
            </form>
        @endcan
    </div>

    <div class="col-md-8">
        <div class="gg-panel table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr class="small text-muted"><th>Cây</th><th>Đơn giá</th><th>SL</th><th>Giảm</th><th class="text-end">Thành tiền</th></tr></thead>
            <tbody>
                @foreach($order->items as $item)
                    <tr>
                        <td>{{ $item->plant_name }}
                            @if($item->returned_good_qty + $item->returned_damaged_qty > 0)
                                <div class="small text-muted">Đã hoàn: {{ $item->returned_good_qty + $item->returned_damaged_qty }}</div>
                            @endif
                            {{-- Đơn đã nhận hàng: mời đánh giá (chỉ khi cây còn bán, vì trang cây ngừng bán trả 404) --}}
                            @if($order->status === OS::Completed && $item->plant?->is_active && ! $item->plant->trashed())
                                @php $mine = $myReviews[$item->plant_id] ?? null; @endphp
                                <div class="mt-1">
                                    @if($mine)
                                        <a href="{{ route('plants.show', $item->plant_id) }}#reviews" class="btn btn-sm btn-outline-secondary py-0">
                                            <span class="gg-stars">{{ str_repeat('★', $mine->rating) }}</span> Đã đánh giá · Sửa</a>
                                    @else
                                        <a href="{{ route('plants.show', $item->plant_id) }}#reviews" class="btn btn-sm btn-green py-0"><i class="fa fa-star"></i> Đánh giá cây này</a>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td>@money($item->unit_price)</td>
                        <td>{{ $item->quantity }}</td>
                        <td class="text-danger">{{ $item->member_discount + $item->coupon_discount > 0 ? '−'.\App\Support\Format::money($item->member_discount + $item->coupon_discount) : '' }}</td>
                        <td class="text-end">@money($item->line_total)</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr><td colspan="4" class="text-end">Tạm tính</td><td class="text-end">@money($order->subtotal)</td></tr>
                @if($order->member_discount > 0)
                    <tr class="text-danger"><td colspan="4" class="text-end">Ưu đãi hạng {{ $order->tier->name }} ({{ $order->member_discount_percent }}%)</td><td class="text-end">−@money($order->member_discount)</td></tr>
                @endif
                @if($order->coupon_discount > 0)
                    <tr class="text-danger"><td colspan="4" class="text-end">Mã {{ $order->coupon_code }}</td><td class="text-end">−@money($order->coupon_discount)</td></tr>
                @endif
                <tr><td colspan="4" class="text-end">Phí vận chuyển</td><td class="text-end">{{ $order->shipping_fee > 0 ? \App\Support\Format::money($order->shipping_fee) : 'Miễn phí' }}</td></tr>
                @if($order->shipping_discount > 0)
                    <tr class="text-danger"><td colspan="4" class="text-end">Giảm phí ship ({{ $order->coupon_code }})</td><td class="text-end">−@money($order->shipping_discount)</td></tr>
                @endif
                <tr><th colspan="4" class="text-end">Tổng cộng</th><th class="text-end text-green fs-5">@money($order->total)</th></tr>
                @if($order->paid_amount > 0)
                    <tr><td colspan="4" class="text-end">Đã thanh toán</td><td class="text-end">@money($order->paid_amount)</td></tr>
                @endif
                @if($order->refunded_amount > 0)
                    <tr><td colspan="4" class="text-end">Đã hoàn lại</td><td class="text-end">@money($order->refunded_amount)</td></tr>
                @endif
            </tfoot>
        </table>
        </div>
    </div>
</div>
@endsection

@push('scripts')
@if($order->status === \App\Enums\OrderStatus::PendingPayment)
<script src="{{ asset('js/vendor/qrcode-generator-2.0.4.js') }}"></script>
<script src="{{ asset('js/payment-qr.js') }}?v={{ @filemtime(public_path('js/payment-qr.js')) }}"></script>
@endif
<script src="{{ asset('js/live-status.js') }}?v={{ @filemtime(public_path('js/live-status.js')) }}"></script>
@endpush
