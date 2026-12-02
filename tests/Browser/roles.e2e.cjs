/*
 * Kịch bản trình duyệt 4 vai trò (khách / NV bán hàng / NV kho / quản trị) — H5, bổ sung H8 (CSP, thanh toán lại, trang lỗi),
 * 26/11: quét mã từng chậu khi đóng gói, phiếu báo lỗi, in tem QR, bong bóng mạng xã hội. 30/11: tách NV kho / NV bán hàng.
 * 01/12: trang "Việc cần làm" (trang đầu của nhân viên), áp mã / đổi tỉnh ở trang đặt hàng không tải lại trang,
 *        ô tìm nhanh trên đầu trang quản trị (gợi ý theo quyền, Enter / máy quét ra trang kết quả).
 * 02/12: khung lọc danh sách cây khi chỉ có 1 kết quả, lập phiếu nhập bằng mã yêu cầu (không nhập lẻ, không ô giá).
 * Chuẩn bị: php artisan migrate:fresh --seed ; php artisan storage:link ; tạo NV bán hàng staff@greenlife.test và
 *           NV kho kho@greenlife.test (role warehouse), mật khẩu 123456 ;
 *           PAYMENT_GATEWAY=fake, APP_ENV=local ; php artisan serve
 * (Máy không có internet: thêm E2E_STUB_CDN=1 để giả lập CDN, vẫn kiểm được CSP)
 * Chạy:     npm i -D playwright && npx playwright install chromium && APP_URL=http://127.0.0.1:8000 node tests/Browser/roles.e2e.cjs
 * CI (01/12): job "e2e" trong .github/workflows/ci.yml chạy đúng các bước trên mỗi lần đẩy code; thoát mã 1 nếu có bước FAIL hoặc lỗi JS / 5xx.
 * Cuối cùng: php artisan shop:reconcile phải toàn ✓
 */
