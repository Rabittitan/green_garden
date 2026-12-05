{{-- Nhận $categories và $plant (có khi sửa, không có khi thêm). Dùng ?? để tránh lỗi khi $plant không tồn tại.
     01/12: chỉ quản trị viên thêm cây và sửa giá bán, phí ship, mã SKU, bật / tắt bán, ngưỡng tồn (PlantService::ADMIN_ONLY);
     nhân viên thấy các ô đó ở dạng chỉ đọc (không gửi lên). --}}
@php
    $plant = $plant ?? null;
    $canMoney = auth()->user()->isAdmin();
@endphp
@unless($canMoney)
    <div class="alert alert-light border small" data-testid="plant-staff-note"><i class="fa fa-circle-info text-green"></i>
        Bạn sửa được thông tin mô tả của cây. <strong>Giá bán, phí ship, mã SKU, bật / tắt bán</strong> và ngưỡng tồn do quản trị viên sửa;
        cần đổi thì báo quản trị viên.</div>
@endunless

<div class="row">
    <div class="col-md-8 mb-3">
        <label class="form-label">Tên cây *</label>
        <input type="text" name="name" value="{{ old('name', $plant->name ?? '') }}" class="form-control @error('name') is-invalid @enderror">
        @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4 mb-3">
        <label class="form-label">Danh mục *</label>
        <select name="category_id" class="form-select @error('category_id') is-invalid @enderror">
            @foreach($categories as $cat)
                <option value="{{ $cat->id }}" @selected(old('category_id', $plant->category_id ?? '') == $cat->id)>{{ $cat->name }}</option>
            @endforeach
        </select>
        @error('category_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
</div>

<div class="row">
    <div class="col-md-3 mb-3">
        <label class="form-label">Giá (VNĐ) *</label>
        @if($canMoney)
            <input type="number" name="price" value="{{ old('price', $plant->price ?? '') }}" class="form-control @error('price') is-invalid @enderror">
            @error('price') <div class="invalid-feedback">{{ $message }}</div> @enderror
        @else
            <input type="text" value="@money($plant->price ?? 0)" class="form-control" disabled data-testid="price-readonly">
        @endif
    </div>
    <div class="col-md-3 mb-3">
        <label class="form-label">Mã SKU</label>
        @if($canMoney)
            <input type="text" name="sku" value="{{ old('sku', $plant->sku ?? '') }}" class="form-control @error('sku') is-invalid @enderror" placeholder="Để trống: tự sinh">
            @error('sku') <div class="invalid-feedback">{{ $message }}</div> @enderror
        @else
            <input type="text" value="{{ $plant->sku ?? '' }}" class="form-control" disabled>
        @endif
    </div>
    <div class="col-md-3 mb-3">
        <label class="form-label">Ánh sáng *</label>
        <select name="light" class="form-select">
            @foreach(\App\Models\Plant::LIGHTS as $key => $label)
                <option value="{{ $key }}" @selected(old('light', $plant->light ?? '') == $key)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3 mb-3">
        <label class="form-label">Mệnh phong thủy *</label>
        <select name="element" class="form-select">
            @foreach(\App\Models\Plant::ELEMENTS as $key => $label)
                <option value="{{ $key }}" @selected(old('element', $plant->element ?? '') == $key)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
</div>

<div class="row" data-testid="plant-shipping-fees">
    <div class="col-md-3 mb-3">
        <label class="form-label" for="ship_base_fee">Phí ship gốc (đ) *</label>
        <input type="number" id="ship_base_fee" @if($canMoney) name="ship_base_fee" min="1" required @else disabled @endif value="{{ old('ship_base_fee', $plant->ship_base_fee ?? config('shop.shipping.default_base_fee')) }}" class="form-control @error('ship_base_fee') is-invalid @enderror">
        @error('ship_base_fee') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">Phí giao 1 cây này (vùng hệ số 100%).</div>
    </div>
    <div class="col-md-3 mb-3">
        <label class="form-label" for="ship_extra_fee">Phí ship mỗi cây thêm (đ) *</label>
        <input type="number" id="ship_extra_fee" @if($canMoney) name="ship_extra_fee" min="0" required @else disabled @endif value="{{ old('ship_extra_fee', $plant->ship_extra_fee ?? config('shop.shipping.default_extra_fee')) }}" class="form-control @error('ship_extra_fee') is-invalid @enderror">
        @error('ship_extra_fee') <div class="invalid-feedback">{{ $message }}</div> @enderror
        <div class="form-text">Cộng thêm cho mỗi cây khác trong cùng đơn; không lớn hơn phí gốc.</div>
    </div>
    <div class="col-md-6 mb-3 small text-muted d-flex align-items-end">
        <span><i class="fa fa-truck-fast"></i> Đơn nhiều cây: tính 1 lần phí gốc cao nhất, mỗi cây còn lại cộng phí "mỗi cây thêm", rồi nhân hệ số % của vùng nhận hàng (Admin → Phí vận chuyển).</span>
    </div>
</div>

<div class="row">
    <div class="col-md-3 mb-3">
        {{-- Tồn ≤ ngưỡng thì báo "sắp hết" + email nhắc mỗi sáng. Chỉ quản trị viên đặt (30/11); cây nhân viên thêm nhận ngưỡng mặc định --}}
        @if(auth()->user()->isAdmin())
            <label class="form-label" for="reorder_point">Ngưỡng nhập thêm *</label>
            {{-- Không điền sẵn (chủ shop 24/11): mỗi cây một ngưỡng, quản trị viên tự quyết --}}
            <input type="number" id="reorder_point" name="reorder_point" min="0" required placeholder="VD: 10" value="{{ old('reorder_point', $plant->reorder_point ?? '') }}" class="form-control @error('reorder_point') is-invalid @enderror">
            @error('reorder_point') <div class="invalid-feedback">{{ $message }}</div> @enderror
        @else
            <label class="form-label">Ngưỡng nhập thêm</label>
            <div class="form-control-plaintext" data-testid="threshold-readonly">{{ $plant->reorder_point ?? config('shop.inventory.default_reorder_point') }}
                <span class="small text-muted">(quản trị viên đặt)</span></div>
        @endif
    </div>
    @if($plant)
        <div class="col-md-5 mb-3">
            <label class="form-label">Tồn kho</label>
            <div class="form-control-plaintext"><strong>{{ $plant->stock }}</strong> cây @if(auth()->user()->hasPermission('inventory'))· <a href="{{ route('admin.inventory.show', $plant) }}">Sổ kho</a>@endif</div>
        </div>
    @else
        <div class="col-md-3 mb-3">
            <label class="form-label">Tồn đầu kỳ *</label>
            <input type="number" name="opening_stock" min="0" value="{{ old('opening_stock', 0) }}" class="form-control @error('opening_stock') is-invalid @enderror">
            @error('opening_stock') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3 mb-3">
            <label class="form-label" title="Giá nhập của số cây tồn đầu kỳ (lớn hơn 0đ khi có tồn đầu kỳ); các lần nhập kho sau sẽ tự tính giá vốn bình quân">Giá nhập tồn đầu kỳ / cây *</label>
            <input type="number" name="cost_price" min="0" value="{{ old('cost_price', 0) }}" class="form-control @error('cost_price') is-invalid @enderror">
            @error('cost_price') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    @endif
    <div class="col-md-3 mb-3 d-flex align-items-end">
        @if($canMoney)
            <div class="form-check">
                <input type="hidden" name="is_active" value="0">
                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="is_active" @checked(old('is_active', $plant->is_active ?? true))>
                <label class="form-check-label" for="is_active">Đang bán</label>
            </div>
        @else
            <span class="badge {{ ($plant->is_active ?? false) ? 'bg-success' : 'bg-secondary' }}">{{ ($plant->is_active ?? false) ? 'Đang bán' : 'Ngừng bán' }}</span>
        @endif
    </div>
    @if($canMoney)
        {{-- Giá bán / giá vốn / biên lợi nhuận: chỉ quản trị viên thấy; tự tính lại ngay khi gõ giá bán mới --}}
        @php
            $initPrice = (int) old('price', $plant->price ?? 0);
            $initCost = (int) ($plant ? $plant->cost_price : old('cost_price', 0));
            $margin = $initPrice - $initCost;
            $marginPct = \App\Services\Pricing\MarginGuardService::percent($initPrice, $initCost) ?? 0.0;
        @endphp
        <div class="col-12 mb-3" data-testid="live-margin-panel" data-fixed-cost="{{ $plant ? $plant->cost_price : '' }}">
            <div class="gg-panel gg-panel-body">
                <div class="fw-semibold mb-2">Giá bán, giá vốn và biên lợi nhuận</div>
                <div class="d-flex flex-wrap gap-3">
                    <div class="gg-mini-stat"><small>Giá bán (đang nhập ở trên)</small><strong data-margin-price>@money($initPrice)</strong></div>
                    <div class="gg-mini-stat"><small>{{ $plant ? 'Giá vốn bình quân' : 'Giá nhập tồn đầu kỳ' }}</small><strong data-margin-cost>@money($initCost)</strong></div>
                    <div class="gg-mini-stat"><small>Lãi gộp mỗi cây (&amp; biên lợi nhuận)</small>
                        <strong data-margin-value class="{{ $margin <= 0 && $initCost > 0 ? 'text-danger' : 'text-success' }}">@money($margin) ({{ number_format($marginPct, 1, ',', '.') }}%)</strong></div>
                </div>
                <div class="alert alert-danger py-2 px-3 small mt-2 mb-0 {{ $initPrice > 0 && $initCost > 0 && $initPrice <= $initCost ? '' : 'd-none' }}" data-margin-warn>
                    <i class="fa fa-triangle-exclamation"></i> Cảnh báo: giá bán đang thấp hơn hoặc bằng giá vốn (biên lợi nhuận ≤ 0%, bán lỗ).
                </div>
                <p class="small text-muted mt-2 mb-2">
                    <strong>Giá vốn bình quân</strong> tự tính khi nhập kho, trả hàng hoặc hủy đơn: (tồn cũ × giá vốn cũ + số lượng × giá gốc) ÷ tồn mới.
                    Mỗi đơn bán chốt cứng giá vốn tại thời điểm đặt để lợi nhuận các đơn cũ không nhảy ngược khi giá nhập đổi. Lãi gộp chưa trừ giảm giá đơn và phí ship.
                </p>
                @if($plant)
                    @if(! empty($recentReceipts) && $recentReceipts->isNotEmpty())
                        <div class="small fw-semibold">Giá nhập 5 lần gần nhất</div>
                        <ul class="small mb-0">
                            @foreach($recentReceipts as $r)
                                <li>@vndt($r->receipt->received_at) · {{ $r->receipt->supplier->name ?? '' }} · {{ $r->quantity_received }} cây × <strong>@money($r->unit_cost)</strong>
                                    (phiếu <a href="{{ route('admin.goods-receipts.show', $r->goods_receipt_id) }}">{{ $r->receipt->code }}</a>)</li>
                            @endforeach
                        </ul>
                    @else
                        <div class="small text-muted">Chưa có phiếu nhập kho nào cho cây này (giá vốn đang là giá lúc khai báo tồn đầu kỳ).</div>
                    @endif
                @endif
            </div>
        </div>
    @endif
</div>

<div class="mb-3">
    <label class="form-label">Link ảnh (URL)</label>
    <input type="text" name="image" value="{{ old('image', $plant->image ?? '') }}" class="form-control @error('image') is-invalid @enderror" placeholder="https://...">
    @error('image') <div class="invalid-feedback">{{ $message }}</div> @enderror
</div>

<div class="mb-3">
    <label class="form-label">Mô tả</label>
    <textarea name="description" rows="4" class="form-control">{{ old('description', $plant->description ?? '') }}</textarea>
</div>

{{-- Thông tin chi tiết (K8): đều không bắt buộc; trống mục nào thì trang cây ẩn mục đó --}}
<fieldset class="border rounded-3 p-3 mb-3">
    <legend class="float-none w-auto px-2 fs-6 fw-bold mb-0">Thông tin chi tiết <span class="fw-normal text-muted small">(hiện ở trang cây, không bắt buộc)</span></legend>
    <div class="row">
        <div class="col-md-3 mb-3">
            <label class="form-label" for="height">Kích thước cây</label>
            <input id="height" name="height" maxlength="60" value="{{ old('height', $plant->height ?? '') }}" class="form-control @error('height') is-invalid @enderror" placeholder="Cao 40–50 cm">
            @error('height') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3 mb-3">
            <label class="form-label" for="pot_size">Chậu</label>
            <input id="pot_size" name="pot_size" maxlength="80" value="{{ old('pot_size', $plant->pot_size ?? '') }}" class="form-control @error('pot_size') is-invalid @enderror" placeholder="Chậu sứ Ø15 cm">
            @error('pot_size') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3 mb-3">
            <label class="form-label" for="growth_rate">Tốc độ lớn</label>
            <select id="growth_rate" name="growth_rate" class="form-select @error('growth_rate') is-invalid @enderror">
                <option value="">-- Chưa nhập --</option>
                @foreach(\App\Models\Plant::GROWTH_RATES as $k => $label)
                    <option value="{{ $k }}" @selected(old('growth_rate', $plant->growth_rate ?? '') === $k)>{{ $label }}</option>
                @endforeach
            </select>
            @error('growth_rate') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3 mb-3">
            <label class="form-label" for="watering">Tưới nước</label>
            <input id="watering" name="watering" maxlength="100" value="{{ old('watering', $plant->watering ?? '') }}" class="form-control @error('watering') is-invalid @enderror" placeholder="2–3 lần/tuần">
            @error('watering') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label" for="growth_info">Quá trình sinh trưởng</label>
            <textarea id="growth_info" name="growth_info" rows="5" maxlength="5000" class="form-control @error('growth_info') is-invalid @enderror" placeholder="Cây lớn ra sao theo thời gian, mùa ra lá/ra hoa, khi nào thay chậu...">{{ old('growth_info', $plant->growth_info ?? '') }}</textarea>
            @error('growth_info') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6 mb-3">
            <label class="form-label" for="care_guide">Cách chăm sóc</label>
            <textarea id="care_guide" name="care_guide" rows="5" maxlength="5000" class="form-control @error('care_guide') is-invalid @enderror" placeholder="Mỗi dòng một ý: ánh sáng, đất, phân bón, sâu bệnh...">{{ old('care_guide', $plant->care_guide ?? '') }}</textarea>
            @error('care_guide') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    </div>
</fieldset>

<button class="btn btn-green"><i class="fa fa-floppy-disk"></i> Lưu</button>
<a href="{{ route('admin.plants.index') }}" class="btn btn-outline-secondary">Hủy</a>

@if($canMoney)
@push('scripts')
<script>
    (function () {
        var panel = document.querySelector('[data-testid="live-margin-panel"]');
        if (!panel) return;
        var form = panel.closest('form');
        var priceInput = form && form.querySelector('input[name="price"]');
        var costInput = form && form.querySelector('input[name="cost_price"]');
        var priceOut = panel.querySelector('[data-margin-price]');
        var costOut = panel.querySelector('[data-margin-cost]');
        var valOut = panel.querySelector('[data-margin-value]');
        var warn = panel.querySelector('[data-margin-warn]');
        var fixedCost = panel.dataset.fixedCost !== '' ? parseInt(panel.dataset.fixedCost, 10) || 0 : null;
        var fmt = function (n) { return new Intl.NumberFormat('vi-VN').format(n) + 'đ'; };
        var recalc = function () {
            var p = priceInput ? Math.max(0, parseInt(priceInput.value, 10) || 0) : 0;
            var c = fixedCost !== null ? fixedCost : (costInput ? Math.max(0, parseInt(costInput.value, 10) || 0) : 0);
            var m = p - c;
            var pct = p > 0 ? ((m * 100) / p).toLocaleString('vi-VN', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) : '0,0';
            if (priceOut) priceOut.textContent = fmt(p);
            if (costOut) costOut.textContent = fmt(c);
            if (valOut) {
                valOut.textContent = fmt(m) + ' (' + pct + '%)';
                valOut.className = (m <= 0 && c > 0) ? 'text-danger' : 'text-success';
            }
            if (warn) warn.classList.toggle('d-none', !(p > 0 && c > 0 && p <= c));
        };
        if (priceInput) priceInput.addEventListener('input', recalc);
        if (costInput) costInput.addEventListener('input', recalc);
    })();
</script>
@endpush
@endif