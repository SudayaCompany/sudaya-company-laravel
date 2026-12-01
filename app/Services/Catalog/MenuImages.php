<?php

namespace App\Services\Catalog;

use App\Exceptions\AccessException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/** Foto menu: validasi isi file, nama aman, dan URL publik bucket menu-images. */
final class MenuImages
{
    /** Satu-satunya bucket publik. Data absensi dan biometrik wajib di bucket privat. */
    public const BUCKET = 'menu-images';

    public const MAX_BYTES = 2 * 1024 * 1024;

    /** Foto produk: admin boleh unggah besar (foto HP), server mengompres sebelum disimpan. */
    public const PHOTO_MAX_BYTES = 15 * 1024 * 1024;

    /** Sisi terpanjang foto produk setelah dikompres (cukup tajam untuk kartu menu & layar retina). */
    public const PHOTO_MAX_SIDE = 1200;

    /** Batas resolusi agar decode GD tidak kehabisan memori (foto HP 50 MP masih masuk). */
    private const PHOTO_MAX_PIXELS = 50_000_000;

    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Deteksi tipe dari isi file (magic bytes), bukan dari nama atau MIME kiriman client.
     *
     * @return array{ext: string, contentType: string}|null
     */
    public static function detect(string $bytes): ?array
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['ext' => 'jpg', 'contentType' => 'image/jpeg'];
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return ['ext' => 'png', 'contentType' => 'image/png'];
        }
        if (strlen($bytes) > 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return ['ext' => 'webp', 'contentType' => 'image/webp'];
        }

        return null;
    }

    /**
     * Null jika tidak ada file yang diunggah. Melempar AccessException jika tidak valid.
     *
     * @return array{bytes: string, ext: string, contentType: string}|null
     */
    public static function read(mixed $file, int $maxBytes = self::MAX_BYTES): ?array
    {
        if (! $file instanceof UploadedFile || $file->getSize() === 0) {
            return null;
        }
        if (! $file->isValid() || $file->getSize() > $maxBytes) {
            throw new AccessException('invalid', 'Ukuran foto maksimal '.intdiv($maxBytes, 1024 * 1024).' MB.');
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $type = self::detect($bytes);
        if ($type === null) {
            throw new AccessException('invalid', 'Format foto harus JPG, PNG, atau WebP.');
        }

        return ['bytes' => $bytes, ...$type];
    }

    /**
     * Foto produk sampai 15 MB, dikompres otomatis: diputar sesuai EXIF, diperkecil ke sisi
     * terpanjang 1200 px, disimpan WebP kualitas 80 (metadata EXIF/GPS ikut terbuang).
     *
     * @return array{bytes: string, ext: string, contentType: string}|null
     */
    public static function readProductPhoto(mixed $file): ?array
    {
        $image = self::read($file, self::PHOTO_MAX_BYTES);
        if ($image === null) {
            return null;
        }
        if (! function_exists('imagewebp')) {
            // Server tanpa ekstensi GD: foto kecil tetap diterima apa adanya, foto besar ditolak.
            if (strlen($image['bytes']) > self::MAX_BYTES) {
                throw new AccessException('invalid', 'Server belum bisa mengompres foto (ekstensi GD belum terpasang). Unggah foto maksimal 2 MB.');
            }

            return $image;
        }

        return self::compress($image['bytes']);
    }

    /** @return array{bytes: string, ext: string, contentType: string} */
    public static function compress(string $bytes): array
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] * $size[1] > self::PHOTO_MAX_PIXELS) {
            throw new AccessException('invalid', 'Foto tidak bisa dibaca atau resolusinya terlalu besar (maks. 50 MP).');
        }
        // Decode foto HP besar butuh ~4 byte per piksel; hanya request upload ini yang dinaikkan.
        ini_set('memory_limit', '512M');
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new AccessException('invalid', 'Foto tidak bisa dibaca. Coba simpan ulang sebagai JPG.');
        }
        if ($size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
            fclose($stream);
            $angle = [3 => 180, 6 => -90, 8 => 90][is_array($exif) ? ($exif['Orientation'] ?? 1) : 1] ?? 0;
            if ($angle !== 0) {
                $image = imagerotate($image, $angle, 0) ?: $image;
            }
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::PHOTO_MAX_SIDE / max($width, $height));
        if ($scale < 1) {
            $image = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC) ?: $image;
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagewebp($image, null, 80);

        return ['bytes' => (string) ob_get_clean(), 'ext' => 'webp', 'contentType' => 'image/webp'];
    }

    /** Nama acak di folder company/brand: nama file dari client tidak pernah dipakai. */
    public static function path(string $companyId, string $brandId, string $ext): string
    {
        return "{$companyId}/{$brandId}/".Str::uuid().".{$ext}";
    }

    /**
     * URL foto menu (disk `public`, disajikan Nginx lewat /storage). Relatif agar sama-origin
     * di domain mana pun (www atau tanpa www), sesuai CSP img-src 'self'.
     */
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));

        return '/storage/'.self::BUCKET.'/'.$encoded;
    }
}
