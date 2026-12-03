<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ulasan pelanggan (26 November 2026): setelah pesanan selesai, pelanggan memberi bintang 1–5 dan
 * komentar opsional dari halaman status, sekali per pesanan. Aditif: kolom boleh kosong.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.orders
            add column if not exists feedback_rating smallint,
            add column if not exists feedback_comment text,
            add column if not exists feedback_at timestamp with time zone');
        DB::statement(<<<'SQL'
            do $$
            begin
                if not exists (select 1 from pg_constraint where conname = 'orders_feedback_check') then
                    alter table public.orders add constraint orders_feedback_check check (
                        (feedback_rating is null and feedback_comment is null and feedback_at is null)
                        or (feedback_rating between 1 and 5 and feedback_at is not null and char_length(coalesce(feedback_comment, '')) <= 500)
                    );
                end if;
            end
            $$
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table public.orders drop constraint if exists orders_feedback_check');
        DB::statement('alter table public.orders
            drop column if exists feedback_at,
            drop column if exists feedback_comment,
            drop column if exists feedback_rating');
    }
};
