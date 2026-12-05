@extends('layouts.admin')
@section('title', 'Lập phiếu báo lỗi')

@section('content')
<a href="{{ route('admin.defect-reports.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Phiếu báo lỗi</a>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mt-2 mb-2">
    <div>
        <h4 class="fw-bold mb-1">Lập phiếu báo lỗi sản phẩm &amp; hàng nhập NCC</h4>
        <p class="small text-muted mb-0">Quét tem QR của từng chậu lỗi đang trên kệ. Hệ thống tự động truy xuất <strong>Lô phiếu nhập (PN-...) &amp; Nhà cung cấp</strong> của từng chậu ngay khi quét.</p>
    </div>
</div>

<div class="row g-2 mb-3" data-testid="defect-vs-return-hint">
    <div class="col-md-6">
        <button type="button" class="w-100 text-start p-3 rounded-3 border bg-white shadow-sm h-100 defect-mode-btn border-success border-2" data-defect-mode="internal">
            <div class="d-flex align-items-center gap-2 fw-bold text-green mb-1">
                <i class="fa fa-warehouse"></i> 1. Lỗi phát sinh tại kho / chăm sóc
            </div>
            <div class="small text-muted">Cây chết/héo, dập gãy cành lá, sâu bệnh trong quá trình lưu kho. Quản trị viên duyệt để xuất hủy khỏi tồn kho.</div>
        </button>
    </div>
    <div class="col-md-6">
        <button type="button" class="w-100 text-start p-3 rounded-3 border bg-white shadow-sm h-100 defect-mode-btn" data-defect-mode="supplier">
            <div class="d-flex align-items-center gap-2 fw-bold text-danger mb-1">
                <i class="fa fa-truck-ramp-box"></i> 2. Báo lỗi sản phẩm nhập từ Nhà cung cấp
            </div>
            <div class="small text-muted">
                Dùng khi chậu lỗi do nguồn hàng NCC giao nhưng <strong>không trả lại được</strong> (ghi nhận vào báo cáo chất lượng NCC).
                Nếu NCC đồng ý nhận lại / trừ công nợ: quét chậu bên dưới để bấm mở thẳng <strong>Phiếu trả hàng NCC</strong> của đúng lô nhập!
            </div>
        </button>
    </div>
</div>

