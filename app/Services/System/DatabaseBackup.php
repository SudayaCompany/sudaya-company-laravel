<?php

namespace App\Services\System;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Backup database dengan pg_dump (format custom, terkompresi): schema `public`, termasuk
 * akun login staf (`users`). File dicek dengan `pg_restore --list` sebelum disimpan, diberi
 * izin 0600, dan backup lebih tua dari batas hari dihapus. Foto (folder storage/app) ikut
 * diarsipkan lewat archiveFiles().
 *
 * Data yang tidak dibutuhkan saat restore tidak ikut: catatan migration (dibuat ulang oleh
 * `migrate`), link undangan/reset password (rahasia; admin cukup membuat link baru), dan
 * sinyal realtime (sementara).
 *
 * pg_dump wajib versi mayor >= server. Kredensial dioper lewat variabel lingkungan PG*,
 * tidak pernah lewat argumen perintah.
 */
final class DatabaseBackup
{
    public const PREFIX = 'sudaya-';

    public const EXTENSION = '.dump';

    /** Tabel yang strukturnya ikut di-backup, tetapi datanya tidak. */
    public const EXCLUDED_DATA = [
        'public.migrations',
        'public.auth_links',
        'public.realtime_signals',
    ];

    public const FILES_PREFIX = 'sudaya-files-';

    public const FILES_EXTENSION = '.tar.gz';

    /**
     * Variabel lingkungan libpq dari konfigurasi koneksi Laravel (DB_URL atau host/port/...).
     *
     * @param  array<string, mixed>  $connection
     * @return array{PGHOST: string, PGPORT: string, PGUSER: string, PGPASSWORD: string, PGDATABASE: string, PGSSLMODE: string}
     */
    public static function environment(array $connection): array
    {
        $url = (string) ($connection['url'] ?? '');
        if ($url !== '') {
            $parts = parse_url($url);
            if ($parts === false || ! isset($parts['host'])) {
                throw new RuntimeException('DB_URL tidak bisa dibaca.');
            }
            parse_str($parts['query'] ?? '', $query);

            return [
                'PGHOST' => $parts['host'],
                'PGPORT' => (string) ($parts['port'] ?? 5432),
                'PGUSER' => rawurldecode($parts['user'] ?? ''),
                'PGPASSWORD' => rawurldecode($parts['pass'] ?? ''),
                'PGDATABASE' => ltrim(rawurldecode($parts['path'] ?? '/postgres'), '/') ?: 'postgres',
                'PGSSLMODE' => (string) ($query['sslmode'] ?? $connection['sslmode'] ?? 'prefer'),
            ];
        }

        return [
            'PGHOST' => (string) ($connection['host'] ?? ''),
            'PGPORT' => (string) ($connection['port'] ?? 5432),
            'PGUSER' => (string) ($connection['username'] ?? ''),
            'PGPASSWORD' => (string) ($connection['password'] ?? ''),
            'PGDATABASE' => (string) ($connection['database'] ?? 'postgres'),
            'PGSSLMODE' => (string) ($connection['sslmode'] ?? 'prefer'),
        ];
    }

    /**
     * @param  array<string, string>  $env  hasil environment()
     * @param  string|list<string>  $pgDump  program (atau awalan perintah) pg_dump
     * @param  string|list<string>  $pgRestore  program (atau awalan perintah) pg_restore
     * @return array{file: string, bytes: int, tables: int, removed: list<string>}
     */
    public function run(string $dir, int $keepDays, array $env, string|array $pgDump = 'pg_dump', string|array $pgRestore = 'pg_restore'): array
    {
        $dir = rtrim($dir, '/\\');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Folder backup {$dir} tidak bisa dibuat.");
        }
        $name = self::PREFIX.gmdate('Ymd-His').self::EXTENSION;
        $final = $dir.DIRECTORY_SEPARATOR.$name;
        $part = $final.'.part';

