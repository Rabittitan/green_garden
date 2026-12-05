@extends('layouts.admin')
@section('title', 'Lập phiếu nhập')

@section('content')
@php
    $prMap = [];
    foreach ($receivableRequests as $req) {
        $rows = [];
        foreach ($req->items as $it) {
            if ($it->remaining > 0) {
                $rows[] = [
                    'plant_id' => $it->plant_id,
                    'plant_name' => $it->plant?->name ?? '',
                    'plant_sku' => $it->plant?->sku ?? '',
                    'approved' => (int) ($it->quantity_approved ?? $it->quantity_requested),
                    'received' => (int) $it->quantity_received,
                    'remaining' => (int) $it->remaining,
                ];
            }
        }
        $prMap[$req->code] = [
            'id' => $req->id,
            'code' => $req->code,
            'supplier_name' => $req->supplier?->name ?? '—',
            'status_label' => $req->status->label(),
            'items' => $rows,
        ];
    }
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="text-green fw-bold mb-1" data-receipt-heading>
            Lập phiếu nhập kho {{ $pr ? 'theo yêu cầu '.$pr->code : '' }}
        </h4>
        <div class="small text-muted">Mọi phiếu nhập kho đều bắt buộc gắn với <strong>Yêu cầu nhập (YCN)</strong> đã được Quản trị viên duyệt và đặt hàng NCC (kiểm đếm độc lập — không nhập giá tại kho).</div>
    </div>
    <a href="{{ route('admin.purchase-requests.index', ['status' => 'cho-hang']) }}" class="btn btn-sm btn-outline-success">
        <i class="fa fa-clipboard-list"></i> Xem danh sách YCN đang chờ hàng về
    </a>
</div>

{{-- Khung chọn / gõ mã YCN tự động nạp thông tin đơn hàng nhập kho --}}
<div class="card card-body shadow-sm border-success-subtle mb-3" data-pr-lookup-box>
    <div class="row g-2 align-items-end">
        <div class="col-md-5">
            <label class="form-label fw-semibold mb-1" for="pr-code-input">
                <i class="fa fa-barcode text-success me-1"></i> Nhập mã đơn đặt hàng nhập kho (YCN-...)
            </label>
            <div class="input-group">
                <input type="text" id="pr-code-input" list="receivable-pr-codes"
                       value="{{ $pr?->code ?? request('pr_code') }}"
                       class="form-control text-uppercase fw-semibold"
                       placeholder="Gõ mã VD: YCN-2612-0001…" autocomplete="off"
                       data-testid="receipt-pr-code-input">
                <button type="button" class="btn btn-outline-success" id="pr-code-apply-btn">
                    <i class="fa fa-bolt"></i> Tải đơn
                </button>
            </div>
            <datalist id="receivable-pr-codes">
                @foreach($receivableRequests as $req)
                    <option value="{{ $req->code }}">{{ $req->supplier?->name }} ({{ $req->status->label() }})</option>
                @endforeach
            </datalist>
        </div>
        <div class="col-md-7">
            <label class="form-label fw-semibold mb-1" for="pr-quick-select">Hoặc chọn nhanh đơn đặt NCC đang chờ hàng về</label>
            <select id="pr-quick-select" class="form-select" data-testid="receipt-pr-select">
                <option value="">— Chọn yêu cầu nhập ({{ $receivableRequests->count() }} đơn đang chờ nhận) —</option>
                @foreach($receivableRequests as $req)
                    <option value="{{ $req->code }}" @selected($pr && $pr->id === $req->id)>
                        {{ $req->code }} · NCC: {{ $req->supplier?->name ?? '—' }} · {{ $req->status->label() }}
                    </option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="small mt-2 d-none" id="pr-lookup-feedback"></div>
</div>

@if($receivableRequests->isEmpty() && ! $pr)
    <div class="alert alert-info shadow-sm">
        <i class="fa fa-circle-info me-1"></i> Hiện chưa có Yêu cầu nhập nào ở trạng thái <strong>Đã đặt NCC / Nhận một phần</strong>.
        Hãy <a href="{{ route('admin.purchase-requests.create') }}" class="fw-semibold">lập yêu cầu nhập</a>, trình Quản trị viên duyệt và bấm <em>Đã đặt hàng với NCC</em> trước khi nhận hàng vào kho.
    </div>
@endif

