# 8. Việc cần làm, tìm nhanh, thông báo, email, tác vụ nền

[← Mục lục luồng nghiệp vụ](README.md)

## Trang "Việc cần làm" (01/12)

Menu quản trị có mục **Việc cần làm** kèm số việc đang chờ. Nhân viên đăng nhập là vào thẳng trang này; quản trị viên vào trang
Thống kê, đầu trang có dải **"Chờ bạn duyệt"** khi có việc chờ duyệt. Mỗi việc ghi số lượng, cách xử lý, link mở đúng danh sách
cần làm và vài dòng đầu (cũ nhất / gấp nhất trước). Trang chỉ đọc, số liệu là lúc mở trang.

Mỗi người chỉ thấy việc thuộc **nhóm quyền** của mình. Số trên menu của nhân viên đếm mọi việc cần làm của họ; của quản trị viên chỉ
đếm khu "Chờ quản trị viên duyệt". Việc đánh dấu *theo dõi* không cộng vào số trên menu. Việc làm một lần cho cả lô
("Chậu trong kho chưa in tem", "Cây dưới ngưỡng chưa có yêu cầu nhập") chỉ tính **1** trên menu, dù thẻ ghi 468 chậu hay 5 cây.

| Khu | Việc | Hiện cho |
|---|---|---|
| **Chờ quản trị viên duyệt** | Chuyển khoản chờ xác nhận (tô đỏ đơn còn dưới 3 giờ là tự hủy) | Quản trị viên |
| | Hoàn tiền chờ chuyển cho khách | Quản trị viên |
| | Yêu cầu nhập chờ duyệt | Quản trị viên |
| | Phiếu nhập lẻ cũ chờ bạn nhập kho (chỉ phiếu lập trước 02/12) | Quản trị viên |
| | Phiếu kiểm kê chờ chốt | Quản trị viên |
| | Phiếu báo lỗi chờ duyệt | Quản trị viên |
| | Điều chỉnh nhập / trả NCC chờ duyệt | Quản trị viên |
| | Flash sale chờ duyệt | Quản trị viên |
| | Việc đã giao, nhân viên chưa xong *(theo dõi)* | Quản trị viên |
| **Việc quản trị viên giao cho bạn** | Việc được giao chưa xong (tô đỏ việc quá hạn) | Mỗi nhân viên, chỉ việc của chính họ |
| **Đơn hàng: bán hàng** | Đơn chờ xác nhận | Nhóm Đơn hàng |
| | Khách yêu cầu trả hàng | Nhóm Đơn hàng |
| **Đơn hàng: kho** | Đơn chờ đóng gói & giao | Nhóm Đóng gói |
| | Hàng hoàn chờ nhận về kho | Nhóm Đóng gói |
| | Đơn đang giao *(theo dõi)* | Nhóm Đóng gói |
| **Kho** | Phiếu kiểm kê đang quét | Nhóm Kho (không hiện cho quản trị viên) |
| | Chậu trong kho chưa in tem | Nhóm Kho |
| | Cây dưới ngưỡng tồn *(theo dõi)* | Nhóm Kho |
| **Nhập hàng** | Cây dưới ngưỡng chưa có yêu cầu nhập | Nhóm Nhập hàng (không hiện cho quản trị viên) |
| | Yêu cầu nhập nháp chưa gửi duyệt | Nhóm Nhập hàng (không hiện cho quản trị viên) |
| | Yêu cầu đã duyệt, chưa đặt NCC | Nhóm Nhập hàng |
| | Phiếu nhập nháp chưa nhập kho | Nhóm Nhập hàng |
| | Đã đặt NCC, chờ hàng về *(theo dõi)* | Nhóm Nhập hàng |
| **Đánh giá & hỏi đáp** | Câu hỏi chưa trả lời | Nhóm Đánh giá & hỏi đáp |
| | Đánh giá chờ duyệt lại | Nhóm Đánh giá & hỏi đáp |
| | Đánh giá 1–2 sao chưa phản hồi | Nhóm Đánh giá & hỏi đáp |
| **Flash sale** | Flash sale nháp / bị từ chối | Nhóm Flash sale (không hiện cho quản trị viên) |

Quản trị viên thấy cả các khu của nhân viên để theo dõi, trừ những việc chỉ người lập chứng từ làm được (quản trị viên không lập
các chứng từ đó). Trang và menu dùng chung một lần đếm (một câu SQL cho mọi việc), số câu SQL không tăng theo dữ liệu.

## Giao việc và thông báo cho nhân viên (01/12)

