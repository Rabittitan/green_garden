# 4. Kho, từng chậu, kiểm kê, hàng lỗi

[← Mục lục luồng nghiệp vụ](README.md)

## Sổ kho: tồn là tổng các bút toán

Mọi thay đổi tồn là một dòng **chỉ ghi thêm** trong sổ kho (`stock_movements`), gắn với chứng từ gốc. Con số tồn trên trang
chỉ là bộ nhớ đệm của tổng sổ; không ai được sửa tay. Muốn sửa tồn sai thì **kiểm kê**.

| Bút toán | Dấu | Sinh ra từ |
|---|:-:|---|
| Tồn đầu kỳ | + | Quản trị viên tạo cây có tồn ban đầu (bắt buộc giá vốn > 0) |
| Nhập hàng | + | Phiếu nhập được nhập kho |
| Bán hàng | − | Khách đặt đơn |
| Hủy đơn | + | Đơn bị hủy trước khi giao |
| Hàng hoàn về | + | NV kho nhận hàng hoàn |
| Hư hỏng | − | Phiếu báo lỗi được duyệt |
| Kiểm kê | + / − | Quản trị viên chốt phiếu kiểm kê |
| Trả nhà cung cấp | − | Phiếu điều chỉnh nhập được duyệt |
| Bớt nhập thừa | − | Phiếu điều chỉnh nhập được duyệt |

Trang **Kho** liệt kê tồn bán được từng cây, lọc theo tên / SKU (gõ có gợi ý), danh mục, tình trạng (hết hàng / dưới ngưỡng /
còn hàng), đang bán hay ngừng bán. Bấm một cây để xem sổ kho của cây đó.

## Mỗi chậu có mã riêng

- Mỗi chậu có một mã 8 ký tự (hiện dạng `ABCD-1234`), in thành **tem QR** 50×30 mm cho máy in tem nhiệt.
- Mã được phát khi nhập kho (phiếu nhập, tồn đầu kỳ) và khi nhận về hàng hoàn của đơn cũ chưa có mã.
- Sau khi in và dán tem, NV kho bấm **"Đã in xong"** trên trang in tem. Phiếu nhập, trang Kho và trang chậu nhắc
  chậu nào chưa in tem; trang Việc cần làm có mục "Chậu trong kho chưa in tem" mở thẳng trang in mọi chậu còn thiếu tem.
- **Tra cứu chậu**: quét / gõ mã để xem chậu thuộc cây nào, phiếu nhập nào, nhà cung cấp nào, đã đi qua những đâu.

```mermaid
stateDiagram-v2
    [*] --> TrenKe: nhập kho / tồn đầu kỳ
    TrenKe --> DaBan: quét khi đóng gói
    DaBan --> TrenKe: hàng hoàn tốt
    DaBan --> DaHuy: hàng hoàn hỏng, phiếu lỗi duyệt
    TrenKe --> DaHuy: phiếu báo lỗi duyệt
    TrenKe --> ThatLac: kiểm kê không thấy
    ThatLac --> TrenKe: kiểm kê tìm lại
    TrenKe --> TraNCC: điều chỉnh nhập (trả NCC)
    TrenKe --> HuyMa: điều chỉnh nhập (ghi thừa)

    TrenKe: Trên kệ
    DaBan: Đã bán
    DaHuy: Hư hỏng
    ThatLac: Thất lạc
    TraNCC: Đã trả NCC
    HuyMa: Hủy mã
```

**Bất biến được đối soát mỗi đêm:** số chậu "Trên kệ" = tồn bán được + số lượng của các đơn Chờ thanh toán / Chờ xác nhận /
Đã xác nhận (hàng đã bán nhưng chưa quét giao vẫn nằm trên kệ).

### Chậu bị giữ

Chậu đang nằm trong một **phiếu báo lỗi** hoặc **phiếu điều chỉnh nhập** chờ duyệt thì bị giữ: không quét giao được, không được
chọn tự động, kiểm kê không quét và không tính là thất lạc, phiếu khác không lấy được. Máy quét và trang chậu báo rõ chậu đang bị
giữ bởi phiếu nào.

## Phiếu báo lỗi (hàng chết, dập, sâu bệnh...)

```mermaid
flowchart LR
    A["NV kho quét tem<br/>chậu lỗi"] --> B["Chọn loại lỗi, ghi chú,<br/>tối đa 3 ảnh"]
    B --> C["Gửi phiếu<br/>(chậu bị giữ)"]
    C --> D{"Quản trị viên<br/>(khác người lập)"}
    D -->|duyệt| E["Mỗi chậu: bút toán Hư hỏng −1<br/>chậu thành Hư hỏng"]
    D -->|từ chối| F["Chậu được thả, về kệ"]
```

