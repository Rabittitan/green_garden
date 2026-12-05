@extends('layouts.admin')
@section('title', 'Điều chỉnh phiếu nhập '.$receipt->code)

@section('content')
<a href="{{ route('admin.goods-receipts.show', $receipt) }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Phiếu nhập {{ $receipt->code }}</a>
<h4 class="fw-bold mt-2 mb-1">Điều chỉnh nhập / trả nhà cung cấp</h4>
<p class="small text-muted mb-3">Phiếu nhập <strong>{{ $receipt->code }}</strong> · NCC <strong>{{ $receipt->supplier->name }}</strong> · nhập kho @vndt($receipt->received_at).
    Gửi phiếu xong, các chậu quét bị giữ lại (không giao, không kiểm kê) tới khi một quản trị viên khác duyệt / từ chối.</p>

<form method="POST" action="{{ route('admin.receipt-adjustments.store', $receipt) }}" class="row g-3" data-adjust-form data-receipt-items='@json($receipt->items->modelKeys())' data-receipt-code="{{ $receipt->code }}">
    @csrf
    <div class="col-lg-7">
        <div class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold">1. Chậu trả NCC / nhập thừa</h6>
            <p class="small text-muted mb-2"><strong>Trả nhà cung cấp</strong>: chậu có thật, gửi trả lại cho NCC để đối trừ (nếu NCC không nhận lại mà shop phải tự bỏ cây chịu lỗ thì lập <em>Phiếu báo lỗi → Lỗi từ nhà cung cấp</em>).
                <strong>Nhập thừa</strong>: phiếu ghi nhiều hơn số chậu thật về, quét tem thừa để hủy mã (không tính là thất lạc).</p>
            <div class="row g-2 align-items-end mb-2">
                <div class="col-sm-6">
                    <label class="form-label small mb-1" for="default-kind">Gán cho chậu vừa quét</label>
                    <select id="default-kind" class="form-select" data-default-kind>
                        @foreach(\App\Enums\ReceiptAdjustmentKind::perPot() as $k)<option value="{{ $k->value }}">{{ $k->label() }}</option>@endforeach
                    </select>
                </div>
            </div>
            @include('admin.partials.scanner', ['label' => 'Quét tem chậu của phiếu nhập này', 'id' => 'adjust-scan'])
            <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Chậu</th><th>Loại</th><th>Ghi chú</th><th></th></tr></thead>
                    @php
                        $oldPotCodes = array_values(array_filter(array_map([\App\Support\UnitCode::class, 'normalize'], array_keys((array) old('pots', [])))));
                        $oldPotUnits = $oldPotCodes === [] ? collect() : \App\Models\PlantUnit::with('plant')->whereIn('code', $oldPotCodes)->get()->keyBy('code');
                    @endphp
                    <tbody data-adjust-rows>
                        @foreach(old('pots', []) as $code => $line)
                            @php
                                $norm = \App\Support\UnitCode::normalize((string) $code);
                                $u = $norm ? $oldPotUnits->get($norm) : null;
                            @endphp
                            <tr data-code="{{ $norm ?? $code }}"><td class="text-nowrap"><code>{{ $u?->displayCode() ?? \App\Support\UnitCode::format((string) ($norm ?? $code)) }}</code>@if($u)<div class="small text-muted">{{ $u->plant->name }}</div>@endif</td>
                                <td><select name="pots[{{ $code }}][kind]" class="form-select form-select-sm">
                                    @foreach(\App\Enums\ReceiptAdjustmentKind::perPot() as $k)<option value="{{ $k->value }}" @selected(($line['kind'] ?? '') === $k->value)>{{ $k->label() }}</option>@endforeach
                                </select></td>
                                <td><input name="pots[{{ $code }}][note]" value="{{ $line['note'] ?? '' }}" maxlength="255" class="form-control form-control-sm"></td>
                                <td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small text-muted mt-2 mb-0" data-adjust-empty @if(old('pots')) hidden @endif>Chưa quét chậu nào.</p>
            </div>
        </div>

        <div class="gg-panel gg-panel-body">
            <h6 class="fw-bold">2. Sửa giá nhập (bỏ trống nếu đúng)</h6>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-1" data-testid="adjust-prices">
                    <thead><tr><th>Cây</th><th class="text-end">Thực nhập</th><th class="text-end">Còn trong kho</th><th class="text-end">Giá đang ghi</th><th style="width: 11rem">Giá đúng</th></tr></thead>
                    <tbody>
                        @foreach($receipt->items as $line)
                            <tr><td>{{ $line->plant->name }}</td><td class="text-end">{{ $line->netReceived() }}</td><td class="text-end">{{ $onShelf[$line->id] ?? 0 }}</td>
                                <td class="text-end">@money($line->unit_cost)</td>
                                <td><input type="number" min="1" name="prices[{{ $line->id }}]" value="{{ old("prices.{$line->id}") }}" class="form-control form-control-sm" aria-label="Giá nhập đúng của {{ $line->plant->name }}"></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">Giá vốn bình quân chỉ được tính lại cho số chậu của dòng còn trong kho; đơn đã bán giữ giá vốn lúc bán.</p>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="gg-panel gg-panel-body">
            @if($receipt->purchase_request_id === null)
                <label class="form-label fw-semibold" for="supplier_id">3. Nhà cung cấp đúng (bỏ trống nếu đúng)</label>
                <select id="supplier_id" name="supplier_id" class="form-select mb-3">
                    <option value="">— Giữ {{ $receipt->supplier->name }} —</option>
                    @foreach($suppliers as $s)
                        @continue($s->id === $receipt->supplier_id)
                        <option value="{{ $s->id }}" @selected((string) old('supplier_id') === (string) $s->id)>{{ $s->name }} ({{ $s->code }})</option>
                    @endforeach
                </select>
            @else
                <p class="small text-muted">Nhà cung cấp lấy theo bước đặt hàng ("Đã đặt hàng với NCC") của yêu cầu
                    <a href="{{ route('admin.purchase-requests.show', $receipt->purchaseRequest) }}">{{ $receipt->purchaseRequest->code }}</a>, không sửa ở đây.</p>
            @endif
            <label class="form-label fw-semibold" for="reason">Lý do</label>
            <textarea id="reason" name="reason" rows="3" maxlength="1000" required class="form-control @error('reason') is-invalid @enderror"
                      placeholder="VD: NCC giao thiếu 2 chậu so với hóa đơn; 3 chậu úng rễ trả lại NCC">{{ old('reason') }}</textarea>
            @error('reason') <div class="invalid-feedback">{{ $message }}</div> @enderror
            <button class="btn btn-green w-100 mt-3"><i class="fa fa-paper-plane"></i> Gửi phiếu chờ duyệt</button>
        </div>
    </div>
