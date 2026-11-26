<?php

namespace Tests\Unit;

use App\Services\System\SystemHealth;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** `php artisan sudaya:doctor`: pemeriksaan tidak pernah berhenti di tengah dan menilai dengan benar. */
class SystemHealthTest extends TestCase
{
    /** @return array<string, array{status: string, message: string, hint: ?string}> */
    private function checks(): array
    {
        $byLabel = [];
        foreach (app(SystemHealth::class)->run() as $check) {
            $byLabel[$check['group'].'/'.$check['label']] = $check;
        }

        return $byLabel;
    }

    public function test_status_terburuk_menentukan_hasil(): void
    {
        $this->assertSame(SystemHealth::OK, SystemHealth::worst([['status' => 'ok'], ['status' => 'ok']]));
        $this->assertSame(SystemHealth::WARN, SystemHealth::worst([['status' => 'ok'], ['status' => 'warn']]));
        $this->assertSame(SystemHealth::FAIL, SystemHealth::worst([['status' => 'warn'], ['status' => 'fail'], ['status' => 'ok']]));
    }

    public function test_database_bukan_postgres_gagal_tanpa_menghentikan_pemeriksaan(): void
    {
        $checks = $this->checks();

        $this->assertSame(SystemHealth::FAIL, $checks['Konfigurasi/DB_CONNECTION']['status']);
        $this->assertSame(SystemHealth::FAIL, $checks['Database/Schema']['status'], 'error SQLite tertangkap sebagai gagal');
        $this->assertArrayHasKey('Penyimpanan/Folder foto', $checks);
        $this->assertArrayHasKey('Operasional/Cron Laravel', $checks, 'pemeriksaan sesudah kegagalan tetap berjalan');
        foreach ($checks as $label => $check) {
            $this->assertSame($check['status'] === SystemHealth::OK, $check['hint'] === null, "petunjuk hanya untuk yang belum OK: {$label}");
        }
    }

    public function test_foto_menu_tanpa_public_storage_ditandai_gagal(): void
    {
        $link = public_path('storage');
        $existed = file_exists($link);
        $this->assertSame($existed ? SystemHealth::OK : SystemHealth::FAIL, $this->checks()['Penyimpanan/Link foto menu']['status']);
        if (! $existed) {
            File::ensureDirectoryExists($link);
            try {
                $this->assertSame(SystemHealth::OK, $this->checks()['Penyimpanan/Link foto menu']['status']);
            } finally {
                File::deleteDirectory($link);
            }
        }
    }

    public function test_password_db_tidak_pernah_tampil(): void
    {
        config(['database.connections.pgsql.url' => 'postgresql://sudaya:rahasia@127.0.0.1:5432/sudaya']);

        $this->assertStringNotContainsString('rahasia', json_encode($this->checks()));
    }
}
