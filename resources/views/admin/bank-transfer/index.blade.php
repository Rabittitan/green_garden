@extends('layouts.admin')
@section('title', 'Cấu hình Thanh toán QR (VietQR)')

@section('content')
<h4 class="text-green fw-bold mb-1"><i class="fa fa-qrcode"></i> Cấu hình Thanh toán chuyển khoản QR (VietQR)</h4>
<p class="small text-muted mb-3">
    Tài khoản dưới đây được dùng để sinh mã QR chuẩn <strong>EMVCo Napas247 (VietQR)</strong> trên trang Đặt hàng &amp; Chi tiết đơn hàng.
    Nội dung chuyển khoản được gài tự động bằng đúng <strong>Mã đơn hàng</strong>. Để trống <em>Số tài khoản</em> nếu muốn tạm tắt phương thức này.
</p>

<div class="row g-4">
    <div class="col-lg-7">
        <form method="POST" action="{{ route('admin.bank-transfer.update') }}" class="gg-panel gg-panel-body">
            @csrf @method('PUT')
            <div class="mb-3">
                <label class="form-label fw-semibold" for="bank_name">Ngân hàng thụ hưởng <span class="text-danger">*</span></label>
                <select id="bank_name" name="bank_name" class="form-select @error('bank_name') is-invalid @enderror">
                    @foreach($banks as $code => $label)
                        <option value="{{ $code }}" @selected(old('bank_name', $bankName) === $code)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('bank_name') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="account_no">Số tài khoản nhận tiền</label>
                <input id="account_no" name="account_no" value="{{ old('account_no', $accountNo) }}" maxlength="30"
                       class="form-control font-monospace @error('account_no') is-invalid @enderror" placeholder="VD: 0011009999999 (để trống = tắt chuyển khoản QR)">
                @error('account_no') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="account_name">Tên chủ tài khoản (in hoa không dấu) <span class="text-danger">*</span></label>
                <input id="account_name" name="account_name" value="{{ old('account_name', $accountName) }}" maxlength="100"
                       class="form-control text-uppercase @error('account_name') is-invalid @enderror" required>
                @error('account_name') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu cấu hình VietQR</button>
        </form>
    </div>

    <div class="col-lg-5">
        <div class="gg-panel gg-panel-body text-center">
            <div class="badge bg-success-subtle text-success border border-success-subtle mb-2 px-3 py-1">Xem trước mã VietQR khách sẽ quét</div>
            @if(trim($accountNo) !== '')
                <div class="bg-white border rounded-3 p-3 d-inline-block shadow-sm my-1">
                    <div data-payment-qr="{{ $samplePayload }}" data-qr-size="190" class="mx-auto" style="width:190px;height:190px"></div>
                </div>
                <div class="small mt-2">
                    <div><strong>{{ $bankName }}</strong> · STK: <code class="fw-bold">{{ $accountNo }}</code></div>
                    <div class="text-muted">Chủ TK: <strong>{{ $accountName }}</strong></div>
                    <div class="mt-1">Số tiền mẫu: <strong class="text-green">280.000đ</strong> · NDCK: <code class="fw-bold">{{ $sampleCode }}</code></div>
                </div>
            @else
                <div class="alert alert-secondary small mb-0 mt-2">
                    Chưa nhập số tài khoản — phương thức <strong>Chuyển khoản ngân hàng (quét mã VietQR)</strong> đang ẩn trên trang Đặt hàng.
                </div>
            @endif
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/payment-qr.js') }}?v={{ @filemtime(public_path('js/payment-qr.js')) }}"></script>
@endpush
