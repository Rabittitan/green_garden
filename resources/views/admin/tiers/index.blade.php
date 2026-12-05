@extends('layouts.admin')
@section('title', 'Hạng thành viên')

@section('content')
<h4 class="text-green fw-bold mb-2"><i class="fa fa-crown"></i> Cấu hình Hạng thành viên đa chiều</h4>
<p class="text-muted small mb-3">
    Khách hàng tự động lên hạng khi thỏa <strong>đồng thời cả 3 tiêu chí</strong>:
    <strong>Tổng chi tiêu trọn đời</strong> (đơn hoàn thành đã qua {{ config('shop.return_window_days') }} ngày đổi trả, trừ phí ship &amp; tiền hoàn)
    <strong>VÀ Số đơn đã mua</strong> (<code>count buy</code>, điền <code>0</code> = không giới hạn)
    <strong>VÀ Thời gian gắn bó</strong> (số ngày từ lúc tạo tài khoản, điền <code>0</code> = không giới hạn).
    Hạng chỉ tự động đi lên; sửa ngưỡng không làm hạ hạng khách hiện tại.
</p>

<form action="{{ route('admin.tiers.update') }}" method="POST" class="card card-body shadow-sm">
    @csrf @method('PUT')
    <div class="table-responsive">
        <table class="table align-middle mb-2">
            <thead class="table-success">
                <tr>
                    <th>Mã</th>
                    <th style="min-width:140px">Tên hiển thị</th>
                    <th style="min-width:145px">Chi tiêu tối thiểu (đ)</th>
                    <th style="min-width:120px">Số đơn mua từ</th>
                    <th style="min-width:130px">Gắn bó từ (ngày)</th>
                    <th style="width:95px">Giảm %</th>
                    <th style="min-width:135px">Trần giảm/đơn (đ)</th>
                    <th style="min-width:155px">Miễn ship từ (đ)</th>
                    <th class="text-end">Số khách</th>
                </tr>
            </thead>
            <tbody>
                @foreach($tiers as $t)
                    <tr>
                        <td><code>{{ $t->code }}</code></td>
                        <td>
                            <input name="tiers[{{ $t->id }}][name]" value="{{ old("tiers.{$t->id}.name", $t->name) }}" class="form-control form-control-sm" required>
                        </td>
                        <td>
                            <input type="number" min="0" name="tiers[{{ $t->id }}][min_spend]"
                                   value="{{ old("tiers.{$t->id}.min_spend", $t->min_spend) }}"
                                   class="form-control form-control-sm" @readonly($t->rank === 0)>
                        </td>
                        <td>
                            <input type="number" min="0" name="tiers[{{ $t->id }}][min_orders]"
                                   value="{{ old("tiers.{$t->id}.min_orders", $t->min_orders ?? 0) }}"
                                   class="form-control form-control-sm" @readonly($t->rank === 0)
                                   placeholder="0 = bỏ qua">
                        </td>
                        <td>
                            <input type="number" min="0" name="tiers[{{ $t->id }}][min_customer_days]"
                                   value="{{ old("tiers.{$t->id}.min_customer_days", $t->min_customer_days ?? 0) }}"
                                   class="form-control form-control-sm" @readonly($t->rank === 0)
                                   placeholder="0 = bỏ qua">
                        </td>
                        <td>
                            <input type="number" min="0" max="50" name="tiers[{{ $t->id }}][discount_percent]"
                                   value="{{ old("tiers.{$t->id}.discount_percent", $t->discount_percent) }}"
                                   class="form-control form-control-sm">
                        </td>
                        <td>
                            <input type="number" min="1" name="tiers[{{ $t->id }}][max_discount_per_order]"
                                   value="{{ old("tiers.{$t->id}.max_discount_per_order", $t->max_discount_per_order) }}"
                                   class="form-control form-control-sm" placeholder="Không trần">
                        </td>
                        <td>
                            <input type="number" min="0" name="tiers[{{ $t->id }}][free_shipping_min_order]"
                                   value="{{ old("tiers.{$t->id}.free_shipping_min_order", $t->free_shipping_min_order) }}"
                                   class="form-control form-control-sm"
                                   placeholder="Mức chung {{ \App\Support\Format::money(config('shop.shipping.free_min_order')) }}">
                        </td>
                        <td class="text-end fw-semibold">{{ $t->users_count }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="small text-muted mb-3">
        Gợi ý: Điền <code>0</code> ở cột <em>Miễn ship từ</em> để miễn phí giao hàng mọi đơn cho hạng cao cấp (VD: Kim cương); để trống để áp dụng mức miễn ship chung của shop ({{ \App\Support\Format::money(config('shop.shipping.free_min_order')) }}).
    </div>
    <div>
        <button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu cấu hình</button>
    </div>
</form>
@endsection
