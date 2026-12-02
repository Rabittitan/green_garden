# Sổ tay NV kho

Vai trò `warehouse`. Đăng nhập xong bạn vào trang **Việc cần làm**, có số việc trên menu. Bạn làm phần hàng hóa:
đóng gói, giao, nhận hàng hoàn, kiểm kê, báo lỗi, in tem, nhập hàng. Bạn **không** quyết tiền và không duyệt chứng từ:
quản trị viên duyệt.

Thiết bị: máy quét mã USB (hoạt động như bàn phím: quét = gõ mã + Enter) hoặc camera điện thoại (trang phải chạy HTTPS),
máy in tem nhiệt 50×30 mm.

## Mỗi ngày

0. Xem **chuông** (góc trên) và mục **"Việc quản trị viên giao cho bạn"** (vd lệnh kiểm kê): bấm để tới đúng trang, xong thì bấm **"Đã xong"**
   ở trang Thông báo. Thông báo mới tự hiện lên, không cần tải lại trang; chứng từ của bạn được duyệt / từ chối cũng được báo ở đây.
1. **Việc cần làm** → **Đơn chờ đóng gói & giao**, làm đơn cũ nhất trước.
2. **Hàng hoàn chờ nhận về kho** khi có kiện quay về.
3. **Đơn đang giao**: bên vận chuyển báo đã giao thì bấm "Giao thành công".
4. **Chậu trong kho chưa in tem**: in và dán tem.
5. Nhóm Nhập hàng: yêu cầu đã duyệt chưa đặt NCC, phiếu nhập nháp, cây dưới ngưỡng chưa có yêu cầu nhập.

## Tìm nhanh (ô tìm trên đầu trang)

Ô **"Tìm đơn, SĐT, cây, mã chậu, mã phiếu…"** nằm trên thanh đầu của mọi trang quản trị (điện thoại: dòng thứ hai của thanh đầu).

- Gõ là có gợi ý ngay, chia theo nhóm: **đơn hàng** (mã đơn, số điện thoại, tên người nhận), **cây** (tên, SKU; mở sổ kho của cây),
  **chậu** (mã trên tem, gõ chữ thường hay có gạch đều được), **phiếu** (YCN-, PN-, DC-, KK-, BL-). Bấm vào gợi ý để mở.
- **Enter** mở trang kết quả đầy đủ. **Máy quét**: bấm vào ô rồi quét tem chậu (máy gõ mã + Enter) để ra ngay chậu đó, bấm vào để xem lịch sử.
- Kết quả khớp đúng mã đứng đầu. Bạn chỉ thấy những gì nhóm quyền của mình mở được.

## Đóng gói và giao

1. Mở đơn (Việc cần làm → Đơn chờ đóng gói & giao). Bấm **In hóa đơn** để bỏ kèm hàng.
2. Ở khung **Đóng gói**, quét tem **từng chậu** lấy từ kệ. Màn hình báo "Đã nhận" từng mã; quét sai cây, chậu đã bán hay chậu đang
   bị giữ (chờ duyệt phiếu lỗi / điều chỉnh) đều bị từ chối.
3. Đủ số chậu thì nút giao mở khóa. Nhập **đơn vị vận chuyển** và **mã vận đơn**, bấm **"Giao cho vận chuyển"**.
4. Khi bên vận chuyển báo đã giao: mở đơn, bấm **"Giao thành công"** (đơn COD được ghi đã thu tiền).
5. Giao không được: báo NV bán hàng để họ chuyển đơn sang hoàn hàng.

## Nhận hàng hoàn

1. Kiện hàng về tới kho: mở đơn (Việc cần làm → Hàng hoàn chờ nhận về kho).
2. Kiểm từng chậu. **Chỉ quét tem các chậu HỎNG** (chậu tốt không cần quét); số tốt / hỏng tự tính theo số tem đã quét.
3. Ghi chú cho quản trị viên nếu cần (hộp móp, cây héo do khách để lâu...). **Không cần nhập tiền**: hệ thống tự đề xuất hoàn
   toàn bộ, quản trị viên chốt số tiền.
4. Bấm **"Xác nhận đã nhận hàng hoàn"**. Chậu tốt về kệ. Chậu hỏng vào một phiếu báo lỗi tự lập (đứng tên bạn), chờ quản trị viên duyệt;
   trong lúc chờ, chậu hỏng không bán được.

