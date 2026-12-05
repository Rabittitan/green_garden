@extends('layouts.admin')
@section('title', 'Sửa mã ' . $coupon->code)
@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <h4 class="text-green fw-bold mb-0"><i class="fa fa-pen-to-square me-1"></i> Sửa mã giảm giá {{ $coupon->code }}</h4>
    <a href="{{ route('admin.coupons.index') }}" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left"></i> Danh sách mã</a>
</div>
<form action="{{ route('admin.coupons.update', $coupon) }}" method="POST">@csrf @method('PUT')
    @include('admin.coupons._form')
</form>
@endsection
