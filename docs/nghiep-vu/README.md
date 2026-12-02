# Luồng nghiệp vụ GreenGarden Shop

Bộ tài liệu này mô tả **shop vận hành thế nào**: ai làm bước nào, hệ thống tự làm gì, tiền và hàng đi đâu.
Đây là tài liệu nghiệp vụ, viết cho chủ shop, nhân viên và người mới vào dự án. Phần "vì sao thiết kế như vậy"
nằm ở [ADR](../adr/README.md). Hướng dẫn thao tác từng vai trò nằm ở [sổ tay](../so-tay/).

Cập nhật: 01/12/2026 (đợt 2: quyền cây cảnh, giao việc + thông báo, đơn tự cập nhật, voucher thu gọn, lọc thống kê), khớp với `main`.

## Bốn vai trò

| Vai trò | Giá trị trong DB | Làm gì | Trang đầu sau đăng nhập |
|---|---|---|---|
| **Khách hàng** | `customer` | Mua cây, thanh toán, theo dõi đơn, trả hàng trong 7 ngày, đánh giá, hỏi đáp, dùng voucher | Trang chủ cửa hàng |
| **NV bán hàng** | `staff` | Xác nhận đơn, hủy đơn, ghi nhận khách trả hàng, tặng mã cho khách (có hạn mức), sửa thông tin mô tả cây (không thêm / xóa cây, không đổi giá, phí ship), đánh giá & hỏi đáp, tin tức, slide, flash sale | **Việc cần làm** |
| **NV kho** | `warehouse` | Đóng gói (quét tem từng chậu), giao, báo giao xong, nhận hàng hoàn, phiếu báo lỗi, kiểm kê, in tem, yêu cầu nhập, phiếu nhập, điều chỉnh nhập / trả NCC | **Việc cần làm** |
| **Quản trị viên** | `admin` | Mọi quyền. Riêng các việc về **tiền và chính sách** thì chỉ quản trị viên làm: xác nhận chuyển khoản, hoàn tiền, duyệt chứng từ, mã giảm giá, hạng, khách hàng, nhân viên, phí vận chuyển, ngưỡng tồn, thêm / xóa cây và giá bán, phí ship của cây, **giao việc** cho nhân viên | Thống kê (có khung "Chờ bạn duyệt") |

Mỗi nhân viên chỉ có các **nhóm quyền** thuộc vai trò của mình. Quản trị viên có thể bỏ bớt nhóm khi tạo hoặc sửa nhân viên
(Quản trị → Nhân viên):

| Nhóm quyền | NV bán hàng | NV kho |
|---|:-:|:-:|
| Thống kê | ✓ | |
| Đơn hàng (xác nhận, hủy, khách trả hàng, tặng mã) | ✓ | |
| Đóng gói & giao hàng (quét chậu, đã giao, nhận hàng hoàn) | | ✓ |
| Cây cảnh (chỉ sửa thông tin mô tả) | ✓ | |
| Kho (tồn, tra cứu chậu, phiếu báo lỗi, kiểm kê) | | ✓ |
| Nhập hàng (yêu cầu nhập, phiếu nhập, nhà cung cấp, điều chỉnh nhập) | | ✓ |
| Đánh giá & hỏi đáp | ✓ | |
| Tin tức & slide trang chủ | ✓ | |
| Flash sale (tạo, gửi duyệt) | ✓ | |

Danh sách đơn, chi tiết đơn và hóa đơn mở được với nhóm Đơn hàng **hoặc** Đóng gói. Trang đơn chỉ hiện các nút
thuộc nhóm của người xem, và ghi rõ bước tiếp theo do ai làm.

## Năm nguyên tắc xuyên suốt

1. **Nhân viên lập, quản trị viên duyệt.** Shop có đúng một quản trị viên (chủ shop). Mọi luật "người duyệt phải khác người
   lập" đều được thỏa bằng cách nhân viên lập chứng từ, quản trị viên chỉ duyệt. Quản trị viên không tự lập: phiếu kiểm kê,
   phiếu báo lỗi, phiếu điều chỉnh nhập, yêu cầu nhập, flash sale (phiếu nhập lẻ đã bỏ từ 02/12). Quản trị viên cũng không tự nhận hàng hoàn
   có chậu hỏng, vì phiếu báo lỗi tự sinh sẽ đứng tên người nhận.
2. **Người làm hàng không quyết tiền.** NV kho đếm chậu; số tiền hoàn do hệ thống đề xuất (toàn bộ số khách đã trả) và quản trị viên
   chốt khi chuyển. NV bán hàng tặng mã trong hạn mức; quản trị viên tặng không giới hạn.
3. **Kho là sổ cái, mỗi chậu có mã.** Mọi thay đổi tồn kho là một dòng chỉ ghi thêm trong sổ kho, gắn với chứng từ gốc. Mỗi chậu
   có mã 8 ký tự in trên tem QR. Muốn sửa tồn thì kiểm kê; không bao giờ sửa tay con số tồn.
4. **Một cửa cho mỗi việc.** Chậu chỉ rời kho qua một trong các cửa: quét giao hàng, phiếu báo lỗi được duyệt, kiểm kê,
   phiếu điều chỉnh nhập được duyệt. Hàng hoàn bị hỏng cũng đi qua phiếu báo lỗi, không xuất hủy thẳng.
