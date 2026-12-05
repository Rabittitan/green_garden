@extends('layouts.admin')
@section('title', 'Phiếu nhập ' . $receipt->code)

@section('content')
<a href="{{ route('admin.goods-receipts.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Phiếu nhập kho</a>
<h4 class="fw-bold mt-2">Phiếu {{ $receipt->code }} <span class="badge bg-{{ $receipt->status->color() }} fs-6">{{ $receipt->status->label() }}</span></h4>
<p class="text-muted">NCC: <strong>{{ $receipt->supplier->name }}</strong>
    @if($receipt->purchaseRequest) · Theo yêu cầu <a href="{{ route('admin.purchase-requests.show', $receipt->purchaseRequest) }}">{{ $receipt->purchaseRequest->code }}</a> @endif
    @if($receipt->supplier_invoice_no) · HĐ {{ $receipt->supplier_invoice_no }} @endif
    · Lập bởi {{ $receipt->receiver->name }} @vndt($receipt->created_at)
    @if($receipt->received_at) · Nhập kho @vndt($receipt->received_at) @endif</p>
@if($receipt->note)<p>Ghi chú: {{ $receipt->note }}</p>@endif

<table class="table bg-white shadow-sm align-middle">
    @php $showCost = auth()->user()->isAdmin(); @endphp
    <thead class="table-success"><tr><th>Cây</th><th class="text-end">Đạt (nhập kho)</th><th class="text-end">Loại</th>@if($showCost)<th class="text-end">Đơn giá</th><th class="text-end">Thành tiền</th>@endif</tr></thead>
    <tbody>
        @foreach($receipt->items as $i)
            <tr><td>{{ $i->plant->name }}</td>
                <td class="text-end">{{ $i->netReceived() }}@if($i->quantity_corrected)<div class="small text-danger" data-testid="receipt-corrected">ghi {{ $i->quantity_received }}, bớt {{ $i->quantity_corrected }} nhập thừa</div>@endif</td>
                <td class="text-end">{{ $i->quantity_rejected }}</td>
                @if($showCost)<td class="text-end">@money($i->unit_cost)</td><td class="text-end">@money($i->netReceived() * $i->unit_cost)</td>@endif</tr>
        @endforeach
    </tbody>
    @if($showCost)<tfoot><tr><th colspan="4" class="text-end">Tổng</th><th class="text-end">@money($receipt->total_cost)</th></tr></tfoot>@endif
</table>

@if($receipt->status === \App\Enums\GoodsReceiptStatus::Draft)
    <div class="d-flex gap-2">
        @if($canComplete)
        <form action="{{ route('admin.goods-receipts.complete', $receipt) }}" method="POST" onsubmit="return confirm('Nhập kho phiếu {{ $receipt->code }}? Tồn kho và giá vốn sẽ được cập nhật, không thể hoàn tác.')">@csrf
            <button class="btn btn-green"><i class="fa fa-box-archive"></i> Nhập kho</button></form>
        @endif
        <form action="{{ route('admin.goods-receipts.cancel', $receipt) }}" method="POST" onsubmit="return confirm('Hủy phiếu nháp?')">@csrf
            <button class="btn btn-outline-danger">Hủy phiếu</button></form>
    </div>
    @if(! $receipt->purchaseRequest)
        <p class="small text-warning-emphasis mt-2 mb-0" data-testid="receipt-needs-admin"><i class="fa fa-user-shield"></i> Phiếu không theo yêu cầu nhập nào:
            một quản trị viên <strong>khác người lập phiếu</strong> kiểm hàng rồi bấm Nhập kho.</p>
    @elseif(! $canComplete)
        <p class="small text-muted mt-2 mb-0">Phiếu theo yêu cầu đã duyệt: NV kho kiểm đếm hàng thực về rồi bấm Nhập kho.</p>
    @endif
    <p class="small text-muted mt-2 mb-0">Khi nhập kho, mỗi chậu được phát một mã riêng; sau đó in tem QR ở đây và dán lên từng chậu.</p>
@elseif($receipt->status === \App\Enums\GoodsReceiptStatus::Completed)
    <div class="gg-panel gg-panel-body d-flex flex-wrap align-items-center gap-3" data-testid="receipt-labels">
        <div class="flex-grow-1"><strong>Tem QR cho chậu của phiếu này</strong>
            <div class="small text-muted">Mỗi chậu nhập về có một mã riêng. In tem (máy in tem nhiệt, khổ 50 × 30 mm) rồi dán lên từng chậu trước khi đưa lên kệ.</div>
            @if($unlabeled > 0)<div class="small text-warning-emphasis mt-1" data-testid="receipt-unlabeled"><i class="fa fa-tag"></i> Còn <strong>{{ $unlabeled }}</strong> chậu trong kho chưa đánh dấu đã in tem
                (in xong bấm "Đã in xong" trên trang in tem).</div>@endif</div>
        <a href="{{ route('admin.units.labels', ['receipt' => $receipt->id]) }}" class="btn btn-green"><i class="fa fa-print"></i> In tem</a>
        @if($unlabeled > 0)<a href="{{ route('admin.units.labels', ['receipt' => $receipt->id, 'unprinted' => 1]) }}" class="btn btn-outline-success">Chỉ chậu chưa in</a>@endif
    </div>
    <div class="gg-panel gg-panel-body mt-3" data-testid="receipt-adjustments">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div class="flex-grow-1"><strong>Điều chỉnh nhập / trả nhà cung cấp</strong>
                <div class="small text-muted">Trả chậu cho NCC, bớt chậu ghi thừa, sửa giá nhập hoặc nhà cung cấp ghi nhầm. Quản trị viên khác người lập duyệt.</div></div>
            @if($receipt->adjustments->where('status', \App\Enums\ReceiptAdjustmentStatus::Submitted)->isEmpty() && ! auth()->user()->isAdmin())
                <a href="{{ route('admin.receipt-adjustments.create', $receipt) }}" class="btn btn-outline-success"><i class="fa fa-right-left"></i> Lập phiếu điều chỉnh</a>
            @endif
        </div>
        @if($receipt->adjustments->isNotEmpty())
            <ul class="small mb-0 mt-2">
                @foreach($receipt->adjustments as $a)
                    <li><a href="{{ route('admin.receipt-adjustments.show', $a) }}">{{ $a->code }}</a> · {{ $a->creator->name }} · @vndt($a->created_at)
                        <span class="badge {{ $a->statusBadge() }}">{{ $a->statusLabel() }}</span></li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
@endsection