## In tem

- Sau khi nhập kho, trang phiếu nhập có nút in tem (tất cả hoặc chỉ chậu chưa in).
- Việc cần làm → **Chậu trong kho chưa in tem** mở trang in mọi chậu còn thiếu tem.
- In xong, dán tem, bấm **"Đã in xong"** trên trang in để hệ thống bỏ nhắc. In lại tem rách: Tra cứu chậu → quét / gõ mã → **In lại tem**.

## Phiếu báo lỗi (cây chết, dập, sâu bệnh)

1. Phiếu báo lỗi → **Lập phiếu báo lỗi**. Quét tem các chậu lỗi; chọn loại lỗi, ghi chú, tối đa 3 ảnh.
2. **Gửi phiếu chờ duyệt.** Chậu trong phiếu bị giữ (không giao được) tới khi quản trị viên duyệt (xuất hủy) hoặc từ chối (về kệ).

## Kiểm kê

1. Phiếu kiểm kê → **Lập phiếu kiểm kê** (cả kho hoặc một danh mục). Hệ thống chụp số tồn lúc lập.
2. Đi từng kệ, **quét tem mọi chậu** thấy được. Chậu nhập / giao / hoàn trong lúc kiểm không bị tính sai.
3. Ghi chú chênh lệch nếu có, rồi **báo quản trị viên chốt phiếu**. Bạn không tự chốt được.
4. Phiếu lập nhầm thì hủy.

## Nhập hàng

1. **Yêu cầu nhập**: lập tay hoặc bấm **"Lập từ cây dưới ngưỡng"** (đã trừ hàng đang đặt dở, không lập trùng); sửa số lượng và
   **giá nhập** mỗi cây (phải > 0: đây là giá nhập kho khi hàng về; ô **lọc nhanh** giúp tìm cây trong bảng dài); **Gửi duyệt**.
   Bạn không tự duyệt được.
2. Quản trị viên duyệt xong: gửi đơn cho nhà cung cấp rồi bấm **"Đã đặt hàng với NCC"** (chọn nhà cung cấp một lần).
3. Hàng về: Phiếu nhập kho → **Lập phiếu nhập** → **gõ hoặc quét mã yêu cầu** (YCN-…; gõ vài số cuối hay tên NCC cũng được,
   hoặc bấm từ danh sách "Yêu cầu đang chờ hàng về"). Trang tự điền nhà cung cấp và các cây còn phải nhận. Bạn chỉ đếm **Đạt / Loại**,
   **không nhập giá** (lấy giá đã duyệt), **Lưu phiếu nháp** rồi bấm **"Nhập kho"**. Chậu được phát mã; in tem ngay.
4. Nhận thiếu thì yêu cầu ở trạng thái "Đã nhận một phần", nhận tiếp ở phiếu sau. Nhà cung cấp không giao nữa thì đóng yêu cầu (ghi lý do).
5. **Không còn phiếu nhập lẻ** (02/12): hàng nào về cũng phải có yêu cầu nhập đã duyệt và đã đặt NCC.
6. Hàng lỗi / sai lệch sau khi nhập: trang phiếu nhập có khung **"Hàng lỗi / sai lệch của phiếu này"**:
   - **Trả lại NCC / điều chỉnh nhập** (NCC nhận lại, hoàn tiền / đổi hàng; ghi thừa; hóa đơn ghi giá khác): quét chậu hoặc sửa giá,
     ghi lý do, gửi duyệt.
   - **Báo lỗi để xuất hủy** (NCC không nhận lại, shop chịu): mở danh sách chậu của phiếu, bấm vào mã các chậu lỗi, chụp ảnh, gửi duyệt.
     Cũng mở được bằng cách gõ / quét mã phiếu nhập (PN-…) ở đầu trang Lập phiếu báo lỗi.

Chi tiết luồng: [Giao hàng](../nghiep-vu/02-xu-ly-don-va-giao-hang.md) · [Trả hàng](../nghiep-vu/03-tra-hang-va-hoan-tien.md) ·
[Kho, kiểm kê, hàng lỗi](../nghiep-vu/04-kho-tung-chau-kiem-ke-hang-loi.md) · [Nhập hàng](../nghiep-vu/05-nhap-hang-va-nha-cung-cap.md)
