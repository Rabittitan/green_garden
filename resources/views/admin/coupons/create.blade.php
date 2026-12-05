@extends('layouts.admin')
@section('title', 'Tạo mã giảm giá')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="text-green fw-bold mb-0"><i class="fa fa-ticket me-1"></i> Tạo mã giảm giá mới</h4>
    <a href="{{ route('admin.coupons.index') }}" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left"></i> Danh sách mã</a>
</div>
@isset($copiedFrom)
    <div class="alert alert-info" data-testid="coupon-copied">Nhân bản từ mã <strong>{{ $copiedFrom->code }}</strong>: nhập mã mới, kiểm lại thời hạn rồi bật hoạt động.</div>
@endisset
<form action="{{ route('admin.coupons.store') }}" method="POST">@csrf
    @include('admin.coupons._form')
</form>
@endsection
