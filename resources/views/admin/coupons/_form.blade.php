{{-- Form tạo / sửa mã giảm giá (làm lại 02/12, chủ shop: "sửa UI tạo mã"): chia nhóm, ô nào chỉ hiện khi cần (theo loại mã và phạm vi),
     khung "Xem trước" nói bằng một câu mã này giảm gì cho ai. Tên trường và luật kiểm tra phía máy chủ giữ nguyên;
     public/js/coupon-form.js chỉ ẩn / hiện và dựng câu xem trước, tắt JS form vẫn gửi được. --}}
@php
    $locked = $coupon->exists && $coupon->isLocked();
    $sel = fn ($rel) => array_map('intval', old($rel.'_ids', $coupon->relationLoaded($rel === 'plant' ? 'plants' : 'categories') ? $coupon->{$rel === 'plant' ? 'plants' : 'categories'}->pluck('id')->all() : []));
    [$pickedPlants, $pickedCategories] = [$sel('plant'), $sel('category')];
    $type = old('type', $coupon->type?->value ?? 'percent');
    $scope = old('scope', $coupon->scope?->value ?? 'order');
    $types = ['percent' => ['Giảm %', 'fa-percent', 'Giảm theo phần trăm tiền hàng'], 'fixed' => ['Giảm số tiền', 'fa-money-bill-wave', 'Giảm thẳng một số tiền'],
        'free_shipping' => ['Miễn phí ship', 'fa-truck-fast', 'Miễn phí vận chuyển cho cả đơn']];
    $scopes = ['order' => ['Cả đơn', 'Mọi cây trong giỏ'], 'plants' => ['Theo cây', 'Chỉ các cây chọn dưới đây'], 'categories' => ['Theo danh mục', 'Gồm cả danh mục con']];
    $flags = ['is_active' => ['Đang bật', 'Tắt thì khách không dùng được, kể cả đã lưu mã.'],
        'is_public' => ['Hiện cho mọi khách ở trang thanh toán', 'Hệ thống tự áp mã tốt nhất trong danh sách. Bỏ chọn: khách phải tự gõ mã.'],
        'combinable_with_tier' => ['Cộng dồn với ưu đãi hạng thành viên', 'Bỏ chọn: hệ thống so và chọn ưu đãi lợi hơn cho khách.']];
    $lockedFlag = fn (string $f) => $locked && ! in_array($f, ['is_active', 'is_public'], true);
@endphp
@if($locked)
    <div class="alert alert-info">Mã đã có {{ $coupon->used_count }} lượt dùng: chỉ đổi được tên, mô tả, thời hạn, số lượt và bật/tắt.</div>