```mermaid
sequenceDiagram
    actor Q as Quản trị viên
    participant S as Hệ thống
    actor N as Nhân viên
    Q->>S: Giao việc: người nhận, loại việc, nội dung, hạn chót
    S->>S: Chọn người nhận đang làm việc và có quyền làm loại việc đó
    S-->>N: Chuông tăng số + thông báo nổi (trong khoảng 30 giây, không cần tải lại)
    N->>S: Bấm "Mở để làm" (đã xem, tới đúng trang cần làm)
    N->>S: Làm xong, bấm "Đã xong"
    S-->>Q: Trang Giao việc: ai đã xem, ai đã xong, lúc nào
```

- **Giao việc** (Quản trị → Giao việc, chỉ quản trị viên): giao cho một nhân viên, cả NV kho, cả NV bán hàng hoặc tất cả. Loại việc:
  kiểm kê, flash sale, nhập hàng, phiếu nhập kho, hàng lỗi, điều chỉnh nhập / trả NCC, cây cảnh, đơn hàng, khác. Gửi cho cả nhóm thì chỉ
  người có quyền làm loại việc đó nhận (vd việc kiểm kê không gửi cho NV bán hàng); giao cho một người không có quyền thì bị báo lỗi.
- **Báo tự động** cho người lập chứng từ khi quản trị viên quyết định: yêu cầu nhập được duyệt / bị từ chối, flash sale được duyệt /
  bị từ chối / bị hủy, phiếu báo lỗi và phiếu điều chỉnh nhập được duyệt / bị từ chối, phiếu kiểm kê được chốt, phiếu nhập lẻ được nhập kho.
  Thông báo được ghi sau khi việc duyệt đã lưu xong; ghi thông báo lỗi cũng không làm hỏng việc duyệt.
- **Nhân viên thấy**: chuông trên đầu trang quản trị (số chưa xem), thông báo nổi cho thông báo mới (mỗi thông báo hiện một lần), trang
  Thông báo (lọc chưa xem / việc chưa xong, ô tìm) và mục "Việc quản trị viên giao cho bạn" trong trang Việc cần làm.
- Mỗi người chỉ đánh dấu đã xem / đã xong thông báo của chính mình.

## Ô tìm nhanh trên đầu trang (01/12)

Thanh trên cùng của **mọi** trang quản trị (kể cả Việc cần làm; trên điện thoại là dòng thứ hai của thanh đầu) có một ô tìm.
Gõ từ 2 ký tự là hiện gợi ý theo nhóm (tối đa 4 dòng mỗi nhóm); bấm gợi ý để mở, **Enter** để ra trang kết quả đầy đủ (tối đa 20 dòng
mỗi nhóm, nhiều hơn thì có link "Xem tất cả trong danh sách" mở danh sách đã lọc sẵn từ khóa). Máy quét tem gõ mã + Enter nên quét
vào ô này là ra ngay chậu đó.

| Nhóm | Tìm theo | Bấm vào mở | Ai thấy |
|---|---|---|---|
| Đơn hàng | Mã đơn, tên người nhận, số điện thoại (gõ có dấu cách, dấu chấm, +84 đều khớp) | Trang đơn | Nhóm Đơn hàng hoặc Đóng gói |
| Cây cảnh | Tên, SKU | Sổ kho của cây (nhóm Kho, thấy tồn) hoặc trang sửa cây (chỉ nhóm Cây cảnh, thấy giá) | Nhóm Cây cảnh hoặc Kho |
| Mã chậu | Mã trên tem, đủ 8 ký tự (chữ thường, có gạch đều được) | Tra cứu chậu | Nhóm Kho |
| Yêu cầu nhập, phiếu nhập kho, điều chỉnh nhập / trả NCC | Mã phiếu (YCN-, PN-, DC-) | Trang phiếu | Nhóm Nhập hàng |
| Phiếu kiểm kê, phiếu báo lỗi | Mã phiếu (KK-, BL-) | Trang phiếu | Nhóm Kho |

- Quản trị viên thấy mọi nhóm. Nhân viên chỉ thấy nhóm mà nhóm quyền của mình mở được trang đích; không có nhóm nào thì ô tìm không hiện.
  Chữ mờ trong ô cho biết người đó tìm được gì (NV bán hàng: "Tìm đơn, SĐT, cây…").
- Nhóm có kết quả **khớp đúng mã** (mã đơn, SKU, mã chậu, mã phiếu) đứng đầu, kèm nhãn "Khớp đúng mã".
- Chỉ đọc; số câu SQL cố định (tối đa 4 cho mọi nhóm), không tăng theo dữ liệu.

## Email tự động

