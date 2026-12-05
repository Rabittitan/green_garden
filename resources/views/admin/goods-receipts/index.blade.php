@extends('layouts.admin')
@section('title', 'Phiếu nhập kho')

@section('content')
@php $isAdmin = auth()->user()->isAdmin(); @endphp
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <h4 class="text-green fw-bold mb-0"><i class="fa fa-truck-ramp-box"></i> Phiếu nhập kho</h4>
    @unless($isAdmin)
        <a href="{{ route('admin.goods-receipts.create') }}" class="btn btn-green">
            <i class="fa fa-plus"></i> Lập phiếu nhập kho (theo mã YCN)
        </a>
    @endunless
</div>
@include('admin.partials.list-search', ['placeholder' => 'Mã phiếu, số hóa đơn NCC, tên NCC, mã yêu cầu…'])
@php $qKeep = \App\Support\Search::clean(request('q')) ?: null; $status = $status ?? null; @endphp
<div class="mb-3 d-flex flex-wrap gap-1">
    <a href="{{ route('admin.goods-receipts.index', array_filter(['q' => $qKeep])) }}" class="btn btn-sm {{ $status === null ? 'btn-dark' : 'btn-outline-dark' }}">Tất cả</a>
    @foreach(\App\Enums\GoodsReceiptStatus::cases() as $gs)
        <a href="{{ route('admin.goods-receipts.index', array_filter(['status' => $gs->value, 'q' => $qKeep])) }}" class="btn btn-sm {{ $status === $gs->value ? 'btn-success' : 'btn-outline-success' }}">{{ $gs->label() }}</a>
    @endforeach
</div>
<table class="table bg-white shadow-sm align-middle">
    <thead class="table-success">
        <tr>
            <th>Mã</th>
            <th>Nhà cung cấp</th>
            <th>Theo yêu cầu</th>
            <th>HĐ NCC</th>
            @if($isAdmin)<th class="text-end">Tổng tiền</th>@endif
            <th>Người lập</th>
            <th>Nhập kho lúc</th>
            <th>Trạng thái</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
        @forelse($receipts as $r)
            <tr>
                <td class="fw-bold">{{ $r->code }}</td>
                <td>{{ $r->supplier->name }}</td>
                <td>
                    @if($r->purchaseRequest)
                        <a href="{{ route('admin.purchase-requests.show', $r->purchaseRequest) }}">{{ $r->purchaseRequest->code }}</a>
                    @else
                        <span class="text-muted small">Lô lịch sử</span>
                    @endif
                </td>
                <td>{{ $r->supplier_invoice_no }}</td>
                @if($isAdmin)<td class="text-end">@money($r->total_cost)</td>@endif
                <td>{{ $r->receiver->name }}</td>
                <td>@vndt($r->received_at)</td>
                <td><span class="badge bg-{{ $r->status->color() }}">{{ $r->status->label() }}</span></td>
                <td><a href="{{ route('admin.goods-receipts.show', $r) }}" class="btn btn-sm btn-outline-success">Chi tiết</a></td>
            </tr>
        @empty
            <tr><td colspan="{{ $isAdmin ? 9 : 8 }}" class="text-center text-muted py-4">Chưa có phiếu nhập.</td></tr>
        @endforelse
    </tbody>
</table>
{{ $receipts->links() }}
@endsection
