<?php

namespace Tests\Unit;

use App\Services\Orders\Qris;
use PHPUnit\Framework\TestCase;

class QrisTest extends TestCase
{
    private static function tlv(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** QRIS statis contoh (struktur EMVCo seperti QRIS bank), opsional dengan tag tip 55. */
    public static function staticQris(bool $tip = false): string
    {
        $merchant = self::tlv('00', 'ID.CO.QRIS.WWW').self::tlv('01', '936000000000000001').self::tlv('02', 'ID1234567890123').self::tlv('03', 'UMI');
        $body = self::tlv('00', '01').self::tlv('01', '11').self::tlv('26', $merchant).self::tlv('52', '5814').self::tlv('53', '360')
            .($tip ? self::tlv('55', '01') : '')
            .self::tlv('58', 'ID').self::tlv('59', 'SUDAYA COFFEE').self::tlv('60', 'JAKARTA').self::tlv('61', '12345').'6304';

        return $body.Qris::crc($body);
    }

    public function test_crc_sesuai_nilai_cek_standar(): void
    {
        // Nilai cek resmi CRC-16/CCITT-FALSE untuk "123456789".
        $this->assertSame('29B1', Qris::crc('123456789'));
    }

    public function test_validasi_qris_statis(): void
    {
        $qris = self::staticQris();
        $this->assertSame($qris, Qris::normalize("  {$qris}\n"));
        $this->assertNull(Qris::normalize(substr($qris, 0, -4).'0000'), 'CRC salah ditolak');
        $this->assertNull(Qris::normalize('https://sudayacoffee.com'), 'QR biasa ditolak');
        $this->assertNull(Qris::normalize(''));
        $this->assertNull(Qris::normalize(null));
        $this->assertNull(Qris::normalize(str_replace('5303360', '5303840', $qris)), 'mata uang selain rupiah ditolak');
    }

    public function test_nominal_terisi_dan_crc_baru(): void
    {
        $dynamic = Qris::withAmount(self::staticQris(tip: true), 15000);

        $this->assertStringStartsWith('000201010212', $dynamic, 'ditandai dinamis');
        $this->assertStringContainsString('5303360540515000', $dynamic, 'nominal tepat setelah mata uang');
        $this->assertStringNotContainsString('550201', $dynamic, 'tag tip dibuang');
        $this->assertStringContainsString('5913SUDAYA COFFEE', $dynamic, 'data merchant tetap');
        $this->assertSame($dynamic, Qris::normalize($dynamic), 'CRC baru sah');
    }
}
