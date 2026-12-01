@extends('layouts.admin')
@section('title', 'Mã '.$coupon->code)

@section('content')
@php
    $applied = $totals->get('applied');
    $released = $totals->get('released');
    $life = $coupon->lifecycle();
@endphp
<a href="{{ route('admin.coupons.index', $coupon->owner_user_id ? ['loai' => 'tang'] : []) }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Mã giảm giá</a>
<div class="d-flex flex-wrap align-items-center gap-2 mt-2 mb-1">
    <h4 class="fw-bold mb-0">{{ $coupon->code }}</h4>
    @if($coupon->trashed()) <span class="badge bg-dark">Đã xóa</span>
    @else <span class="badge {{ \App\Models\Coupon::LIFECYCLES[$life][1] }}">{{ \App\Models\Coupon::LIFECYCLES[$life][0] }}</span> @endif
    @if($coupon->is_public)<span class="badge bg-light text-success border">hiện cho khách</span>@endif
</div>
<p class="text-muted mb-3">{{ $coupon->name }} · {{ $coupon->benefitText() }}
    @if($coupon->owner) · mã riêng của <a href="{{ route('admin.customers.show', $coupon->owner) }}">{{ $coupon->owner->name }}</a>@endif
    @if($coupon->creator) · tạo bởi {{ $coupon->creator->name }}@endif</p>
@if($coupon->description)<p class="small">{{ $coupon->description }}</p>@endif

<div class="row g-3 mb-3" data-testid="coupon-stats">
    <div class="col-sm-4"><div class="gg-panel gg-panel-body"><div class="small text-muted">Đơn đang dùng mã</div><div class="fs-4 fw-bold">{{ (int) ($applied->c ?? 0) }}</div></div></div>
    <div class="col-sm-4"><div class="gg-panel gg-panel-body"><div class="small text-muted">Tổng tiền đã giảm (đơn chưa hủy)</div><div class="fs-4 fw-bold text-danger">@money((int) ($applied->s ?? 0))</div></div></div>
    <div class="col-sm-4"><div class="gg-panel gg-panel-body"><div class="small text-muted">Lượt trả lại do hủy đơn</div><div class="fs-4 fw-bold">{{ (int) ($released->c ?? 0) }}</div></div></div>
</div>

<div class="d-flex flex-wrap gap-2 mb-3">
    @unless($coupon->trashed())<a href="{{ route('admin.coupons.edit', $coupon) }}" class="btn btn-sm btn-warning"><i class="fa fa-pen"></i> Sửa</a>@endunless
    @unless($coupon->owner_user_id)<a href="{{ route('admin.coupons.create', ['tu' => $coupon->id]) }}" class="btn btn-sm btn-outline-primary"><i class="fa fa-copy"></i> Nhân bản</a>@endunless
</div>

<h6 class="fw-bold">Đơn đã dùng mã</h6>
<div class="table-responsive">
<table class="table bg-white shadow-sm align-middle gg-table-stack">
    <thead class="table-success"><tr><th>Đơn</th><th>Khách</th><th class="text-end">Giảm</th><th>Lượt</th><th>Lúc</th></tr></thead>
    <tbody>
        @forelse($redemptions as $r)
            <tr>
                <td data-label="Đơn">@if($r->order)<a href="{{ route('admin.orders.show', $r->order) }}">{{ $r->order->code }}</a>@else — @endif</td>
                <td data-label="Khách">{{ $r->user?->name ?? '—' }}</td>
                <td data-label="Giảm" class="text-end">@money((int) $r->discount_amount)</td>
                <td data-label="Lượt">{!! $r->status->value === 'applied' ? '<span class="badge bg-success">Đang dùng</span>' : '<span class="badge bg-secondary">Đã trả lại</span>' !!}</td>
                <td data-label="Lúc">@vndt($r->created_at)</td>
            </tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Chưa có đơn nào dùng mã này.</td></tr>
        @endforelse
    </tbody>
</table>
</div>
{{ $redemptions->links() }}
@endsection
