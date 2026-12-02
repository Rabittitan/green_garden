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
    <thead class="table-success"><tr><th>Cây</th><th class="text-end">Đạt (nhập kho)</th><th class="text-end">Loại</th><th class="text-end">Đơn giá</th><th class="text-end">Thành tiền</th></tr></thead>
    <tbody>
        @foreach($receipt->items as $i)
            <tr><td>{{ $i->plant->name }}</td>
                <td class="text-end">{{ $i->netReceived() }}@if($i->quantity_corrected)<div class="small text-danger" data-testid="receipt-corrected">ghi {{ $i->quantity_received }}, bớt {{ $i->quantity_corrected }} nhập thừa</div>@endif</td>
                <td class="text-end">{{ $i->quantity_rejected }}</td>
                <td class="text-end">@money($i->unit_cost)</td><td class="text-end">@money($i->netReceived() * $i->unit_cost)</td></tr>
        @endforeach
    </tbody>
    <tfoot><tr><th colspan="4" class="text-end">Tổng</th><th class="text-end">@money($receipt->total_cost)</th></tr></tfoot>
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
        <p class="small text-warning-emphasis mt-2 mb-0" data-testid="receipt-needs-admin"><i class="fa fa-user-shield"></i> Phiếu nhập lẻ lập trước 02/12 (nay không lập mới được):
            một quản trị viên <strong>khác người lập phiếu</strong> kiểm hàng rồi bấm Nhập kho, hoặc hủy phiếu.</p>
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
    {{-- 02/12 (chủ shop: "chỉnh lại UI báo lỗi sản phẩm nhập từ NCC"): một chỗ cho hàng lỗi / sai lệch của phiếu, nói rõ 2 cách xử lý --}}
    <div class="gg-panel gg-panel-body mt-3" data-testid="receipt-adjustments">
        <strong>Hàng lỗi / sai lệch của phiếu này</strong>
        <div class="small text-muted mb-2">Cả hai cách đều chờ quản trị viên duyệt; trong lúc chờ, chậu đã chọn bị giữ lại (không giao, không kiểm kê).</div>
        <div class="row g-2">
            <div class="col-md-6"><div class="border rounded-3 p-2 h-100">
                <div class="fw-semibold"><i class="fa fa-right-left text-success"></i> Trả lại NCC / điều chỉnh nhập</div>
                <div class="small text-muted mb-2">NCC nhận lại chậu lỗi (hoàn tiền / đổi hàng), bớt chậu ghi thừa, sửa giá nhập hoặc NCC ghi nhầm.</div>
                @if($receipt->adjustments->where('status', \App\Enums\ReceiptAdjustmentStatus::Submitted)->isEmpty() && ! auth()->user()->isAdmin())
                    <a href="{{ route('admin.receipt-adjustments.create', $receipt) }}" class="btn btn-sm btn-outline-success" data-testid="receipt-return-btn">Lập phiếu trả NCC / điều chỉnh</a>
                @elseif(! auth()->user()->isAdmin())
                    <span class="small text-warning-emphasis">Phiếu này đang có 1 phiếu điều chỉnh chờ duyệt.</span>
                @endif
            </div></div>
            <div class="col-md-6"><div class="border rounded-3 p-2 h-100">
                <div class="fw-semibold"><i class="fa fa-triangle-exclamation text-danger"></i> Báo lỗi để xuất hủy (shop chịu)</div>
                <div class="small text-muted mb-2">Chậu chết, dập, sâu bệnh mà NCC không nhận lại: mở danh sách chậu của phiếu này, tích chậu lỗi.</div>
                @if(! auth()->user()->isAdmin() && auth()->user()->hasPermission(\App\Enums\StaffPermission::Inventory))
                    <a href="{{ route('admin.defect-reports.create', ['phieu' => $receipt->code]) }}" class="btn btn-sm btn-outline-danger" data-testid="receipt-defect-btn">Báo lỗi hàng của phiếu này</a>
                @endif
            </div></div>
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
