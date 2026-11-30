@extends('layouts.admin')
@section('title', 'Phí vận chuyển')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h4 class="text-green fw-bold mb-0"><i class="fa fa-truck-fast"></i> Phí vận chuyển</h4>
    <a href="{{ route('admin.shipping-zones.create') }}" class="btn btn-green"><i class="fa fa-plus"></i> Thêm vùng</a>
</div>
@php
    $calc = app(\App\Services\ShippingFeeCalculator::class);
    [$b, $x] = [(int) config('shop.shipping.default_base_fee'), (int) config('shop.shipping.default_extra_fee')];
    $one = $calc::parcelFee([['base' => $b, 'extra' => $x, 'qty' => 1]]);
    $ten = $calc::parcelFee([['base' => $b, 'extra' => $x, 'qty' => 10]]);
@endphp
<p class="small text-muted" data-testid="shipping-formula">Phí ship mỗi đơn = <strong>phí gốc cao nhất</strong> trong đơn (tính 1 lần) + <strong>phí mỗi cây thêm</strong> của từng cây còn lại,
    rồi nhân <strong>hệ số %</strong> của vùng nhận hàng và làm tròn lên {{ \App\Support\Format::money((int) config('shop.shipping.round_to')) }}.
    Phí gốc và phí mỗi cây thêm nhập ở form từng cây. Tỉnh chưa gán vùng dùng <strong>vùng mặc định</strong>@if($zones->isEmpty()) (chưa có vùng nào: hệ số 100%)@endif.
    Đơn đạt ngưỡng miễn ship (chung {{ \App\Support\Format::money(config('shop.shipping.free_min_order')) }} hoặc theo hạng) vẫn miễn phí.</p>

<div class="row g-3">
    @foreach($zones as $z)
        <div class="col-lg-6">
            <div class="gg-panel gg-panel-body h-100">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div><div class="fw-bold fs-5">{{ $z->name }} @if($z->is_default)<span class="badge bg-success">Mặc định</span>@endif</div>
                        <div class="small">Hệ số <strong>{{ $z->fee_percent }}%</strong></div>
                        <div class="small text-muted">Ví dụ cây gốc @money($b), thêm @money($x)/cây: 1 cây @money($calc->applyZone($one, $z)) · 10 cây @money($calc->applyZone($ten, $z))</div></div>
                    <a href="{{ route('admin.shipping-zones.edit', $z) }}" class="btn btn-sm btn-outline-success">Sửa</a>
                </div>
                <div class="small mt-2"><strong>{{ $z->provinces->count() }}</strong> tỉnh/thành:
                    {{ $z->provinces->pluck('province')->implode(', ') ?: ($z->is_default ? 'mọi tỉnh chưa gán vùng' : '—') }}</div>
            </div>
        </div>
    @endforeach
</div>
@if($zones->isNotEmpty() && $unassigned)
    <p class="small text-muted mt-3">Tỉnh chưa gán vùng (đang dùng vùng mặc định): {{ implode(', ', $unassigned) }}.</p>
@endif
@endsection
