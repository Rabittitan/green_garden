/*
 * Trang tự cập nhật khi đơn đổi trạng thái (01/12), không cần bấm tải lại:
 * phần tử [data-live-url][data-live-token] -> mỗi 20 giây (khi tab đang hiện) hỏi máy chủ dấu phiên bản mới (GET chỉ đọc).
 *  - data-live-mode="reload": dấu khác -> tự tải lại trang, TRỪ KHI người dùng đang gõ / đã sửa ô nào trong form
 *    (khi đó hiện thanh "Tải lại" để họ tự bấm, không làm mất chữ đang gõ);
 *  - data-live-mode="banner": luôn chỉ hiện thanh "Tải lại" (trang có thao tác dở dang như quét chậu khi đóng gói).
 */
(function () {
    var el = document.querySelector('[data-live-url][data-live-token]');
    if (!el || !window.fetch) return;
    var url = el.dataset.liveUrl, token = el.dataset.liveToken, mode = el.dataset.liveMode || 'reload', dirty = false, shown = false, busyReq = false;

    document.addEventListener('input', function (e) { if (e.target && e.target.closest && e.target.closest('form')) dirty = true; }, true);
    function typing() {
        var a = document.activeElement;
        return dirty || (a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && !/^(button|submit|checkbox|radio|hidden)$/.test(a.type || ''));
    }
    function bar(message) {
        shown = true;
        var b = document.createElement('div');
        b.className = 'gg-live-bar'; b.setAttribute('role', 'status'); b.dataset.testid = 'live-bar';
        var t = document.createElement('span'); t.textContent = message || 'Trang có cập nhật mới.';
        var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'btn btn-sm btn-light'; btn.textContent = 'Tải lại';
        btn.addEventListener('click', function () { location.reload(); });
        b.appendChild(t); b.appendChild(btn); document.body.appendChild(b);
    }
    function tick() {
        if (shown || busyReq || document.hidden) return;
        busyReq = true;
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
            .then(function (d) {
                if (!d.token || d.token === token) return;
                if (mode === 'reload' && !typing()) { location.reload(); return; }
                bar(d.message);
            })
            .catch(function () { /* mất mạng / hết phiên: lần sau thử lại */ })
            .then(function () { busyReq = false; });
    }
    setInterval(tick, 20000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
})();
