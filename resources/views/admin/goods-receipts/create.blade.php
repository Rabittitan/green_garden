@extends('layouts.admin')
@section('title', 'Lập phiếu nhập')

{{-- 02/12: không còn phiếu nhập lẻ. Gõ / quét / chọn mã yêu cầu nhập đã đặt NCC -> trang tự điền NCC và các cây còn phải nhận.
     Không có ô giá: giá nhập lấy theo giá quản trị viên đã duyệt trên yêu cầu (sai giá thì lập "Điều chỉnh nhập" sau khi nhập kho). --}}
@section('content')
<a href="{{ route('admin.goods-receipts.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i> Phiếu nhập kho</a>
<h4 class="text-green fw-bold mt-2 mb-1">Lập phiếu nhập kho{{ $pr ? ' theo yêu cầu '.$pr->code : '' }}</h4>
<p class="text-muted small mb-3">Hàng về theo một yêu cầu nhập đã đặt nhà cung cấp. Gõ, quét hoặc chọn mã yêu cầu: trang tự điền nhà cung cấp và các cây còn phải nhận.</p>

<form action="{{ route('admin.goods-receipts.create') }}" method="GET" class="card card-body shadow-sm mb-3" data-code-autofill data-testid="receipt-code-form">
    <label class="form-label fw-semibold mb-1" for="receipt-code"><i class="fa fa-barcode"></i> Mã yêu cầu nhập</label>
    <div class="input-group" style="max-width: 560px">
        <input id="receipt-code" name="ma" value="{{ $code }}" list="receivable-codes" class="form-control" autocomplete="off" @unless($pr) autofocus @endunless
               placeholder="VD: YCN-{{ now(config('shop.display_timezone'))->format('ym') }}-0001, gõ vài số cuối hoặc tên NCC" data-testid="receipt-code-input">
        <button class="btn btn-green">{{ $pr ? 'Đổi yêu cầu' : 'Mở' }}</button>
    </div>
    <datalist id="receivable-codes">
        @foreach($receivable as $r)<option value="{{ $r->code }}">{{ $r->supplier?->name }}</option>@endforeach
    </datalist>
</form>

@if($pr)
    <form action="{{ route('admin.goods-receipts.store') }}" method="POST" class="card card-body shadow-sm">@csrf
        <input type="hidden" name="purchase_request_id" value="{{ $pr->id }}">
        <div class="row g-3 mb-2">
            <div class="col-md-4"><div class="small text-muted">Nhà cung cấp</div>
                {{-- NCC chọn 1 lần ở bước "Đặt hàng nhà cung cấp" (30/11), không đổi ở đây --}}
                <div class="fw-semibold" data-testid="receipt-supplier-fixed">{{ $pr->supplier?->name ?? '—' }}</div></div>
            <div class="col-md-4"><div class="small text-muted">Yêu cầu nhập</div>
                <a href="{{ route('admin.purchase-requests.show', $pr) }}" class="fw-semibold">{{ $pr->code }}</a>
                <span class="badge bg-{{ $pr->status->color() }}">{{ $pr->status->label() }}</span>
                <div class="small text-muted">Lập bởi {{ $pr->requester?->name }}@if($pr->needed_by) · cần trước {{ $pr->needed_by->format('d/m/Y') }}@endif</div></div>
            <div class="col-md-4"><label class="small text-muted" for="invoice-no">Số hóa đơn NCC</label>
                <input id="invoice-no" name="supplier_invoice_no" value="{{ old('supplier_invoice_no') }}" class="form-control form-control-sm" maxlength="50"></div>
        </div>
        @if($pr->reason)<p class="small mb-2"><span class="text-muted">Lý do nhập:</span> {{ $pr->reason }}</p>@endif

        <p class="small text-muted mb-2">"Đạt" = cây tốt, được cộng vào kho. "Loại" = chết, dập, không đạt (trả NCC, không cộng kho). Để 0 nếu dòng đó chưa về.</p>
        <div class="table-responsive">
        <table class="table table-sm align-middle" id="receipt-lines" data-testid="receipt-lines">
            <thead class="table-light"><tr><th>Cây</th><th class="text-end">Đã duyệt</th><th class="text-end">Đã nhận</th><th class="text-end">Còn phải nhận</th>
                <th style="width:110px">Đạt</th><th style="width:110px">Loại</th></tr></thead>
            <tbody>
                @forelse($pr->items->where('remaining', '>', 0) as $row)
                    <tr>
                        <td>{{ $row->plant->name }} <span class="small text-muted">{{ $row->plant->sku }}</span></td>
                        <td class="text-end">{{ $row->quantity_approved ?? $row->quantity_requested }}</td>
                        <td class="text-end">{{ $row->quantity_received }}</td>
                        <td class="text-end fw-semibold">{{ $row->remaining }}</td>
                        <td><input type="number" min="0" max="{{ $row->remaining }}" name="lines[{{ $row->plant_id }}][quantity_received]"
                                   value="{{ old("lines.{$row->plant_id}.quantity_received", $row->remaining) }}" class="form-control form-control-sm" aria-label="Đạt: {{ $row->plant->name }}"></td>
                        <td><input type="number" min="0" name="lines[{{ $row->plant_id }}][quantity_rejected]"
                                   value="{{ old("lines.{$row->plant_id}.quantity_rejected") }}" class="form-control form-control-sm" aria-label="Loại: {{ $row->plant->name }}"></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-3">Yêu cầu này không còn cây nào phải nhận.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        <div class="mb-3"><label class="form-label small text-muted" for="receipt-note">Ghi chú</label>
            <input id="receipt-note" name="note" value="{{ old('note') }}" class="form-control form-control-sm" maxlength="1000"></div>
        <p class="small text-muted mb-3" data-testid="receipt-price-note"><i class="fa fa-circle-info"></i> Giá nhập lấy theo giá đã duyệt trên yêu cầu {{ $pr->code }}, NV kho không cần nhập.
            Hóa đơn NCC ghi giá khác: sau khi nhập kho, lập <strong>Điều chỉnh nhập</strong> (sửa giá) để quản trị viên duyệt.</p>
        <div class="d-flex gap-2"><button class="btn btn-green">Lưu phiếu nháp</button>
            <a href="{{ route('admin.purchase-requests.show', $pr) }}" class="btn btn-outline-secondary">Hủy</a></div>
    </form>
