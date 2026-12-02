# ADR-008: Một quản trị viên: nhân viên lập, quản trị viên duyệt; mỗi vai trò có hàng việc riêng

**Status:** Accepted · **Date:** 2026-12-01 · **Deciders:** chủ shop

## Context
Nhiều luồng có luật "người duyệt phải khác người lập" (4 mắt): yêu cầu nhập, phiếu nhập lẻ, phiếu báo lỗi, phiếu điều chỉnh nhập,
phiếu kiểm kê thất lạc lớn. Hai luật được giữ cả ở tầng DB (`chk_dr_four_eyes`, `chk_ra_four_eyes`).
Shop thực tế chỉ có **một** quản trị viên (chủ shop, 01/12). Khi chính quản trị viên lập chứng từ thì không còn ai đủ quyền duyệt:
chứng từ kẹt vĩnh viễn. Ngoài ra, việc chờ xử lý nằm rải rác ở nhiều trang; nhân viên phải tự đi tìm, quản trị viên dễ quên xác nhận
chuyển khoản (đơn tự hủy sau 24 giờ dù khách đã trả tiền).

## Decision
1. **Nhân viên lập, quản trị viên duyệt.** Service từ chối quản trị viên lập: phiếu kiểm kê, phiếu báo lỗi, phiếu điều chỉnh nhập,
   phiếu nhập lẻ, yêu cầu nhập, flash sale; nút lập bị ẩn, trang lập chuyển hướng. Quản trị viên không nhận hàng hoàn có chậu hỏng
   (phiếu báo lỗi tự sinh sẽ đứng tên người nhận). Phiếu kiểm kê: NV kho lập và quét, chỉ quản trị viên chốt.
2. **Người làm hàng không quyết tiền.** Nhận hàng hoàn không có ô tiền: đề xuất hoàn = toàn bộ số còn hoàn được;
   quản trị viên chốt số thực chuyển.
3. **Mỗi vai trò có hàng việc** (`WorkQueueService`, trang `admin.tasks`): danh sách việc theo nhóm quyền, số việc trên menu,
   trang đầu của nhân viên. Quản trị viên có khu "Chờ quản trị viên duyệt"; trang Thống kê chỉ có một dải "Chờ bạn duyệt".
4. **Email nhắc việc tiền**: đơn chuyển khoản mới báo quản trị viên ngay, nhắc một lần trước giờ tự hủy.

## Options Considered

### A: Bỏ luật 4 mắt khi shop chỉ có một quản trị viên
**Cons:** mất kiểm soát chéo đúng ở những chứng từ làm thay đổi kho và giá vốn (xuất hủy, trả NCC, nhập lẻ). Loại.

### B: Cho quản trị viên tự duyệt chứng từ của mình khi không có quản trị viên nào khác
**Cons:** phải sửa CHECK ở tầng DB (đổi schema), và vẫn là một người vừa lập vừa duyệt. Loại.

### C: Nhân viên lập, quản trị viên duyệt (chọn)
| Dimension | Assessment |
|---|---|
| Complexity | Thấp: chặn ở service + ẩn nút, không đổi schema |
| Kiểm soát | Giữ nguyên 4 mắt: luôn có 2 người (nhân viên lập, chủ shop duyệt) |
| Vận hành | Cần ít nhất 1 NV kho và 1 NV bán hàng (đã ghi trong H7) |

### D (hàng việc): mỗi trang danh sách tự lọc "việc của tôi"
**Cons:** nhân viên vẫn phải mở từng trang; không có một chỗ nhìn tổng. Trang riêng + số trên menu rẻ hơn và rõ hơn.

## Trade-off Analysis
C giữ nguyên các ràng buộc đã có test và DB bảo vệ, chỉ đổi **ai được bấm nút lập**. Cái giá là quản trị viên không tự làm được
một số việc khi thiếu người; điều này được chấp nhận vì đó chính là mục đích của 4 mắt.
Hàng việc là trang **chỉ đọc**, số câu SQL cố định (một câu đếm mọi việc bằng truy vấn con, cộng tối đa 5 câu xem trước),
menu và trang dùng chung kết quả trong request, nên thêm vào mọi trang quản trị chỉ tốn một câu SQL.

## Consequences
- Dễ hơn: không bao giờ kẹt chứng từ; mỗi người mở máy là thấy việc của mình; quản trị viên không quên tiền chuyển khoản.
- Khó hơn: thêm luồng mới cần trả lời "ai lập, ai duyệt" và thêm một mục vào `WorkQueueService::definitions()` nếu có việc chờ.
- Khung "Việc cần làm" cũ trên trang Thống kê (bỏ theo yêu cầu 24/11) không được đưa lại; `DashboardTrendTest` chặn việc này.
- Cần xem lại nếu shop có thêm quản trị viên thứ hai: các chặn ở service vẫn đúng, nhưng có thể nới để quản trị viên lập và
  một quản trị viên khác duyệt.

## Action Items
1. [x] Test: `FlowReview01Test`, `StockCountTest`, `DefectReportTest`, `ReceiptAdjustmentTest`, `PurchasingTest`, `QueryBudgetTest` (trang Việc cần làm)
2. [x] Tài liệu: [luồng nghiệp vụ](../nghiep-vu/README.md), [sổ tay quản trị viên](../so-tay/quan-tri-vien.md)

## Cập nhật 02/12/2026

Chủ shop: "bỏ nhập lẻ", "bỏ mục giá". **Không còn phiếu nhập lẻ**: mọi phiếu nhập đi theo một yêu cầu nhập đã được quản trị viên duyệt
và đã đặt nhà cung cấp, nên luật "phiếu lẻ phải do quản trị viên khác người lập nhập kho" chỉ còn cho phiếu nháp lẻ cũ. Giá nhập
nằm trên yêu cầu nhập (phải > 0 khi gửi duyệt) và quản trị viên duyệt cùng số lượng; phiếu nhập lấy đúng giá đó, NV kho chỉ đếm hàng.
Đây là nguyên tắc 2 ("người làm hàng không quyết tiền") áp sang nhập hàng; giá trên hóa đơn khác thì sửa qua phiếu điều chỉnh nhập,
cũng do quản trị viên duyệt.
