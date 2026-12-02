# 1. Đặt hàng và thanh toán

[← Mục lục luồng nghiệp vụ](README.md)

## Tóm tắt

Khách thêm cây vào giỏ, mở trang **Đặt hàng**, điền địa chỉ (tỉnh → phường/xã), chọn voucher và phương thức thanh toán rồi bấm đặt.
Con số khách thấy trên trang là con số phải trả: server tính lại lúc đặt, khác một đồng là báo "giá đã thay đổi" và không tạo đơn.

```mermaid
sequenceDiagram
    actor K as Khách
    participant W as Trang đặt hàng
    participant S as Server
    actor Q as Quản trị viên
    K->>W: Mở trang đặt hàng
    W->>S: Báo giá theo tỉnh mặc định + danh sách voucher
    S-->>W: Tự áp mã tốt nhất (nếu khách chưa tự chọn)
    K->>W: Đổi tỉnh nhận hàng
    W->>S: Tính lại phí ship, voucher, tổng (không tải lại trang)
    K->>W: Bấm "Đặt hàng" (kèm tổng tiền đã thấy)
    S->>S: Khóa cây, khóa mã, báo giá lại, so tổng tiền
    alt Tổng khác
        S-->>K: "Giá đã thay đổi", không tạo đơn
    else Khớp
        S-->>K: Tạo đơn, trừ kho, giữ hàng, email xác nhận
        S-->>Q: Đơn chuyển khoản: email báo ngay
    end
```

## Báo giá: một công thức duy nhất

Trang xem trước và lúc đặt hàng dùng đúng một công thức (`PricingService::quote`). Tiền là số nguyên VND.

1. **Tạm tính** = đơn giá × số lượng. Đơn giá là giá flash sale nếu cây đang trong đợt sale đã duyệt, còn đủ suất cho cả số lượng
   của dòng **và** giá sale thấp hơn giá thường; ngược lại là giá thường.
2. **Ưu đãi hạng** = % của hạng, tối đa mức trần của hạng.
3. **Mã giảm giá** tính trên tiền sau ưu đãi hạng, trong phạm vi của mã (cả đơn / một số cây / một số danh mục).
   Mã không cộng dồn với hạng thì hệ thống tính cả hai phương án và chọn phương án lợi hơn cho khách.
4. **Phí vận chuyển** (xem bên dưới), rồi **giảm phí ship** nếu dùng mã miễn ship.
5. **Tổng** = tạm tính − ưu đãi hạng − mã + phí ship − giảm phí ship.

Tiền giảm được chia xuống từng dòng hàng theo phương pháp "dư lớn nhất", nên tổng các dòng luôn khớp tổng đơn.

## Phí vận chuyển

- Tiền hàng sau giảm đạt ngưỡng miễn ship (ngưỡng chung, hoặc ngưỡng riêng thấp hơn của hạng) thì phí ship **0đ**.
- Ngược lại: **phí gốc cao nhất** trong đơn tính một lần, cộng **phí mỗi cây thêm** của từng chậu còn lại
  (không nhân phí gốc theo số lượng; đơn nhiều cây vẫn là một kiện).
- Nhân **hệ số % của vùng** chứa tỉnh nhận hàng (Quản trị → Phí vận chuyển; tỉnh chưa gán vùng dùng vùng mặc định;
  chưa có vùng nào thì 100%), rồi **làm tròn lên** tới 1.000đ.
- Cây mới được điền sẵn phí gốc 30.000đ, mỗi cây thêm 5.000đ (`shop.shipping`). Phí mỗi cây thêm không được lớn hơn phí gốc.

## Voucher ở trang đặt hàng

- Khung voucher **thu gọn** (01/12): chỉ hiện mã đang dùng và số tiền được giảm, cùng nút **"Mã của tôi"**. Bấm nút mới mở danh sách:
  mã trong ví của khách (mã được tặng riêng) và các mã chung shop cho hiện công khai (tối đa 30 mã), **mã tốt nhất đứng đầu, có nhãn
  "Tốt nhất"**, mỗi mã ghi số tiền tiết kiệm thêm. Mã chưa dùng được gom vào mục "Chưa dùng được" (kèm lý do: chưa đủ giá trị tối thiểu,
  hết hạn, không áp cho cây trong giỏ, ưu đãi hạng đang lợi hơn...). Ô gõ mã khác nằm cuối danh sách.
- Khi khách **chưa tự chọn hay tự bỏ mã**, hệ thống **tự áp mã tốt nhất** (tổng thanh toán thấp nhất).
- **Đổi tỉnh nhận hàng** thì phí ship đổi, nên mã tốt nhất có thể đổi theo (ví dụ ship xa thì mã miễn ship lợi hơn mã giảm 20.000đ).
  Từ 01/12 trang tự tính lại cả danh sách voucher và tự đổi sang mã tốt nhất mới, kèm thông báo.
- Khách bấm **"Dùng mã"**, **"Áp dụng"** (mã gõ tay) hay **"Bỏ mã"** thì hệ thống tôn trọng lựa chọn đó tới khi đặt xong đơn,
  không tự đổi nữa. Các nút này chạy tại chỗ, không tải lại trang, nên không mất địa chỉ khách đang gõ
  (trình duyệt không chạy JavaScript thì gửi form bình thường).
- Mã gõ tay không có trong danh sách (mã chung không hiện công khai) vẫn dùng được nếu hợp lệ.

## Ba phương thức thanh toán

