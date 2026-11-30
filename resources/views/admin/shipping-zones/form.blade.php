@extends('layouts.admin')
@section('title', $zone->exists ? 'Sửa vùng phí ship' : 'Thêm vùng phí ship')

@section('content')
<h4 class="text-green fw-bold mb-3"><a href="{{ route('admin.shipping-zones.index') }}" class="text-green text-decoration-none"><i class="fa fa-arrow-left"></i></a>
    {{ $zone->exists ? 'Sửa vùng: '.$zone->name : 'Thêm vùng phí ship' }}</h4>
<form action="{{ $zone->exists ? route('admin.shipping-zones.update', $zone) : route('admin.shipping-zones.store') }}" method="POST">@csrf
    @if($zone->exists) @method('PUT') @endif
    <div class="row g-4">
        <div class="col-lg-5">
            <div class="gg-panel gg-panel-body">
                <div class="mb-2"><label class="form-label fw-semibold" for="name">Tên vùng *</label>
                    <input id="name" name="name" maxlength="100" required value="{{ old('name', $zone->name) }}" class="form-control @error('name') is-invalid @enderror" placeholder="VD: Nội thành TP.HCM">
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror</div>
                <div class="row g-2">
                    <div class="col-6"><label class="form-label fw-semibold small" for="fee_percent">Hệ số phí (%) *</label>
                        <input type="number" id="fee_percent" name="fee_percent" min="1" max="1000" required value="{{ old('fee_percent', $zone->fee_percent ?? 100) }}" class="form-control @error('fee_percent') is-invalid @enderror">
                        @error('fee_percent') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        <div class="form-text">100% = đúng phí ship ghi ở từng cây; 150% = gấp rưỡi.</div></div>
                    <div class="col-6"><label class="form-label fw-semibold small" for="sort_order">Thứ tự</label>
                        <input type="number" id="sort_order" name="sort_order" min="0" value="{{ old('sort_order', $zone->sort_order ?? 0) }}" class="form-control"></div>
                </div>
                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" name="is_default" value="1" id="is_default" @checked(old('is_default', $zone->is_default))>
                    <label class="form-check-label" for="is_default">Vùng mặc định (áp cho tỉnh chưa gán vùng nào)</label>
                </div>
                <button class="btn btn-green mt-3"><i class="fa fa-floppy-disk"></i> Lưu</button>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="gg-panel gg-panel-body">
                <div class="fw-semibold mb-2">Tỉnh / thành thuộc vùng này</div>
                <p class="small text-muted mb-2">Chọn tỉnh đang ở vùng khác thì tỉnh đó chuyển sang vùng này.</p>
                <div class="gg-province-grid">
                    @foreach($provinces as $i => $p)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="provinces[]" value="{{ $p }}" id="pv-{{ $i }}" @checked(in_array($p, old('provinces', $mine), true))>
                            <label class="form-check-label" for="pv-{{ $i }}">{{ $p }} @if(isset($taken[$p]))<span class="small text-muted">({{ $taken[$p] }})</span>@endif</label>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</form>
@if($zone->exists)
    <form action="{{ route('admin.shipping-zones.destroy', $zone) }}" method="POST" class="mt-3" onsubmit="return confirm('Xóa vùng này? Các tỉnh của vùng sẽ dùng vùng mặc định.')">@csrf @method('DELETE')
        <button class="btn btn-link text-danger p-0"><i class="fa fa-trash"></i> Xóa vùng</button></form>
@endif
@endsection
