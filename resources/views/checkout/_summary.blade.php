{{-- Khung tóm tắt đơn ở trang đặt hàng: báo giá + mã đang dùng + danh sách voucher. Dùng chung cho lần mở trang và
     cho JSON khi khách đổi tỉnh / đổi mã (CheckoutController::summaryJson), nên con số luôn từ cùng một chỗ. --}}
<div class="d-flex justify-content-between align-items-center mb-2">
    <h2 class="h6 fw-bold mb-0">Đơn hàng của bạn</h2>
    <span class="badge gg-tier"><i class="fa fa-crown"></i> Hạng {{ $quote->tier->name }}</span>
</div>
<ul class="list-group list-group-flush mb-2">
    @foreach($quote->lines as $line)
        <li class="list-group-item px-0">
            <div class="d-flex justify-content-between">
                <span>{{ $line->plant->name }} <span class="text-muted">× {{ $line->quantity }}</span>
                    @if($line->flashItem)<span class="badge bg-danger"><i class="fa fa-bolt"></i> Sale</span>
                        <div class="small text-muted"><s>@money($line->listPrice())</s> → <span class="text-danger">@money($line->unitPrice)</span></div>@endif</span>
                <span>@money($line->subtotal())</span>
            </div>
            @if($line->memberDiscount + $line->couponDiscount > 0)
                <div class="small text-danger text-end">−@money($line->memberDiscount + $line->couponDiscount)</div>
            @endif
        </li>
    @endforeach
</ul>
<table class="table table-sm mb-2">
    <tr><td>Tạm tính</td><td class="text-end">@money($quote->subtotal())</td></tr>
    @if($quote->memberDiscount() > 0)
        <tr class="text-danger"><td>Ưu đãi hạng {{ $quote->tier->name }} ({{ $quote->memberDiscountPercent }}%)</td><td class="text-end">−@money($quote->memberDiscount())</td></tr>
    @endif
    @if($quote->couponDiscount() > 0)
        <tr class="text-danger"><td>Mã {{ $quote->coupon->code }}</td><td class="text-end">−@money($quote->couponDiscount())</td></tr>
    @endif
    <tr><td>Phí vận chuyển <span class="small text-muted d-block">theo cây, số lượng và tỉnh nhận hàng</span></td><td class="text-end" data-quote-shipping>{{ $quote->shippingFee > 0 ? \App\Support\Format::money($quote->shippingFee) : 'Miễn phí' }}</td></tr>
    @if($quote->shippingDiscount > 0)
        <tr class="text-danger"><td>Mã {{ $quote->coupon->code }} (giảm ship)</td><td class="text-end">−@money($quote->shippingDiscount)</td></tr>
    @endif
    <tr class="fs-5 fw-bold"><td class="border-0 pt-3">Tổng thanh toán</td><td class="text-end text-green border-0 pt-3" data-quote-total>@money($quote->total())</td></tr>
</table>
@foreach($quote->notices as $notice)
    <div class="alert alert-info small py-2">{{ $notice }}</div>
@endforeach

{{-- Mã giảm giá (01/12: thu gọn theo góp ý chủ shop): chỉ hiện mã đang dùng + nút "Mã của tôi"; bấm nút mới mở danh sách,
     mã tốt nhất đứng đầu có nhãn "Tốt nhất", mã chưa dùng được gom vào mục riêng, ô gõ mã khác nằm cuối danh sách.
     <details> là HTML thường: không có JS vẫn mở được. Các form có data-summary-form: trang đặt hàng gửi tại chỗ (JSON). --}}
@php
    $usableOffers = collect($offers)->filter(fn ($o) => $o->usable())
        ->sort(fn ($a, $b) => [$b->best, $b->saving] <=> [$a->best, $a->saving])->values();
    $blockedOffers = collect($offers)->reject(fn ($o) => $o->usable())->values();
