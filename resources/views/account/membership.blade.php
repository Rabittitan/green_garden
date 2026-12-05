@extends('layouts.app')
@section('title', 'Hạng thành viên')

@section('content')
@include('account._nav')
<div class="gg-page-head"><h1><i class="fa fa-crown text-warning"></i> Hạng thành viên</h1></div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="gg-tier-card text-center">
            <div class="text-white-50">Hạng hiện tại</div>
            <div class="display-6 fw-bold">{{ $user->tier->name }}</div>
            @if($user->tier->discount_percent > 0)
                <div>Giảm {{ $user->tier->discount_percent }}% mọi đơn
                    @if($user->tier->max_discount_per_order) (tối đa @money($user->tier->max_discount_per_order)/đơn) @endif</div>
            @endif

            <div class="row g-2 mt-3 text-start bg-dark bg-opacity-25 rounded-3 p-2 small">
                <div class="col-12 d-flex justify-content-between">
                    <span class="text-white-50">Tổng chi tiêu đã chốt:</span>
                    <strong>@money($user->lifetime_spend)</strong>
                </div>
                <div class="col-12 d-flex justify-content-between">
                    <span class="text-white-50">Số đơn đã hoàn thành:</span>
                    <strong>{{ $ordersCount }} đơn</strong>
                </div>
                <div class="col-12 d-flex justify-content-between">
                    <span class="text-white-50">Thời gian đồng hành:</span>
                    <strong>{{ $customerDays }} ngày</strong>
                </div>
            </div>

            @if($pendingSpend > 0)
                <div class="small text-white-50 mt-2">+ @money($pendingSpend) đang chờ hết {{ $returnDays }} ngày đổi trả để được cộng</div>
            @endif

            @if($next)
                <div class="text-start mt-3">
                    <div class="small fw-semibold mb-1">Tiến độ lên hạng <strong>{{ $next->name }}</strong>:</div>

                    <div class="small d-flex justify-content-between">
                        <span>Chi tiêu</span>
                        <span>@if($remaining > 0) Còn <strong>@money($remaining)</strong> @else <i class="fa fa-check"></i> Đã đạt @endif</span>
                    </div>
                    <div class="progress mb-2" style="height: 8px"><div class="progress-bar bg-warning" style="width: {{ $progress }}%"></div></div>

                    @if($next->min_orders > 0)
                        <div class="small d-flex justify-content-between">
                            <span>Số đơn mua ({{ $ordersCount }}/{{ $next->min_orders }})</span>
                            <span>@if($remainingOrders > 0) Còn <strong>{{ $remainingOrders }} đơn</strong> @else <i class="fa fa-check"></i> Đã đạt @endif</span>
                        </div>
                        <div class="progress mb-2" style="height: 8px"><div class="progress-bar bg-info" style="width: {{ $ordersProgress }}%"></div></div>
                    @endif

                    @if($next->min_customer_days > 0)
                        <div class="small d-flex justify-content-between">
                            <span>Thời gian gắn bó ({{ $customerDays }}/{{ $next->min_customer_days }} ngày)</span>
                            <span>@if($remainingDays > 0) Còn <strong>{{ $remainingDays }} ngày</strong> @else <i class="fa fa-check"></i> Đã đạt @endif</span>
                        </div>
                        <div class="progress mb-1" style="height: 8px"><div class="progress-bar bg-light" style="width: {{ $daysProgress }}%"></div></div>
                    @endif
                </div>
            @else
                <div class="badge bg-warning text-dark mt-3">Bạn đang ở hạng cao nhất</div>
            @endif
            <div class="small text-white-50 mt-3">Hạng xét theo tổng giá trị đơn hoàn thành, số lần mua và thời gian gắn bó; giữ vĩnh viễn, không tự hạ.</div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="gg-panel mb-3">
            <div class="gg-panel-head">Quyền lợi &amp; Điều kiện các hạng</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Hạng</th>
                            <th>Điều kiện đạt hạng</th>
                            <th>Ưu đãi giảm</th>
                            <th>Miễn phí ship từ</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($tiers as $t)
                        <tr class="{{ $t->id === $user->membership_tier_id ? 'table-success fw-bold' : '' }}">
                            <td>{{ $t->name }}</td>
                            <td class="small">
                                <div>@money($t->min_spend)</div>
                                @if($t->min_orders > 0 || $t->min_customer_days > 0)
                                    <div class="text-muted fw-normal">
                                        @if($t->min_orders > 0) ≥ {{ $t->min_orders }} đơn @endif
                                        @if($t->min_orders > 0 && $t->min_customer_days > 0) · @endif
                                        @if($t->min_customer_days > 0) ≥ {{ $t->min_customer_days }} ngày @endif
                                    </div>
                                @endif
                            </td>
                            <td>{{ $t->discount_percent }}%{{ $t->max_discount_per_order ? ' (tối đa '.\App\Support\Format::money($t->max_discount_per_order).')' : '' }}</td>
                            <td>{{ $t->free_shipping_min_order === null ? \App\Support\Format::money(config('shop.shipping.free_min_order')) : ($t->free_shipping_min_order === 0 ? 'Mọi đơn' : \App\Support\Format::money($t->free_shipping_min_order)) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="gg-panel">
            <div class="gg-panel-head">Lịch sử hạng</div>
            <ul class="list-group list-group-flush">
                @foreach($histories as $h)
                    <li class="list-group-item small">@vndt($h->created_at) — {{ $h->reason->label() }}:
                        {{ $h->fromTier?->name ?? '—' }} → <strong>{{ $h->toTier->name }}</strong>
                        @if($h->note) <span class="text-muted">({{ $h->note }})</span> @endif</li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
@endsection
