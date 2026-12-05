@extends('layouts.admin')
@section('title', 'Phiếu điều chỉnh '.$adj->code)

@section('content')
@php
    $me = auth()->user();
    $pots = $adj->items->whereIn('kind', \App\Enums\ReceiptAdjustmentKind::perPot());
    $prices = $adj->items->where('kind', \App\Enums\ReceiptAdjustmentKind::Price);
    $approved = $adj->status === \App\Enums\ReceiptAdjustmentStatus::Approved;
    $value = $pots->sum('old_unit_cost');
    $canSeeUnits = $me->hasPermission('inventory');
@endphp
<a href="{{ route('admin.receipt-adjustments.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Điều chỉnh nhập / trả NCC</a>
<div class="d-flex flex-wrap align-items-center gap-2 mt-2 mb-1">
    <h4 class="fw-bold mb-0">Phiếu {{ $adj->code }}</h4>
    <span class="badge {{ $adj->statusBadge() }} fs-6">{{ $adj->statusLabel() }}</span>
</div>
<p class="text-muted">Phiếu nhập <a href="{{ route('admin.goods-receipts.show', $adj->receipt) }}">{{ $adj->receipt->code }}</a>
    · NCC {{ $adj->receipt->supplier->name }}
    @if($adj->receipt->purchaseRequest) · Theo yêu cầu <a href="{{ route('admin.purchase-requests.show', $adj->receipt->purchaseRequest) }}">{{ $adj->receipt->purchaseRequest->code }}</a> @endif</p>

<div class="row g-3">
    <div class="col-lg-8">
        @if($pots->isNotEmpty())
            <div class="table-responsive">
                <table class="table bg-white shadow-sm align-middle gg-table-stack" data-testid="adjust-pots">
                    <thead class="table-success"><tr><th>Chậu</th><th>Cây</th><th>Loại</th><th>Ghi chú</th><th class="text-end">Giá nhập</th></tr></thead>
                    <tbody>
                        @foreach($pots as $item)
                            <tr>
                                <td data-label="Chậu">@if($canSeeUnits)<a href="{{ route('admin.units.index', ['ma' => $item->unit?->code]) }}"><code>{{ $item->unit?->displayCode() }}</code></a>@else<code>{{ $item->unit?->displayCode() }}</code>@endif</td>
                                <td data-label="Cây">{{ $item->plant->name }}</td>
                                <td data-label="Loại">{{ $item->kindLabel() }}</td>
                                <td data-label="Ghi chú">{{ $item->note ?? '—' }}</td>
                                <td data-label="Giá nhập" class="text-end">@money($item->old_unit_cost)</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><th colspan="4" class="text-end">Giá trị theo giá nhập lúc lập phiếu</th><th class="text-end">@money($value)</th></tr></tfoot>
                </table>
            </div>
        @endif
        @if($prices->isNotEmpty())
            <div class="table-responsive">
                <table class="table bg-white shadow-sm align-middle gg-table-stack" data-testid="adjust-price-lines">
                    <thead class="table-success"><tr><th>Sửa giá nhập</th><th class="text-end">Giá đang ghi</th><th class="text-end">Giá đúng</th>
                        @if($approved)<th class="text-end">Giá vốn bình quân</th>@endif</tr></thead>
                    <tbody>
                        @foreach($prices as $item)
                            <tr>
                                <td data-label="Cây">{{ $item->plant->name }}</td>
                                <td data-label="Giá đang ghi" class="text-end">@money($item->old_unit_cost)</td>
                                <td data-label="Giá đúng" class="text-end fw-semibold">@money((int) $item->new_unit_cost)</td>
                                @if($approved)<td data-label="Giá vốn bình quân" class="text-end small">@money((int) $item->avg_cost_before) → @money((int) $item->avg_cost_after)
                                    <div class="text-muted">tính lại cho {{ (int) $item->applied_qty }} chậu còn trong kho</div></td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if($adj->new_supplier_id)
            <div class="gg-panel gg-panel-body mb-3" data-testid="adjust-supplier">Sửa nhà cung cấp: <strong>{{ $adj->oldSupplier?->name }}</strong> → <strong>{{ $adj->newSupplier?->name }}</strong></div>
        @endif
    </div>
    <div class="col-lg-4">
        <div class="gg-panel gg-panel-body mb-3 small">
            <div>Người lập: <strong>{{ $adj->creator->name }}</strong> · @vndt($adj->created_at)</div>
            @if($adj->decider)<div class="mt-1">{{ $approved ? 'Người duyệt' : 'Người từ chối' }}: <strong>{{ $adj->decider->name }}</strong> · @vndt($adj->decided_at)</div>@endif
            @if($adj->reject_reason)<div class="mt-1 text-danger">Lý do từ chối: {{ $adj->reject_reason }}</div>@endif
            <div class="mt-2" style="white-space: pre-line">{{ $adj->reason }}</div>
        </div>

        @if($adj->status === \App\Enums\ReceiptAdjustmentStatus::Submitted)
            @if($me->isAdmin() && $me->id !== $adj->created_by)
                <form method="POST" action="{{ route('admin.receipt-adjustments.approve', $adj) }}" class="gg-panel gg-panel-body mb-3"
                      onsubmit="return confirm('Duyệt phiếu {{ $adj->code }}? Kho, giá vốn và phiếu nhập sẽ được điều chỉnh, không hoàn tác được.')">@csrf
                    @php
                        $returnCount = $pots->where('kind', \App\Enums\ReceiptAdjustmentKind::Return)->count();
                        $excessCount = $pots->where('kind', \App\Enums\ReceiptAdjustmentKind::Excess)->count();
                    @endphp
                    <ul class="small mb-2 ps-3">
                        @if($returnCount > 0)<li>Trừ kho {{ $returnCount }} chậu trả NCC (theo giá nhập của lô).</li>@endif
                        @if($excessCount > 0)<li>Hủy mã {{ $excessCount }} chậu ghi thừa, bớt số đã nhận của phiếu nhập{{ $adj->receipt->purchaseRequest ? ' và yêu cầu nhập' : '' }}.</li>@endif
                        @if($prices->isNotEmpty())<li>Sửa giá nhập {{ $prices->count() }} dòng, tính lại giá vốn cho chậu còn trong kho.</li>@endif
                        @if($adj->new_supplier_id)<li>Đổi nhà cung cấp của phiếu nhập.</li>@endif
                    </ul>
                    <button class="btn btn-green w-100"><i class="fa fa-check"></i> Duyệt phiếu</button>
                </form>
                <form method="POST" action="{{ route('admin.receipt-adjustments.reject', $adj) }}" class="gg-panel gg-panel-body">@csrf
                    <label class="form-label small" for="reason">Từ chối (chậu được thả ra, kho và phiếu nhập giữ nguyên)</label>
                    <input id="reason" name="reason" required maxlength="255" class="form-control mb-2" placeholder="Lý do">
                    <button class="btn btn-outline-secondary w-100">Từ chối</button>
                </form>
            @elseif($me->id === $adj->created_by)
                <div class="alert alert-info small mb-0">Phiếu đang chờ một quản trị viên khác duyệt.</div>
            @else
                <div class="alert alert-info small mb-0">Phiếu đang chờ quản trị viên duyệt.</div>
            @endif
        @endif
    </div>
</div>
@endsection