@endphp
<div class="gg-voucher-box border rounded-3 p-2" data-testid="voucher-box">
    @if($quote->coupon)
        <form action="{{ route('checkout.coupon.remove') }}" method="POST" class="d-flex justify-content-between align-items-center gap-2" data-summary-form>
            @csrf
            <span class="small"><i class="fa fa-ticket text-success"></i> Đang dùng mã <strong>{{ $quote->coupon->code }}</strong>
                · giảm @money($quote->couponBenefit())
                @if($autoCoupon)<span class="badge bg-success-subtle text-success-emphasis">tự chọn mã tốt nhất</span>@endif</span>
            <button class="btn btn-sm btn-outline-danger text-nowrap">Bỏ mã</button>
        </form>
    @else
        <div class="small text-muted"><i class="fa fa-ticket"></i> Chưa dùng mã giảm giá.</div>
    @endif
    <details class="gg-voucher-picker mt-2" data-testid="voucher-picker">
        <summary class="btn btn-sm btn-outline-green w-100" data-testid="voucher-open">
            <i class="fa fa-wallet"></i> Mã của tôi
            @if($usableOffers->isNotEmpty())<span class="badge bg-success ms-1">{{ $usableOffers->count() }} dùng được</span>@endif
        </summary>
        <div class="gg-voucher-panel mt-2">
            <div class="d-grid gap-2" data-testid="voucher-list">
                @forelse($usableOffers as $o)
                    @php $current = $quote->coupon?->code === $o->coupon->code; @endphp
                    <div class="border rounded-3 p-2 small d-flex align-items-center gap-2 bg-white {{ $o->best ? 'gg-voucher-best' : '' }} {{ $current ? 'border-success' : '' }}"
                         data-voucher="{{ $o->coupon->code }}">
                        <i class="fa {{ $o->coupon->owner_user_id ? 'fa-gift' : 'fa-ticket' }} text-success"></i>
                        <div class="flex-grow-1">
                            <div><strong>{{ $o->coupon->code }}</strong> · {{ $o->coupon->benefitText() }}
                                @if($o->best)<span class="badge bg-success" data-testid="voucher-best"><i class="fa fa-star"></i> Tốt nhất</span>@endif
                                @if($o->coupon->owner_user_id)<span class="badge bg-light text-dark border">Mã của bạn</span>@endif</div>
                            <div class="text-success">Tiết kiệm thêm @money($o->saving)
                                @if($o->coupon->ends_at)<span class="text-muted"> · hạn @vndt($o->coupon->ends_at)</span>@endif</div>
                        </div>
                        @if($current)
                            <span class="badge bg-success">Đang dùng</span>
                        @else
                            <form action="{{ route('checkout.coupon.apply') }}" method="POST" data-summary-form>@csrf
                                <input type="hidden" name="coupon_code" value="{{ $o->coupon->code }}">
                                <button class="btn btn-sm btn-outline-success text-nowrap">Dùng mã</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <div class="small text-muted">Chưa có mã nào dùng được cho đơn này.</div>
                @endforelse
            </div>
            @if($blockedOffers->isNotEmpty())
                <details class="mt-2">
                    <summary class="small text-muted">Chưa dùng được ({{ $blockedOffers->count() }})</summary>
                    <div class="d-grid gap-2 mt-2">
                        @foreach($blockedOffers as $o)
                            <div class="border rounded-3 p-2 small bg-light text-muted" data-voucher="{{ $o->coupon->code }}">
                                <strong>{{ $o->coupon->code }}</strong> · {{ $o->coupon->benefitText() }}
                                <div class="text-danger-emphasis" data-testid="voucher-reason">{{ $o->reason }}</div>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
            <form action="{{ route('checkout.coupon.apply') }}" method="POST" class="input-group input-group-sm mt-2" data-summary-form>
                @csrf
                <input type="text" name="coupon_code" class="form-control" placeholder="Có mã khác? Nhập mã" value="{{ old('coupon_code') }}" maxlength="40" aria-label="Mã giảm giá">
                <button class="btn btn-outline-green">Áp dụng</button>
            </form>
        </div>
    </details>
</div>

@if($nextTier)
    <div class="small text-muted mt-3"><i class="fa fa-crown text-warning"></i>
        Mua thêm @money(max(0, $nextTier->min_spend - $user->lifetime_spend)) để lên hạng {{ $nextTier->name }} (giảm {{ $nextTier->discount_percent }}%).</div>
@endif
