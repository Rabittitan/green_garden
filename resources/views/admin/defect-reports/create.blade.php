@extends('layouts.admin')
@section('title', 'Lập phiếu báo lỗi')

@php
    $types = \App\Models\DefectReportItem::TYPES;
    $oldLines = old('lines', []);
    // Chậu của phiếu nhập đang mở (02/12): chọn bằng ô tích, không lặp lại thành dòng quét bên dưới
    $gridCodes = $receiptPots->flatten()->pluck('code')->all();
@endphp

@section('content')
<a href="{{ route('admin.defect-reports.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Phiếu báo lỗi</a>
<h4 class="fw-bold mt-2 mb-1">Lập phiếu báo lỗi</h4>
<p class="small text-muted">Chậu lỗi đang trong kho: <strong>quét tem từng chậu</strong>, hoặc nếu nhà cung cấp giao hàng lỗi thì <strong>mở phiếu nhập</strong> rồi tích các chậu lỗi.
    Gửi phiếu xong, quản trị viên duyệt thì chậu mới bị xuất hủy.</p>

{{-- 02/12 (chủ shop: "chỉnh lại UI báo lỗi sản phẩm nhập từ NCC"): gõ / quét / chọn mã phiếu nhập -> danh sách chậu của phiếu --}}
<form method="GET" action="{{ route('admin.defect-reports.create') }}" class="gg-panel gg-panel-body mb-3" data-code-autofill data-testid="defect-receipt-form">
    <label class="form-label fw-semibold mb-1" for="defect-receipt"><i class="fa fa-truck-ramp-box"></i> Hàng nhà cung cấp giao lỗi? Mã phiếu nhập</label>
    <div class="d-flex flex-wrap gap-2">
        <input id="defect-receipt" name="phieu" value="{{ $receiptCode }}" list="defect-receipts" class="form-control" style="max-width: 360px"
               autocomplete="off" placeholder="VD: PN-{{ now(config('shop.display_timezone'))->format('ym') }}-0001">
        <datalist id="defect-receipts">
            @foreach($recentReceipts as $r)<option value="{{ $r->code }}">{{ $r->supplier?->name }} · nhập kho @vndt($r->received_at)</option>@endforeach
        </datalist>
        <button class="btn btn-outline-success">Mở phiếu nhập</button>
        @if($receipt)<a href="{{ route('admin.defect-reports.create') }}" class="btn btn-link text-secondary">Bỏ chọn phiếu</a>@endif
    </div>
    @if($receiptCode !== '' && ! $receipt)
        <div class="small text-danger mt-2" data-testid="defect-receipt-miss">Không thấy phiếu nhập đã nhập kho có mã "{{ $receiptCode }}".</div>
    @endif
</form>