</form>
<template data-kind-options>@foreach(\App\Enums\ReceiptAdjustmentKind::perPot() as $k)<option value="{{ $k->value }}">{{ $k->label() }}</option>@endforeach</template>
@endsection

@push('scripts')
<script>
    // Mỗi chậu quét (của phiếu nhập này, đang trong kho, không bị phiếu khác giữ) -> 1 dòng: trả NCC / nhập thừa + ghi chú.
    // Kiểm sớm ở trình duyệt cho nhanh; server kiểm lại khi gửi.
    (function () {
        var form = document.querySelector('[data-adjust-form]'), scanner = document.getElementById('adjust-scan');
        var lineIds = JSON.parse(form.dataset.receiptItems || '[]'), receiptCode = form.dataset.receiptCode;
        var rows = form.querySelector('[data-adjust-rows]'), empty = form.querySelector('[data-adjust-empty]');
        var options = document.querySelector('[data-kind-options]').innerHTML, def = form.querySelector('[data-default-kind]');
        function refresh() { empty.hidden = rows.children.length > 0; }
        rows.addEventListener('click', function (e) { if (e.target.matches('[data-remove]')) { e.target.closest('tr').remove(); refresh(); } });
        scanner.addEventListener('gg:scan', function (e) {
            if (!e.detail.ok) return;
            var u = e.detail.unit;
            if (rows.querySelector('tr[data-code="' + u.code + '"]')) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã có trong phiếu.');
            if (lineIds.indexOf(u.goods_receipt_item_id) < 0) return scanner.ggAccept(false, 'Chậu ' + u.display + ' không thuộc phiếu nhập ' + receiptCode + '.');
            if (u.status !== 'in_stock') return scanner.ggAccept(false, 'Chậu ' + u.display + ' đang "' + u.status_label + '", chỉ trả / bớt chậu đang trong kho.');
            if (u.held_by) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đang chờ xử lý trong phiếu ' + u.held_by + '.');
            var tr = document.createElement('tr'); tr.dataset.code = u.code;
            tr.innerHTML = '<td class="text-nowrap"><code></code><div class="small text-muted"></div></td>'
                + '<td><select class="form-select form-select-sm">' + options + '</select></td>'
                + '<td><input maxlength="255" class="form-control form-control-sm" placeholder="Tình trạng / lý do"></td>'
                + '<td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td>';
            tr.querySelector('code').textContent = u.display; tr.querySelector('.small').textContent = u.plant_name;
            var sel = tr.querySelector('select'); sel.name = 'pots[' + u.code + '][kind]'; sel.value = def.value;
            tr.querySelector('input').name = 'pots[' + u.code + '][note]';
            rows.prepend(tr); refresh();
            scanner.ggAccept(true, 'Đã thêm ' + u.display + ' · ' + u.plant_name);
        });
        refresh();
    })();
</script>
@endpush
