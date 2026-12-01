/*
 * Lọc nhanh dòng của một bảng dài theo chữ đang gõ (rà soát kho 01/12): <input data-table-filter="#id-bang"> lọc các <tbody tr>
 * của bảng theo nội dung chữ (không phân biệt hoa thường, gõ không dấu vẫn khớp). Chỉ ẩn dòng trên màn hình: ô nhập của dòng bị ẩn
 * vẫn được gửi đi, nên lọc không làm mất số đã nhập. Enter trong ô lọc không gửi form.
 */
(function () {
    function norm(s) { return (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd'); }
    document.querySelectorAll('input[data-table-filter]').forEach(function (input) {
        var table = document.querySelector(input.dataset.tableFilter);
        if (!table) return;
        var rows = Array.prototype.slice.call(table.querySelectorAll('tbody > tr'));
        var text = rows.map(function (r) { return norm(r.textContent); });
        var out = input.dataset.tableFilterCount ? document.querySelector(input.dataset.tableFilterCount) : null;
        input.addEventListener('input', function () {
            var q = norm(input.value.trim()), shown = 0;
            rows.forEach(function (r, i) { var ok = q === '' || text[i].indexOf(q) !== -1; r.hidden = !ok; if (ok) shown++; });
            if (out) out.textContent = q === '' ? '' : shown + ' / ' + rows.length + ' dòng';
        });
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    });
})();
