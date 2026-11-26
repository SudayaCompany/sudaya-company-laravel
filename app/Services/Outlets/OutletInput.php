<?php

namespace App\Services\Outlets;

use App\Exceptions\AccessException;

/** Validasi input pengaturan outlet dan daftar meja. Murni, tanpa database. */
final class OutletInput
{
    /** Nama/nomor meja: huruf, angka, spasi, '-', maks 30 (mis. T03, VIP-1, RUANG RAPAT). Sama dengan CheckoutInput. */
    public const TABLE_PATTERN = '/^[A-Z0-9][A-Z0-9 -]{0,29}$/';

    public const MAX_TABLES_PER_REQUEST = 50;

    /** @return array{name: string, address: ?string, orderNumberPrefix: string, pendingPaymentTtlMinutes: int, isActive: bool} */
    public static function settings(array $raw): array
    {
        $name = is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
        if (mb_strlen($name) < 2) {
            self::fail('Nama outlet minimal 2 karakter.');
        }
        if (mb_strlen($name) > 80) {
            self::fail('Nama outlet maksimal 80 karakter.');
        }

        $address = $raw['address'] ?? null;
        if ($address !== null && ! is_string($address)) {
            self::fail('Input tidak valid.');
        }
        $address = $address === null || trim($address) === '' ? null : trim($address);
        if ($address !== null && mb_strlen($address) > 200) {
            self::fail('Alamat maksimal 200 karakter.');
        }

        $prefix = is_string($raw['orderNumberPrefix'] ?? null) ? strtoupper(trim($raw['orderNumberPrefix'])) : '';
        if (preg_match('/^[A-Z0-9]{1,6}$/', $prefix) !== 1) {
            self::fail('Prefix antrean 1–6 huruf atau angka, mis. SDY.');
        }

        $ttl = $raw['pendingPaymentTtlMinutes'] ?? null;
        if (is_string($ttl) && preg_match('/^\d+$/', trim($ttl)) === 1) {
            $ttl = (int) trim($ttl);
        }
        if (! is_int($ttl) || $ttl < 5 || $ttl > 180) {
            self::fail('Batas waktu pembayaran harus 5–180 menit.');
        }

        $isActive = $raw['isActive'] ?? null;
        if (! is_bool($isActive)) {
            self::fail('Input tidak valid.');
        }

        return ['name' => $name, 'address' => $address, 'orderNumberPrefix' => $prefix, 'pendingPaymentTtlMinutes' => $ttl, 'isActive' => $isActive];
    }

    /**
     * Daftar meja dari satu isian: dipisah koma, titik koma, atau baris baru (spasi bagian dari
     * nama). Dinormalkan ke huruf besar, spasi ganda dirapatkan, duplikat dibuang, urutan tetap.
     *
     * @return list<string>
     */
    public static function tableNumbers(mixed $raw): array
    {
        if (! is_string($raw)) {
            self::fail('Isi nomor meja.');
        }
        $numbers = array_values(array_unique(array_filter(array_map(
            fn (string $n) => self::tableName($n),
            preg_split('/[,;
]+/', $raw) ?: [],
        ), fn (string $n) => $n !== '')));
        if ($numbers === []) {
            self::fail('Isi nomor meja.');
        }
        if (count($numbers) > self::MAX_TABLES_PER_REQUEST) {
            self::fail('Maksimal '.self::MAX_TABLES_PER_REQUEST.' meja sekali tambah.');
        }
        foreach ($numbers as $number) {
            if (preg_match(self::TABLE_PATTERN, $number) !== 1) {
                self::fail("Nomor meja \"{$number}\" tidak valid. Gunakan huruf, angka, spasi, dan '-', maks 30 karakter.");
            }
        }

        return $numbers;
    }

    /** Bentuk baku nama meja, dipakai juga saat checkout: huruf besar, satu spasi antar kata. */
    public static function tableName(string $raw): string
    {
        return strtoupper(trim((string) preg_replace('/\s+/', ' ', $raw)));
    }

    private static function fail(string $message): never
    {
        throw new AccessException('invalid', $message);
    }
}
