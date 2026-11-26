<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Absen masuk dibatasi sekali per hari (24 November 2026). Staf yang masih bekerja setelah absen
 * pulang mengajukan tambahan jam kerja: jam pulang sesi itu diperpanjang setelah disetujui.
 * Aditif: menambah nilai `extra_hours` pada enum `attendance_correction_kind`.
 */
return new class extends Migration
{
    /** ALTER TYPE … ADD VALUE tidak bisa dipakai di transaksi yang sama; jalankan di luar transaksi. */
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("alter type public.attendance_correction_kind add value if not exists 'extra_hours'");
    }

    public function down(): void
    {
        // Postgres tidak bisa menghapus nilai enum tanpa membuat ulang tipe; nilai tak terpakai tidak berdampak.
    }
};
