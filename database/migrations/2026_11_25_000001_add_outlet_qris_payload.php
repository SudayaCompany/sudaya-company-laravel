<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Isi kode QRIS statis outlet (25 November 2026), dibaca dari gambar QRIS saat admin mengunggahnya.
 * Dari sini dibuat QR per pesanan dengan nominal terisi. Aditif: kolom baru, boleh kosong
 * (outlet lama tetap memakai gambar statis sampai gambarnya diunggah ulang).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.outlets add column if not exists qris_payload text');
    }

    public function down(): void
    {
        DB::statement('alter table public.outlets drop column if exists qris_payload');
    }
};