<form method="POST" action="{{ route('admin.defect-reports.store') }}" enctype="multipart/form-data" class="row g-3" data-defect-form>
    @csrf
    <div class="col-lg-7">
        <div class="gg-panel gg-panel-body">
            <div class="row g-2 align-items-end mb-3">
                <div class="col-sm-7">
                    <label class="form-label small fw-semibold mb-1" for="default-type">Loại lỗi mặc định gán cho chậu vừa quét</label>
                    <select id="default-type" class="form-select" data-default-type>
                        @foreach(\App\Models\DefectReportItem::TYPES as $k => $label)
                            <option value="{{ $k }}" @selected(request('source') === 'supplier' && $k === 'supplier')>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-5">
                    <div class="small text-muted bg-light rounded p-2 border" data-mode-status>
                        <i class="fa fa-qrcode text-green me-1"></i> Quét tem để xem ngay lô nhập &amp; NCC gốc.
                    </div>
                </div>
            </div>

            @include('admin.partials.scanner', ['label' => 'Quét tem QR trên chậu cây lỗi', 'id' => 'defect-scan'])

            {{-- Gợi ý chuyển nhanh sang Trả hàng NCC khi quét trúng chậu thuộc lô nhập NCC --}}
            <div class="alert alert-warning border-warning small py-2 px-3 mt-2 mb-0 d-none" data-supplier-return-banner>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <i class="fa fa-right-left me-1"></i>
                        Chậu vừa quét thuộc lô <strong data-banner-receipt></strong> của NCC <strong data-banner-supplier></strong>.
                        Nếu nhà cung cấp đồng ý đổi trả / trừ tiền hóa đơn:
                    </div>
                    <a href="#" class="btn btn-sm btn-warning fw-semibold" data-banner-adjust-link>
                        <i class="fa fa-truck-arrow-right"></i> Mở phiếu trả hàng NCC
                    </a>
                </div>
            </div>

            <div class="table-responsive mt-3">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Chậu &amp; Nguồn gốc lô nhập</th>
                            <th style="width: 185px">Phân loại lỗi</th>
                            <th>Ghi chú tình trạng</th>
                            <th></th>
                        </tr>
                    </thead>
                    @php
                        $oldDefectCodes = array_values(array_filter(array_map([\App\Support\UnitCode::class, 'normalize'], array_keys((array) old('lines', [])))));
                        $oldDefectUnits = $oldDefectCodes === [] ? collect() : \App\Models\PlantUnit::with(['plant', 'receiptItem.receipt.supplier'])->whereIn('code', $oldDefectCodes)->get()->keyBy('code');
                    @endphp
                    <tbody data-defect-rows>
                        @foreach(old('lines', []) as $code => $line)
                            @php
                                $norm = \App\Support\UnitCode::normalize((string) $code);
                                $u = $norm ? $oldDefectUnits->get($norm) : null;
                                $rc = $u?->receiptItem?->receipt;
                            @endphp
                            <tr data-code="{{ $norm ?? $code }}">
                                <td>
                                    <code class="fw-bold">{{ $u?->displayCode() ?? \App\Support\UnitCode::format((string) ($norm ?? $code)) }}</code>
                                    @if($u)<div class="small fw-semibold">{{ $u->plant->name }}</div>@endif
                                    @if($rc)
                                        <span class="badge bg-light text-dark border mt-1">
                                            <i class="fa fa-box text-success me-1"></i>{{ $rc->code }} · {{ $rc->supplier?->name ?? 'NCC' }}
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    <select name="lines[{{ $code }}][type]" class="form-select form-select-sm">
                                        @foreach(\App\Models\DefectReportItem::TYPES as $k => $label)
                                            <option value="{{ $k }}" @selected(($line['type'] ?? '') === $k)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td>
                                    <input name="lines[{{ $code }}][note]" value="{{ $line['note'] ?? '' }}" maxlength="255" class="form-control form-control-sm" placeholder="VD: Thối gốc từ bầu ươm NCC">
                                </td>
                                <td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small text-muted mt-2 mb-0" data-defect-empty @if(old('lines')) hidden @endif>Chưa quét chậu nào.</p>
            </div>
            @error('lines') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
        </div>
    </div>

    <div class="col-lg-5">
        <div class="gg-panel gg-panel-body">
            <h6 class="fw-bold mb-2"><i class="fa fa-file-circle-exclamation text-danger me-1"></i> Hồ sơ minh chứng báo lỗi</h6>
            <label class="form-label fw-semibold" for="note">Mô tả nguyên nhân / đợt kiểm tra</label>
            <textarea id="note" name="note" rows="3" maxlength="1000" class="form-control"
                      placeholder="VD: Kiểm tra lô hàng nhập từ NCC phát hiện rễ bị úng ngầm sau 2 ngày dỡ hàng">{{ old('note') }}</textarea>

            <label class="form-label fw-semibold mt-3" for="photos">Ảnh chụp thực tế (tối đa {{ \App\Services\DefectReportService::MAX_PHOTOS }}, JPG/PNG/WEBP ≤ 4MB)</label>
            <input id="photos" type="file" name="photos[]" multiple accept="image/jpeg,image/png,image/webp,image/gif" capture="environment"
                   class="form-control @error('photos') is-invalid @enderror @error('photos.*') is-invalid @enderror">
            <div class="form-text">Chụp rõ tem mã chậu và vị trí hư hỏng / sâu bệnh để Quản trị viên đối chiếu duyệt nhanh.</div>
            @error('photos') <div class="invalid-feedback">{{ $message }}</div> @enderror
            @error('photos.*') <div class="invalid-feedback">{{ $message }}</div> @enderror

            <button class="btn btn-danger w-100 mt-3" data-defect-submit><i class="fa fa-paper-plane"></i> Gửi phiếu chờ duyệt</button>
            <div class="small text-muted mt-1" data-defect-hint @if(old('lines')) hidden @endif>Quét tem ít nhất 1 chậu lỗi thì mới gửi được.</div>
        </div>
    </div>
