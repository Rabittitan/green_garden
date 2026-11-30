@extends('layouts.admin')
@section('title', 'Mã giảm giá')

@section('content')
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
    <h4 class="text-green fw-bold"><i class="fa fa-ticket"></i> Mã giảm giá</h4>
    <div class="d-flex gap-2">
        <a href="{{ route('admin.coupon-gifts.index') }}" class="btn btn-outline-success"><i class="fa fa-gift"></i> Quà tặng khi mua</a>
        <a href="{{ route('admin.coupons.create') }}" class="btn btn-green"><i class="fa fa-plus"></i> Tạo mã</a>
    </div>
</div>
<ul class="nav nav-pills gap-2 mb-2">
    <li class="nav-item"><a class="nav-link {{ $gifted ? '' : 'active' }}" href="{{ route('admin.coupons.index') }}">Mã chung</a></li>
    <li class="nav-item"><a class="nav-link {{ $gifted ? 'active' : '' }}" href="{{ route('admin.coupons.index', ['loai' => 'tang']) }}">Mã đã tặng riêng cho khách</a></li>
</ul>
<form method="GET" class="d-flex flex-wrap gap-2 align-items-center mb-3" data-testid="coupon-filters">
    @if($gifted)<input type="hidden" name="loai" value="tang">@endif
    <a href="{{ route('admin.coupons.index', array_filter(['loai' => $gifted ? 'tang' : null, 'q' => $q ?: null])) }}" class="btn btn-sm {{ $filter === null ? 'btn-success' : 'btn-outline-secondary' }}">Tất cả</a>
    @foreach(\App\Http\Controllers\Admin\CouponController::FILTERS as $key => $label)
        <a href="{{ route('admin.coupons.index', array_filter(['loai' => $gifted ? 'tang' : null, 'trang-thai' => $key, 'q' => $q ?: null])) }}"
           class="btn btn-sm {{ $filter === $key ? 'btn-success' : 'btn-outline-secondary' }}">{{ $label }}</a>
    @endforeach
    @if($filter)<input type="hidden" name="trang-thai" value="{{ $filter }}">@endif
    <input name="q" value="{{ $q }}" class="form-control form-control-sm ms-auto" style="max-width: 16rem" placeholder="Tìm mã hoặc tên" aria-label="Tìm mã">
    <button class="btn btn-sm btn-outline-success"><i class="fa fa-magnifying-glass"></i></button>
</form>
<div class="table-responsive">
<table class="table bg-white shadow-sm align-middle gg-table-stack">
    <thead class="table-success"><tr><th>Mã</th><th>Tên</th><th>Ưu đãi</th><th>Điều kiện</th><th>Đã dùng</th><th>Thời hạn</th><th>Trạng thái</th><th></th></tr></thead>
    <tbody>
        @forelse($coupons as $c)
            @php $life = $c->lifecycle(); @endphp
            <tr>
                <td data-label="Mã" class="fw-bold"><a href="{{ route('admin.coupons.show', $c) }}">{{ $c->code }}</a>
                    @if($c->is_public)<div><span class="badge bg-light text-success border" title="Hiện cho khách ở trang thanh toán">hiện cho khách</span></div>@endif</td>
                <td data-label="Tên">{{ $c->name }}
                    @if($c->owner)<div class="small text-muted"><i class="fa fa-gift"></i> của {{ $c->owner->name }}@if($c->creator) · tặng bởi {{ $c->creator->name }}@endif</div>@endif
                    @if($gifted && $c->description)<div class="small text-muted">{{ $c->description }}</div>@endif</td>
                <td data-label="Ưu đãi">{{ $c->benefitText() }}</td>
                <td data-label="Điều kiện" class="small">
                    @if($c->min_order_amount) Đơn từ @money($c->min_order_amount)<br>@endif
                    @if($c->minTier) Hạng {{ $c->minTier->name }}+<br>@endif
                    @if($c->first_order_only) Đơn đầu tiên<br>@endif
                    @unless($c->combinable_with_tier) Không cộng dồn hạng<br>@endunless
                    {{ $c->scope->value !== 'order' ? 'Theo '.($c->scope->value === 'plants' ? 'cây' : 'danh mục') : '' }}
                </td>
                <td data-label="Đã dùng">{{ $c->used_count }}{{ $c->usage_limit ? '/'.$c->usage_limit : '' }} <span class="small text-muted">({{ $c->usage_limit_per_user }}/khách)</span></td>
                <td data-label="Thời hạn" class="small">@vndt($c->starts_at) – @vndt($c->ends_at)</td>
                <td data-label="Trạng thái">@if($c->trashed()) <span class="badge bg-dark">Đã xóa</span>
                    @else <span class="badge {{ \App\Models\Coupon::LIFECYCLES[$life][1] }}">{{ \App\Models\Coupon::LIFECYCLES[$life][0] }}</span> @endif</td>
                <td data-label="" class="text-nowrap">
                    @unless($c->trashed())
                        <form action="{{ route('admin.coupons.toggle', $c) }}" method="POST" class="d-inline">@csrf
                            <button class="btn btn-sm {{ $c->is_active ? 'btn-outline-secondary' : 'btn-outline-success' }}" title="{{ $c->is_active ? 'Tắt mã' : 'Bật mã' }}"
                                    data-testid="coupon-toggle"><i class="fa {{ $c->is_active ? 'fa-toggle-on' : 'fa-toggle-off' }}"></i></button></form>
                        <a href="{{ route('admin.coupons.edit', $c) }}" class="btn btn-sm btn-warning" title="Sửa"><i class="fa fa-pen"></i></a>
                    @endunless
                    @unless($c->owner_user_id)<a href="{{ route('admin.coupons.create', ['tu' => $c->id]) }}" class="btn btn-sm btn-outline-primary" title="Nhân bản"><i class="fa fa-copy"></i></a>@endunless
                    @unless($c->trashed())
                        <form action="{{ route('admin.coupons.destroy', $c) }}" method="POST" class="d-inline" onsubmit="return confirm('Xóa mã {{ $c->code }}? Mã sẽ không dùng lại được.')">
                            @csrf @method('DELETE')<button class="btn btn-sm btn-danger" title="Xóa"><i class="fa fa-trash"></i></button></form>
                    @endunless
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="text-center text-muted py-4">Không có mã nào.</td></tr>
        @endforelse
    </tbody>
</table>
</div>
{{ $coupons->links() }}
@endsection