const { chromium } = require('playwright');
const B = process.env.APP_URL || 'http://127.0.0.1:8000';
(async () => {
  const browser = await chromium.launch();
  const errors = [];
  let failed = 0;
  const ctx = async () => { const c = await browser.newContext();
    // E2E_STUB_CDN=1: máy không ra được internet -> trả nội dung giả cho CDN/ảnh. CSP vẫn được trình duyệt áp
    // TRƯỚC khi gửi request, nên tài nguyên bị CSP chặn nhầm vẫn hiện lỗi "Refused to load" ở console.
    if (process.env.E2E_STUB_CDN) {
      await c.route(/^https:\/\/(cdn\.jsdelivr\.net|cdnjs\.cloudflare\.com|images\.unsplash\.com|placehold\.co|fonts\.(googleapis|gstatic)\.com)\//, r => {
        const u = r.request().url();
        const type = u.endsWith('.css') ? 'text/css' : u.endsWith('.js') ? 'application/javascript' : 'image/svg+xml';
        r.fulfill({ status: 200, contentType: type, body: type === 'image/svg+xml' ? '<svg xmlns="http://www.w3.org/2000/svg"/>' : '' });
      });
    }
    const p = await c.newPage();
    p.on('pageerror', e => errors.push('JS: ' + e.message));
    // H8: CSP (H6) chặn nhầm CSS/JS/font/ảnh -> trình duyệt báo ở console; test PHP không thấy được lỗi này
    p.on('console', m => { if (m.type() === 'error' && /Content Security Policy|Refused to/i.test(m.text())) errors.push('CSP: ' + m.text()); });
    p.on('requestfailed', r => { if (!/favicon/.test(r.url())) errors.push('Tải lỗi: ' + r.url() + ' ' + (r.failure() || {}).errorText); });
    p.on('response', r => { if (r.status() >= 500) errors.push('HTTP ' + r.status() + ' ' + r.url()); });
    p.on('dialog', d => d.accept()); return p; };
  // Chờ tới khi hàm (chạy trong trang) trả true. Dùng page.evaluate thay cho waitForFunction: vài bản Playwright chạy
  // waitForFunction bằng eval, bị chính CSP của shop chặn ('unsafe-eval' không được phép) dù trang không lỗi gì.
  const until = async (p, fn, arg = null, timeout = 5000) => {
    const end = Date.now() + timeout;
    for (;;) {
      if (await p.evaluate(fn, arg).catch(() => false)) return;     // trang đang chuyển: thử lại
      if (Date.now() > end) throw new Error('quá ' + timeout + 'ms chờ điều kiện trên trang');
      await p.waitForTimeout(100);
    }
  };
  const step = async (name, fn) => { try { await fn(); console.log('OK  ', name); } catch (e) { failed++; console.log('FAIL', name, '-', e.message.split('\n')[0]); } };
  const login = async (p, email) => { await p.goto(B + '/dang-nhap'); await p.fill('input[name=email]', email); await p.fill('input[name=password]', '123456');
    await Promise.all([p.waitForNavigation(), p.click('form[action$="dang-nhap"] button')]); };
  const click = async (p, text) => Promise.all([p.waitForNavigation(), p.click(text)]);
  // Mã các chậu "Trong kho" của 1 cây (trang Tra cứu chậu), mở ở tab phụ để không rời trang đang làm
  const shelfCodes = async (p, plantId, n) => { const t = await p.context().newPage(); await t.goto(B + '/admin/units?plant=' + plantId);
    const codes = await t.$$eval('.gg-code-grid a', as => as.map(a => new URL(a.href).searchParams.get('ma'))); await t.close(); return codes.slice(0, n); };
  // Máy quét USB = gõ mã rồi Enter vào ô quét; chờ trang báo nhận đúng mã đó
  const scan = async (p, input, code, okWord) => { await p.fill(input, code); await p.press(input, 'Enter');
    const shown = code.slice(0, 4) + '-' + code.slice(4);
    await until(p, ([w, c]) => [...document.querySelectorAll('[data-scan-status]')].some(s => s.textContent.includes(w + ' ' + c)), [okWord, shown]); };
  const expect = async (p, text) => { if (!(await p.content()).includes(text)) throw new Error('không thấy: ' + text); };

  const customer = await ctx(), staff = await ctx(), kho = await ctx(), admin = await ctx();
  await login(customer, 'khach@greenlife.test'); await login(staff, 'staff@greenlife.test'); await login(kho, 'kho@greenlife.test');
  await login(admin, 'admin@greenlife.test');
  let orderUrl;

  await step('đăng nhập: nhân viên vào trang Việc cần làm, quản trị viên vào Thống kê', async () => {
    for (const p of [staff, kho]) if (new URL(p.url()).pathname !== '/admin/viec-can-lam') throw new Error('nhân viên vào ' + p.url());
    if (new URL(admin.url()).pathname !== '/admin') throw new Error('quản trị viên vào ' + admin.url());
    await expect(kho, 'Việc cần làm'); await expect(admin, 'Thống kê kinh doanh');
  });

  // ===== KHÁCH: đặt COD
  await step('khách: thêm cây, đặt COD', async () => {
    await customer.goto(B + '/cay-canh/1'); await customer.fill('input[name=quantity]', '1');
    await click(customer, 'form[action*="gio-hang/them"] button');
    await customer.goto(B + '/dat-hang'); await customer.check('#pm-cod');
    await click(customer, '#submit-btn'); orderUrl = customer.url(); await expect(customer, 'Chờ xác nhận');
  });
  // ===== KHÁCH: ghi chú cho shop (trước khi shop xác nhận) + in hóa đơn
  await step('khách: thêm ghi chú cho shop, mở hóa đơn bán lẻ', async () => {
    await customer.fill('#order-note', 'Giao giờ hành chính E2E'); await click(customer, '#ghi-chu button');
    await expect(customer, 'Đã lưu ghi chú cho shop.');
    await customer.goto(orderUrl + '/hoa-don'); await expect(customer, 'HÓA ĐƠN BÁN LẺ'); await expect(customer, 'Giao giờ hành chính E2E');
    if (!(await customer.isVisible('#print-btn'))) throw new Error('thiếu nút in');
  });
  // ===== NHÂN VIÊN: xử lý đơn
  await step('NV bán hàng xác nhận -> NV kho quét mã từng chậu khi đóng gói -> giao -> hoàn thành', async () => {
    await staff.goto(B + '/admin/orders'); await click(staff, 'text=Chi tiết'); await expect(staff, 'Ghi chú của khách:');
    await click(staff, 'text=Xác nhận đơn'); await expect(staff, 'Bước tiếp theo do NV kho làm');
    if (await staff.isVisible('#dong-goi')) throw new Error('NV bán hàng thấy khung đóng gói');
    await kho.goto(B + '/admin/viec-can-lam'); await expect(kho, 'data-task="pack"');            // việc mới hiện trong hàng việc của NV kho
    if (!(await kho.isVisible('[data-testid="menu-tasks-count"]'))) throw new Error('menu không hiện số việc');
    await kho.goto(staff.url());
    if (!(await kho.isDisabled('[data-pack-submit]'))) throw new Error('chưa quét mà nút giao không bị khóa');
    if (await kho.isVisible('text=Hủy đơn')) throw new Error('NV kho thấy nút hủy đơn');
    const lines = JSON.parse(await kho.textContent('#dong-goi [data-pack-lines]'));
    for (const l of lines) {
      for (const code of await shelfCodes(kho, l.plant, l.qty)) await scan(kho, '#pack-scan-input', code, 'Đã nhận');   // máy quét USB: gõ mã + Enter
    }
    await kho.fill('input[name=shipping_carrier]', 'GHN'); await kho.fill('input[name=tracking_code]', 'E2E-STAFF');
    await click(kho, 'text=Giao cho vận chuyển'); await expect(kho, 'Đã giao cho đơn vị vận chuyển');
    await click(kho, 'text=Giao thành công'); await expect(kho, 'Đơn đã hoàn thành');
  });
  await step('NV kho: lập phiếu báo lỗi bằng quét tem; quản trị viên duyệt -> xuất hủy', async () => {
    const [code] = await shelfCodes(kho, 2, 1);
    await kho.goto(B + '/admin/defect-reports/create'); await scan(kho, '#defect-scan-input', code, 'Đã thêm');
    await click(kho, 'text=Gửi phiếu chờ duyệt'); await expect(kho, 'chờ quản trị viên duyệt');
    const url = kho.url();
    await admin.goto(url); await click(admin, 'text=Duyệt & xuất hủy 1 chậu'); await expect(admin, 'Đã duyệt, đã xuất hủy');
  });
  await step('in tem QR: trang tem vẽ được mã QR (thư viện tự host, CSP cho phép)', async () => {
    await kho.goto(B + '/admin/units/labels?plant=3');
    const svgs = await kho.$$eval('.label .qr svg', s => s.length), labels = await kho.$$eval('.label', s => s.length);
    if (!labels || svgs !== labels) throw new Error('QR vẽ ' + svgs + '/' + labels + ' tem');
  });
  await step('nhân viên: không thấy menu quản trị tiền / mã / hạng', async () => {
    await staff.goto(B + '/admin'); const html = await staff.content();
    if (html.includes('Mã giảm giá') || html.includes('Hạng thành viên')) throw new Error('nhân viên thấy menu chỉ dành cho quản trị');
    await staff.goto(B + '/admin/coupons');                                       // không có quyền -> về trang đầu của nhân viên (Việc cần làm) + thông báo nổi
    if (new URL(staff.url()).pathname !== '/admin/viec-can-lam') throw new Error('không bị chuyển về trang đầu: ' + staff.url());
    if (!(await staff.isVisible('.gg-toast.error'))) throw new Error('thiếu thông báo nổi "không có quyền"');
    await expect(staff, 'Bạn không có quyền truy cập trang đó.');
  });
  // ===== KHÁCH: sổ địa chỉ chọn Tỉnh -> Phường/xã (K9: tải danh sách xã bằng JS, CSP vẫn áp)
  await step('khách: thêm vào giỏ từ giữa trang danh sách -> giữ nguyên chỗ cuộn, thông báo nổi', async () => {
    await customer.goto(B + '/cay-canh'); const btn = (await customer.$$('form[action*="/gio-hang/them/"] button'))[5];
    await btn.scrollIntoViewIfNeeded(); const before = await customer.evaluate(() => scrollY);
    await Promise.all([customer.waitForNavigation(), btn.click()]); await customer.waitForSelector('.gg-toast.success');
    const after = await customer.evaluate(() => scrollY);
    if (before < 200 || Math.abs(after - before) > 40) throw new Error('trang nhảy: ' + before + ' -> ' + after);
  });
  // 02/12: lớp "gg-suggest-host" của ô gợi ý tìm từng đè kiểu sticky của khung lọc thành relative (+ top 96px): khung tụt xuống,
  // đè chân trang khi trang chỉ có 1 cây
  await step('khách: tìm ra đúng 1 cây -> khung lọc vẫn đúng chỗ, không đè chân trang', async () => {
    await customer.goto(B + '/cay-canh?keyword=' + encodeURIComponent('Kim Ngân'));
    const n = await customer.$$eval('.plant-card', c => c.length); if (n !== 1) throw new Error('cần đúng 1 kết quả, thấy ' + n);
    const r = await customer.evaluate(() => { const f = document.querySelector('.gg-filter'), box = e => e.getBoundingClientRect();
      return { pos: getComputedStyle(f).position, top: box(f).top, parentTop: box(f.parentElement).top, bottom: box(f).bottom,
        footer: box(document.querySelector('footer')).top }; });
    if (r.pos !== 'sticky') throw new Error('khung lọc không "dính" (sticky): ' + r.pos);
    if (Math.abs(r.top - r.parentTop) > 2) throw new Error('khung lọc tụt ' + Math.round(r.top - r.parentTop) + 'px so với chỗ của nó');
    if (r.bottom > r.footer) throw new Error('khung lọc đè chân trang');
  });
  await step('khách: bong bóng mạng xã hội mở / đóng, link mở tab mới', async () => {
    await customer.goto(B + '/'); await customer.click('.gg-social-toggle');
    const links = await customer.$$eval('.gg-social-item', as => as.filter(a => a.getBoundingClientRect().width > 0 && a.target === '_blank').length);
    if (links < 1) throw new Error('không thấy kênh liên hệ'); await customer.click('.gg-social-toggle');
  });
  await step('khách: sổ địa chỉ — đổi tỉnh thì tải danh sách phường/xã', async () => {
    await customer.goto(B + '/tai-khoan/dia-chi'); await customer.selectOption('#f-province', 'Thành phố Đà Nẵng');
    await until(customer, () => [...document.querySelectorAll('#f-ward option')].some(o => o.value === 'Phường Hải Châu'));
  });
  // ===== KHÁCH: đánh giá + hỏi đáp
  await step('khách: đánh giá cây đã nhận + đặt câu hỏi', async () => {
    await customer.goto(B + '/cay-canh/1'); await customer.selectOption('select[name=rating]', '5');
    await customer.fill('textarea[name=content] >> nth=0', 'Cây khỏe, đóng gói kỹ');
    await click(customer, 'form[action$="danh-gia"] button'); await expect(customer, 'Đã hiển thị');   // K11: đăng ngay, không chờ duyệt
    await expect(customer, 'Cây khỏe, đóng gói kỹ</div>');
    await customer.fill('form[action$="hoi-dap"] textarea', 'Bao lâu thay chậu một lần?');
    await click(customer, 'form[action$="hoi-dap"] textarea >> xpath=../button'); await expect(customer, 'Bao lâu thay chậu');
  });
  // ===== NHÂN VIÊN: xem đánh giá vừa đăng, trả lời hỏi đáp, lập yêu cầu nhập
  await step('nhân viên: thấy đánh giá đang hiển thị + trả lời hỏi đáp', async () => {
    await staff.goto(B + '/admin/reviews'); await expect(staff, 'Cây khỏe, đóng gói kỹ'); await expect(staff, 'Từ chối');
    await staff.goto(B + '/admin/comments'); await staff.fill('input[name=content]', 'Khoảng 1 năm bạn nhé.'); await click(staff, 'button:has-text("Trả lời")');
    await customer.goto(B + '/cay-canh/1'); await expect(customer, 'Shop trả lời'); await expect(customer, '5</strong>/5');
  });
  // ===== NHÂN VIÊN: slide trang chủ (tắt 1 slide -> trang chủ bớt 1)
  await step('nhân viên: tắt 1 slide -> trang chủ còn 4 slide, vẫn có mục sản phẩm hot', async () => {
    await staff.goto(B + '/admin/slides'); await click(staff, '.gg-panel >> nth=0 >> text=Sửa');
    await staff.uncheck('#is_active'); await click(staff, 'button:has-text("Lưu slide")'); await expect(staff, 'Đã cập nhật slide.');
    await customer.goto(B + '/'); const n = await customer.$$eval('.gg-slide', l => l.length);
    if (n !== 4) throw new Error('số slide trên trang chủ: ' + n);
    await expect(customer, 'Sản phẩm hot');
  });
  // ===== NHÂN VIÊN: đăng tin tức có ảnh (tải ảnh lên qua nút "Chèn ảnh" + ảnh bìa)
  await step('nhân viên: viết bài, chèn ảnh, đăng -> khách đọc được, ảnh hiện', async () => {
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');   // ảnh PNG 1×1
    await staff.goto(B + '/admin/articles/create');
    await staff.fill('#title', 'Bài E2E: chăm cây mùa mưa'); await staff.fill('#summary', 'Tóm tắt bài E2E');
    await staff.fill('#content', 'Mùa mưa cần giảm tưới.\n\n## Lưu ý\n\n- Kê chậu cao');
    await staff.setInputFiles('[data-md-image]', { name: 'trong-bai.png', mimeType: 'image/png', buffer: png });
    await until(staff, () => document.querySelector('#content').value.includes('](/storage/articles/'));
    await staff.setInputFiles('#cover', { name: 'bia.png', mimeType: 'image/png', buffer: png });
    await staff.check('#st-pub'); await click(staff, '#article-form button.btn-green.w-100'); await expect(staff, 'Đã đăng bài.');
    await customer.goto(B + '/tin-tuc'); await expect(customer, 'Bài E2E: chăm cây mùa mưa');
    await customer.click('text=Bài E2E: chăm cây mùa mưa'); await customer.waitForLoadState();
    await expect(customer, '<h2>Lưu ý</h2>');
    const imgs = await customer.$$eval('.gg-article-cover img, .gg-article-body img', l => l.map(i => i.complete && i.naturalWidth > 0 && i.getAttribute('src').startsWith('/storage/articles/')));
    if (imgs.length !== 2 || imgs.includes(false)) throw new Error('ảnh bài viết không hiện: ' + JSON.stringify(imgs));
  });
  await step('NV kho: lập yêu cầu nhập từ cây dưới ngưỡng, gửi duyệt, KHÔNG tự duyệt được', async () => {
    await kho.goto(B + '/admin/purchase-requests'); await click(kho, 'text=Lập từ cây dưới ngưỡng');
    await click(kho, 'button:has-text("Gửi duyệt")'); await expect(kho, 'Chờ quản trị viên khác người lập duyệt');
  });
  // ===== QUẢN TRỊ: duyệt yêu cầu nhập; nhân viên nhập kho
  await step('quản trị: duyệt yêu cầu nhập; NV kho gõ mã yêu cầu -> phiếu nhập tự điền (không ô giá, không nhập lẻ) -> nhập kho', async () => {
    await admin.goto(B + '/admin/purchase-requests'); await click(admin, 'text=Chi tiết');
    await click(admin, 'text=Duyệt (theo số'); await expect(admin, 'Đã duyệt');
    await kho.goto(B + '/admin/purchase-requests'); await click(kho, 'text=Chi tiết');
    await click(kho, 'button:has-text("Đã đặt hàng với NCC")'); await expect(kho, 'Đã ghi nhận đặt hàng nhà cung cấp');   // bắt buộc từ 30/11
    const code = ((await kho.content()).match(/YCN-\d{4}-\d{4}/) || [])[0]; if (!code) throw new Error('không thấy mã yêu cầu');
    // 02/12: trang Lập phiếu nhập chỉ nhận mã yêu cầu; gõ đúng mã thì trang tự mở thông tin (code-autofill.js), không cần bấm
    await kho.goto(B + '/admin/goods-receipts'); await click(kho, '[data-testid="receipt-create"]');
    if (await kho.$('select[name="supplier_id"]')) throw new Error('còn form nhập lẻ (chọn NCC)');
    await Promise.all([kho.waitForNavigation(), kho.fill('#receipt-code', code.toLowerCase())]);
    if (!(await kho.$('[data-testid="receipt-lines"] input[name$="[quantity_received]"]'))) throw new Error('không tự điền dòng hàng');
    if (await kho.$('input[name$="[unit_cost]"]')) throw new Error('còn ô giá nhập');
    await click(kho, 'text=Lưu phiếu nháp');
    await click(kho, 'button:has-text("Nhập kho")'); await expect(kho, 'Đã nhập kho');
  });
  // ===== KHÁCH: đơn VNPay rồi hủy -> quản trị hoàn tiền
  await step('khách: đơn VNPay, thanh toán, tự hủy', async () => {
    await customer.goto(B + '/cay-canh/3'); await click(customer, 'form[action*="gio-hang/them"] button');
    await customer.goto(B + '/dat-hang'); await customer.check('#pm-vnpay');
    await Promise.all([customer.waitForURL(/gia-lap/), customer.click('#submit-btn')]);
    await Promise.all([customer.waitForURL(/don-hang\/GL/), customer.click('text=Thanh toán thành công')]);
    await customer.fill('form[action$="huy"] input[name=reason]', 'Đặt nhầm'); await click(customer, 'text=Hủy đơn hàng');
    await expect(customer, 'Chờ hoàn tiền');
  });
  await step('khách: VNPay thất bại -> bấm nút Thanh toán (POST) trên trang đơn -> thành công', async () => {
    await customer.goto(B + '/cay-canh/2'); await click(customer, 'form[action*="gio-hang/them"] button');
    await customer.goto(B + '/dat-hang'); await customer.check('#pm-vnpay');
    await Promise.all([customer.waitForURL(/gia-lap/), customer.click('#submit-btn')]);
    await Promise.all([customer.waitForURL(/don-hang\/GL/), customer.click('text=Hủy / thất bại')]);
    await expect(customer, 'Chờ thanh toán');
    await Promise.all([customer.waitForURL(/gia-lap/), customer.click('form[action$="thanh-toan"] button')]);
    await Promise.all([customer.waitForURL(/don-hang\/GL/), customer.click('text=Thanh toán thành công')]);
    await expect(customer, 'Thanh toán thành công');
  });
  await step('quản trị: xác nhận đã hoàn tiền', async () => {
    await admin.goto(B + '/admin/orders?payment_status=refund_pending'); await click(admin, 'text=Chi tiết');
    await admin.fill('input[name=provider_ref]', 'VNP-RF-E2E'); await click(admin, 'button:has-text("Đã hoàn")');
    await expect(admin, 'Đã hoàn tiền');
  });
  await step('quản trị: tạo mã giảm giá; khách áp mã tại chỗ (không mất địa chỉ đang gõ), đổi tỉnh thì tính lại', async () => {
    await admin.goto(B + '/admin/coupons/create'); await admin.fill('input[name=code]', 'E2E15'); await admin.fill('input[name=name]', 'E2E');
    await admin.fill('input[name=value]', '15'); await click(admin, 'button:has-text("Lưu")'); await expect(admin, 'E2E15');
    await customer.goto(B + '/cay-canh/5'); await click(customer, 'form[action*="gio-hang/them"] button');
    await customer.goto(B + '/dat-hang'); await customer.fill('#f-address_line', '99 Đường E2E');
    await customer.click('[data-testid="voucher-open"]');                         // 01/12: danh sách mã chỉ mở khi bấm "Mã của tôi"
    await customer.fill('input[name=coupon_code][type=text]', 'e2e15');
    await customer.click('form.input-group[action$="ap-ma"] button');            // JS gửi tại chỗ, không tải lại trang
    await until(customer, () => document.querySelector('[data-checkout-summary]').textContent.replace(/\s+/g, ' ').includes('Đang dùng mã E2E15'));
    if ((await customer.inputValue('#f-address_line')) !== '99 Đường E2E') throw new Error('mất địa chỉ đang gõ');
    await Promise.all([customer.waitForResponse(r => r.url().includes('/dat-hang/phi-ship') && r.ok()), customer.selectOption('#f-province', 'Thành phố Hà Nội')]);
    await customer.waitForTimeout(200);
    const totals = await customer.$$eval('[data-quote-total]', l => l.map(e => e.textContent.trim()));
    const expected = await customer.inputValue('[data-quote-total-input]');
    if (new Set(totals).size !== 1 || totals[0].replace(/\D/g, '') !== expected) throw new Error('tổng không khớp: ' + totals.join(' / ') + ' vs ' + expected);
    await expect(customer, 'Mã E2E15');
  });
  await step('ô tìm nhanh trên đầu trang: NV kho gõ / quét mã chậu, NV bán hàng tìm đơn; mỗi người chỉ thấy phần của mình', async () => {
    const [code] = await shelfCodes(kho, 3, 1), shown = code.slice(0, 4) + '-' + code.slice(4);
    const names = async p => p.$$eval('.gg-admin-search .gg-suggest-name', l => l.map(e => e.textContent));
    await kho.goto(B + '/admin/viec-can-lam');
    await kho.fill('#admin-search-input', shown.toLowerCase());                         // gõ tay: chữ thường, có gạch vẫn khớp
    await kho.waitForSelector('.gg-admin-search .gg-suggest:not([hidden]) .gg-suggest-item', { timeout: 5000 });
    if (!(await names(kho)).includes('Chậu ' + shown)) throw new Error('gợi ý thiếu chậu: ' + (await names(kho)).join(' | '));
    await kho.fill('#admin-search-input', code);                                          // máy quét USB: mã + Enter -> trang kết quả
    await Promise.all([kho.waitForNavigation(), kho.press('#admin-search-input', 'Enter')]);
    if (new URL(kho.url()).pathname !== '/admin/tim-kiem') throw new Error('Enter không ra trang kết quả: ' + kho.url());
    await click(kho, '[data-testid="search-group-units"] a.gg-search-hit'); await expect(kho, shown);
    const orderCode = new URL(orderUrl).pathname.split('/').pop();
    await staff.goto(B + '/admin/viec-can-lam'); await staff.fill('#admin-search-input', orderCode.slice(0, -2));
    const hit = '.gg-admin-search a.gg-suggest-item:has-text("' + orderCode + '")';
    await staff.waitForSelector(hit, { timeout: 5000 });
    await Promise.all([staff.waitForNavigation(), staff.click(hit)]);
    if (!/^\/admin\/orders\/\d+$/.test(new URL(staff.url()).pathname)) throw new Error('không mở được đơn: ' + staff.url());
    await expect(staff, orderCode);
    await staff.goto(B + '/admin/tim-kiem?q=' + code); await expect(staff, 'data-testid="search-empty"');   // NV bán hàng không thấy chậu
  });
  await step('quản trị trên điện thoại (390px): các trang danh sách không tràn ngang', async () => {
    await admin.setViewportSize({ width: 390, height: 844 });
    for (const u of ['/admin', '/admin/viec-can-lam', '/admin/orders', '/admin/articles', '/admin/slides', '/admin/plants', '/admin/inventory', '/admin/coupons', '/admin/customers', '/admin/tiers', '/admin/purchase-requests', '/admin/goods-receipts', '/admin/suppliers', '/admin/tim-kiem?q=0']) {
      await admin.goto(B + u); const w = await admin.evaluate(() => document.documentElement.scrollWidth);
      if (w > 391) throw new Error(u + ' tràn ngang: ' + w + 'px');
    }
    // Ô tìm nhanh hiện trên điện thoại; danh sách gợi ý mở ra không làm trang tràn ngang
    if (!(await admin.isVisible('#admin-search-input'))) throw new Error('điện thoại không thấy ô tìm nhanh');
    await admin.fill('#admin-search-input', 'GL'); await admin.waitForSelector('.gg-admin-search .gg-suggest:not([hidden])', { timeout: 5000 });
    const w = await admin.evaluate(() => document.documentElement.scrollWidth);
    if (w > 391) throw new Error('gợi ý tìm nhanh tràn ngang: ' + w + 'px');
    await admin.setViewportSize({ width: 1280, height: 720 });
  });
  await step('trang lỗi 404 tiếng Việt; link không có quyền -> về trang chủ, thông báo nổi đóng được', async () => {
    const r = await customer.goto(B + '/khong-co-trang-nay'); if (r.status() !== 404) throw new Error('404? ' + r.status());
    await expect(customer, 'Không tìm thấy trang');
    await customer.goto(B + '/admin'); if (new URL(customer.url()).pathname !== '/') throw new Error('không về trang chủ: ' + customer.url());
    const pos = await customer.$eval('.gg-toast.error', t => getComputedStyle(t.parentElement).position);
    if (pos !== 'fixed') throw new Error('thông báo không nổi: ' + pos);
    await customer.click('.gg-toast.error [data-toast-close]'); await customer.waitForSelector('.gg-toast.error', { state: 'detached', timeout: 2000 });
    const h = await customer.goto(B + '/'); const csp = h.headers()['content-security-policy'] || '';
    if (!csp.includes("frame-ancestors 'none'")) throw new Error('thiếu CSP');
  });
  console.log(errors.length ? 'LỖI JS/5xx:\n' + errors.join('\n') : 'Không có lỗi JS / 5xx.');
  console.log(failed ? `${failed} bước FAIL` : 'TẤT CẢ BƯỚC ĐẠT');
  await browser.close();
  process.exitCode = failed || errors.length ? 1 : 0;                 // CI (job e2e) đỏ khi có bước hỏng hoặc lỗi JS / 5xx / CSP
})();
