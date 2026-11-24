<?php

namespace Tests\Live;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tests\TestCase;

/**
 * Test ke database PostgreSQL sungguhan (DB_URL di .env, mis. sudaya_test lokal). Fixture
 * dibuat sekali per kelas test dan dihapus di akhir kelas. Tidak memakai RefreshDatabase:
 * database ini bisa berisi data lain.
 */
abstract class LiveTestCase extends TestCase
{
    protected static ?LiveContext $ctx = null;

    /** @var array<string, mixed> fixture per kelas */
    protected static array $fixture = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Test live butuh DB_URL PostgreSQL di .env (jalankan dengan phpunit.live.xml).');
        }
        if ($this->app->isProduction()) {
            $this->fail('Test live tidak boleh dijalankan dengan APP_ENV=production.');
        }
        if (static::$ctx === null) {
            static::$ctx = new LiveContext;
            static::$fixture = $this->fixtures(static::$ctx);
        }
    }

    /** @return array<string, mixed> */
    protected function fixtures(LiveContext $ctx): array
    {
        return [];
    }

    protected function ctx(): LiveContext
    {
        return static::$ctx;
    }

    protected function tearDown(): void
    {
        // Jangan biarkan koneksi menggantung antar test (batas max_connections PostgreSQL).
        DB::disconnect();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (static::$ctx !== null) {
            $app = require __DIR__.'/../../bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();
            try {
                static::$ctx->cleanup();
            } finally {
                DB::disconnect();
                static::$ctx = null;
                static::$fixture = [];
                $app->flush();
                Facade::clearResolvedInstances();
                // App sementara ini memasang error handler; tanpa dilepas, test kelas berikutnya ditandai risky.
                HandleExceptions::flushState();
            }
        }
        parent::tearDownAfterClass();
    }
}
