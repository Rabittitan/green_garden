# 6. Voucher, flash sale, hạng thành viên

[← Mục lục luồng nghiệp vụ](README.md)

## Mã giảm giá (voucher)

| Thuộc tính | Ý nghĩa |
|---|---|
| Loại | Giảm % (nên có mức giảm tối đa) · giảm số tiền · miễn phí vận chuyển |
| Phạm vi | Cả đơn · một số cây · một số danh mục |
| Đơn tối thiểu | Tiền hàng phải đạt mới dùng được |
| Giới hạn lượt | Tổng số lượt, và số lượt mỗi khách |
| Thời gian | Bắt đầu / kết thúc (có thể để trống) |
| Cộng dồn với hạng | Không cộng dồn thì hệ thống so hai phương án và chọn phương án lợi hơn cho khách |
| Hiện cho khách | Mã chung có bật "hiện" thì xuất hiện trong danh sách voucher ở trang đặt hàng; không bật thì khách phải gõ mã |
| Chủ sở hữu | Mã riêng của một khách (nằm trong ví "Mã của tôi"); người khác không dùng được |

- Quản trị viên quản lý ở **Quản trị → Mã giảm giá**: lọc theo tình trạng (đang chạy / sắp chạy / hết hạn, hết lượt / đang tắt),
  tìm theo mã hoặc tên, bật tắt nhanh, **nhân bản** một mã có sẵn, xem các đơn đã dùng mã và tổng tiền đã giảm.
- Mã **đã có người dùng** thì chỉ sửa được tên, mô tả, giới hạn lượt, thời gian, bật tắt, hiện cho khách; không sửa được quyền lợi
  (loại, giá trị, phạm vi) để không làm sai các đơn đã dùng.
- Đơn bị hủy thì lượt dùng mã được trả lại.
- Áp mã mà mã không mang lại đồng nào thì bị từ chối, khách không mất lượt.
- Ở trang đặt hàng hệ thống tự áp mã tốt nhất và chọn lại khi đổi tỉnh (xem [Đặt hàng và thanh toán](01-dat-hang-va-thanh-toan.md)).

## Tặng mã cho khách

```mermaid
flowchart LR
    subgraph Tu dong
        A["Luật tặng mã<br/>(Quản trị → Quà tặng khi mua)"] --> B["Mỗi giờ: đơn Hoàn thành<br/>đã qua 7 ngày đổi trả"]
        B --> C{"Tiền hàng thực trả<br/>(trừ hoàn, không gồm ship)<br/>≥ mức của luật?"}
        C -->|có| D["Phát 1 mã riêng vào ví khách<br/>email khách"]
    end
    subgraph Tay
        E["Quản trị viên<br/>trang khách hàng"] -->|không giới hạn| D
        F["NV bán hàng<br/>trang đơn, ghi lý do"] -->|trong hạn mức| D
    end
```

- **Luật tặng tự động**: chỉ xét đơn hoàn thành **sau khi luật được tạo**, đã qua hạn đổi trả. Mỗi luật tặng tối đa một mã cho mỗi đơn
  (ràng buộc ở tầng DB), nên tác vụ chạy lại nhiều lần cũng không tặng trùng.
- **NV bán hàng tặng từ trang đơn** (ví dụ xin lỗi giao chậm), bắt buộc ghi lý do, trong hạn mức `shop.gifts`:
  mã giảm tiền hoặc giảm % có mức tối đa **≤ 50.000đ**, hạn dùng **≤ 30 ngày**, tối đa **20 mã mỗi nhân viên mỗi tháng** (giờ Việt Nam),
  không tặng mã miễn ship. Hệ thống khóa tài khoản người tặng trước khi đếm, nên bấm hai lần cùng lúc cũng không vượt hạn mức.
  Mô tả mã ghi "Nhân viên X tặng (đơn …): lý do".
- **Quản trị viên tặng** từ trang khách hàng, không giới hạn.
- Mã tặng là mã riêng: dùng một lần, chỉ chủ mã dùng được, hủy đơn thì được trả lại.

## Flash sale

```mermaid
stateDiagram-v2
    [*] --> Nhap: NV bán hàng tạo (cây, giá sale, số suất)
    Nhap --> ChoDuyet: Gửi duyệt
    ChoDuyet --> DaDuyet: quản trị viên duyệt
    ChoDuyet --> TuChoi: quản trị viên từ chối (lý do)
    TuChoi --> ChoDuyet: sửa rồi gửi lại
    Nhap --> DaHuy: người lập / quản trị viên hủy
    ChoDuyet --> DaHuy: người lập / quản trị viên hủy
    TuChoi --> DaHuy: người lập / quản trị viên hủy
    DaDuyet --> DaHuy: chỉ quản trị viên hủy

    Nhap: Nháp
    ChoDuyet: Chờ duyệt
    DaDuyet: Đã duyệt (chạy theo giờ đặt)
    TuChoi: Bị từ chối
    DaHuy: Đã hủy
```

- Quản trị viên không tạo flash sale (nhân viên lập, quản trị viên duyệt).
- Giá sale phải thấp hơn giá thường. Một cây không được nằm trong hai đợt đã duyệt trùng thời gian; khi duyệt, hệ thống khóa cây
  trước khi kiểm tra trùng, nên hai lần duyệt cùng lúc không lọt.
- Trong thời gian sale, dòng hàng dùng giá sale nếu **còn đủ suất cho cả số lượng của dòng** và giá sale **vẫn thấp hơn giá thường
  hiện tại**; ngược lại dùng giá thường (thiếu suất thì có thông báo). Ưu đãi hạng và mã giảm giá vẫn tính tiếp trên giá sale.
- Đặt hàng trừ suất; hủy đơn trả suất. Đối soát mỗi đêm so số suất đã bán với các dòng đơn chưa hủy.
- Sửa giá thường của một cây đang trong đợt sale đã duyệt thì trang sửa cây cảnh báo.

## Hạng thành viên

| Hạng | Chi tiêu trọn đời từ | Giảm mỗi đơn | Giảm tối đa / đơn | Miễn ship từ |
|---|---:|---:|---:|---:|
| Thành viên | 0đ | 0% | | ngưỡng chung (500.000đ) |
| Bạc | 3.000.000đ | 3% | 100.000đ | 400.000đ |
| Vàng | 10.000.000đ | 5% | 300.000đ | 300.000đ |
| Kim cương | 30.000.000đ | 8% | 800.000đ | mọi đơn |

(Giá trị mặc định khi cài đặt; quản trị viên sửa ở Quản trị → Hạng thành viên.)

- **Chi tiêu xét hạng** = tiền khách thực trả cho hàng, trừ tiền đã hoàn, **không gồm phí ship**, không âm.
- Một đơn chỉ được cộng **sau khi qua 7 ngày đổi trả** (tác vụ mỗi giờ). Vì vậy cột "Chi tiêu xét hạng" của khách mới mua
  vẫn là 0 trong 7 ngày đầu: đây không phải lỗi. Trang khách hàng có thêm cột "Đã mua" cập nhật ngay.
- **Chỉ lên hạng, không tự hạ.** Quản trị viên hạ hạng tay thì hạng đó thành "sàn": tự động lên hạng vẫn tôn trọng sàn.
- Lên hạng thì khách nhận email chúc mừng.
- Hoàn tiền cho đơn đã được cộng thì chi tiêu được tính lại.
