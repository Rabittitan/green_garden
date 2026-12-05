@extends('layouts.admin')
@section('title', 'Điều chỉnh nhập / trả NCC')

@section('content')
<h4 class="text-green fw-bold mb-2"><i class="fa fa-right-left"></i> Điều chỉnh nhập / trả nhà cung cấp</h4>
<p class="small text-muted">Lập từ trang một <a href="{{ route('admin.goods-receipts.index') }}">phiếu nhập đã nhập kho</a>: trả chậu cho nhà cung cấp,
    bớt chậu ghi nhập thừa, sửa giá nhập hoặc nhà cung cấp ghi nhầm. Quản trị viên (khác người lập) duyệt thì kho, giá vốn và phiếu nhập mới đổi.</p>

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