| Phương thức | Trạng thái đơn khi vừa đặt | Giữ hàng | Ai xác nhận tiền | Hết hạn |
|---|---|---|---|---|
| **COD** (trả khi nhận) | Chờ xác nhận | Không giới hạn | Tự ghi nhận khi NV kho bấm "Giao thành công" | Không |
| **VNPay** | Chờ thanh toán | 15 phút | Cổng VNPay gọi IPN (có chữ ký HMAC-SHA512, kiểm số tiền) | Quá hạn + 2 phút: tự hủy, trả hàng về kho |
| **Chuyển khoản** | Chờ thanh toán | 24 giờ | **Quản trị viên** đối chiếu sao kê, bấm "Xác nhận chuyển khoản" (số tiền phải khớp tuyệt đối) | Quá hạn + 2 phút: tự hủy |

- Đơn 0đ (giảm hết) không cần thanh toán, vào thẳng "Chờ xác nhận".
- Mỗi khách giữ tối đa 3 đơn "Chờ thanh toán" cùng lúc, để không ai giữ hết hàng.
- Đơn quá hạn được hủy bởi tác vụ chạy mỗi phút, và cũng được hủy ngay khi khách mở đơn (nếu tác vụ chưa kịp chạy).
- Thanh toán VNPay thất bại thì khách bấm "Thanh toán" lại trên trang đơn, trong thời gian giữ hàng.
- **Mã QR chuyển khoản (VietQR, 02/12):** đơn chuyển khoản đang chờ thanh toán hiện mã QR chuẩn NAPAS cạnh thông tin chữ. Quét bằng
  app ngân hàng nào cũng điền sẵn tài khoản, **số tiền** và **nội dung = mã đơn**, khách khỏi gõ sai. Mã được dựng ngay trên máy chủ
  (không gọi dịch vụ ngoài) và vẽ bằng thư viện tự host. Cần khai `SHOP_BANK_BIN` (mã ngân hàng 6 số) cùng số tài khoản; chưa khai
  thì trang chỉ hiện thông tin chữ như trước. Quản trị viên vẫn đối chiếu sao kê rồi bấm "Xác nhận chuyển khoản".

### Đơn chuyển khoản: quản trị viên được nhắc (01/12)

```mermaid
flowchart LR
    A["Khách đặt đơn<br/>chuyển khoản"] -->|ngay| B["Email quản trị viên:<br/>mã đơn, số tiền, nội dung CK"]
    A --> C{"Quản trị viên xác nhận<br/>trong 24 giờ?"}
    C -->|có| D["Đơn sang Chờ xác nhận<br/>email khách: đã nhận tiền"]
    C -->|"còn ≤ 3 giờ, chưa xác nhận"| E["Email nhắc lần 2<br/>(1 lần mỗi đơn)"]
    E --> C
    C -->|quá hạn| F["Đơn tự hủy, hàng về kho"]
    F --> G["Tiền đến sau: tạo khoản hoàn<br/>email khách, không mở lại đơn"]
```

- Email đầu tiên gửi ngay khi khách đặt (sau khi đơn đã lưu chắc chắn), tới mọi quản trị viên đang hoạt động.
- Email nhắc gửi một lần cho mỗi đơn, khi còn khoảng 3 giờ trước giờ tự hủy (`shop.payment.bank_transfer_remind_before_minutes`,
  tác vụ `orders:remind-bank-transfers` chạy 15 phút một lần).
- Hàng đợi gửi chậm mà tới lúc gửi đơn đã được xác nhận hoặc đã hủy thì email không gửi nữa.
- Trang **Việc cần làm** của quản trị viên luôn có mục "Chuyển khoản chờ xác nhận", tô đỏ đơn sắp tự hủy.
- Trang đơn của khách **tự cập nhật** (01/12): hỏi máy chủ mỗi 20 giây, khi tiền về / shop xác nhận / đơn đổi trạng thái thì tự tải lại
  (nếu khách đang gõ thì hiện thanh "Tải lại" để không mất chữ).

## Tiền đến sau khi đơn đã hủy

Đơn đã hủy (ví dụ quá hạn) mà tiền VNPay hoặc chuyển khoản mới về thì hệ thống **không mở lại đơn** (hàng có thể đã bán cho người khác).
Hệ thống ghi nhận khoản thu, tạo ngay một **khoản hoàn chờ chuyển** và email báo khách. Quản trị viên chuyển trả rồi bấm "Đã hoàn"
(xem [Trả hàng và hoàn tiền](03-tra-hang-va-hoan-tien.md)).

## Chống trùng và an toàn

- Bấm đặt hàng nhiều lần, F5, mở nhiều tab: mỗi trang đặt hàng có một mã phiên; cùng mã thì trả lại đơn đã tạo.
- Hai khách tranh cây cuối: cây bị khóa theo thứ tự cố định, người sau nhận thông báo "chỉ còn N cây".
- IPN VNPay: ghi nguyên văn trước, kiểm chữ ký và số tiền sau, xử lý lặp lại nhiều lần vẫn cho cùng kết quả.

## Email cho khách

Đặt hàng thành công (kèm chi tiết đơn) · đã nhận thanh toán · đơn bị hủy · đang giao · giao thành công · hướng dẫn trả hàng ·
đã hoàn tiền · tiền đến sau khi đơn đã hủy · lên hạng · được tặng mã. Xem bảng đầy đủ ở
[Việc cần làm, thông báo, email, tác vụ nền](08-viec-can-lam-email-tac-vu-nen.md).