        $handle = @fopen($part, 'wb');
        if ($handle === false) {
            throw new RuntimeException("File {$part} tidak bisa ditulis.");
        }
        @chmod($part, 0600);
        $error = '';
        $dump = new Process(
            [
                ...(array) $pgDump, '--format=custom', '--no-owner', '--no-privileges', '--schema=public',
                ...array_map(fn (string $table) => '--exclude-table-data='.$table, self::EXCLUDED_DATA),
            ],
            null,
            $env + ['PGCONNECT_TIMEOUT' => '15'],
            null,
            1800,
        );
        try {
            $dump->run(function (string $type, string $buffer) use ($handle, &$error) {
                $type === Process::OUT ? fwrite($handle, $buffer) : $error .= $buffer;
            });
        } finally {
            fclose($handle);
        }
        if (! $dump->isSuccessful() || (int) filesize($part) === 0) {
            @unlink($part);
            throw new RuntimeException('pg_dump gagal (exit '.$dump->getExitCode().'): '.self::clean($error, $env));
        }

        $input = fopen($part, 'rb');
        $list = new Process([...(array) $pgRestore, '--list'], null, $env, $input, 600);
        try {
            $list->run();
        } finally {
            is_resource($input) && fclose($input);
        }
        $tables = preg_match_all('/ TABLE DATA public /', $list->getOutput());
        if (! $list->isSuccessful() || $tables === 0) {
            @unlink($part);
            throw new RuntimeException('File backup rusak: pg_restore --list gagal ('.self::clean($list->getErrorOutput(), $env).').');
        }
        if (! @rename($part, $final)) {
            @unlink($part);
            throw new RuntimeException("File backup tidak bisa disimpan sebagai {$final}.");
        }
        @chmod($final, 0600);

        return ['file' => $final, 'bytes' => (int) filesize($final), 'tables' => $tables, 'removed' => $this->prune($dir, $keepDays, $final)];
    }

    /**
     * Arsip tar.gz folder foto (relatif terhadap $root) ke $dir, izin 0600.
     *
     * @param  list<string>  $folders
     * @param  string|list<string>  $tar
     * @return array{file: string, bytes: int, removed: list<string>}
     */
    public function archiveFiles(string $dir, int $keepDays, string $root, array $folders, string|array $tar = 'tar'): array
    {
        $dir = rtrim($dir, '/\\');
        $existing = array_values(array_filter($folders, fn (string $folder) => is_dir($root.DIRECTORY_SEPARATOR.$folder)));
        if ($existing === []) {
            throw new RuntimeException('Folder foto tidak ditemukan.');
        }
        $final = $dir.DIRECTORY_SEPARATOR.self::FILES_PREFIX.gmdate('Ymd-His').self::FILES_EXTENSION;
        $part = $final.'.part';
        // Nama arsip relatif (cwd = folder backup): GNU tar membaca "C:..." sebagai host remote.
        $process = new Process([...(array) $tar, '-czf', basename($part), '-C', $root, ...$existing], $dir, null, null, 1800);
        $process->run();
        if (! $process->isSuccessful() || ! is_file($part)) {
            @unlink($part);
            throw new RuntimeException('Arsip foto gagal: '.mb_substr(trim($process->getErrorOutput()), 0, 500));
        }
        @chmod($part, 0600);
        if (! @rename($part, $final)) {
            @unlink($part);
            throw new RuntimeException("Arsip foto tidak bisa disimpan sebagai {$final}.");
        }

        return ['file' => $final, 'bytes' => (int) filesize($final), 'removed' => $this->prune($dir, $keepDays, $final, self::FILES_PREFIX, self::FILES_EXTENSION)];
    }

    /**
     * Hapus backup lebih tua dari batas hari. File terbaru tidak pernah dihapus.
     *
     * @return list<string>
     */
    public function prune(string $dir, int $keepDays, string $keep, string $prefix = self::PREFIX, string $extension = self::EXTENSION): array
    {
        $removed = [];
        $limit = time() - max(1, $keepDays) * 86400;
        foreach (glob(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$prefix.'*'.$extension) ?: [] as $file) {
            if (realpath($file) !== realpath($keep) && (int) @filemtime($file) < $limit && @unlink($file)) {
                $removed[] = basename($file);
            }
        }

        return $removed;
    }

    /** Pesan error pg_dump/psql tanpa password atau URL koneksi. */
    public static function clean(string $message, array $env): string
    {
        $message = trim($message);
        if (($env['PGPASSWORD'] ?? '') !== '') {
            $message = str_replace($env['PGPASSWORD'], '***', $message);
        }

        return mb_substr((string) preg_replace('#postgres(ql)?://\S+#i', 'postgresql://***', $message), 0, 500);
    }
}
