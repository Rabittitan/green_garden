<?php

namespace Tests\Unit\Support;

use App\Support\VietQr;
use PHPUnit\Framework\TestCase;

/** 02/12: chuỗi VietQR (NAPAS 247 / EMVCo) cho mã QR chuyển khoản trên trang đơn. */
class VietQrTest extends TestCase
{
    /**
     * Tách chuỗi TLV (mã 2 số + độ dài 2 số + giá trị) thành mảng mã => giá trị.
     *
     * @return array<string, string>
     */
    private function tlv(string $s): array
    {
        $out = [];
        for ($i = 0; $i < strlen($s);) {
            $id = substr($s, $i, 2);
            $len = (int) substr($s, $i + 2, 2);
            $out[$id] = substr($s, $i + 4, $len);
            $i += 4 + $len;
        }

        return $out;
    }

    public function test_crc_is_ccitt_false(): void
    {
        $this->assertSame('29B1', VietQr::crc16('123456789'));               // giá trị kiểm chuẩn của CRC-16/CCITT-FALSE
        $this->assertSame('FFFF', VietQr::crc16(''));
    }

    public function test_payload_has_the_napas_fields_and_a_valid_crc(): void
    {
        $qr = VietQr::payload('970436', '0011 0123 45678', 100000, 'GG261202ABC234');

        $this->assertStringStartsWith('00020101021238570010A00000072701270006970436011300110123456780208QRIBFTTA53037045406100000', (string) $qr);
        $top = $this->tlv((string) $qr);
        $this->assertSame(['00', '01', '38', '53', '54', '58', '62', '63'], array_map('strval', array_keys($top)));   // PHP đổi khóa "38" thành số
        $this->assertSame(['01', '12', '704', '100000', 'VN'], [$top['00'], $top['01'], $top['53'], $top['54'], $top['58']]);
        $merchant = $this->tlv($top['38']);
        $this->assertSame([VietQr::NAPAS_GUID, VietQr::SERVICE_TO_ACCOUNT], [$merchant['00'], $merchant['02']]);
        $this->assertSame(['970436', '0011012345678'], array_values($this->tlv($merchant['01'])));
        $this->assertSame(['08' => 'GG261202ABC234'], $this->tlv($top['62']));                      // "08" giữ dạng chuỗi
        $this->assertSame(VietQr::crc16(substr((string) $qr, 0, -4)), $top['63']);   // CRC tính trên cả "6304"
        $this->assertStringEndsWith('6304'.$top['63'], (string) $qr);
    }

    public function test_memo_is_plain_ascii_and_short(): void
    {
        $this->assertSame('Don hang GG 123 Dang', VietQr::memo('Đơn hàng #GG-123 (Đặng)'));
        $this->assertSame(25, strlen(VietQr::memo(str_repeat('ABCDE ', 10))));
        $this->assertSame('', VietQr::memo('###'));
        $this->assertStringNotContainsString('62', substr((string) VietQr::payload('970436', '123', 5000, '###'), 60));   // nội dung rỗng: bỏ trường 62
    }

    public function test_missing_or_wrong_bank_data_gives_no_qr(): void
    {
        foreach ([['', '0011012345678', 1000], ['97043', '0011012345678', 1000], ['970436', '', 1000], ['970436', '0011-0123', 1000],
            ['970436', '0011012345678', 0], ['970436', str_repeat('1', 20), 1000]] as [$bin, $acct, $amount]) {
            $this->assertNull(VietQr::payload($bin, $acct, $amount, 'GG1'), "{$bin} / {$acct} / {$amount}");
        }
    }
}
