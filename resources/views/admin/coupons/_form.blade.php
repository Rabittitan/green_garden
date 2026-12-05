@php
    $locked = $coupon->exists && $coupon->isLocked();
    $selectedPlants = array_map('intval', (array) old('plant_ids', $coupon->relationLoaded('plants') ? $coupon->plants->pluck('id')->all() : []));
    $selectedCategories = array_map('intval', (array) old('category_ids', $coupon->relationLoaded('categories') ? $coupon->categories->pluck('id')->all() : []));
    $currentScope = old('scope', $coupon->scope?->value ?? 'order');
    $currentType = old('type', $coupon->type?->value ?? 'percent');
@endphp

@if($locked)
    <div class="alert alert-info shadow-sm mb-3">
        <i class="fa fa-lock me-1"></i> Mã đã có <strong>{{ $coupon->used_count }}</strong> lượt dùng: hệ thống khóa công thức giảm và phạm vi để đảm bảo đối soát lịch sử; bạn vẫn đổi được tên, mô tả, thời hạn, giới hạn lượt và bật/tắt.
    </div>
@endif

<div class="row g-4" data-coupon-builder>
    {{-- CỘT TRÁI: 3 bước cấu hình mã rõ ràng --}}
    <div class="col-lg-8">
        {{-- Thẻ 1: Định danh & Mức ưu đãi --}}
        <div class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold text-green mb-3"><i class="fa fa-ticket me-1"></i> 1. Mã định danh &amp; Công thức ưu đãi</h6>
            <div class="row g-3">
                <div class="col-md-5">
                    <label class="form-label fw-semibold" for="coupon-code">Mã voucher <span class="text-danger">*</span></label>
                    <div class="input-group">
                        <input id="coupon-code" name="code" value="{{ old('code', $coupon->code) }}" maxlength="30"
                               class="form-control text-uppercase fw-bold font-monospace @error('code') is-invalid @enderror"
                               placeholder="VD: GGSALE20" data-coupon-code @readonly($locked) required>
                        @unless($locked)
                            <button type="button" class="btn btn-outline-success" id="btn-gen-code" title="Tạo mã ngẫu nhiên dễ nhớ">
                                <i class="fa fa-wand-magic-sparkles"></i> Tự sinh
                            </button>
                        @endunless
                    </div>
                    @error('code') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-7">
                    <label class="form-label fw-semibold" for="coupon-name">Tên chương trình ưu đãi <span class="text-danger">*</span></label>
                    <input id="coupon-name" name="name" value="{{ old('name', $coupon->name) }}" maxlength="120"
                           class="form-control @error('name') is-invalid @enderror" placeholder="VD: Ưu đãi mùa xanh giảm 20%" data-coupon-name required>
                    @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold" for="coupon-desc">Mô tả ngắn (hiển thị trong ví voucher khách hàng)</label>
                    <textarea id="coupon-desc" name="description" rows="2" class="form-control" placeholder="VD: Áp dụng cho cây để bàn và cây phong thủy">{{ old('description', $coupon->description) }}</textarea>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="coupon-type">Hình thức giảm <span class="text-danger">*</span></label>
                    <select id="coupon-type" name="type" class="form-select" data-coupon-type @disabled($locked)>
                        @foreach(\App\Enums\CouponType::cases() as $t)
                            <option value="{{ $t->value }}" @selected($currentType === $t->value)>
                                {{ ['percent' => 'Giảm theo phần trăm (%)', 'fixed' => 'Giảm số tiền cố định (đ)', 'free_shipping' => 'Miễn phí vận chuyển'][$t->value] }}
                            </option>
                        @endforeach
                    </select>
                    @if($locked)<input type="hidden" name="type" value="{{ $coupon->type->value }}">@endif
                </div>

                <div class="col-md-4" data-value-wrap>
                    <label class="form-label fw-semibold" for="coupon-val" data-value-label>Mức giảm</label>
                    <div class="input-group">
                        <input id="coupon-val" type="number" name="value" min="0" value="{{ old('value', $coupon->value ?? 10) }}"
                               class="form-control @error('value') is-invalid @enderror" data-coupon-value @readonly($locked)>
                        <span class="input-group-text bg-light fw-semibold" data-value-unit>%</span>
                    </div>
                    @error('value') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                </div>

                <div class="col-md-4" data-cap-wrap>
                    <label class="form-label fw-semibold" for="coupon-cap" data-cap-label>Giảm tối đa (đ)</label>
                    <input id="coupon-cap" type="number" name="max_discount_amount" min="1"
                           value="{{ old('max_discount_amount', $coupon->max_discount_amount) }}"
                           class="form-control @error('max_discount_amount') is-invalid @enderror"
                           placeholder="Để trống = không trần" data-coupon-cap @readonly($locked)>
                    @error('max_discount_amount') <div class="invalid-feedback">{{ $message }}</div> @enderror
                </div>
            </div>
        </div>

        {{-- Thẻ 2: Phạm vi & Điều kiện đơn hàng --}}
        <div class="gg-panel gg-panel-body mb-3">
            <h6 class="fw-bold text-green mb-3"><i class="fa fa-filter me-1"></i> 2. Điều kiện đơn hàng &amp; Phạm vi sản phẩm</h6>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="coupon-min-order">Đơn hàng tối thiểu (đ) <span class="text-danger">*</span></label>
                    <input id="coupon-min-order" type="number" name="min_order_amount" min="0"
                           value="{{ old('min_order_amount', $coupon->min_order_amount ?? 0) }}"
                           class="form-control" data-coupon-min @readonly($locked)>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="coupon-scope">Phạm vi áp dụng <span class="text-danger">*</span></label>
                    <select id="coupon-scope" name="scope" class="form-select" data-coupon-scope @disabled($locked)>
                        @foreach(['order' => 'Toàn bộ đơn hàng', 'categories' => 'Theo danh mục cây', 'plants' => 'Chỉ định từng cây'] as $v => $l)
                            <option value="{{ $v }}" @selected($currentScope === $v)>{{ $l }}</option>
                        @endforeach
                    </select>
                    @if($locked)<input type="hidden" name="scope" value="{{ $coupon->scope->value }}">@endif
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold" for="coupon-tier">Hạng thành viên tối thiểu</label>
                    <select id="coupon-tier" name="min_tier_id" class="form-select" data-coupon-tier @disabled($locked)>
                        <option value="">Mọi khách hàng</option>
                        @foreach($tiers as $t)
                            <option value="{{ $t->id }}" @selected((int) old('min_tier_id', $coupon->min_tier_id) === $t->id)>Từ hạng {{ $t->name }}</option>
                        @endforeach
                    </select>
                    @if($locked && $coupon->min_tier_id)<input type="hidden" name="min_tier_id" value="{{ $coupon->min_tier_id }}">@endif
                </div>

                {{-- Khung chọn Danh mục: chỉ mở khi scope === 'categories' --}}
                <div class="col-12 {{ $currentScope === 'categories' ? '' : 'd-none' }}" data-scope-panel="categories">
                    <div class="border rounded-3 p-3 bg-light">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="fw-semibold small mb-0">Chọn danh mục được giảm giá (gồm cả danh mục con)</label>
                            <span class="badge bg-success" data-cat-count>{{ count($selectedCategories) }} đã chọn</span>
                        </div>
                        <div class="row g-2" style="max-height: 200px; overflow-y: auto">
                            @foreach($categories as $c)
                                <div class="col-sm-6 col-md-4">
                                    <label class="form-check bg-white border rounded px-3 py-1 m-0 d-flex align-items-center gap-2 small">
                                        <input type="checkbox" class="form-check-input m-0" name="category_ids[]" value="{{ $c->id }}"
                                               data-cat-check @checked(in_array($c->id, $selectedCategories, true)) @disabled($locked)>
                                        <span class="text-truncate">{{ $c->name }}</span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Khung chọn Cây: chỉ mở khi scope === 'plants', có ô lọc nhanh --}}
                <div class="col-12 {{ $currentScope === 'plants' ? '' : 'd-none' }}" data-scope-panel="plants">
                    <div class="border rounded-3 p-3 bg-light">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <label class="fw-semibold small mb-0">Chọn cây áp dụng mã giảm giá</label>
                            <div class="d-flex align-items-center gap-2">
                                <input type="search" class="form-control form-control-sm" style="width: 220px"
                                       placeholder="Tìm tên cây hoặc SKU…" data-plant-search>
                                <span class="badge bg-success" data-plant-count>{{ count($selectedPlants) }} đã chọn</span>
                            </div>
                        </div>
                        <div class="row g-2" style="max-height: 220px; overflow-y: auto" data-plant-list>
                            @foreach($plants as $p)
                                <div class="col-sm-6" data-plant-item="{{ mb_strtolower($p->name.' '.$p->sku) }}">
                                    <label class="form-check bg-white border rounded px-3 py-1 m-0 d-flex align-items-center gap-2 small">
                                        <input type="checkbox" class="form-check-input m-0" name="plant_ids[]" value="{{ $p->id }}"
                                               data-plant-check @checked(in_array($p->id, $selectedPlants, true)) @disabled($locked)>
                                        <span class="text-truncate">{{ $p->name }} <small class="text-muted">({{ $p->sku }})</small></span>
                                    </label>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Thẻ 3: Giới hạn lượt, Thời hạn & Tùy chọn hiển thị --}}
        <div class="gg-panel gg-panel-body">
            <h6 class="fw-bold text-green mb-3"><i class="fa fa-clock me-1"></i> 3. Giới hạn phát hành &amp; Thời gian hiệu lực</h6>
            <div class="row g-3 mb-3">
                <div class="col-sm-6 col-md-3">
                    <label class="form-label fw-semibold" for="coupon-limit">Tổng lượt phát hành</label>
                    <input id="coupon-limit" type="number" name="usage_limit" min="1" value="{{ old('usage_limit', $coupon->usage_limit) }}"
                           class="form-control" placeholder="Không giới hạn">
                </div>
                <div class="col-sm-6 col-md-3">
                    <label class="form-label fw-semibold" for="coupon-per-user">Tối đa / khách <span class="text-danger">*</span></label>
                    <input id="coupon-per-user" type="number" name="usage_limit_per_user" min="1"
                           value="{{ old('usage_limit_per_user', $coupon->usage_limit_per_user ?? 1) }}" class="form-control">
                </div>
                <div class="col-sm-6 col-md-3">
                    <label class="form-label fw-semibold" for="coupon-start">Bắt đầu từ</label>
                    <input id="coupon-start" type="datetime-local" name="starts_at"
                           value="{{ old('starts_at', $coupon->starts_at?->format('Y-m-d\TH:i')) }}" class="form-control">
                </div>
                <div class="col-sm-6 col-md-3">
                    <label class="form-label fw-semibold" for="coupon-end">Hết hạn lúc</label>
                    <input id="coupon-end" type="datetime-local" name="ends_at"
                           value="{{ old('ends_at', $coupon->ends_at?->format('Y-m-d\TH:i')) }}" class="form-control" data-coupon-end>
                </div>
            </div>

            <div class="row g-2 pt-2 border-top">
                @foreach([
                    'combinable_with_tier' => ['Cộng dồn với ưu đãi Hạng thành viên', 'Bỏ chọn thì hệ thống tự áp mức ưu đãi có lợi hơn cho khách.'],
                    'first_order_only' => ['Chỉ dành cho đơn hàng đầu tiên', 'Khách chưa có đơn hoàn thành nào mới áp dụng được.'],
                    'is_public' => ['Hiển thị công khai ở trang Đặt hàng', 'Tự gợi ý mã tốt nhất cho khách; bỏ chọn nếu là mã bí mật gửi riêng.'],
                    'is_active' => ['Đang bật hoạt động', 'Tắt nếu muốn tạm dừng nhận mã mà không xóa lịch sử.'],
                ] as $f => [$title, $hint])
                    <div class="col-md-6">
                        <div class="form-check form-switch border rounded-3 p-2 ps-5 h-100 bg-light bg-opacity-50">
                            <input type="hidden" name="{{ $f }}" value="{{ $locked && ! in_array($f, ['is_active', 'is_public'], true) ? (int) $coupon->{$f} : 0 }}">
                            <input class="form-check-input" type="checkbox" role="switch" name="{{ $f }}" value="1" id="{{ $f }}"
                                   @checked(old($f, $coupon->exists ? $coupon->{$f} : ($f === 'is_active' || $f === 'combinable_with_tier')))
                                   @disabled($locked && ! in_array($f, ['is_active', 'is_public'], true))>
                            <label class="form-check-label fw-semibold d-block" for="{{ $f }}">{{ $title }}</label>
                            <span class="small text-muted d-block">{{ $hint }}</span>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="d-flex gap-2 mt-4">
                <button class="btn btn-green px-4"><i class="fa fa-floppy-disk"></i> Lưu mã giảm giá</button>
                <a href="{{ route('admin.coupons.index') }}" class="btn btn-outline-secondary">Hủy</a>
            </div>
        </div>
    </div>

    {{-- CỘT PHẢI: Xem trước thẻ Voucher trực tiếp (Live Preview) --}}
    <div class="col-lg-4">
        <div class="gg-panel gg-panel-body gg-sticky" data-testid="coupon-live-preview">
            <div class="small text-uppercase fw-bold text-muted mb-2"><i class="fa fa-eye text-green me-1"></i> Xem trước thẻ Voucher</div>
            <div class="border border-2 border-success rounded-4 overflow-hidden shadow-sm bg-white">
                <div class="bg-success text-white px-3 py-2 d-flex justify-content-between align-items-center">
                    <span class="badge bg-white text-success fw-bold font-monospace fs-6" data-preview-code>{{ old('code', $coupon->code) ?: 'GGVOUCHER' }}</span>
                    <span class="small opacity-75" data-preview-scope>Toàn bộ đơn</span>
                </div>
                <div class="p-3">
                    <div class="fs-4 fw-bold text-green mb-1" data-preview-benefit>Giảm 10%</div>
                    <div class="fw-semibold text-dark mb-1" data-preview-name>{{ old('name', $coupon->name) ?: 'Tên chương trình ưu đãi' }}</div>
                    <div class="small text-muted mb-2" data-preview-min>Đơn tối thiểu: 0đ</div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between small text-muted">
                        <span data-preview-cap>Không giới hạn mức giảm</span>
                        <span data-preview-exp>Không thời hạn</span>
                    </div>
                </div>
            </div>
            <div class="small text-muted mt-3">
                <i class="fa fa-lightbulb text-warning me-1"></i> <strong>Mẹo cấu hình chuẩn:</strong>
                Với mã <em>Giảm theo %</em>, luôn nên đặt <strong>Giảm tối đa (đ)</strong> để kiểm soát ngân sách khuyến mãi trên các đơn hàng cây lớn.
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    var root = document.querySelector('[data-coupon-builder]');
    if (!root) return;
    var codeIn = root.querySelector('[data-coupon-code]');
    var nameIn = root.querySelector('[data-coupon-name]');
    var typeSel = root.querySelector('[data-coupon-type]');
    var valIn = root.querySelector('[data-coupon-value]');
    var valWrap = root.querySelector('[data-value-wrap]');
    var valUnit = root.querySelector('[data-value-unit]');
    var capIn = root.querySelector('[data-coupon-cap]');
    var capWrap = root.querySelector('[data-cap-wrap]');
    var capLabel = root.querySelector('[data-cap-label]');
    var minIn = root.querySelector('[data-coupon-min]');
    var scopeSel = root.querySelector('[data-coupon-scope]');
    var endIn = root.querySelector('[data-coupon-end]');
    var genBtn = document.getElementById('btn-gen-code');

    var pCode = root.querySelector('[data-preview-code]');
    var pScope = root.querySelector('[data-preview-scope]');
    var pBenefit = root.querySelector('[data-preview-benefit]');
    var pName = root.querySelector('[data-preview-name]');
    var pMin = root.querySelector('[data-preview-min]');
    var pCap = root.querySelector('[data-preview-cap]');
    var pExp = root.querySelector('[data-preview-exp]');

    function money(n) {
        var v = parseInt(n || 0, 10);
        return (isNaN(v) ? 0 : v).toLocaleString('vi-VN') + 'đ';
    }

    function syncFormAndPreview() {
        var t = typeSel ? typeSel.value : 'percent';
        var free = t === 'free_shipping';
        var fixed = t === 'fixed';

        if (valIn && !valIn.hasAttribute('readonly')) {
            // chỉ tự khóa khi là free_shipping và mã chưa bị lock
        }
        if (valIn && @json(! $locked)) {
            valIn.readOnly = free;
            if (free) valIn.value = '0';
        }
        if (valUnit) valUnit.textContent = t === 'percent' ? '%' : 'đ';
        if (valWrap) valWrap.classList.toggle('opacity-50', free);
        if (capWrap) capWrap.classList.toggle('d-none', fixed);
        if (capLabel) capLabel.textContent = free ? 'Trần hỗ trợ phí ship (đ)' : 'Giảm tối đa (đ)';

        var sc = scopeSel ? scopeSel.value : 'order';
        root.querySelectorAll('[data-scope-panel]').forEach(function (panel) {
            panel.classList.toggle('d-none', panel.dataset.scopePanel !== sc);
        });

        if (pCode && codeIn) pCode.textContent = (codeIn.value || 'GGVOUCHER').trim().toUpperCase();
        if (pName && nameIn) pName.textContent = (nameIn.value || 'Tên chương trình ưu đãi').trim();
        if (pScope) pScope.textContent = { order: 'Toàn bộ đơn', categories: 'Theo danh mục', plants: 'Theo sản phẩm' }[sc] || 'Toàn bộ đơn';

        var valNum = parseInt(valIn ? valIn.value : 0, 10) || 0;
        if (pBenefit) {
            pBenefit.textContent = free ? 'Miễn phí vận chuyển' : (t === 'percent' ? ('Giảm ' + valNum + '%') : ('Giảm ' + money(valNum)));
        }
        if (pMin && minIn) {
            var m = parseInt(minIn.value || 0, 10) || 0;
            pMin.textContent = m > 0 ? ('Đơn tối thiểu: ' + money(m)) : 'Áp dụng mọi giá trị đơn';
        }
        if (pCap) {
            var c = capIn && capIn.value ? parseInt(capIn.value, 10) : 0;
            pCap.textContent = fixed ? 'Trừ trực tiếp vào đơn' : (c > 0 ? ('Tối đa ' + money(c)) : 'Không giới hạn trần');
        }
        if (pExp && endIn) {
            pExp.textContent = endIn.value ? ('HSD: ' + endIn.value.replace('T', ' ')) : 'Không giới hạn ngày';
        }
    }

    if (genBtn && codeIn) {
        genBtn.addEventListener('click', function () {
            var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            var out = 'GG';
            for (var i = 0; i < 6; i++) out += chars.charAt(Math.floor(Math.random() * chars.length));
            codeIn.value = out;
            syncFormAndPreview();
        });
    }

    var plantSearch = root.querySelector('[data-plant-search]');
    if (plantSearch) {
        plantSearch.addEventListener('input', function () {
            var q = plantSearch.value.trim().toLowerCase();
            root.querySelectorAll('[data-plant-item]').forEach(function (el) {
                el.classList.toggle('d-none', q !== '' && el.dataset.plantItem.indexOf(q) < 0);
            });
        });
    }

    function updateCounts() {
        var pc = root.querySelector('[data-plant-count]');
        if (pc) pc.textContent = root.querySelectorAll('[data-plant-check]:checked').length + ' đã chọn';
        var cc = root.querySelector('[data-cat-count]');
        if (cc) cc.textContent = root.querySelectorAll('[data-cat-check]:checked').length + ' đã chọn';
    }

    root.addEventListener('input', syncFormAndPreview);
    root.addEventListener('change', function () { syncFormAndPreview(); updateCounts(); });
    syncFormAndPreview();
    updateCounts();
})();
</script>
@endpush