<form method="POST" action="{{ route('admin.defect-reports.store') }}" enctype="multipart/form-data" class="row g-3" data-defect-form>
    @csrf
    <div class="col-lg-7">
        @if($receipt)
            <div class="gg-panel gg-panel-body mb-3" data-testid="defect-receipt-pots">
                <div class="mb-2"><strong>Phiếu nhập {{ $receipt->code }}</strong> · NCC <strong>{{ $receipt->supplier->name }}</strong> · nhập kho @vndt($receipt->received_at)
                    <div class="small text-muted">Bấm vào mã các chậu lỗi (loại lỗi: <strong>{{ $types['supplier'] }}</strong>). Chậu đã giao, đã xuất hoặc đang chờ duyệt ở phiếu khác thì không chọn được.</div></div>
                @foreach($receiptPots as $plantPots)
                    @php $inStock = $plantPots->where('status', \App\Enums\PlantUnitStatus::InStock)->count(); @endphp
                    <div class="mb-2">
                        <div class="small fw-semibold">{{ $plantPots->first()->plant?->name }}
                            <span class="text-muted fw-normal">· {{ $inStock }}/{{ $plantPots->count() }} chậu còn trong kho</span></div>
                        <div class="d-flex flex-wrap gap-1 mt-1">
                            @foreach($plantPots as $pot)
                                @php $free = $pot->status === \App\Enums\PlantUnitStatus::InStock && ! isset($heldBy[$pot->id]); @endphp
                                <input type="checkbox" class="btn-check" id="pot-{{ $pot->code }}" name="lines[{{ $pot->code }}][type]" value="supplier" autocomplete="off"
                                       data-receipt-pot="{{ $pot->code }}" data-plant="{{ $pot->plant?->name }}"
                                       @checked(($oldLines[$pot->code]['type'] ?? null) === 'supplier') @disabled(! $free)>
                                <label class="btn btn-sm {{ $free ? 'btn-outline-danger' : 'btn-outline-secondary' }} gg-pot-chip" for="pot-{{ $pot->code }}">
                                    <code>{{ $pot->displayCode() }}</code>@unless($free)<span class="small"> · {{ isset($heldBy[$pot->id]) ? 'chờ duyệt '.$heldBy[$pot->id] : $pot->status->label() }}</span>@endunless
                                </label>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <p class="small mb-0 mt-2 text-muted" data-testid="defect-receipt-return-hint"><i class="fa fa-circle-info"></i>
                    Phiếu báo lỗi = <strong>xuất hủy, shop chịu</strong>. Muốn nhà cung cấp <strong>nhận lại / hoàn tiền</strong> thì
                    @if(auth()->user()->hasPermission(\App\Enums\StaffPermission::Purchasing))
                        <a href="{{ route('admin.receipt-adjustments.create', $receipt) }}">lập phiếu trả NCC</a> thay vì báo lỗi.
                    @else
                        nhờ người phụ trách nhập hàng lập phiếu "Điều chỉnh nhập / trả NCC".
                    @endif
                </p>
            </div>
        @endif
        <div class="gg-panel gg-panel-body">
            <div class="row g-2 align-items-end mb-2">
                <div class="col-sm-6">
                    <label class="form-label small mb-1" for="default-type">Loại lỗi gán cho chậu vừa quét</label>
                    <select id="default-type" class="form-select" data-default-type>
                        @foreach($types as $k => $label)<option value="{{ $k }}" @selected($receipt && $k === 'supplier')>{{ $label }}</option>@endforeach
                    </select>
                </div>
            </div>
            @include('admin.partials.scanner', ['label' => $receipt ? 'Hoặc quét tem chậu lỗi (chậu của phiếu trên được tích sẵn)' : 'Quét tem chậu lỗi', 'id' => 'defect-scan'])
            <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Chậu</th><th>Loại lỗi</th><th>Ghi chú</th><th></th></tr></thead>
                    <tbody data-defect-rows>
                        @foreach(collect($oldLines)->except($gridCodes) as $code => $line)
                            <tr data-code="{{ $code }}"><td class="text-nowrap"><code>{{ $code }}</code></td>
                                <td><select name="lines[{{ $code }}][type]" class="form-select form-select-sm">
                                    @foreach($types as $k => $label)<option value="{{ $k }}" @selected(($line['type'] ?? '') === $k)>{{ $label }}</option>@endforeach
                                </select></td>
                                <td><input name="lines[{{ $code }}][note]" value="{{ $line['note'] ?? '' }}" maxlength="255" class="form-control form-control-sm"></td>
                                <td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small text-muted mt-2 mb-0" data-defect-empty>Chưa quét chậu nào.</p>
            </div>
            @error('lines') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
    </div>
    <div class="col-lg-5">
        <div class="gg-panel gg-panel-body">
            <div class="small mb-2" data-defect-count aria-live="polite"></div>
            <label class="form-label fw-semibold" for="note">Mô tả chung</label>
            <textarea id="note" name="note" rows="3" maxlength="1000" class="form-control" placeholder="VD: lô Kim Tiền nhập ngày 20/11 bị úng rễ">{{ old('note', $receipt ? 'NCC '.$receipt->supplier->name.' giao lỗi, phiếu nhập '.$receipt->code.': ' : '') }}</textarea>
            <label class="form-label fw-semibold mt-3" for="photos">Ảnh chụp (tối đa {{ \App\Services\DefectReportService::MAX_PHOTOS }}, JPG/PNG/WEBP ≤ 4MB)</label>
            <input id="photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" capture="environment"
                   class="form-control @error('photos') is-invalid @enderror @error('photos.*') is-invalid @enderror">
            @error('photos') <div class="invalid-feedback">{{ $message }}</div> @enderror
            @error('photos.*') <div class="invalid-feedback">{{ $message }}</div> @enderror
            <button class="btn btn-danger w-100 mt-3" data-defect-submit><i class="fa fa-paper-plane"></i> Gửi phiếu chờ duyệt</button>
            <div class="small text-muted mt-1" data-defect-hint>Chọn hoặc quét ít nhất 1 chậu lỗi thì mới gửi được.</div>
        </div>
    </div>