@else
    @if($code !== '')
        <div class="alert alert-warning py-2" data-testid="receipt-code-miss">
            @if($matches->isEmpty())
                Không có yêu cầu nhập nào đang chờ hàng về khớp "<strong>{{ $code }}</strong>".
            @else
                Có {{ $matches->count() }} yêu cầu khớp "<strong>{{ $code }}</strong>": chọn một yêu cầu bên dưới.
            @endif
        </div>
    @endif
    @php $list = $matches->isNotEmpty() ? $matches : $receivable; @endphp
    <div class="card shadow-sm">
        <div class="card-header bg-white fw-semibold">Yêu cầu đang chờ hàng về ({{ $list->count() }})</div>
        <div class="table-responsive">
        <table class="table align-middle mb-0" data-testid="receivable-requests">
            <thead class="table-light"><tr><th>Mã yêu cầu</th><th>Nhà cung cấp</th><th class="text-end">Còn phải nhận</th><th>Cần trước</th><th>Trạng thái</th><th></th></tr></thead>
            <tbody>
                @forelse($list as $r)
                    <tr>
                        <td class="fw-semibold">{{ $r->code }}</td>
                        <td>{{ $r->supplier?->name ?? '—' }}</td>
                        <td class="text-end">{{ $r->items->sum('remaining') }} cây · {{ $r->items->where('remaining', '>', 0)->count() }} dòng</td>
                        <td>{{ $r->needed_by?->format('d/m/Y') ?? '—' }}</td>
                        <td><span class="badge bg-{{ $r->status->color() }}">{{ $r->status->label() }}</span></td>
                        <td class="text-end"><a href="{{ route('admin.goods-receipts.create', ['purchase_request' => $r->id]) }}" class="btn btn-sm btn-green">Lập phiếu nhập</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-4">Chưa có yêu cầu nào đang chờ hàng về.
                        Quy trình: <a href="{{ route('admin.purchase-requests.index') }}">lập yêu cầu nhập</a> → quản trị viên duyệt → "Đã đặt hàng với NCC" → hàng về thì lập phiếu nhập ở đây.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script src="{{ asset('js/code-autofill.js') }}?v={{ @filemtime(public_path('js/code-autofill.js')) }}"></script>
@endpush