- Loại lỗi: cây chết / héo · dập, gãy cành, vỡ chậu · sâu bệnh, nấm · nhà cung cấp giao lỗi · hỏng khi vận chuyển · khác.
- **Hàng nhà cung cấp giao lỗi** (02/12): gõ / quét mã phiếu nhập ở đầu trang Lập phiếu báo lỗi (hoặc bấm "Báo lỗi hàng của phiếu này"
  trên trang phiếu nhập) để mở danh sách chậu của phiếu đó, rồi bấm vào mã các chậu lỗi; loại lỗi đặt sẵn "Nhà cung cấp giao lỗi".
  Quét tem một chậu của phiếu cũng tự tích chậu đó. Phiếu báo lỗi là **xuất hủy, shop chịu**; muốn NCC nhận lại / hoàn tiền thì lập
  phiếu "Điều chỉnh nhập / trả NCC" ([luồng 5](05-nhap-hang-va-nha-cung-cap.md)), trang có link sẵn.
- Phiếu từ hàng hoàn hỏng được hệ thống **tự lập** (loại "Hỏng khi vận chuyển") khi NV kho nhận hàng hoàn.
- Người duyệt phải khác người lập (ràng buộc ở tầng DB). Quản trị viên không tự lập phiếu báo lỗi.
- **Báo cáo hàng lỗi** (nhóm Thống kê hoặc Kho): tổng số chậu và giá trị thiệt hại theo loại lỗi, theo cây,
  theo nhà cung cấp của phiếu nhập đã đưa chậu vào kho.

## Kiểm kê bằng quét tem

```mermaid
sequenceDiagram
    actor K as NV kho
    participant S as Hệ thống
    actor Q as Quản trị viên
    K->>S: Lập phiếu kiểm kê (cả kho hoặc một danh mục)
    S->>S: Chụp số tồn trên sổ + mốc sự kiện chậu
    loop Từng kệ
        K->>S: Quét tem từng chậu thấy được
    end
    K->>S: Ghi chú chênh lệch (nếu có)
    K-->>Q: Báo đã quét xong (phiếu hiện trong "Chờ quản trị viên duyệt")
    Q->>S: Xem chênh lệch, bấm "Chốt phiếu"
    S->>S: Chậu trên kệ không quét, không có sự kiện sau mốc → Thất lạc (−n)
    S->>S: Chậu Thất lạc được quét lại → về kệ (+n)
```

- **NV kho** lập phiếu, quét, ghi chú, hủy phiếu. **Chỉ quản trị viên chốt.** Cảnh báo về việc chốt (thất lạc lớn, thiếu hàng do đơn giữ chậu)
  hiện cho quản trị viên; NV kho chỉ thấy cảnh báo thiếu hàng khi đã bắt đầu quét. Bảng phiếu có ô lọc nhanh theo tên / SKU cây.
- Chậu nhập / giao / hoàn **trong lúc đang kiểm** không bao giờ bị tính là thất lạc.
- Phiếu bao gồm cả cây ngừng bán / đã xóa nhưng còn chậu trên kệ.
- Nếu một cây thiếu nhiều chậu hơn tồn bán được (phần còn lại đều đang giữ cho đơn chưa giao), hệ thống **từ chối chốt** và nêu
  tên cây cùng các đơn đang giữ chậu; shop hủy hoặc giảm các đơn đó trước. Trang phiếu cảnh báo trước điều này.
- Thất lạc vượt 2 chậu hoặc vượt 500.000đ thì người chốt phải khác người lập (`shop.stock_count`). Với cách
  "nhân viên lập, quản trị viên chốt" thì luật này luôn được thỏa.
- Sau khi chốt, số trên sổ được ghi lại theo thời điểm chốt, nên "số đếm được" chính là tồn thực tế sau kiểm kê.

## Ngưỡng tồn và nhắc hàng sắp hết

- Mỗi cây có **ngưỡng đặt hàng lại**. Chỉ quản trị viên đặt (sửa nhanh nhiều cây trên trang Kho); cây do nhân viên thêm nhận ngưỡng
  mặc định 5 (`shop.inventory.default_reorder_point`).
- Tồn bán được ≤ ngưỡng: trang Kho tô "Sắp hết"; **email mỗi sáng 07:47** gửi quản trị viên và nhân viên nhóm Nhập hàng,
  kèm yêu cầu nhập đang mở của từng cây. Không có cây nào dưới ngưỡng thì không gửi.
- Trang Việc cần làm của nhân viên nhập hàng có mục "Cây dưới ngưỡng chưa có yêu cầu nhập".