@endif
<div class="row g-3" data-coupon-form @if($locked) data-locked @endif>
    <div class="col-lg-8">
        <section class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold mb-3">1. Mã và tên</h6>
            <div class="row g-3">
                <div class="col-md-5"><label class="form-label" for="c-code">Mã khách gõ *</label>
                    <div class="input-group">
                        <input id="c-code" name="code" value="{{ old('code', $coupon->code) }}" class="form-control text-uppercase @error('code') is-invalid @enderror"
                               maxlength="40" @readonly($locked) required placeholder="VD: TET2027" data-coupon-code>
                        @unless($locked)<button type="button" class="btn btn-outline-secondary" data-coupon-random title="Tạo mã ngẫu nhiên"><i class="fa fa-shuffle"></i></button>@endunless
                    </div>
                    <div class="form-text">Chữ, số, gạch ngang. Không phân biệt hoa thường khi khách gõ.</div>
                    @error('code')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                <div class="col-md-7"><label class="form-label" for="c-name">Tên hiển thị *</label>
                    <input id="c-name" name="name" value="{{ old('name', $coupon->name) }}" class="form-control @error('name') is-invalid @enderror" maxlength="150" required
                           placeholder="VD: Tết 2027 giảm 10%">
                    @error('name')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                <div class="col-12"><label class="form-label" for="c-desc">Mô tả <span class="text-muted small">(khách thấy trong danh sách mã)</span></label>
                    <textarea id="c-desc" name="description" rows="2" maxlength="1000" class="form-control">{{ old('description', $coupon->description) }}</textarea></div>
            </div>
        </section>

        <section class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold mb-3">2. Mức giảm</h6>
            <div class="row g-2 mb-3" role="radiogroup" aria-label="Loại mã">
                @foreach($types as $v => [$label, $icon, $hint])
                    <div class="col-sm-4">
                        <input type="radio" class="btn-check" name="type" id="type-{{ $v }}" value="{{ $v }}" autocomplete="off" @checked($type === $v) @disabled($locked)>
                        <label class="btn btn-outline-success w-100 h-100 text-start gg-choice" for="type-{{ $v }}">
                            <span class="fw-semibold"><i class="fa {{ $icon }} me-1"></i>{{ $label }}</span><span class="d-block small">{{ $hint }}</span></label>
                    </div>
                @endforeach
                @if($locked)<input type="hidden" name="type" value="{{ $coupon->type->value }}">@endif
            </div>
            <div class="row g-3">
                <div class="col-md-4" data-show-type="percent fixed"><label class="form-label" for="c-value">Giảm *</label>
                    <div class="input-group">
                        <input id="c-value" type="number" name="value" min="0" value="{{ old('value', $coupon->value ?? 0) }}" class="form-control @error('value') is-invalid @enderror" @readonly($locked)
                               data-keep-enabled>
                        <span class="input-group-text" data-value-unit>{{ $type === 'percent' ? '%' : 'đ' }}</span>
                    </div>
                    @error('value')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                <div class="col-md-4" data-show-type="percent"><label class="form-label" for="c-max">Giảm tối đa</label>
                    <div class="input-group">
                        <input id="c-max" type="number" name="max_discount_amount" min="1" value="{{ old('max_discount_amount', $coupon->max_discount_amount) }}" class="form-control" @readonly($locked)
                               placeholder="Không giới hạn">
                        <span class="input-group-text">đ</span>
                    </div></div>
                <div class="col-md-4"><label class="form-label" for="c-min">Đơn tối thiểu *</label>
                    <div class="input-group">
                        <input id="c-min" type="number" name="min_order_amount" min="0" value="{{ old('min_order_amount', $coupon->min_order_amount ?? 0) }}" class="form-control" @readonly($locked)>
                        <span class="input-group-text">đ</span>
                    </div>
                    <div class="form-text">0 = đơn nào cũng dùng được.</div></div>
            </div>
        </section>

        <section class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold mb-3">3. Áp dụng cho</h6>
            <div class="row g-2 mb-2" role="radiogroup" aria-label="Phạm vi">
                @foreach($scopes as $v => [$label, $hint])
                    <div class="col-sm-4">
                        <input type="radio" class="btn-check" name="scope" id="scope-{{ $v }}" value="{{ $v }}" autocomplete="off" @checked($scope === $v) @disabled($locked)>
                        <label class="btn btn-outline-success w-100 h-100 text-start gg-choice" for="scope-{{ $v }}">
                            <span class="fw-semibold">{{ $label }}</span><span class="d-block small">{{ $hint }}</span></label>
                    </div>
                @endforeach
                @if($locked)<input type="hidden" name="scope" value="{{ $coupon->scope->value }}">@endif
            </div>
            <div class="small text-warning-emphasis mb-2" data-free-ship-note hidden>Mã miễn phí ship luôn áp cho cả đơn.</div>
            @error('scope')<div class="text-danger small mb-2">{{ $message }}</div>@enderror

            <div class="mb-3" data-show-scope="plants">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                    <label class="form-label mb-0" for="c-plant-filter">Cây áp dụng</label>
                    <input id="c-plant-filter" type="search" class="form-control form-control-sm" style="max-width: 260px" placeholder="Lọc theo tên / SKU…"
                           data-table-filter="#coupon-plants" data-table-filter-count="#coupon-plants-count">
                    <span class="small text-muted" id="coupon-plants-count"></span>
                    <span class="small fw-semibold ms-auto" data-picked-count="plant_ids[]"></span>
                </div>
                <div class="gg-check-list">
                    <table class="table table-sm mb-0" id="coupon-plants">
                        <tbody>
                            @foreach($plants as $p)
                                <tr><td><label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="plant_ids[]" value="{{ $p->id }}"
                                    @checked(in_array($p->id, $pickedPlants, true)) @disabled($locked)>
                                    <span class="form-check-label">{{ $p->name }} <span class="text-muted small">{{ $p->sku }}</span></span></label></td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @error('plant_ids')<div class="text-danger small">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3" data-show-scope="categories">
                <div class="d-flex align-items-center gap-2 mb-1"><span class="form-label mb-0">Danh mục áp dụng <span class="text-muted small">(gồm cả danh mục con)</span></span>
                    <span class="small fw-semibold ms-auto" data-picked-count="category_ids[]"></span></div>
                <div class="d-flex flex-wrap gap-2">
                    @foreach($categories as $c)
                        <input type="checkbox" class="btn-check" name="category_ids[]" id="cat-{{ $c->id }}" value="{{ $c->id }}" autocomplete="off"
                               @checked(in_array($c->id, $pickedCategories, true)) @disabled($locked)>
                        <label class="btn btn-sm btn-outline-success" for="cat-{{ $c->id }}">{{ $c->name }}</label>
                    @endforeach
                </div>
                @error('category_ids')<div class="text-danger small">{{ $message }}</div>@enderror
            </div>
            <div class="row g-3">
                <div class="col-md-5"><label class="form-label" for="c-tier">Hạng tối thiểu</label>
                    <select id="c-tier" name="min_tier_id" class="form-select" @disabled($locked)>
                        <option value="">Mọi hạng</option>
                        @foreach($tiers as $t)<option value="{{ $t->id }}" @selected((int) old('min_tier_id', $coupon->min_tier_id) === $t->id)>{{ $t->name }} trở lên</option>@endforeach
                    </select>
                    @if($locked && $coupon->min_tier_id)<input type="hidden" name="min_tier_id" value="{{ $coupon->min_tier_id }}">@endif</div>
                <div class="col-md-7 d-flex align-items-end">
                    <div class="form-check">
                        <input type="hidden" name="first_order_only" value="{{ $lockedFlag('first_order_only') ? (int) $coupon->first_order_only : 0 }}">
                        <input class="form-check-input" type="checkbox" name="first_order_only" value="1" id="first_order_only"
                               @checked(old('first_order_only', $coupon->first_order_only)) @disabled($lockedFlag('first_order_only'))>
                        <label class="form-check-label" for="first_order_only">Chỉ cho đơn đầu tiên của khách</label>
                    </div>
                </div>
            </div>
        </section>

        <section class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold mb-3">4. Thời gian và số lượt</h6>
            <div class="row g-3">
                <div class="col-md-6"><label class="form-label" for="c-start">Bắt đầu</label>
                    <input id="c-start" type="datetime-local" name="starts_at" value="{{ old('starts_at', $coupon->starts_at?->format('Y-m-d\TH:i')) }}" class="form-control">
                    <div class="form-text">Trống = dùng được ngay.</div></div>
                <div class="col-md-6"><label class="form-label" for="c-end">Kết thúc</label>
                    <input id="c-end" type="datetime-local" name="ends_at" value="{{ old('ends_at', $coupon->ends_at?->format('Y-m-d\TH:i')) }}" class="form-control @error('ends_at') is-invalid @enderror">
                    <div class="form-text">Trống = không hết hạn.</div>
                    @error('ends_at')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="c-limit">Tổng số lượt</label>
                    <input id="c-limit" type="number" name="usage_limit" min="1" value="{{ old('usage_limit', $coupon->usage_limit) }}" class="form-control @error('usage_limit') is-invalid @enderror"
                           placeholder="Không giới hạn">
                    @error('usage_limit')<div class="text-danger small">{{ $message }}</div>@enderror</div>
                <div class="col-md-6"><label class="form-label" for="c-per">Mỗi khách dùng tối đa *</label>
                    <div class="input-group">
                        <input id="c-per" type="number" name="usage_limit_per_user" min="1" value="{{ old('usage_limit_per_user', $coupon->usage_limit_per_user ?? 1) }}" class="form-control">
                        <span class="input-group-text">lượt</span>
                    </div></div>
            </div>
        </section>

        <section class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold mb-3">5. Hiển thị</h6>
            @foreach($flags as $f => [$label, $hint])
                <div class="form-check form-switch mb-2">
                    <input type="hidden" name="{{ $f }}" value="{{ $lockedFlag($f) ? (int) $coupon->{$f} : 0 }}">
                    <input class="form-check-input" type="checkbox" role="switch" name="{{ $f }}" value="1" id="{{ $f }}" @checked(old($f, $coupon->{$f})) @disabled($lockedFlag($f))>
                    <label class="form-check-label" for="{{ $f }}">{{ $label }}<span class="d-block small text-muted">{{ $hint }}</span></label>
                </div>
            @endforeach
        </section>

        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu mã</button>
            <a href="{{ route('admin.coupons.index') }}" class="btn btn-outline-secondary">Hủy</a>
        </div>
    </div>

    <div class="col-lg-4">
        <aside class="gg-panel gg-panel-body gg-coupon-preview" data-coupon-preview aria-live="polite">
            <div class="small text-muted mb-1">Xem trước</div>
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="gg-coupon-code" data-preview-code>{{ old('code', $coupon->code) ?: 'MÃ CỦA BẠN' }}</span>
                <span class="badge" data-preview-active></span>
            </div>
            <div class="fw-semibold" data-preview-name>{{ old('name', $coupon->name) }}</div>
            <p class="mb-2" data-preview-main></p>
            <ul class="small mb-0 ps-3" data-preview-rules></ul>
        </aside>
    </div>
</div>

@push('scripts')
<script src="{{ asset('js/table-filter.js') }}?v={{ @filemtime(public_path('js/table-filter.js')) }}"></script>
<script src="{{ asset('js/coupon-form.js') }}?v={{ @filemtime(public_path('js/coupon-form.js')) }}"></script>
@endpush
