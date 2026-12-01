# 5. Nhập hàng và nhà cung cấp

[← Mục lục luồng nghiệp vụ](README.md)

Nhập hàng do nhân viên nhóm **Nhập hàng** (mặc định là NV kho) làm; quản trị viên **duyệt**. Quản trị viên không tự lập yêu cầu nhập
và không tự lập phiếu nhập lẻ (shop chỉ có một quản trị viên: nhân viên lập, quản trị viên duyệt).

## Yêu cầu nhập

```mermaid
stateDiagram-v2
    [*] --> Nhap: NV lập (tay hoặc "Lập từ cây dưới ngưỡng")
    Nhap --> ChoDuyet: Gửi duyệt
    ChoDuyet --> Nhap: rút lại để sửa
    ChoDuyet --> DaDuyet: quản trị viên duyệt (sửa được số lượng duyệt)
    ChoDuyet --> TuChoi: quản trị viên từ chối (ghi lý do)
    DaDuyet --> DaDatNCC: NV bấm "Đã đặt hàng với NCC" (chọn NCC 1 lần)
    DaDatNCC --> NhanMotPhan: phiếu nhập nhận thiếu
    NhanMotPhan --> NhanDu: nhận đủ, hoặc đóng yêu cầu khi NCC giao thiếu (ghi lý do)
    DaDatNCC --> NhanDu: nhận đủ
    Nhap --> DaHuy: hủy (ghi lý do)
    DaDuyet --> DaHuy: hủy (ghi lý do)
    DaDatNCC --> DaHuy: hủy (ghi lý do)

    Nhap: Nháp
    ChoDuyet: Chờ duyệt
    DaDuyet: Đã duyệt
    TuChoi: Từ chối
    DaDatNCC: Đã đặt NCC
    NhanMotPhan: Đã nhận một phần
    NhanDu: Đã nhận đủ
    DaHuy: Đã hủy
```

- **Nguyên tắc 4 mắt:** người lập không được tự duyệt hay tự từ chối.
- "Lập từ cây dưới ngưỡng" gom mọi cây đang bán có tồn ≤ ngưỡng thành một yêu cầu nháp (mục tiêu: ngưỡng × 3) để nhân viên sửa rồi gửi duyệt.
  Từ 01/12 (sửa lỗi) nó **trừ phần đang đặt dở** của các yêu cầu còn mở (nháp, chờ duyệt, đã duyệt, đã đặt NCC, nhận một phần), bỏ qua cây đã
  được đặt đủ, và báo mã yêu cầu đang mở khi mọi cây đã có yêu cầu: bấm hai lần hay hai người bấm cùng lúc không còn đặt trùng hàng.
- Phải qua bước **Đã đặt NCC** rồi mới lập phiếu nhập. Nhà cung cấp được chọn **một lần** ở bước này; phiếu nhập của yêu cầu
  luôn dùng đúng nhà cung cấp đó.
- Hủy yêu cầu còn phiếu nhập nháp thì phải hủy phiếu nháp trước. Yêu cầu đã nhận một phần không hủy được; nhà cung cấp
  giao thiếu và không giao thêm thì **đóng yêu cầu** (ghi lý do), phần đã nhận giữ nguyên.

## Phiếu nhập kho

```mermaid
flowchart LR
    A["Yêu cầu Đã đặt NCC"] --> B["NV lập phiếu nhập từ yêu cầu<br/>(NCC cố định)"]
    B --> C["Kiểm đếm hàng thực nhận,<br/>giá nhập từng dòng > 0"]
    C --> D["Bấm Nhập kho"]
    D --> E["Bút toán Nhập hàng +n<br/>phát mã từng chậu, in tem"]
    D --> F["Giá vốn bình quân gia quyền<br/>được cập nhật"]
    D --> G["Yêu cầu: Đã nhận một phần / đủ"]
```

- Một yêu cầu có thể nhận làm nhiều lần (nhiều phiếu nhập). Phiếu nháp hủy được.
- Bảng dòng hàng ở trang lập yêu cầu nhập / lập phiếu nhập có **ô lọc nhanh** theo tên / SKU (gõ là lọc, số đã nhập ở dòng bị ẩn vẫn giữ).
- **Giá nhập mỗi dòng phải > 0**: giá 0 sẽ kéo giá vốn bình quân và lợi nhuận gộp trên trang Thống kê đi sai.
- **Phiếu nhập lẻ** (không theo yêu cầu nhập) chưa qua ai duyệt, nên NV kho lập và **quản trị viên** kiểm rồi bấm Nhập kho.
  Trang Việc cần làm của quản trị viên có mục "Phiếu nhập lẻ chờ bạn nhập kho".

## Điều chỉnh nhập / trả nhà cung cấp

Lập từ trang một phiếu nhập **đã nhập kho**, khi phát hiện sai sót sau khi nhập:

| Việc | Cách làm | Kết quả khi quản trị viên duyệt |
|---|---|---|
| **Trả chậu cho nhà cung cấp** | Quét tem chậu cần trả | Bút toán "Trả nhà cung cấp" −1 mỗi chậu, chậu thành "Đã trả NCC" |
| **Bớt chậu ghi nhập thừa** (có trên phiếu nhưng không có thật) | Quét / chọn mã chậu thừa | Bút toán "Bớt nhập thừa" −1, mã bị hủy; số đã nhận của phiếu và của yêu cầu giảm theo (yêu cầu quay về "Đã nhận một phần" nếu thiếu) |
| **Sửa giá nhập** một dòng | Nhập giá đúng | Giá vốn của các chậu dòng đó **còn trong kho** được tính lại; đơn đã bán giữ nguyên giá vốn lúc bán |
| **Sửa nhà cung cấp** (phiếu lẻ ghi nhầm) | Chọn NCC đúng | Phiếu nhập đổi nhà cung cấp |

- Chậu bớt ra được trừ theo giá của chính lô đó (đảo ngược bình quân gia quyền), không theo giá vốn chung.
- Chậu trong phiếu chờ duyệt **bị giữ**: không giao, không kiểm kê, không báo lỗi được.
- Người duyệt phải khác người lập (ràng buộc ở tầng DB). Mỗi phiếu nhập có tối đa **một** phiếu điều chỉnh chờ duyệt.
- Từ chối thì chậu được thả, không có gì thay đổi.

## Nhà cung cấp

Danh sách, thêm, sửa nhà cung cấp (mã, tên, liên hệ) ở trang Nhà cung cấp (nhóm Nhập hàng). Báo cáo hàng lỗi thống kê thiệt hại
theo nhà cung cấp của phiếu nhập đã đưa chậu vào kho, giúp chọn nhà cung cấp tốt hơn.
