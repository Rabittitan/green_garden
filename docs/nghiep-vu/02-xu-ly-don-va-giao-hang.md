# 2. Xử lý đơn và giao hàng

[← Mục lục luồng nghiệp vụ](README.md)

## Trạng thái đơn

Mọi lần đổi trạng thái đều đi qua một chỗ (`OrderStateWriter`) và ghi một dòng lịch sử (ai, lúc nào, lý do).
Chuyển trạng thái không có trong sơ đồ dưới đây đều bị từ chối.

```mermaid
stateDiagram-v2
    [*] --> ChoThanhToan: đặt VNPay / chuyển khoản
    [*] --> ChoXacNhan: đặt COD hoặc đơn 0đ
    ChoThanhToan --> ChoXacNhan: đã thanh toán
    ChoThanhToan --> DaHuy: khách hủy / quá hạn / nhân viên hủy
    ChoXacNhan --> DaXacNhan: NV bán hàng xác nhận
    ChoXacNhan --> DaHuy: khách hủy / nhân viên hủy
    DaXacNhan --> DangGiao: NV kho quét chậu, giao
    DaXacNhan --> DaHuy: nhân viên hủy
    DangGiao --> HoanThanh: NV kho bấm "Giao thành công"
    DangGiao --> DangHoanVe: giao không thành công
    HoanThanh --> DangHoanVe: khách trả hàng (trong 7 ngày)
    DangHoanVe --> HoanThanh: khách đổi ý, hủy yêu cầu trả
    DangHoanVe --> DaHoanHang: NV kho nhận hàng hoàn
    DaHuy --> [*]
    DaHoanHang --> [*]

    ChoThanhToan: Chờ thanh toán
    ChoXacNhan: Chờ xác nhận
    DaXacNhan: Đã xác nhận
    DangGiao: Đang giao
    HoanThanh: Hoàn thành
    DangHoanVe: Đang hoàn về
    DaHoanHang: Đã hoàn hàng
    DaHuy: Đã hủy
```

## Ai làm bước nào

| Bước | Ai làm | Nhóm quyền | Ghi chú |
|---|---|---|---|
| Xác nhận đơn | NV bán hàng | Đơn hàng | Kiểm tra đơn, liên hệ khách nếu cần |
| Hủy đơn (trước khi giao) | NV bán hàng | Đơn hàng | Bắt buộc ghi lý do |
| Đóng gói + giao | NV kho | Đóng gói & giao hàng | Quét tem từng chậu, nhập đơn vị vận chuyển + mã vận đơn |
| Giao thành công | NV kho | Đóng gói & giao hàng | COD được ghi đã thu; bắt đầu 7 ngày đổi trả |
| Ghi nhận giao không thành công / khách trả hàng | NV bán hàng | Đơn hàng | Bắt buộc ghi lý do |
| Hủy yêu cầu trả hàng (khách đổi ý) | NV bán hàng | Đơn hàng | Đơn về lại Hoàn thành |
| Nhận hàng hoàn | NV kho | Đóng gói & giao hàng | Xem [Trả hàng và hoàn tiền](03-tra-hang-va-hoan-tien.md) |
| Tặng mã cho khách của đơn | NV bán hàng | Đơn hàng | Có hạn mức, xem [Voucher](06-voucher-flash-sale-hang-thanh-vien.md) |
| Xác nhận chuyển khoản, hoàn tiền | Quản trị viên | (chỉ quản trị viên) | |

Trang đơn chỉ hiện nút của nhóm người xem có, và ghi "Bước tiếp theo do NV kho làm" / "do NV bán hàng làm" để không ai chờ nhầm.

**Không cần tải lại trang (01/12):** trang đơn và danh sách đơn của quản trị hỏi máy chủ mỗi 20 giây; khi người khác vừa xác nhận,
giao, hủy hoặc khách vừa thanh toán thì hiện thanh **"Tải lại"** (không tự tải lại vì NV kho có thể đang quét chậu dở). Trang đơn của
khách thì tự tải lại.

## Ai được hủy đơn

| Người hủy | Được hủy khi | Ghi chú |
|---|---|---|
| Khách | Đơn của chính mình, đang **Chờ thanh toán** hoặc **Chờ xác nhận** | Shop đã xác nhận thì khách phải liên hệ shop |
| Nhân viên (Đơn hàng) | Mọi trạng thái **trước Đang giao** | |
| Hệ thống | Chỉ đơn Chờ thanh toán đã **quá hạn giữ hàng** | Tác vụ mỗi phút + khi khách mở đơn |

Hủy đơn thì hệ thống tự: trả hàng về kho (bút toán "Hủy đơn"), trả suất flash sale, trả lượt dùng mã, hủy khoản thu đang chờ,
và nếu khách **đã trả tiền** thì tạo một khoản hoàn **toàn bộ** chờ quản trị viên chuyển. Khách nhận email "Đơn đã hủy".
Chậu chưa rời kệ lúc hủy (đơn chưa quét giao) nên không có chậu nào phải đổi trạng thái.

## Đóng gói: quét tem từng chậu

```mermaid
flowchart TD
    A["Đơn Đã xác nhận<br/>(hiện trong Việc cần làm của NV kho)"] --> B["Mở đơn, khung Đóng gói"]
    B --> C["Quét tem QR từng chậu<br/>máy quét USB hoặc camera điện thoại"]
    C --> D{"Chậu hợp lệ?"}
    D -->|"đúng cây, đang trên kệ,<br/>không bị giữ"| E["Nhận, đếm lên"]
    D -->|"sai cây / đã bán /<br/>đang chờ duyệt phiếu"| F["Báo lỗi, không nhận"]
    E --> G{"Đủ số chậu<br/>mọi dòng?"}
    G -->|chưa| C
    G -->|đủ| H["Nhập đơn vị vận chuyển,<br/>mã vận đơn, bấm Giao"]
    H --> I["Đơn Đang giao, chậu thành Đã bán<br/>email khách: đang giao"]
```

- Nút giao bị khóa tới khi quét đủ. Server kiểm lại lần nữa: đủ số, đúng cây, chậu còn trên kệ, không bị giữ.
- Chậu **bị giữ** (đang nằm trong phiếu báo lỗi hoặc phiếu điều chỉnh nhập chờ duyệt) không giao được.
- Đặt và hủy đơn không đụng tới từng chậu; chậu chỉ rời kệ khi được **quét lúc đóng gói**.
- Máy quét USB hoạt động như bàn phím (gõ mã + Enter). Camera điện thoại cần trang chạy HTTPS.
- NV kho in **hóa đơn bán lẻ** (trang In hóa đơn của đơn) để bỏ kèm hàng. Đây không phải hóa đơn GTGT.

## Ghi chú của khách

Khách thêm / sửa ghi chú cho shop (giờ giao, lời nhắn) khi đơn còn **Chờ thanh toán** hoặc **Chờ xác nhận**.
Sau khi shop xác nhận thì không sửa được nữa (shop đã soạn hàng theo ghi chú cũ). Ghi chú hiện trên trang đơn của nhân viên
và trên hóa đơn.

## Việc tự động liên quan

| Việc | Khi nào |
|---|---|
| Hủy đơn chờ thanh toán quá hạn | Mỗi phút (`orders:expire-unpaid`) |
| Cộng chi tiêu xét hạng, tặng mã theo luật | Mỗi giờ, cho đơn Hoàn thành đã qua 7 ngày đổi trả (`orders:after-return-window`) |
| Email khách ở mỗi mốc | Ngay sau khi trạng thái đổi (sau commit, qua hàng đợi) |
