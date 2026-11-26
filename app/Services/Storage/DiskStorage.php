<?php

namespace App\Services\Storage;

use App\Services\Attendance\AttendancePhotoStorage;
use App\Services\Catalog\MenuImageStorage;
use App\Services\Inventory\EvidenceStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Foto di disk VPS (folder `storage/` yang dibagi antar rilis), satu folder per jenis.
 * Disk `public` disajikan Nginx lewat /storage; disk `local` (privat) hanya keluar lewat
 * route berizin yang meneruskan isinya. Nama file selalu dibuat server.
 */
final class DiskStorage implements AttendancePhotoStorage, EvidenceStorage, MenuImageStorage
{
    public function __construct(private string $disk, private string $folder) {}

    public function upload(string $path, string $bytes, string $contentType): void
    {
        // Sama dengan x-upsert: false sebelumnya: file yang sudah ada tidak pernah ditimpa.
        if ($this->fs()->exists($this->key($path))) {
            throw new RuntimeException('Upload foto gagal (file sudah ada).');
        }
        if (! $this->fs()->put($this->key($path), $bytes)) {
            throw new RuntimeException('Upload foto gagal (disk tidak bisa ditulis).');
        }
    }

    public function download(string $path): ?string
    {
        return $this->fs()->get($this->key($path));
    }

    public function remove(array $paths): void
    {
        if ($paths !== [] && ! $this->fs()->delete(array_map($this->key(...), $paths))) {
            throw new RuntimeException('Hapus foto gagal.');
        }
    }

    private function key(string $path): string
    {
        return $this->folder.'/'.ltrim($path, '/');
    }

    private function fs(): Filesystem
    {
        return Storage::disk($this->disk);
    }
}
