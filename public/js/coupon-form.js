/*
 * Form tạo / sửa mã giảm giá (02/12): chỉ hiện ô cần cho loại mã và phạm vi đang chọn, dựng câu "Xem trước" mã này giảm gì cho ai,
 * nút tạo mã ngẫu nhiên. Máy chủ vẫn kiểm mọi luật (CouponController::validated); tắt JS form vẫn gửi được, chỉ không ẩn ô.
 *  - [data-show-type="percent fixed"]: chỉ hiện với các loại mã đó; ô bị ẩn thì tắt (không gửi), trừ ô có data-keep-enabled
 *  - [data-show-scope="plants"]: chỉ hiện với phạm vi đó (máy chủ bỏ qua danh sách của phạm vi khác)
 *  - Mã miễn phí ship luôn áp cho cả đơn: chọn loại này thì khóa phạm vi về "Cả đơn"
 */
(function () {
    'use strict';
    var root = document.querySelector('[data-coupon-form]');
    if (!root) {
        return;
    }
    var form = root.closest('form');
    var locked = root.hasAttribute('data-locked');
    var $ = function (sel) { return form.querySelector(sel); };
    var val = function (name) { var el = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]'); return el ? el.value : ''; };
    var num = function (name) { var n = parseInt(val(name), 10); return isNaN(n) ? 0 : n; };
    var money = function (n) { return n.toLocaleString('vi-VN') + 'đ'; };
    var when = function (s) { return s ? new Date(s).toLocaleString('vi-VN', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''; };
    var checked = function (name) { var el = form.querySelector('input[type=checkbox][name="' + name + '"]'); return !!(el && el.checked); };
    var picked = function (name) { return form.querySelectorAll('input[name="' + name + '"]:checked').length; };

    function showOnly(attr, current) {
        form.querySelectorAll('[' + attr + ']').forEach(function (box) {
            var on = box.getAttribute(attr).split(' ').indexOf(current) !== -1;
            box.hidden = !on;
            if (attr === 'data-show-type' && !locked) {
                box.querySelectorAll('input, select').forEach(function (i) { if (!i.hasAttribute('data-keep-enabled')) i.disabled = !on; });
            }
        });
    }

    function preview() {
        var type = val('type'), scope = val('scope'), value = num('value'), max = num('max_discount_amount'), min = num('min_order_amount');
        var main = type === 'percent' ? 'Giảm ' + value + '%' + (max > 0 ? ', tối đa ' + money(max) : '')
            : type === 'fixed' ? 'Giảm ' + money(value) : 'Miễn phí vận chuyển';
        main += min > 0 ? ' cho đơn từ ' + money(min) + '.' : ' cho mọi đơn.';
        var rules = [];
        if (type !== 'free_shipping') {
            rules.push(scope === 'plants' ? 'Chỉ tính trên ' + picked('plant_ids[]') + ' cây đã chọn'
                : scope === 'categories' ? 'Chỉ tính trên cây thuộc ' + picked('category_ids[]') + ' danh mục đã chọn' : 'Tính trên mọi cây trong giỏ');
        }
        var tier = $('[name="min_tier_id"]');
        if (tier && tier.value) rules.push('Hạng ' + tier.options[tier.selectedIndex].text);
        if (checked('first_order_only')) rules.push('Chỉ đơn đầu tiên của khách');
        var from = when(val('starts_at')), to = when(val('ends_at'));
        rules.push(from && to ? 'Từ ' + from + ' đến ' + to : from ? 'Từ ' + from + ', không hết hạn' : to ? 'Dùng tới ' + to : 'Dùng được ngay, không hết hạn');
        var limit = num('usage_limit'), per = num('usage_limit_per_user') || 1;
        rules.push((limit > 0 ? 'Tổng ' + limit + ' lượt' : 'Không giới hạn tổng lượt') + ', mỗi khách ' + per + ' lượt');
        rules.push(checked('is_public') ? 'Hiện trong danh sách mã ở trang thanh toán' : 'Khách phải tự gõ mã');
        rules.push(checked('combinable_with_tier') ? 'Cộng dồn với ưu đãi hạng' : 'Không cộng dồn: hệ thống chọn ưu đãi lợi hơn');

        $('[data-preview-code]').textContent = (val('code') || 'MÃ CỦA BẠN').toUpperCase();
        $('[data-preview-name]').textContent = val('name');
        $('[data-preview-main]').textContent = main;
        var active = $('[data-preview-active]');
        active.textContent = checked('is_active') ? 'Đang bật' : 'Đang tắt';
        active.className = 'badge ' + (checked('is_active') ? 'bg-success' : 'bg-secondary');
        var list = $('[data-preview-rules]');
        list.textContent = '';
        rules.forEach(function (r) { var li = document.createElement('li'); li.textContent = r; list.appendChild(li); });
        form.querySelectorAll('[data-picked-count]').forEach(function (el) {
            var n = picked(el.getAttribute('data-picked-count'));
            el.textContent = n ? 'Đã chọn ' + n : 'Chưa chọn';
        });
    }

    function sync() {
        var type = val('type');
        showOnly('data-show-type', type);
        var unit = $('[data-value-unit]');
        if (unit) unit.textContent = type === 'percent' ? '%' : 'đ';
        var freeShip = type === 'free_shipping';
        $('[data-free-ship-note]').hidden = !freeShip;
        if (!locked) {
            form.querySelectorAll('input[name="scope"]').forEach(function (r) {
                if (freeShip && r.value === 'order') r.checked = true;
                r.disabled = freeShip && r.value !== 'order';
            });
        }
        showOnly('data-show-scope', val('scope'));
        preview();
    }

    var random = $('[data-coupon-random]');
    if (random) {
        random.addEventListener('click', function () {
            var abc = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ', code = 'GG';       // bỏ 0/O/1/I dễ đọc nhầm
            var bytes = new Uint8Array(6);
            (window.crypto || window.msCrypto).getRandomValues(bytes);
            bytes.forEach(function (b) { code += abc[b % abc.length]; });
            $('[data-coupon-code]').value = code;
            preview();
        });
    }
    form.addEventListener('change', sync);
    form.addEventListener('input', preview);
    sync();
})();
