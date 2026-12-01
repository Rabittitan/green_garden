# 3. Trả hàng và hoàn tiền

[← Mục lục luồng nghiệp vụ](README.md)

## Hai đường vào "Đang hoàn về"

| Tình huống | Đơn đang ở | Ai bấm | Kết quả |
|---|---|---|---|
| **Khách trả hàng** | Hoàn thành, trong **7 ngày** kể từ lúc giao thành công | Khách (trang đơn) hoặc NV bán hàng | Khách nhận email hướng dẫn gửi trả: địa chỉ shop, ghi mã đơn ngoài gói |
| **Giao không thành công** | Đang giao | NV bán hàng | Hàng đang trên đường quay về shop |

Cả hai đều bắt buộc ghi lý do. Khách đổi ý (chỉ với trường hợp khách trả hàng) thì NV bán hàng bấm **"Hủy yêu cầu trả hàng"**,
đơn quay lại Hoàn thành. Hàng giao không thành công thì không có đường lùi: hàng phải được nhận về kho.

## Nhận hàng hoàn (NV kho)

```mermaid
flowchart TD
    A["Đơn Đang hoàn về<br/>(Việc cần làm của NV kho)"] --> B["Hàng về tới kho,<br/>mở đơn, khung Nhận hàng hoàn"]
    B --> C["Quét tem các chậu HỎNG<br/>(chậu tốt không cần quét)"]
    C --> D["Bấm Xác nhận đã nhận hàng hoàn"]
    D --> E["Chậu tốt: về kệ<br/>(bút toán Hàng hoàn về)"]
    D --> F["Chậu hỏng: tự lập phiếu báo lỗi<br/>loại Hỏng khi vận chuyển, chậu bị giữ"]
    D --> G["COD chưa thu: hủy khoản thu"]
    D --> H["Đã thu tiền: tạo khoản hoàn<br/>ĐỀ XUẤT = toàn bộ số còn hoàn được"]
    F --> I{"Quản trị viên duyệt phiếu lỗi"}
    I -->|duyệt| J["Xuất hủy chậu hỏng"]
    I -->|từ chối| K["Chậu về kệ, bán tiếp"]
    H --> L["Quản trị viên chuyển tiền,<br/>sửa số tiền nếu trừ phí, bấm Đã hoàn"]
```

- Mỗi dòng phải khai đủ: số tốt + số hỏng = số đã bán. Hệ thống tự tính số hỏng theo số tem đã quét.
- **NV kho không nhập tiền** (từ 01/12). Khung nhận hàng chỉ có ô ghi chú cho quản trị viên
  (ví dụ "hộp móp", "khách đổi ý", "cây héo do khách để lâu"). Ghi chú này đi kèm khoản hoàn.
- Đơn giao trước khi shop có mã từng chậu: hệ thống phát mã mới cho các chậu nhận về.
- **Quản trị viên không tự nhận hàng hoàn có chậu hỏng.** Phiếu báo lỗi tự sinh đứng tên người nhận, và người duyệt phải khác
  người lập; shop chỉ có một quản trị viên nên để NV kho nhận. Hàng hoàn không có chậu hỏng thì quản trị viên vẫn nhận được.
- Chậu hỏng nằm ngoài tồn bán được trong lúc chờ duyệt (không ai bán nhầm), nhưng chưa bị xuất hủy.

## Hoàn tiền: hệ thống đề xuất, quản trị viên chốt

```mermaid
sequenceDiagram
    actor K as NV kho
    participant S as Hệ thống
    actor Q as Quản trị viên
    actor C as Khách
    K->>S: Nhận hàng hoàn (đếm chậu tốt / hỏng, ghi chú)
    S->>S: Tạo khoản hoàn "chờ chuyển" = toàn bộ số còn hoàn được
    S-->>Q: Hiện trong Việc cần làm: "Hoàn tiền chờ chuyển cho khách"
    Q->>S: Mở đơn: thấy số chậu tốt / hỏng, ghi chú kho
    Q->>C: Chuyển tiền (ngân hàng / cổng)
    Q->>S: Nhập số tiền thực chuyển + mã giao dịch, bấm "Đã hoàn"
    S->>S: Ghi "Đề xuất X, chốt Y", tính lại tiền của đơn
    S-->>C: Email "đã hoàn tiền"
```

- Số tiền chốt được sửa trong khoảng 1đ tới số còn hoàn được của đơn (tính cả khoản đang chốt).
  Ví dụ khách đổi ý, shop trừ phí ship: đề xuất 500.000đ, chốt 470.000đ; đơn còn 30.000đ có thể hoàn sau nếu cần.
- Đơn đã được cộng vào chi tiêu xét hạng thì chi tiêu của khách được tính lại ngay sau khi hoàn.

## Các trường hợp hoàn tiền khác

| Tình huống | Ai tạo khoản hoàn | Số tiền đề xuất |
|---|---|---|
| Hủy đơn đã trả tiền (khách / nhân viên / hệ thống) | Tự động | Toàn bộ số đã trả |
| Tiền VNPay / chuyển khoản đến **sau** khi đơn đã hủy | Tự động, email khách ngay | Đúng số tiền vừa nhận |
| Hoàn một phần không trả hàng (ví dụ cây chết sau khi nhận) | Quản trị viên, nút "Tạo hoàn tiền" trên trang đơn, ghi lý do | Quản trị viên nhập |
| Nhận hàng hoàn | Tự động khi NV kho nhận | Toàn bộ số còn hoàn được |

Trong lúc đơn **Đang hoàn về** thì không tạo hoàn tiền tay được: hàng chưa về, chưa kiểm được tình trạng, dễ hoàn trùng.
Hoàn tiền được làm ở bước nhận hàng hoàn.

## Tiền của đơn luôn được suy ra

Bảng `payments` giữ cả khoản thu và khoản hoàn. Các con số trên đơn (đã thu, đã hoàn, trạng thái thanh toán:
chưa thanh toán / đã thanh toán / chờ hoàn tiền / hoàn một phần / đã hoàn tiền) luôn được tính lại từ bảng này, không ai sửa tay.
Mỗi đơn có tối đa một khoản thu thành công (ràng buộc ở tầng DB).