</form>
<template data-type-options>@foreach(\App\Models\DefectReportItem::TYPES as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</template>
@endsection

@push('scripts')
<script>
    (function () {
        var form = document.querySelector('[data-defect-form]'), scanner = document.getElementById('defect-scan');
        var rows = form.querySelector('[data-defect-rows]'), empty = form.querySelector('[data-defect-empty]');
        var options = document.querySelector('[data-type-options]').innerHTML, def = form.querySelector('[data-default-type]');
        var submit = form.querySelector('[data-defect-submit]'), hint = form.querySelector('[data-defect-hint]');
        var modeBtns = document.querySelectorAll('[data-defect-mode]'), modeStatus = document.querySelector('[data-mode-status]');
        var banner = document.querySelector('[data-supplier-return-banner]');
        var bannerReceipt = document.querySelector('[data-banner-receipt]');
        var bannerSupplier = document.querySelector('[data-banner-supplier]');
        var bannerLink = document.querySelector('[data-banner-adjust-link]');

        function setMode(mode) {
            modeBtns.forEach(function (b) {
                var active = b.dataset.defectMode === mode;
                b.classList.toggle('border-2', active);
                b.classList.toggle('border-success', active && mode === 'internal');
                b.classList.toggle('border-danger', active && mode === 'supplier');
            });
            if (mode === 'supplier') {
                def.value = 'supplier';
                if (modeStatus) modeStatus.innerHTML = '<i class="fa fa-truck-ramp-box text-danger me-1"></i> Đang gán mặc định: <strong>Nhà cung cấp giao lỗi</strong>.';
            } else {
                if (def.value === 'supplier') def.value = 'dead';
                if (modeStatus) modeStatus.innerHTML = '<i class="fa fa-warehouse text-green me-1"></i> Đang gán mặc định: <strong>Lỗi phát sinh tại kho</strong>.';
            }
        }

        modeBtns.forEach(function (btn) {
            btn.addEventListener('click', function () { setMode(btn.dataset.defectMode); });
        });

        function esc(s) {
            var d = document.createElement('div');
            d.textContent = s == null ? '' : String(s);
            return d.innerHTML;
        }

        function refresh() { var has = rows.children.length > 0; empty.hidden = has; submit.disabled = !has; hint.hidden = has; }
        refresh();
        rows.addEventListener('click', function (e) { if (e.target.matches('[data-remove]')) { e.target.closest('tr').remove(); refresh(); } });

        scanner.addEventListener('gg:scan', function (e) {
            if (!e.detail.ok) return;
            var u = e.detail.unit;
            if (rows.querySelector('tr[data-code="' + u.code + '"]')) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã có trong phiếu.');
            if (u.status !== 'in_stock') return scanner.ggAccept(false, 'Chậu ' + u.display + ' đang "' + u.status_label + '", chỉ báo lỗi chậu đang trong kho.');
            if (u.held_by) return scanner.ggAccept(false, 'Chậu ' + u.display + ' đã nằm trong phiếu ' + u.held_by + ' đang chờ duyệt.');

            var lotBadge = u.receipt_code
                ? '<span class="badge bg-light text-dark border mt-1" data-unit-lot><i class="fa fa-box text-success me-1"></i>'
                  + esc(u.receipt_code) + (u.supplier_name ? ' · ' + esc(u.supplier_name) : '')
                  + (u.received_at ? ' (' + esc(u.received_at) + ')' : '') + '</span>'
                : '<span class="badge bg-light text-muted border mt-1">Tồn đầu kỳ / chưa gắn lô NCC</span>';

            if (banner && u.receipt_code && u.adjust_url) {
                bannerReceipt.textContent = u.receipt_code;
                bannerSupplier.textContent = u.supplier_name || 'NCC';
                bannerLink.href = u.adjust_url;
                banner.classList.remove('d-none');
            }

            var tr = document.createElement('tr'); tr.dataset.code = u.code;
            tr.innerHTML = '<td><code class="fw-bold"></code><div class="small fw-semibold unit-plant"></div>' + lotBadge + '</td>'
                + '<td><select class="form-select form-select-sm">' + options + '</select></td>'
                + '<td><input maxlength="255" class="form-control form-control-sm" placeholder="Mô tả lỗi cụ thể (VD: úng rễ từ NCC)"></td>'
                + '<td><button type="button" class="btn btn-sm btn-link text-danger" data-remove>Bỏ</button></td>';
            tr.querySelector('code').textContent = u.display;
            tr.querySelector('.unit-plant').textContent = u.plant_name;
            var sel = tr.querySelector('select'); sel.name = 'lines[' + u.code + '][type]'; sel.value = def.value;
            tr.querySelector('input').name = 'lines[' + u.code + '][note]';
            rows.prepend(tr); refresh();
            var lotText = u.receipt_code ? ' · Lô ' + u.receipt_code + ' (' + (u.supplier_name || 'NCC') + ')' : '';
            scanner.ggAccept(true, 'Đã thêm ' + u.display + ' · ' + u.plant_name + lotText);
        });
        refresh();
    })();
</script>
@endpush
