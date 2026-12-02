# Sổ tay quản trị viên (chủ shop)

Vai trò `admin`. Shop có **một** quản trị viên. Nguyên tắc: **nhân viên lập, bạn duyệt**; tiền và chính sách chỉ bạn làm.
Đăng nhập xong bạn vào **Thống kê**; đầu trang có dải **"Chờ bạn duyệt"** khi có việc. Menu **Việc cần làm** có số việc chờ
bạn duyệt; trang đó cũng cho bạn theo dõi việc của nhân viên.

## Mỗi ngày

1. **Chuyển khoản chờ xác nhận** (email báo ngay khi khách đặt, nhắc lại khi còn khoảng 3 giờ là đơn tự hủy):
   mở app ngân hàng, tìm giao dịch **đúng số tiền**, nội dung là **mã đơn**; trên trang đơn nhập số tiền + mã giao dịch,
   bấm **"Xác nhận chuyển khoản"**. Số tiền phải khớp tuyệt đối; lệch thì liên hệ khách.
2. **Hoàn tiền chờ chuyển**: mở đơn, xem dải nhắc (số chậu tốt / hỏng, ghi chú kho). Chuyển tiền cho khách; nếu trừ phí thì sửa
   số tiền ở dòng hoàn tiền; nhập mã giao dịch, bấm **"Đã hoàn"**. Hệ thống ghi "Đề xuất X, chốt Y" và email khách.
3. **Duyệt chứng từ** theo thứ tự trên trang Việc cần làm: yêu cầu nhập, phiếu kiểm kê chờ chốt, phiếu báo lỗi,
   điều chỉnh nhập / trả NCC, flash sale (phiếu nhập lẻ cũ nếu còn).
4. Xem email **Hàng sắp hết** (07:47) và email **Đối soát** nếu có (02:17, chỉ gửi khi lệch).

## Tìm nhanh

Ô tìm trên đầu mọi trang quản trị: đơn (mã, số điện thoại, tên người nhận), cây (tên, SKU), mã chậu, mã phiếu (YCN-, PN-, DC-, KK-, BL-).
Gợi ý hiện ngay khi gõ; **Enter** ra trang kết quả đầy đủ, mã khớp đúng đứng đầu; nhóm nhiều hơn 20 kết quả có link mở danh sách đã lọc sẵn.
Nhân viên dùng cùng ô này nhưng chỉ thấy phần thuộc nhóm quyền của họ (NV bán hàng: đơn, cây; NV kho: thêm chậu, phiếu).

## Duyệt chứng từ

| Chứng từ | Bạn làm | Kết quả |
|---|---|---|
| Yêu cầu nhập | Xem số lượng và **giá nhập** từng cây, duyệt (sửa được số lượng duyệt) hoặc từ chối kèm lý do | Nhân viên đặt hàng NCC; hàng về thì phiếu nhập lấy đúng giá bạn duyệt (02/12: NV kho không nhập giá) |
| Phiếu nhập lẻ cũ (lập trước 02/12) | Kiểm số lượng, giá nhập, bấm **Nhập kho** hoặc hủy | Không lập phiếu lẻ mới được nữa |
| Phiếu kiểm kê | Xem chênh lệch, bấm **Chốt phiếu** | Chậu không thấy thành thất lạc, chậu tìm lại về kệ |
| Phiếu báo lỗi | Xem ảnh, duyệt hoặc từ chối | Duyệt: xuất hủy chậu. Từ chối: chậu về kệ |
| Điều chỉnh nhập / trả NCC | Duyệt hoặc từ chối | Duyệt: kho, giá vốn, phiếu nhập được điều chỉnh |
| Flash sale | Duyệt, từ chối (lý do) hoặc hủy | Đợt chạy theo giờ đã đặt |

Phiếu kiểm kê bị **từ chối chốt** khi một cây thiếu nhiều chậu hơn tồn bán được: hệ thống nêu các đơn đang giữ chậu của cây đó;
hủy hoặc giảm các đơn đó trước rồi chốt lại.

## Giao việc cho nhân viên (01/12)