<form action="{{ route('admin.goods-receipts.store') }}" method="POST" class="card card-body shadow-sm" id="goods-receipt-form">@csrf
    <input type="hidden" name="purchase_request_id" id="purchase_request_id" value="{{ old('purchase_request_id', $pr?->id) }}">

    <div class="row">
        <div class="col-md-5 mb-3">
            <label class="form-label">Nhà cung cấp (tự nạp theo YCN)</label>
            <div class="form-control bg-light fw-semibold" id="receipt-supplier-display" data-testid="receipt-supplier-fixed">
                {{ $pr?->supplier?->name ?? '— Chọn hoặc nhập mã YCN ở trên —' }}
            </div>
            <div class="form-text" id="receipt-pr-summary">
                @if($pr)
                    Theo bước đặt hàng của yêu cầu <strong>{{ $pr->code }}</strong> ({{ $pr->status->label() }}).
                @else
                    Thông tin nhà cung cấp và danh sách cây sẽ tự động điền ngay khi nhập đúng mã YCN.
                @endif
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <label class="form-label">Số hóa đơn / phiếu giao NCC</label>
            <input name="supplier_invoice_no" value="{{ old('supplier_invoice_no') }}" class="form-control" placeholder="VD: HD-00128">
        </div>
        <div class="col-md-4 mb-3">
            <label class="form-label">Ghi chú kiểm nhận</label>
            <input name="note" value="{{ old('note') }}" class="form-control" placeholder="VD: Xe tải giao đợt 1 lúc 9h sáng">
        </div>
    </div>

    <p class="small text-muted mb-2">
        <strong>"Đạt"</strong> = cây khỏe đẹp, được cộng vào tồn kho và phát tem QR.
        <strong>"Loại"</strong> = cây dập, gãy, sâu bệnh từ chối nhận ngay tại cửa kho (trả lại xe giao, không cộng kho).
    </p>

    <div class="d-flex align-items-center gap-2 mb-2" data-testid="table-filter">
        <input type="search" class="form-control form-control-sm" style="max-width: 320px" data-table-filter="#receipt-lines" data-table-filter-count="#receipt-lines-count"
               placeholder="Lọc cây theo tên / SKU…" aria-label="Lọc cây theo tên / SKU…">
        <span class="small text-muted" id="receipt-lines-count"></span>
    </div>

    <div class="table-responsive">
        <table class="table table-sm align-middle" id="receipt-lines">
            <thead class="table-light">
                <tr>
                    <th>Cây trong đơn đặt</th>
                    <th class="text-end">Đã duyệt đặt</th>
                    <th class="text-end">Đã nhận</th>
                    <th class="text-end">Còn phải nhận</th>
                    <th style="width:140px">Số lượng Đạt</th>
                    <th style="width:140px">Số lượng Loại</th>
                </tr>
            </thead>
            <tbody id="receipt-lines-body">
                @if($pr)
                    @foreach($pr->items->where('remaining', '>', 0) as $row)
                        @php $plant = $row->plant; @endphp
                        <tr>
                            <td>
                                <span class="fw-semibold">{{ $plant->name }}</span>
                                <span class="small text-muted">{{ $plant->sku }}</span>
                            </td>
                            <td class="text-end text-muted">{{ $row->quantity_approved ?? $row->quantity_requested }}</td>
                            <td class="text-end text-muted">{{ $row->quantity_received }}</td>
                            <td class="text-end fw-bold text-success">{{ $row->remaining }}</td>
                            <td>
                                <input type="number" min="0" max="{{ $row->remaining }}"
                                       name="lines[{{ $plant->id }}][quantity_received]"
                                       value="{{ old("lines.{$plant->id}.quantity_received", $row->remaining) }}"
                                       class="form-control form-control-sm">
                            </td>
                            <td>
                                <input type="number" min="0"
                                       name="lines[{{ $plant->id }}][quantity_rejected]"
                                       value="{{ old("lines.{$plant->id}.quantity_rejected") }}"
                                       class="form-control form-control-sm">
                            </td>
                        </tr>
                    @endforeach
                @else
                    <tr data-empty-pr-row>
                        <td colspan="6" class="text-center text-muted py-4">
                            Nhập hoặc chọn mã <strong>YCN-...</strong> ở khung phía trên để tự động tải danh sách sản phẩm cần nhập kho.
                        </td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>

    <div class="d-flex gap-2 mt-2">
        <button class="btn btn-green" id="save-receipt-btn" @disabled(! $pr)>Lưu phiếu nháp</button>
        <a href="{{ $pr ? route('admin.purchase-requests.show', $pr) : route('admin.goods-receipts.index') }}" class="btn btn-outline-secondary">Hủy</a>
    </div>
