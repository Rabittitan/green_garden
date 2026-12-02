/*
 * Ô gõ / quét mã chứng từ (02/12): <form data-code-autofill> có một ô <input list="..."> trỏ tới <datalist> các mã đang mở.
 * Khi giá trị gõ (bỏ khoảng trắng đầu cuối, không phân biệt hoa thường) trùng đúng một mã trong danh sách thì tự gửi form:
 * trang mở ra với thông tin của chứng từ đó (vd "Lập phiếu nhập": gõ mã yêu cầu nhập -> tự điền NCC và các cây còn phải nhận).
 * Máy quét USB gõ mã rồi Enter: form gửi như bình thường. Không có JS: bấm nút / Enter vẫn gửi được.
 */
(function () {
    'use strict';
    document.querySelectorAll('form[data-code-autofill]').forEach(function (form) {
        var input = form.querySelector('input[list]');
        if (!input || !input.list) {
            return;
        }
        var codes = Array.prototype.map.call(input.list.options, function (o) { return o.value.trim().toUpperCase(); });
        var initial = input.value.trim().toUpperCase();          // mã đang mở: gõ lại đúng mã này thì không gửi lại
        var sent = false;
        var check = function () {
            var v = input.value.trim().toUpperCase();
            if (sent || v === '' || v === initial || codes.indexOf(v) === -1) {
                return;
            }
            sent = true;
            input.value = v;
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                form.submit();
            }
        };
        input.addEventListener('input', check);
        input.addEventListener('change', check);
    });
})();
