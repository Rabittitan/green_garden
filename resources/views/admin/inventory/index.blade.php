@extends('layouts.admin')
@section('title', 'Kho')

@section('content')
@php $C = \App\Http\Controllers\Admin\InventoryController::class; $filtered = $f['q'] !== '' || $f['category'] || $f['state'] || $f['sale']; @endphp
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
    <h4 class="text-green fw-bold mb-0"><i class="fa fa-warehouse"></i> Kho</h4>
    <div class="d-flex flex-wrap gap-1">
        @foreach($C::STOCK_STATES as $k => $label)
            <a href="{{ route('admin.inventory.index', array_filter(['tinh-trang' => $f['state'] === $k ? null : $k, 'q' => $f['q'] ?: null, 'category' => $f['category'], 'ban' => $f['sale'], 'sap-xep' => $f['sort'] !== 'can-nhap' ? $f['sort'] : null])) }}"
               class="btn btn-sm {{ $f['state'] === $k ? ($k === 'con-hang' ? 'btn-success' : 'btn-danger') : 'btn-outline-secondary' }}">{{ $label }}</a>
        @endforeach
    </div>
</div>
{{-- Lọc nhanh (30/11): gõ tên / SKU là có gợi ý (bấm mở sổ kho của cây); đổi ô chọn là lọc ngay --}}
<form method="GET" action="{{ route('admin.inventory.index') }}" class="gg-panel gg-panel-body d-flex flex-wrap gap-2 align-items-center mb-3" data-autosubmit data-testid="inventory-filters">
    <div class="flex-grow-1" style="min-width: 220px; max-width: 360px">
        <input id="inventory-q" name="q" value="{{ $f['q'] }}" class="form-control form-control-sm" placeholder="Tìm tên cây hoặc SKU…" aria-label="Tìm cây trong kho"
               data-suggest data-suggest-url="{{ route('admin.inventory.suggest') }}" data-suggest-title="Cây trong kho">
    </div>
    <select name="category" class="form-select form-select-sm w-auto" aria-label="Danh mục">
        <option value="">Mọi danh mục</option>
        @foreach($categories as $c)<option value="{{ $c->id }}" @selected($f['category'] === $c->id)>{{ $c->name }}</option>@endforeach
    </select>
    <select name="tinh-trang" class="form-select form-select-sm w-auto" aria-label="Tình trạng tồn">
        <option value="">Mọi tình trạng tồn</option>
        @foreach($C::STOCK_STATES as $k => $label)<option value="{{ $k }}" @selected($f['state'] === $k)>{{ $label }}</option>@endforeach
    </select>
    <select name="ban" class="form-select form-select-sm w-auto" aria-label="Đang bán">
        <option value="">Đang bán + ngừng bán</option>
        @foreach($C::SALE_STATES as $k => $label)<option value="{{ $k }}" @selected($f['sale'] === $k)>{{ $label }}</option>@endforeach
    </select>
    <select name="sap-xep" class="form-select form-select-sm w-auto" aria-label="Sắp xếp">
        @foreach($C::SORTS as $k => $label)<option value="{{ $k }}" @selected($f['sort'] === $k)>{{ $label }}</option>@endforeach
    </select>
    <button class="btn btn-sm btn-green"><i class="fa fa-magnifying-glass"></i> Lọc</button>
    @if($filtered)<a href="{{ route('admin.inventory.index') }}" class="btn btn-sm btn-link">Bỏ lọc</a>@endif
    <span class="small text-muted ms-auto" data-testid="inventory-count">{{ $plants->total() }} cây</span>
</form>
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
                <td class="text-end">@money($p->cost_price)
                    @if($editThresholds && $p->cost_price > 0)
                        @php $pct = \App\Services\Pricing\MarginGuardService::percent($p->price, $p->cost_price); @endphp
                        @if($pct !== null)
                            <div class="small {{ $pct <= 0 ? 'text-danger fw-bold' : 'text-muted' }}">Biên LN {{ number_format($pct, 1, ',', '.') }}%</div>
                        @endif
                    @endif
                </td>
                <td class="text-end">@money($p->stock * $p->cost_price)</td>
                <td><a href="{{ route('admin.inventory.show', $p) }}" class="btn btn-sm btn-outline-success" title="Sổ kho, từng chậu, in tem, báo lỗi">Sổ kho &amp; chậu</a></td>
            </tr>
        @endforeach
        @if($plants->isEmpty())<tr><td colspan="8" class="text-center text-muted py-4">Không có cây nào khớp bộ lọc.</td></tr>@endif
    </tbody>
</table>
</div>
@if($editThresholds)<div class="d-flex justify-content-end mb-2"><button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu ngưỡng</button></div></form>@endif
{{ $plants->links() }}
@endsection

@push('scripts')
{{-- js/search-suggest.js đã được layout quản trị nạp (ô tìm nhanh trên đầu trang); ô tìm của trang Kho dùng chung --}}
<script>
    // Đổi ô chọn trong form lọc là lọc ngay (ô tìm: gõ có gợi ý, Enter = lọc)
    document.querySelectorAll('form[data-autosubmit] select').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
</script>
@endpush