</form>
@endsection

@push('scripts')
<script src="{{ asset('js/table-filter.js') }}?v={{ @filemtime(public_path('js/table-filter.js')) }}"></script>
<script>
(function () {
    var prMap = @json($prMap);
    var codeInput = document.getElementById('pr-code-input');
    var applyBtn = document.getElementById('pr-code-apply-btn');
    var quickSelect = document.getElementById('pr-quick-select');
    var hiddenPrId = document.getElementById('purchase_request_id');
    var supplierBox = document.getElementById('receipt-supplier-display');
    var summaryBox = document.getElementById('receipt-pr-summary');
    var feedbackBox = document.getElementById('pr-lookup-feedback');
    var tbody = document.getElementById('receipt-lines-body');
    var saveBtn = document.getElementById('save-receipt-btn');
    var heading = document.querySelector('[data-receipt-heading]');
    var baseUrl = @json(route('admin.goods-receipts.create'));

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML;
    }

    function showFeedback(ok, msg) {
        feedbackBox.className = 'small mt-2 ' + (ok ? 'text-success fw-semibold' : 'text-danger fw-semibold');
        feedbackBox.textContent = msg;
    }

    function applyPrCode(rawCode, notifyIfMissing) {
        var code = String(rawCode || '').trim().toUpperCase();
        if (!code) return;
        var pr = prMap[code];
        if (!pr) {
            if (notifyIfMissing) {
                showFeedback(false, 'Không tìm thấy đơn đặt hàng chờ nhận mang mã "' + code + '". Kiểm tra lại mã YCN hoặc trạng thái đặt hàng NCC.');
            }
            return;
        }
        codeInput.value = pr.code;
        quickSelect.value = pr.code;
        hiddenPrId.value = pr.id;
        supplierBox.textContent = pr.supplier_name;
        summaryBox.innerHTML = 'Theo bước đặt hàng của yêu cầu <strong>' + esc(pr.code) + '</strong> (' + esc(pr.status_label) + ').';
        if (heading) heading.textContent = 'Lập phiếu nhập kho theo yêu cầu ' + pr.code;

        if (!pr.items.length) {
            tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">Yêu cầu này đã nhận đủ số lượng trên mọi dòng.</td></tr>';
            saveBtn.disabled = true;
        } else {
            tbody.innerHTML = pr.items.map(function (it) {
                return '<tr>'
                    + '<td><span class="fw-semibold">' + esc(it.plant_name) + '</span> <span class="small text-muted">' + esc(it.plant_sku) + '</span></td>'
                    + '<td class="text-end text-muted">' + it.approved + '</td>'
                    + '<td class="text-end text-muted">' + it.received + '</td>'
                    + '<td class="text-end fw-bold text-success">' + it.remaining + '</td>'
                    + '<td><input type="number" min="0" max="' + it.remaining + '" name="lines[' + it.plant_id + '][quantity_received]" value="' + it.remaining + '" class="form-control form-control-sm"></td>'
                    + '<td><input type="number" min="0" name="lines[' + it.plant_id + '][quantity_rejected]" value="" class="form-control form-control-sm"></td>'
                    + '</tr>';
            }).join('');
            saveBtn.disabled = false;
        }
        showFeedback(true, 'Đã tự động nạp ' + pr.items.length + ' dòng sản phẩm từ đơn đặt ' + pr.code + ' · NCC ' + pr.supplier_name + '.');
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', baseUrl + '?purchase_request=' + encodeURIComponent(pr.id));
        }
    }

    if (quickSelect) {
        quickSelect.addEventListener('change', function () {
            if (quickSelect.value) applyPrCode(quickSelect.value, true);
        });
    }
    if (codeInput) {
        codeInput.addEventListener('input', function () {
            var v = codeInput.value.trim().toUpperCase();
            if (prMap[v]) applyPrCode(v, false);
        });
        codeInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyPrCode(codeInput.value, true);
            }
        });
    }
    if (applyBtn) {
        applyBtn.addEventListener('click', function () {
            applyPrCode(codeInput.value, true);
        });
    }
})();
</script>
@endpush
