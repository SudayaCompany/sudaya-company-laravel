<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pengajuan absen masuk saja (3 Desember 2026): staf yang lupa absen masuk mengajukan jam masuk;
 * setelah disetujui sesi terbuka dan staf absen pulang seperti biasa. Jenis ini tidak punya jam pulang,
 * jadi `requested_check_out_at` boleh kosong. Aditif.
 */
return new class extends Migration
{
    /** ALTER TYPE … ADD VALUE tidak bisa dipakai di transaksi yang sama; jalankan di luar transaksi. */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter type public.attendance_correction_kind add value if not exists 'missing_check_in'");
        DB::statement('alter table attendance_corrections alter column requested_check_out_at drop not null');
    }

    public function down(): void
    {
        // Nilai enum tidak bisa dihapus tanpa membuat ulang tipe; kolom dibiarkan nullable (baris missing_check_in tidak punya jam pulang).
    }
};
