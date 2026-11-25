<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Meja rapat (permintaan owner 25 November 2026): admin menandai meja/ruang rapat. Pesanan dari
 * QR meja rapat langsung diproses dan invoicenya langsung terbit (belum lunas), dibayar setelah
 * rapat. Aditif saja; meja dan pesanan lama tetap personal.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.outlet_tables add column if not exists is_meeting boolean not null default false');
        DB::statement('alter table public.orders add column if not exists is_meeting boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table public.orders drop column if exists is_meeting');
        DB::statement('alter table public.outlet_tables drop column if exists is_meeting');
    }
};