5. **Hệ thống nhắc việc, không để quên.** Trang **Việc cần làm** gom việc đang chờ theo vai trò. Quản trị viên **giao việc** cho nhân viên
   (kiểm kê, tạo flash sale...), nhân viên thấy **chuông + thông báo nổi** ngay trên màn hình và bấm "Đã xong"; chứng từ của nhân viên
   được duyệt / từ chối thì họ được báo tự động. Email tự động báo quản trị viên khi có đơn chuyển khoản, nhắc trước giờ tự hủy,
   nhắc hàng sắp hết, báo khi đối soát phát hiện lệch. Trang đơn hàng tự cập nhật khi đơn đổi trạng thái, không cần tải lại.

## Bản đồ các luồng

```mermaid
flowchart LR
    subgraph Ban["Bán hàng"]
        A["Khách đặt hàng<br/>+ voucher"] --> B["Thanh toán<br/>COD / VNPay / chuyển khoản"]
        B --> C["NV bán hàng<br/>xác nhận đơn"]
        C --> D["NV kho đóng gói<br/>quét tem từng chậu"]
        D --> E["Giao hàng"]
        E --> F["Hoàn thành"]
        F -- "trong 7 ngày" --> G["Khách trả hàng"]
        E -- "giao thất bại" --> G
        G --> H["NV kho nhận hàng hoàn"]
        H --> I["Quản trị viên<br/>chốt hoàn tiền"]
    end
    subgraph Kho["Kho và nhập hàng"]
        J["Yêu cầu nhập<br/>NV kho lập"] --> K["Quản trị viên duyệt"]
        K --> L["Đặt hàng NCC"] --> M["Phiếu nhập<br/>phát mã chậu, in tem"]
        M --> N["Chậu trên kệ"]
        N --> D
        N --> O["Phiếu báo lỗi / kiểm kê<br/>quản trị viên duyệt, chốt"]
        M --> P["Điều chỉnh nhập / trả NCC<br/>quản trị viên duyệt"]
    end
    H -- "chậu tốt" --> N
    H -- "chậu hỏng" --> O
    F -- "sau 7 ngày" --> Q["Cộng chi tiêu<br/>lên hạng, tặng mã"]
```

## Mục lục

| # | Luồng | Nội dung chính |
|---|---|---|
| 1 | [Đặt hàng và thanh toán](01-dat-hang-va-thanh-toan.md) | Giỏ hàng, báo giá, phí ship theo vùng, voucher tự chọn mã tốt nhất, COD / VNPay / chuyển khoản (có mã QR VietQR), giữ hàng, tự hủy |
| 2 | [Xử lý đơn và giao hàng](02-xu-ly-don-va-giao-hang.md) | Trạng thái đơn, ai làm bước nào, quét tem khi đóng gói, hủy đơn |
| 3 | [Trả hàng và hoàn tiền](03-tra-hang-va-hoan-tien.md) | Khách trả hàng, giao thất bại, nhận hàng hoàn, đề xuất và chốt hoàn tiền, tiền đến sau khi đơn đã hủy |
| 4 | [Kho, từng chậu, kiểm kê, hàng lỗi](04-kho-tung-chau-kiem-ke-hang-loi.md) | Sổ kho, mã chậu, tem QR, chậu bị giữ, phiếu báo lỗi, kiểm kê, ngưỡng tồn |
| 5 | [Nhập hàng và nhà cung cấp](05-nhap-hang-va-nha-cung-cap.md) | Yêu cầu nhập (có giá nhập), đặt NCC, phiếu nhập bằng mã yêu cầu (không nhập lẻ, không ô giá), hàng lỗi của phiếu: trả NCC hoặc báo hủy |
| 6 | [Voucher, flash sale, hạng thành viên](06-voucher-flash-sale-hang-thanh-vien.md) | Mã giảm giá, ví mã, tặng mã, luật tặng, flash sale, hạng và chi tiêu trọn đời |
| 7 | [Đánh giá, hỏi đáp, nội dung](07-danh-gia-hoi-dap-noi-dung.md) | Đánh giá, hỏi đáp, tin tức, slide trang chủ, kênh liên hệ |
| 8 | [Việc cần làm, tìm nhanh, thông báo, email, tác vụ nền](08-viec-can-lam-email-tac-vu-nen.md) | Trang Việc cần làm theo vai trò, ô tìm nhanh trên đầu trang (theo quyền), giao việc + chuông thông báo, mọi email tự động, lịch chạy nền, đối soát |

## Nơi đổi chính sách

Tham số nghiệp vụ nằm trong `config/shop.php`: phí ship mặc định, thời gian giữ hàng, hạn đổi trả, hạn mức tặng mã của nhân viên,
ngưỡng kiểm kê, ngưỡng tồn mặc định, giờ nhắc chuyển khoản... Đổi ở đó, không sửa code. Phí ship theo vùng, hạng thành viên,
mã giảm giá và luật tặng mã thì quản trị viên đổi ngay trên trang quản trị.
