/*
 * Vẽ mã QR chuyển khoản VietQR (02/12) trên trang đơn của khách. Chuỗi dữ liệu do máy chủ dựng (App\Support\VietQr, đã có CRC),
 * nằm ở data-vietqr; ảnh vẽ bằng thư viện tự host public/js/vendor/qrcode-generator (CSP chỉ cho script từ chính shop).
 * Thiếu thư viện: ẩn khung QR, khách vẫn chuyển khoản theo thông tin chữ bên cạnh.
 */
(function () {
    'use strict';
    document.querySelectorAll('[data-vietqr]').forEach(function (el) {
        var box = el.closest('.gg-vietqr') || el;
        if (typeof window.qrcode !== 'function') {
            box.hidden = true;
            return;
        }
        var qr = window.qrcode(0, 'M');                       // mức sửa lỗi M: đủ cho màn hình điện thoại / ảnh chụp màn hình
        qr.addData(el.getAttribute('data-vietqr'));
        qr.make();
        el.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 3, scalable: true });
    });
})();
