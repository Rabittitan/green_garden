@extends('layouts.admin')
@section('title', 'Kho')

@section('content')
<div class="d-flex justify-content-between mb-3">
    <h4 class="text-green fw-bold"><i class="fa fa-warehouse"></i> Kho</h4>
    <div>
        <a href="{{ route('admin.inventory.index') }}" class="btn btn-sm {{ request('low') ? 'btn-outline-dark' : 'btn-dark' }}">Tất cả</a>
        <a href="{{ route('admin.inventory.index', ['low' => 1]) }}" class="btn btn-sm {{ request('low') ? 'btn-danger' : 'btn-outline-danger' }}">Dưới ngưỡng</a>
    </div>
</div>
<p class="text-muted small">Tồn kho chỉ thay đổi qua sổ kho: bán / hủy / hoàn hàng, nhập hàng, kiểm kê, hư hỏng. Mỗi thay đổi đều có 1 dòng trong sổ.
    @if(auth()->user()->isAdmin()) <strong>Ngưỡng nhập thêm</strong>: sửa ngay trong bảng rồi bấm "Lưu ngưỡng" (tồn ≤ ngưỡng thì báo sắp hết + email nhắc mỗi sáng). @endif</p>
@php $editThresholds = auth()->user()->isAdmin(); @endphp
@if($editThresholds)<form method="POST" action="{{ route('admin.inventory.thresholds') }}" data-testid="threshold-form">@csrf @endif
<div class="table-responsive">
<table class="table bg-white shadow-sm align-middle">
    <thead class="table-success"><tr><th>SKU</th><th>Cây</th><th>Danh mục</th><th class="text-end">Tồn</th><th class="text-end">Ngưỡng</th><th class="text-end">Giá vốn BQ</th><th class="text-end">Giá trị tồn</th><th></th></tr></thead>
    <tbody>
        @foreach($plants as $p)
            <tr class="{{ $p->stock <= $p->reorder_point ? 'table-warning' : '' }}">
                <td class="small">{{ $p->sku }}</td>
                <td>{{ $p->name }} @unless($p->is_active)<span class="badge bg-secondary">Ngừng bán</span>@endunless</td>
                <td>{{ $p->category->name }}</td>
                <td class="text-end fw-bold">{{ $p->stock }}</td>
                <td class="text-end">@if($editThresholds)<input type="number" min="0" max="100000" name="thresholds[{{ $p->id }}]" value="{{ $p->reorder_point }}"
                        class="form-control form-control-sm text-end ms-auto" style="max-width:6rem" aria-label="Ngưỡng nhập thêm {{ $p->name }}">@else{{ $p->reorder_point }}@endif</td>
                <td class="text-end">@money($p->cost_price)</td>
                <td class="text-end">@money($p->stock * $p->cost_price)</td>
                <td><a href="{{ route('admin.inventory.show', $p) }}" class="btn btn-sm btn-outline-success">Sổ kho / Kiểm kê</a></td>
            </tr>
        @endforeach
    </tbody>
</table>
</div>
@if($editThresholds)<div class="d-flex justify-content-end mb-2"><button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu ngưỡng</button></div></form>@endif
{{ $plants->links() }}
@endsection
