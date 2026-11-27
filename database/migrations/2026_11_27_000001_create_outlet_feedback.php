<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ulasan dari QR ulasan (27 November 2026): pelanggan memindai QR khusus di outlet lalu memberi
 * bintang 1–5 + komentar tanpa harus punya pesanan. Ulasan per pesanan tetap di kolom orders.feedback_*.
 * Aditif: tabel baru, RLS aktif tanpa policy (hanya server yang mengakses).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            create table if not exists public.outlet_feedback (
                id uuid primary key default gen_random_uuid(),
                company_id uuid not null references public.companies(id),
                outlet_id uuid not null references public.outlets(id),
                rating smallint not null check (rating between 1 and 5),
                comment text check (char_length(comment) <= 500),
                customer_name text check (char_length(customer_name) <= 80),
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index if not exists outlet_feedback_outlet_created on public.outlet_feedback (outlet_id, created_at desc)');
        DB::statement('alter table public.outlet_feedback enable row level security');
    }

    public function down(): void
    {
        DB::statement('drop table if exists public.outlet_feedback');
    }
};
