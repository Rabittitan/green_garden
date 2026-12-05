@extends('layouts.admin')
@section('title', 'Điều chỉnh nhập / trả NCC')

@section('content')
<h4 class="text-green fw-bold mb-2"><i class="fa fa-right-left"></i> Điều chỉnh nhập / trả nhà cung cấp</h4>
<p class="small text-muted">Lập từ một <a href="{{ route('admin.goods-receipts.index') }}">phiếu nhập đã nhập kho</a>: trả chậu cho nhà cung cấp,
    bớt chậu ghi nhập thừa hoặc đề xuất điều chỉnh chứng từ nhập. Quản trị viên (khác người lập) duyệt thì kho, giá vốn và phiếu nhập mới đổi.</p>

@unless(auth()->user()->isAdmin())
<form method="GET" action="{{ route('admin.receipt-adjustments.index') }}" class="card card-body shadow-sm border-success-subtle py-2 px-3 mb-3">
    <div class="row g-2 align-items-center">
        <div class="col-md-8">
            <div class="input-group input-group-sm">
                <span class="input-group-text bg-light fw-semibold"><i class="fa fa-barcode text-success me-1"></i> Nhập mã phiếu nhập cần điều chỉnh / trả NCC</span>
                <input type="text" name="receipt_code" list="completed-receipt-codes" class="form-control text-uppercase" placeholder="VD: PN-2612-0001…" required>
            </div>
            <datalist id="completed-receipt-codes">
                @foreach($completedReceipts ?? [] as $gr)
                    <option value="{{ $gr->code }}">{{ $gr->supplier?->name }} · @vndt($gr->received_at)</option>
                @endforeach
            </datalist>
        </div>
        <div class="col-md-4 text-md-end">
            <button class="btn btn-sm btn-green w-100"><i class="fa fa-right-left"></i> Nạp thông tin phiếu nhập &amp; lập điều chỉnh</button>
        </div>
    </div>
</form>
@endunless

@include('admin.partials.list-search', ['placeholder' => 'Mã phiếu điều chỉnh hoặc mã phiếu nhập…'])
@php $qKeep = \App\Support\Search::clean(request('q')) ?: null; @endphp
<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="{{ route('admin.receipt-adjustments.index', array_filter(['q' => $qKeep])) }}" class="btn btn-sm {{ $status === null ? 'btn-success' : 'btn-outline-secondary' }}">Tất cả</a>
    @foreach(\App\Enums\ReceiptAdjustmentStatus::cases() as $s)
        <a href="{{ route('admin.receipt-adjustments.index', array_filter(['status' => $s->value, 'q' => $qKeep])) }}" class="btn btn-sm {{ $status === $s->value ? 'btn-success' : 'btn-outline-secondary' }}">{{ $s->label() }} ({{ $counts[$s->value] ?? 0 }})</a>
    @endforeach
</div>

<div class="table-responsive">
    <table class="table bg-white shadow-sm align-middle gg-table-stack">
        <thead class="table-success"><tr><th>Mã phiếu</th><th>Phiếu nhập</th><th>Ngày lập</th><th>Người lập</th><th>Nội dung</th><th>Trạng thái</th><th></th></tr></thead>
        <tbody>
            @forelse($adjustments as $a)
                <tr>
                    <td data-label="Mã phiếu" class="fw-semibold">{{ $a->code }}</td>
                    <td data-label="Phiếu nhập">{{ $a->receipt->code }} <div class="small text-muted">{{ $a->receipt->supplier->name }}</div></td>
                    <td data-label="Ngày lập">@vndt($a->created_at)</td>
                    <td data-label="Người lập">{{ $a->creator->name }}</td>
                    <td data-label="Nội dung" class="small">
                        @if($a->returns_count) <div>Trả NCC {{ $a->returns_count }} chậu</div> @endif
                        @if($a->excess_count) <div>Bớt nhập thừa {{ $a->excess_count }} chậu</div> @endif
                        @if($a->prices_count) <div>Sửa giá {{ $a->prices_count }} dòng</div> @endif
                        @if($a->new_supplier_id) <div>Sửa nhà cung cấp</div> @endif
                    </td>
                    <td data-label="Trạng thái"><span class="badge {{ $a->statusBadge() }}">{{ $a->statusLabel() }}</span></td>
                    <td data-label=""><a href="{{ route('admin.receipt-adjustments.show', $a) }}" class="btn btn-sm btn-outline-success">Chi tiết</a></td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-4">Chưa có phiếu nào.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $adjustments->links() }}
@endsection
