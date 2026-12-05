@extends('layouts.admin')
@section('title', 'Phiếu nhập kho')

@section('content')
<div class="d-flex justify-content-between mb-3">
    <h4 class="text-green fw-bold"><i class="fa fa-truck-ramp-box"></i> Phiếu nhập kho</h4>
    @unless(auth()->user()->isAdmin())<a href="{{ route('admin.goods-receipts.create') }}" class="btn btn-green"><i class="fa fa-plus"></i> Phiếu nhập lẻ (không theo yêu cầu)</a>@endunless
</div>
@include('admin.partials.list-search', ['placeholder' => 'Mã phiếu, số hóa đơn NCC, tên NCC, mã yêu cầu…'])
@php $qKeep = \App\Support\Search::clean(request('q')) ?: null; $status = $status ?? null; $kind = $kind ?? null; @endphp
<div class="mb-3 d-flex flex-wrap gap-1">
    <a href="{{ route('admin.goods-receipts.index', array_filter(['q' => $qKeep])) }}" class="btn btn-sm {{ $status === null && $kind === null ? 'btn-dark' : 'btn-outline-dark' }}">Tất cả</a>
    @foreach(\App\Enums\GoodsReceiptStatus::cases() as $gs)
        <a href="{{ route('admin.goods-receipts.index', array_filter(['status' => $gs->value, 'loai' => $kind, 'q' => $qKeep])) }}" class="btn btn-sm {{ $status === $gs->value ? 'btn-success' : 'btn-outline-success' }}">{{ $gs->label() }}</a>
    @endforeach
    <a href="{{ route('admin.goods-receipts.index', array_filter(['status' => $status, 'loai' => $kind === 'le' ? null : 'le', 'q' => $qKeep])) }}" class="btn btn-sm {{ $kind === 'le' ? 'btn-warning' : 'btn-outline-secondary' }}">Phiếu nhập lẻ</a>
    <a href="{{ route('admin.goods-receipts.index', array_filter(['status' => $status, 'loai' => $kind === 'yeu-cau' ? null : 'yeu-cau', 'q' => $qKeep])) }}" class="btn btn-sm {{ $kind === 'yeu-cau' ? 'btn-warning' : 'btn-outline-secondary' }}">Theo yêu cầu nhập</a>
</div>
<table class="table bg-white shadow-sm align-middle">
    <thead class="table-success"><tr><th>Mã</th><th>Nhà cung cấp</th><th>Theo yêu cầu</th><th>HĐ NCC</th><th class="text-end">Tổng tiền</th><th>Người lập</th><th>Nhập kho lúc</th><th>Trạng thái</th><th></th></tr></thead>
    <tbody>
        @forelse($receipts as $r)
            <tr>
                <td class="fw-bold">{{ $r->code }}</td>
                <td>{{ $r->supplier->name }}</td>
                <td>@if($r->purchaseRequest)<a href="{{ route('admin.purchase-requests.show', $r->purchaseRequest) }}">{{ $r->purchaseRequest->code }}</a>@else <span class="text-muted">Nhập lẻ</span> @endif</td>
                <td>{{ $r->supplier_invoice_no }}</td>
                <td class="text-end">@money($r->total_cost)</td>
                <td>{{ $r->receiver->name }}</td>
                <td>@vndt($r->received_at)</td>
                <td><span class="badge bg-{{ $r->status->color() }}">{{ $r->status->label() }}</span></td>
                <td><a href="{{ route('admin.goods-receipts.show', $r) }}" class="btn btn-sm btn-outline-success">Chi tiết</a></td>
            </tr>
        @empty
            <tr><td colspan="9" class="text-center text-muted py-4">Chưa có phiếu nhập.</td></tr>
        @endforelse
    </tbody>
</table>
{{ $receipts->links() }}
@endsection
