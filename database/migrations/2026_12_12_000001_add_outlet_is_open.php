<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Buka/tutup toko (12 Desember 2026): saat ditutup kasir atau admin, menu QR/web/kiosk tidak bisa
 * dibuka dan pesanan pelanggan ditolak; kasir tetap bisa mencatat pesanan di POS. Berbeda dengan
 * is_active (outlet dinonaktifkan permanen). Aditif: kolom baru, default buka.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.outlets add column if not exists is_open boolean not null default true');
    }

    public function down(): void
    {
        DB::statement('alter table public.outlets drop column if exists is_open');
    }
};
