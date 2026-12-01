/*
 * Gợi ý khi đang gõ ở ô tìm (30/11): <input data-suggest data-suggest-url="..."> trong 1 <form>.
 *  - Gõ là gọi URL ?q=... (chờ 180 ms sau phím cuối, hủy lượt gọi cũ), hiện danh sách ngay dưới ô.
 *  - JSON: { items: [{name, url, image?, meta?, price?, old_price?, badge?}], categories?: [{name, url}], all_url? }
 *    hoặc có nhóm (ô tìm nhanh quản trị, 01/12): { groups: [{title, items: [...]}], all_url? } — mỗi nhóm một tiêu đề.
 *  - Phím ↑ ↓ chọn, Enter mở mục đang chọn (không chọn thì gửi form như cũ = tìm đầy đủ), Esc đóng.
 *  - Chỉ dùng textContent (không chèn HTML từ server), không cần thư viện / CDN; CSP connect-src 'self' là đủ.
 */
(function () {
    'use strict';

    function setup(input) {
        var url = input.dataset.suggestUrl;
        if (!url || input.dataset.suggestReady) return;
        input.dataset.suggestReady = '1';
        var host = input.parentElement;
        host.classList.add('gg-suggest-host');
        var box = document.createElement('div');
        var listId = (input.id || ('s' + Math.random().toString(36).slice(2))) + '-suggest';
        box.className = 'gg-suggest'; box.id = listId; box.setAttribute('role', 'listbox'); box.hidden = true;
        host.appendChild(box);
        input.setAttribute('role', 'combobox'); input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', listId); input.setAttribute('aria-expanded', 'false'); input.setAttribute('autocomplete', 'off');

        var timer = null, ctrl = null, active = -1, last = null;

        function close() { box.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; input.removeAttribute('aria-activedescendant'); }
        function links() { return box.querySelectorAll('a.gg-suggest-item'); }
        function mark(i) {
            var all = links();
            all.forEach(function (a, k) { a.classList.toggle('active', k === i); a.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
            active = i;
            if (i >= 0 && all[i]) { input.setAttribute('aria-activedescendant', all[i].id); all[i].scrollIntoView({ block: 'nearest' }); }
        }
        function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

        function render(data, q) {
            box.textContent = '';
            var n = 0;
            function item(it, kind) {
                var a = el('a', 'gg-suggest-item gg-suggest-' + kind); a.href = it.url; a.id = listId + '-' + (n++); a.setAttribute('role', 'option');
                if (it.image) { var img = el('img'); img.src = it.image; img.alt = ''; img.loading = 'lazy'; a.appendChild(img); }
                var body = el('span', 'gg-suggest-body'); body.appendChild(el('span', 'gg-suggest-name', it.name));
                if (it.meta) body.appendChild(el('span', 'gg-suggest-meta', it.meta));
                a.appendChild(body);
                if (it.price || it.badge) {
                    var right = el('span', 'gg-suggest-right');
                    if (it.badge) right.appendChild(el('span', 'gg-suggest-badge', it.badge));
                    if (it.price) right.appendChild(el('span', 'gg-suggest-price', it.price));
                    if (it.old_price) right.appendChild(el('s', 'gg-suggest-old', it.old_price));
                    a.appendChild(right);
                }
                return a;
            }
            var cats = data.categories || [], items = data.items || [], groups = (data.groups || []).filter(function (g) { return g.items && g.items.length; });
            if (cats.length) { box.appendChild(el('div', 'gg-suggest-head', 'Danh mục')); cats.forEach(function (c) { box.appendChild(item(c, 'cat')); }); }
            if (items.length) { box.appendChild(el('div', 'gg-suggest-head', input.dataset.suggestTitle || 'Sản phẩm')); items.forEach(function (it) { box.appendChild(item(it, 'item')); }); }
            groups.forEach(function (g) { box.appendChild(el('div', 'gg-suggest-head', g.title)); g.items.forEach(function (it) { box.appendChild(item(it, 'item')); }); });
            if (!cats.length && !items.length && !groups.length) box.appendChild(el('div', 'gg-suggest-empty', 'Không có kết quả cho "' + q + '"'));
            else if (data.all_url) box.appendChild(item({ name: 'Xem tất cả kết quả cho "' + q + '"', url: data.all_url }, 'all'));
            box.hidden = false; input.setAttribute('aria-expanded', 'true'); active = -1;
        }

        function query() {
            var q = input.value.trim();
            if (q.length < (+input.dataset.suggestMin || 1)) { close(); return; }
            if (q === last && !box.hidden) return;
            last = q;
            if (ctrl) ctrl.abort();
            ctrl = window.AbortController ? new AbortController() : null;
            fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(q), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', signal: ctrl ? ctrl.signal : undefined,
            }).then(function (r) { return r.ok ? r.json() : null; })
              .then(function (data) { if (data && input.value.trim() === q) render(data, q); })
              .catch(function () { /* mạng lỗi / bị hủy: giữ nguyên, Enter vẫn tìm bình thường */ });
        }

        input.addEventListener('input', function () { clearTimeout(timer); last = null; timer = setTimeout(query, 180); });
        input.addEventListener('focus', function () { if (input.value.trim() && box.childNodes.length) { box.hidden = false; input.setAttribute('aria-expanded', 'true'); } });
        input.addEventListener('keydown', function (e) {
            var all = links();
            if (e.key === 'ArrowDown' && all.length) { e.preventDefault(); if (box.hidden) { box.hidden = false; } mark(Math.min(active + 1, all.length - 1)); }
            else if (e.key === 'ArrowUp' && all.length) { e.preventDefault(); mark(Math.max(active - 1, 0)); }
            else if (e.key === 'Escape') { close(); }
            else if (e.key === 'Enter' && !box.hidden && active >= 0 && all[active]) { e.preventDefault(); window.location.href = all[active].href; }
        });
        document.addEventListener('click', function (e) { if (!host.contains(e.target)) close(); });
    }

    document.querySelectorAll('input[data-suggest]').forEach(setup);
})();