Mọi email gửi **sau khi dữ liệu đã lưu chắc chắn** và đi qua hàng đợi; gửi lỗi (SMTP...) chỉ ghi log, không làm hỏng thao tác.

### Gửi khách

| Email | Khi nào |
|---|---|
| Đặt hàng thành công (chi tiết đơn) | Vừa đặt đơn |
| Đã nhận thanh toán | VNPay báo thành công, hoặc quản trị viên xác nhận chuyển khoản |
| Đơn đã hủy | Khách / nhân viên / hệ thống hủy |
| Đơn đang giao | NV kho giao cho đơn vị vận chuyển |
| Giao thành công | NV kho bấm "Giao thành công" (mốc bắt đầu 7 ngày đổi trả) |
| Hướng dẫn trả hàng | Đơn đã giao chuyển sang Đang hoàn về |
| Đã hoàn tiền | Quản trị viên bấm "Đã hoàn" |
| Tiền đến sau khi đơn đã hủy | Tiền VNPay / chuyển khoản về sau khi đơn bị hủy: shop sẽ hoàn |
| Lên hạng | Chi tiêu trọn đời vượt mốc hạng mới |
| Được tặng mã | Luật tặng tự động, hoặc nhân viên / quản trị viên tặng tay |
| Đổi mật khẩu, đổi email (gửi cả email cũ) | Khách tự đổi trong hồ sơ |

### Gửi nhân viên / quản trị viên

| Email | Gửi ai | Khi nào |
|---|---|---|
| Đơn chuyển khoản mới chờ xác nhận | Quản trị viên đang hoạt động | Ngay khi khách đặt đơn chuyển khoản |
| [Nhắc] Đơn sắp tự hủy, chưa xác nhận chuyển khoản | Quản trị viên đang hoạt động | Còn khoảng 3 giờ trước giờ tự hủy, 1 lần mỗi đơn |
| Hàng sắp hết | Quản trị viên + nhân viên nhóm Nhập hàng | 07:47 mỗi sáng, chỉ khi có cây dưới ngưỡng |
| [Cần xử lý] Đối soát phát hiện lệch | Quản trị viên đang hoạt động | Khi đối soát đêm (02:17) có mục lệch |

## Tác vụ chạy nền

Máy chủ cần cron chạy `php artisan schedule:run` mỗi phút và một tiến trình `php artisan queue:work` (gửi email).
Xem [sổ tay vận hành](../H7-van-hanh.md).

| Lệnh | Lịch | Làm gì |
|---|---|---|
| `orders:expire-unpaid` | Mỗi phút | Hủy đơn chờ thanh toán quá hạn (+2 phút dự phòng IPN chậm), trả hàng về kho |
| `orders:remind-bank-transfers` | 15 phút / lần | Nhắc quản trị viên đơn chuyển khoản sắp tự hủy |
| `orders:after-return-window` | Mỗi giờ | Đơn đã qua 7 ngày đổi trả: cộng chi tiêu xét hạng (tự lên hạng) rồi tặng mã theo luật |
| `inventory:low-stock-digest` | 07:47 giờ VN | Email hàng sắp hết |
| `shop:reconcile` | 02:17 giờ VN | Đối soát 10 bất biến dữ liệu, lệch thì email quản trị viên |
| `payments:prune-webhook-logs` | 03:23 giờ VN | Xóa nhật ký IPN cũ hơn 180 ngày |
| `queue:prune-failed --hours=720` | 03:41 giờ VN | Dọn email gửi lỗi cũ hơn 30 ngày |

## Đối soát dữ liệu (`shop:reconcile`)

Mười kiểm tra, chạy mỗi đêm và chạy được bằng tay bất cứ lúc nào (lệch thì thoát mã 1):

1. Tồn kho khớp sổ kho
2. Giảm giá từng dòng khớp tổng đơn
3. Tiền đã thu / đã hoàn trên đơn khớp bảng thanh toán
4. Lượt dùng mã khớp số đơn đã dùng
5. Điểm đánh giá của cây khớp các đánh giá đang hiện
6. Lượt "hữu ích" khớp
7. Không có đơn chờ thanh toán quá hạn hơn 10 phút (tác vụ hủy có chạy)
8. Chi tiêu xét hạng của khách khớp các đơn đã chốt
9. Suất flash sale đã bán khớp các dòng đơn chưa hủy
10. Số chậu trên kệ khớp tồn + hàng đã đặt chưa giao

Khi có lệch: **không sửa tay trong DB**; làm theo mục "Khi đối soát báo lệch" trong [sổ tay vận hành](../H7-van-hanh.md).
