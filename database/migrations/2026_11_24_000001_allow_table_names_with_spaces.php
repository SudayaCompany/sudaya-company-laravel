<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Meja boleh bernama dengan spasi, maks 30 (mis. RUANG RAPAT); sama dengan OutletInput::TABLE_PATTERN. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.outlet_tables drop constraint outlet_tables_number_check');
        DB::statement("alter table public.outlet_tables add constraint outlet_tables_number_check check (number ~ '^[A-Z0-9][A-Z0-9 -]{0,29}$')");
    }

    public function down(): void
    {
        // Gagal bila sudah ada meja bernama spasi/panjang: hapus atau ganti namanya dulu.
        DB::statement('alter table public.outlet_tables drop constraint outlet_tables_number_check');
        DB::statement("alter table public.outlet_tables add constraint outlet_tables_number_check check (number ~ '^[A-Z0-9-]{1,10}$')");
    }
};
