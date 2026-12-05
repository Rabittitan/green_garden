/*
 * Vẽ mã QR thanh toán (SVG từ js/vendor/qrcode-generator-2.0.4.js tự host), nút sao chép nhanh NDCK / số tiền
 * và đồng hồ đếm ngược thời hạn giữ đơn.
 */
(function () {
    document.querySelectorAll('[data-payment-qr]').forEach(function (el) {
        var text = el.dataset.paymentQr || '';
        if (!text) return;
        if (!window.qrcode) { el.textContent = text; return; }
        var qr = window.qrcode(0, 'M');
        qr.addData(text);
        qr.make();
        el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true });
    });

    document.querySelectorAll('[data-copy-value]').forEach(function (btn) {
        var original = btn.innerHTML;
        btn.addEventListener('click', function () {
            var val = btn.dataset.copyValue || '';
            if (!val || !navigator.clipboard) return;
            navigator.clipboard.writeText(val).then(function () {
                btn.innerHTML = '<i class="fa fa-check"></i> Đã chép';
                if (window.ggToast) window.ggToast('success', 'Đã sao chép: ' + val);
                setTimeout(function () { btn.innerHTML = original; }, 1800);
            }).catch(function () {});
        });
    });

    document.querySelectorAll('[data-pay-countdown]').forEach(function (el) {
        var until = new Date(el.dataset.payCountdown).getTime();
        if (!until) return;
        function tick() {
            var left = Math.max(0, Math.floor((until - Date.now()) / 1000));
            var m = Math.floor(left / 60), s = left % 60;
            el.textContent = (m >= 60 ? Math.floor(m / 60) + 'g ' + String(m % 60).padStart(2, '0') + 'p'
                : String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0'));
            if (left === 0) clearInterval(timer);
        }
        var timer = setInterval(tick, 1000);
        tick();
    });
})();
