<?php

use App\Support\Database\BaselineSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Schema dasar untuk database PostgreSQL baru (staging/production).
 *
 * Isinya 10 migration Drizzle dari repo Next.js di `database/schema/baseline`: 18 enum,
 * 41 tabel `public`, fungsi + trigger. Semuanya dipasang dalam satu transaksi.
 *
 * Database yang schema-nya sudah lengkap dilewati tanpa perubahan.
 * Schema setengah jadi dan PostgreSQL di bawah versi 15 ditolak sebelum ada perubahan.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('Schema Sudaya hanya untuk PostgreSQL (DB_CONNECTION=pgsql).');
        }

        $state = BaselineSchema::state();
        if ($state === BaselineSchema::INSTALLED) {
            return;
        }
        if ($state === BaselineSchema::PARTIAL) {
            throw new RuntimeException('Sebagian tabel Sudaya sudah ada di database ini, tetapi tidak lengkap. Tidak ada yang diubah. Pakai database yang benar-benar kosong.');
        }

        $missing = BaselineSchema::missingPrerequisites();
        if ($missing !== []) {
            throw new RuntimeException('Database belum siap. Tidak ada yang diubah. '.implode(' ', $missing));
        }

        DB::transaction(fn () => BaselineSchema::install());
    }

    public function down(): void
    {
        // Sengaja kosong: schema dasar memuat seluruh data bisnis dan tidak pernah dihapus lewat rollback.
    }
};
