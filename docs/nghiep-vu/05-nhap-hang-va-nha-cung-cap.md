# 5. Nhập hàng và nhà cung cấp

[← Mục lục luồng nghiệp vụ](README.md)

Nhập hàng do nhân viên nhóm **Nhập hàng** (mặc định là NV kho) làm; quản trị viên **duyệt**. Quản trị viên không tự lập yêu cầu nhập
(shop chỉ có một quản trị viên: nhân viên lập, quản trị viên duyệt).

**Từ 02/12 hàng chỉ vào kho theo một yêu cầu nhập** (chủ shop: "bỏ nhập lẻ", "bỏ mục giá"): không còn phiếu nhập lẻ, NV kho không nhập giá
khi hàng về. Giá nhập nằm trên yêu cầu nhập và được quản trị viên duyệt cùng số lượng.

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
- **Giá nhập mỗi dòng phải > 0 khi gửi duyệt** (02/12): giá này là giá nhập kho khi hàng về, nên quản trị viên duyệt luôn cả giá.
  Yêu cầu gửi trước 02/12 còn dòng giá 0 thì quản trị viên trả về nháp để nhân viên nhập giá.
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
    A["Yêu cầu Đã đặt NCC"] --> B["NV gõ / quét / chọn mã yêu cầu<br/>trang tự điền NCC + cây còn phải nhận"]
    B --> C["Kiểm đếm hàng thực nhận<br/>(đạt / loại, không nhập giá)"]
    C --> D["Bấm Nhập kho"]
    D --> E["Bút toán Nhập hàng +n<br/>phát mã từng chậu, in tem"]
    D --> F["Giá vốn bình quân gia quyền<br/>được cập nhật"]
    D --> G["Yêu cầu: Đã nhận một phần / đủ"]
```

- **Lập phiếu nhập bằng mã yêu cầu** (02/12): trang "Lập phiếu nhập" có ô mã yêu cầu (gợi ý các yêu cầu đang chờ hàng về). Gõ đúng mã,
  quét, hoặc gõ vài số cuối / tên NCC là trang tự mở phiếu với nhà cung cấp và các cây còn phải nhận; gõ chưa khớp đúng 1 yêu cầu thì
  trang liệt kê các yêu cầu gần đúng để chọn. Dưới ô mã là danh sách mọi yêu cầu đang chờ hàng về.
- **Không có ô giá**: mỗi dòng lấy đúng giá đã duyệt trên yêu cầu. Hóa đơn NCC ghi giá khác thì sau khi nhập kho lập
  **Điều chỉnh nhập → Sửa giá nhập** (quản trị viên duyệt). Giá 0 vẫn bị chặn vì kéo giá vốn bình quân và lợi nhuận gộp đi sai.
- Một yêu cầu có thể nhận làm nhiều lần (nhiều phiếu nhập). Phiếu nháp hủy được.
- **Không còn phiếu nhập lẻ** (02/12). Phiếu lẻ lập trước đó vẫn xem được; phiếu lẻ còn nháp vẫn do quản trị viên khác người lập
  kiểm rồi bấm Nhập kho (hoặc hủy). Trang Việc cần làm của quản trị viên giữ mục "Phiếu nhập lẻ cũ chờ bạn nhập kho" cho số phiếu đó.

## Hàng lỗi / sai lệch của phiếu nhập

Trang một phiếu nhập **đã nhập kho** có khung "Hàng lỗi / sai lệch của phiếu này" với 2 cách (02/12), cả hai đều chờ quản trị viên duyệt:

- **Trả lại NCC / điều chỉnh nhập**: nhà cung cấp nhận lại chậu lỗi (hoàn tiền / đổi hàng), bớt chậu ghi thừa, sửa giá hoặc NCC (bảng dưới).
- **Báo lỗi để xuất hủy (shop chịu)**: mở trang Lập phiếu báo lỗi với danh sách chậu của phiếu nhập này; bấm vào mã các chậu lỗi,
  loại lỗi đặt sẵn "Nhà cung cấp giao lỗi". Cũng mở được bằng cách gõ / quét mã phiếu nhập ở đầu trang Lập phiếu báo lỗi.
  Chậu đã giao, đã xuất hoặc đang chờ duyệt ở phiếu khác thì không chọn được. Xem [luồng 4](04-kho-tung-chau-kiem-ke-hang-loi.md).

### Điều chỉnh nhập / trả nhà cung cấp

Lập từ trang một phiếu nhập **đã nhập kho**, khi phát hiện sai sót sau khi nhập:

| Việc | Cách làm | Kết quả khi quản trị viên duyệt |
|---|---|---|
| **Trả chậu cho nhà cung cấp** | Quét tem chậu cần trả | Bút toán "Trả nhà cung cấp" −1 mỗi chậu, chậu thành "Đã trả NCC" |
| **Bớt chậu ghi nhập thừa** (có trên phiếu nhưng không có thật) | Quét / chọn mã chậu thừa | Bút toán "Bớt nhập thừa" −1, mã bị hủy; số đã nhận của phiếu và của yêu cầu giảm theo (yêu cầu quay về "Đã nhận một phần" nếu thiếu) |
| **Sửa giá nhập** một dòng | Nhập giá đúng | Giá vốn của các chậu dòng đó **còn trong kho** được tính lại; đơn đã bán giữ nguyên giá vốn lúc bán |
| **Sửa nhà cung cấp** (chỉ phiếu lẻ cũ ghi nhầm; phiếu theo yêu cầu dùng NCC đã đặt) | Chọn NCC đúng | Phiếu nhập đổi nhà cung cấp |

- Chậu bớt ra được trừ theo giá của chính lô đó (đảo ngược bình quân gia quyền), không theo giá vốn chung.
- Chậu trong phiếu chờ duyệt **bị giữ**: không giao, không kiểm kê, không báo lỗi được.
- Người duyệt phải khác người lập (ràng buộc ở tầng DB). Mỗi phiếu nhập có tối đa **một** phiếu điều chỉnh chờ duyệt.
- Từ chối thì chậu được thả, không có gì thay đổi.

## Nhà cung cấp

Danh sách, thêm, sửa nhà cung cấp (mã, tên, liên hệ) ở trang Nhà cung cấp (nhóm Nhập hàng). Báo cáo hàng lỗi thống kê thiệt hại
theo nhà cung cấp của phiếu nhập đã đưa chậu vào kho, giúp chọn nhà cung cấp tốt hơn.
