<?php

namespace App\Services\Orders;

/**
 * Kode QRIS (format EMVCo: TLV dua digit id + dua digit panjang + nilai, ditutup CRC16 tag 63).
 * Dari QRIS statis outlet dibuat QR per pesanan dengan nominal terisi (tag 54), sehingga pelanggan
 * tidak mengetik nominal. Bukan QRIS dinamis resmi dari penyedia: pembayaran tetap dikonfirmasi kasir.
 */
final class Qris
{
    private const MAX_LENGTH = 512;

    /** Payload QRIS statis yang sah (format + CRC), atau null. */
    public static function normalize(mixed $payload): ?string
    {
        if (! is_string($payload)) {
            return null;
        }
        $payload = trim($payload);
        if ($payload === '' || strlen($payload) > self::MAX_LENGTH || preg_match('/^[\x20-\x7E]+$/', $payload) !== 1) {
            return null;
        }
        $pairs = self::parse($payload);
        $tags = $pairs === null ? null : self::map($pairs);
        if ($tags === null || ($tags['00'] ?? null) !== '01' || ($tags['53'] ?? null) !== '360' || ! isset($tags['58'], $tags['59'], $tags['63'])) {
            return null;
        }
        // CRC dihitung atas seluruh isi sampai "6304".
        if (strtoupper($tags['63']) !== self::crc(substr($payload, 0, -4))) {
            return null;
        }

        return $payload;
    }

    /** QR berisi nominal pesanan (rupiah bulat) dari payload statis yang sudah divalidasi. */
    public static function withAmount(string $payload, int $amount): string
    {
        $pairs = self::parse($payload) ?? throw new \InvalidArgumentException('Payload QRIS tidak sah.');
        $hasType = isset(self::map($pairs)['01']);
        $out = '';
        foreach ($pairs as [$id, $value]) {
            // 54 nominal lama, 55–57 tip/biaya layanan (tidak dipakai), 63 CRC dihitung ulang.
            if (in_array($id, ['54', '55', '56', '57', '63'], true)) {
                continue;
            }
            if ($id === '01') {
                $value = '12'; // 11 = statis, 12 = dinamis (sekali pakai dengan nominal)
            }
            $out .= self::field($id, $value);
            if ($id === '00' && ! $hasType) {
                $out .= self::field('01', '12');
            }
            if ($id === '53') {
                $out .= self::field('54', (string) $amount);
            }
        }
        $out .= '6304';

        return $out.self::crc($out);
    }

    /** CRC-16/CCITT-FALSE (poly 0x1021, awal 0xFFFF), 4 digit hex huruf besar. */
    public static function crc(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return sprintf('%04X', $crc);
    }

    /** @return list<array{0: string, 1: string}>|null tag tingkat atas [id, nilai], urutan asli */
    private static function parse(string $payload): ?array
    {
        $tags = [];
        $i = 0;
        $n = strlen($payload);
        while ($i < $n) {
            if ($i + 4 > $n || ! ctype_digit(substr($payload, $i, 4))) {
                return null;
            }
            $id = substr($payload, $i, 2);
            $len = (int) substr($payload, $i + 2, 2);
            if ($i + 4 + $len > $n || in_array($id, array_column($tags, 0), true)) {
                return null;
            }
            $tags[] = [$id, substr($payload, $i + 4, $len)];
            $i += 4 + $len;
        }

        // Tag 63 (CRC) wajib paling akhir.
        return $tags !== [] && end($tags)[0] === '63' ? $tags : null;
    }

    /**
     * Peta id → nilai, hanya untuk pencarian isset/[]: PHP mengubah kunci seperti "63" menjadi
     * integer, jadi urutan dan perbandingan ketat memakai daftar pasangan dari parse().
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, string>
     */
    private static function map(array $pairs): array
    {
        $map = [];
        foreach ($pairs as [$id, $value]) {
            $map[$id] = $value;
        }

        return $map;
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }
}
