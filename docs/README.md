# Tài liệu GreenGarden Shop

Chọn theo việc bạn cần:

| Bạn là / bạn cần | Đọc |
|---|---|
| **Tổng quan nhanh**: hệ thống có gì, luồng nghiệp vụ, kiểm thử, đề xuất cải tiến | [Báo cáo tổng kết](BAO-CAO-TONG-KET.md) |
| **Chủ shop, nhân viên**: shop vận hành thế nào, ai làm bước nào | [Luồng nghiệp vụ](nghiep-vu/README.md) |
| **Thao tác hằng ngày** theo vai trò | Sổ tay: [quản trị viên](so-tay/quan-tri-vien.md) · [NV bán hàng](so-tay/nv-ban-hang.md) · [NV kho](so-tay/nv-kho.md) · [khách hàng](so-tay/khach-hang.md) |
| **Cài đặt, triển khai, sao lưu, xử lý sự cố** | [Sổ tay vận hành (H7)](H7-van-hanh.md) |
| **Lập trình viên**: vì sao hệ thống thiết kế như vậy | [Quyết định kiến trúc (ADR)](adr/README.md) |
| **Kiểm thử tự động** kiểm những gì | [Rà soát luồng & phân quyền (H5)](H5-ra-soat-luong.md) |
| **Nghiệm thu**: tiêu chí, kết quả, thay đổi sau nghiệm thu, phần chưa kiểm được | [Báo cáo nghiệm thu (H8)](H8-nghiem-thu.md) |
| **Chất lượng code**: rà soát clean code theo luồng, đã sửa gì, đề xuất gì | [Rà soát clean code (H9)](H9-ra-soat-clean-code.md) |
| Hướng dẫn cho trợ lý lập trình (quy tắc code, lệnh, kiến trúc tóm tắt) | [`CLAUDE.md`](../CLAUDE.md) |

## Luồng nghiệp vụ

1. [Đặt hàng và thanh toán](nghiep-vu/01-dat-hang-va-thanh-toan.md)
2. [Xử lý đơn và giao hàng](nghiep-vu/02-xu-ly-don-va-giao-hang.md)
3. [Trả hàng và hoàn tiền](nghiep-vu/03-tra-hang-va-hoan-tien.md)
4. [Kho, từng chậu, kiểm kê, hàng lỗi](nghiep-vu/04-kho-tung-chau-kiem-ke-hang-loi.md)
5. [Nhập hàng và nhà cung cấp](nghiep-vu/05-nhap-hang-va-nha-cung-cap.md)
6. [Voucher, flash sale, hạng thành viên](nghiep-vu/06-voucher-flash-sale-hang-thanh-vien.md)
7. [Đánh giá, hỏi đáp, nội dung](nghiep-vu/07-danh-gia-hoi-dap-noi-dung.md)
8. [Việc cần làm, tìm nhanh, email, tác vụ nền](nghiep-vu/08-viec-can-lam-email-tac-vu-nen.md)

Sơ đồ trong tài liệu viết bằng Mermaid; GitHub tự vẽ khi xem file.

## Quy ước

- Tài liệu, giao diện, thông báo và commit đều bằng tiếng Việt.
- Tên hiển thị cho khách là **GreenGarden**. Một số định danh kỹ thuật giữ tên cũ có chủ ý: DB `green_life`, email mẫu `@greenlife.test`,
  thư mục `/var/www/greenlife`, tên file trong `deploy/`.
- Đổi chính sách kinh doanh ở `config/shop.php` hoặc trên trang quản trị, không sửa code.
- Thay đổi schema DB cần chủ shop duyệt, chỉ thêm migration mới (không sửa migration cũ), và ghi vào H8 (tiêu chí C2).
