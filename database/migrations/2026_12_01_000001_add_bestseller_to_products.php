<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tanda menu bestseller (permintaan owner 1 Desember 2026): admin menandai menu, pelanggan melihat
 * label "Bestseller" di menu. Aditif saja; menu lama tidak bertanda.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.products add column if not exists is_bestseller boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table public.products drop column if exists is_bestseller');
    }
};