</form>
<template data-type-options>@foreach($types as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</template>
@endsection

@push('scripts')
<script src="{{ asset('js/code-autofill.js') }}?v={{ @filemtime(public_path('js/code-autofill.js')) }}"></script>
<script>
    // Mỗi chậu quét (đang trong kho, chưa có trong phiếu) -> 1 dòng: chọn loại lỗi + ghi chú; server kiểm lại khi gửi.
    // Chậu thuộc phiếu nhập đang mở (02/12) thì quét = tích ô của chậu đó (loại "Nhà cung cấp giao lỗi").
    (function () {
        var form = document.querySelector('[data-defect-form]'), scanner = document.getElementById('defect-scan');
        var rows = form.querySelector('[data-defect-rows]'), empty = form.querySelector('[data-defect-empty]');
        var options = document.querySelector('[data-type-options]').innerHTML, def = form.querySelector('[data-default-type]');
        var submit = form.querySelector('[data-defect-submit]'), hint = form.querySelector('[data-defect-hint]');
        var count = form.querySelector('[data-defect-count]');
        var picked = function () { return form.querySelectorAll('[data-receipt-pot]:checked').length; };
        // Chưa chọn / quét chậu nào: khóa nút gửi (máy chủ vẫn kiểm "ít nhất 1 chậu") - rà soát 01/12
        function refresh() {
            var n = rows.children.length + picked();
            empty.hidden = rows.children.length > 0; submit.disabled = n === 0; hint.hidden = n > 0;
            count.textContent = n ? 'Đã chọn ' + n + ' chậu lỗi.' : '';
        }
        rows.addEventListener('click', function (e) { if (e.target.matches('[data-remove]')) { e.target.closest('tr').remove(); refresh(); } });
        form.addEventListener('change', function (e) { if (e.target.matches('[data-receipt-pot]')) refresh(); });
        scanner.addEventListener('gg:scan', function (e) {
            if (!e.detail.ok) return;
            var u = e.detail.unit;
            var box = form.querySelector('[data-receipt-pot="' + u.code + '"]');
            if (box) {
                if (box.disabled) return scanner.ggAccept(false, 'Chậu ' + u.display + ' không chọn được (đã giao / đã xuất / đang chờ duyệt).');
                if (box.checked) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã được chọn.');
                box.checked = true; refresh();
                return scanner.ggAccept(true, 'Đã chọn ' + u.display + ' · ' + u.plant_name + ' (phiếu nhập)');
            }
            if (rows.querySelector('tr[data-code="' + u.code + '"]')) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã có trong phiếu.');
            if (u.status !== 'in_stock') return scanner.ggAccept(false, 'Chậu ' + u.display + ' đang "' + u.status_label + '", chỉ báo lỗi chậu đang trong kho.');
            if (u.held_by) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã nằm trong phiếu ' + u.held_by + ' đang chờ duyệt.');
            var tr = document.createElement('tr'); tr.dataset.code = u.code;
            tr.innerHTML = '<td class="text-nowrap"><code></code><div class="small text-muted"></div></td>'
                + '<td><select class="form-select form-select-sm">' + options + '</select></td>'
                + '<td><input maxlength="255" class="form-control form-control-sm" placeholder="Tình trạng cụ thể"></td>'
                + '<td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td>';
            tr.querySelector('code').textContent = u.display; tr.querySelector('.small').textContent = u.plant_name;
            var sel = tr.querySelector('select'); sel.name = 'lines[' + u.code + '][type]'; sel.value = def.value;
            tr.querySelector('input').name = 'lines[' + u.code + '][note]';
            rows.prepend(tr); refresh();
            scanner.ggAccept(true, 'Đã thêm ' + u.display + ' · ' + u.plant_name);
        });
        refresh();
    })();
</script>
@endpush
