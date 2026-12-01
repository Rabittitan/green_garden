# 7. Đánh giá, hỏi đáp, nội dung

[← Mục lục luồng nghiệp vụ](README.md)

Phần này do NV bán hàng phụ trách (nhóm quyền **Đánh giá & hỏi đáp** và **Tin tức & slide trang chủ**).

## Đánh giá cây

```mermaid
stateDiagram-v2
    [*] --> HienThi: khách đã nhận cây gửi đánh giá
    HienThi --> TuChoi: nhân viên bấm "Từ chối" (ẩn, ghi lý do)
    HienThi --> HienThi: khách sửa
    TuChoi --> ChoDuyet: khách sửa lại (kể cả xóa rồi viết lại)
    ChoDuyet --> HienThi: nhân viên duyệt
    ChoDuyet --> TuChoi: nhân viên từ chối

    HienThi: Đang hiển thị
    TuChoi: Bị từ chối (ẩn)
    ChoDuyet: Chờ duyệt lại
```

- Chỉ khách có **dòng đơn đã hoàn thành** của cây đó mới đánh giá được; mỗi khách một đánh giá cho mỗi cây.
- Đánh giá **hiện ngay** và được tính vào điểm sao của cây. Nhân viên ẩn đánh giá không phù hợp bằng "Từ chối".
- Đánh giá đã bị từ chối mà khách sửa lại thì chuyển sang **chờ duyệt lại**, để khách không tự đăng lại nội dung shop đã gỡ.
- Shop **phản hồi** dưới đánh giá. Trang Việc cần làm nhắc "Đánh giá 1–2 sao chưa phản hồi" và "Đánh giá chờ duyệt lại".
- Khách có tab **"Chờ đánh giá"** trong Đơn hàng của tôi: các cây đã nhận mà chưa đánh giá, chấm sao và viết ngay tại chỗ.

## Hỏi đáp

- Khách hỏi dưới trang cây hoặc dưới bài viết. Câu trả lời của nhân viên được **ghim** lên đầu.
- Nhân viên ẩn / hiện câu hỏi không phù hợp. Không trả lời được vào câu hỏi đã ẩn.
- Trang Hỏi đáp của quản trị mặc định lọc **câu hỏi chưa trả lời**; trang Việc cần làm cũng đếm số này.

## Tin tức

- Viết bằng Markdown, có nút **Xem trước** (dựng ở server). HTML trong bài bị loại bỏ, link không an toàn bị chặn.
- Ảnh bìa và ảnh trong bài: JPG / PNG / WEBP / GIF, tối đa 4 MB, đổi tên ngẫu nhiên khi lưu. Ảnh bị gỡ khỏi bài (hoặc bài bị xóa) được
  xóa khỏi ổ đĩa nếu không bài nào khác còn dùng.
- **Hẹn giờ đăng**: chọn đăng với thời điểm trong tương lai; bài chỉ hiện khi tới giờ.

## Trang chủ

- **Slide ảnh đầu trang**: thêm, sửa, sắp thứ tự, bật / tắt. Slider tự chạy, có nút tạm dừng.
- **Sản phẩm hot**: cây bán chạy nhất trong 30 ngày (`shop.home.hot_days`), chỉ tính đơn chưa hủy / hoàn của cây đang bán.
- **Bong bóng liên hệ** (Zalo / Facebook / TikTok) ở góc trang: quản lý tại Kênh liên hệ; mỗi kênh chỉ nhận link đúng tên miền của kênh.
