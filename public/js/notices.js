/*
 * Chuông thông báo + số việc trên menu tự cập nhật (01/12), không cần tải lại trang:
 *  - hỏi máy chủ (GET chỉ đọc, admin.notices.poll) 1,5 giây sau khi mở trang rồi mỗi 30 giây khi tab đang hiện;
 *  - cập nhật số trên chuông [data-notice-count] và số "Việc cần làm" [data-todo-count];
 *  - thông báo mới chưa xem hiện nổi (ggToast) đúng 1 lần trên mỗi trình duyệt: nhớ id lớn nhất đã hiện trong localStorage.
 * Không có fetch / localStorage: bỏ qua, chuông vẫn đúng ở mỗi lần tải trang.
 */
(function () {
    var box = document.querySelector('[data-notice-poll]');
    if (!box || !window.fetch) return;
    var url = box.dataset.noticePoll, list = box.dataset.noticeList, key = 'gg-notice-seen-' + box.dataset.noticeUser, first = true, busy = false;

    function seen() { try { return parseInt(localStorage.getItem(key) || '0', 10) || 0; } catch (e) { return 0; } }
    function remember(id) { try { localStorage.setItem(key, String(id)); } catch (e) { /* chế độ riêng tư */ } }
    function setCount(selector, n) {
        document.querySelectorAll(selector).forEach(function (el) {
            el.textContent = n;
            el.classList.toggle('d-none', !(n > 0));
        });
    }
    function tick() {
        if (busy || document.hidden) return;
        busy = true;
        var since = seen();
        fetch(url + '?sau=' + since + (first ? '&dau=1' : ''), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
            .then(function (d) {
                setCount('[data-notice-count]', d.unread);
                setCount('[data-todo-count]', d.todo);
                var max = since;
                (d.items || []).slice().reverse().forEach(function (it) {   // cũ trước, mới sau
                    if (it.id > max) max = it.id;
                    if (window.ggToast) {
                        var openHref = d.open_url ? d.open_url.replace('__ID__', String(it.id)) : list;
                        window.ggToast('warning', (it.kind === 'assignment' ? 'Việc mới được giao: ' : 'Thông báo: ') + it.title,
                            { href: openHref, post: !!d.open_url, label: d.open_url ? 'Mở' : 'Xem' });
                    }
                });
                if (max > since) remember(max);
                first = false;
            })
            .catch(function () { /* mất mạng / hết phiên: lần sau thử lại */ })
            .then(function () { busy = false; });
    }
    setTimeout(tick, 1500);
    setInterval(tick, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) tick(); });
})();