Quản trị → **Giao việc**: chọn người nhận (một người / cả NV kho / cả NV bán hàng / tất cả), loại việc (vd **Kiểm kê**, **Flash sale**),
việc cần làm, ghi chú, hạn chót. Nhân viên thấy thông báo nổi + chuông ngay trên màn hình; bấm vào là tới đúng trang cần làm. Trang Giao
việc cho biết ai đã xem, ai đã xong; mục "Việc đã giao, nhân viên chưa xong" trong Việc cần làm giúp theo dõi.

## Thống kê

Chọn kỳ: **7 ngày**, **1 tháng**, **theo năm** (biểu đồ theo tháng) hoặc **tự chọn từ ngày đến ngày** (tối đa 3 năm; khoảng dài hơn 62 ngày
vẽ theo tháng). Mọi thẻ số liệu so với kỳ liền trước dài bằng kỳ đang xem.

## Những việc bạn không tự làm

Bạn không lập yêu cầu nhập, phiếu kiểm kê, phiếu báo lỗi, phiếu điều chỉnh nhập, flash sale; và không nhận hàng hoàn
có chậu hỏng. Lý do: người duyệt phải khác người lập, mà shop chỉ có một quản trị viên. Nút lập bị ẩn với bạn; hãy giao cho nhân viên.
Các việc bán hàng / kho khác (xác nhận đơn, đóng gói, giao) bạn vẫn làm được khi cần.

## Chính sách (chỉ quản trị viên)

| Trang | Việc |
|---|---|
| Mã giảm giá | Tạo, sửa, bật / tắt, nhân bản mã; xem các đơn đã dùng mã. Mã đã có người dùng thì không sửa được quyền lợi. Form tạo mã (02/12) chia 5 nhóm, chỉ hiện ô cần cho loại mã và phạm vi đang chọn (vd "Giảm tối đa" chỉ có ở mã giảm %), tích cây / danh mục thay vì giữ Ctrl để chọn, nút tạo mã ngẫu nhiên, khung **Xem trước** nói bằng một câu mã giảm gì cho ai |
| Quà tặng khi mua | Luật tặng mã tự động sau khi đơn qua 7 ngày đổi trả |
| Khách hàng | Xem chi tiêu, đơn; tặng mã tay (không giới hạn); đổi hạng (hạ hạng thành "sàn"); khóa / mở tài khoản |
| Hạng thành viên | Mốc chi tiêu, % giảm, mức giảm tối đa, ngưỡng miễn ship của từng hạng |
| Phí vận chuyển | Vùng (hệ số %) và tỉnh thuộc vùng; một vùng mặc định |
| Kho | **Ngưỡng tồn**: sửa nhanh nhiều cây một lúc |
| Cây cảnh | **Thêm / xóa cây**, sửa **giá bán, phí ship, mã SKU, bật / tắt bán** (01/12: nhân viên chỉ sửa thông tin mô tả); cây mới có thể kèm **tồn đầu kỳ** (bắt buộc giá vốn > 0) |
| Nhân viên | Tạo / sửa nhân viên: chọn vai trò NV bán hàng hoặc NV kho, bỏ bớt nhóm quyền, khóa tài khoản |

## Khi có sự cố

- Email **"Đối soát phát hiện lệch"**: không sửa tay trong DB. Làm theo [sổ tay vận hành](../H7-van-hanh.md), mục "Khi đối soát báo lệch".
- Khách báo **đã chuyển khoản nhưng đơn đã tự hủy**: xác nhận khoản tiền trên đơn đã hủy; hệ thống không mở lại đơn mà tạo khoản hoàn
  và email khách. Chuyển trả rồi bấm "Đã hoàn", hoặc hướng dẫn khách đặt lại.
- Nhân viên nghỉ việc: Nhân viên → khóa tài khoản (không xóa, để giữ lịch sử).

Chi tiết luồng: [Tổng quan](../nghiep-vu/README.md) · [Thanh toán](../nghiep-vu/01-dat-hang-va-thanh-toan.md) ·
[Hoàn tiền](../nghiep-vu/03-tra-hang-va-hoan-tien.md) · [Việc cần làm, tìm nhanh, email](../nghiep-vu/08-viec-can-lam-email-tac-vu-nen.md)
