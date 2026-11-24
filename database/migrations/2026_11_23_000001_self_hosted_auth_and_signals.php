<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lepas dari Supabase (keputusan owner 23 November 2026: semua di VPS sendiri).
 * - Email dan password staf disimpan di `users` (dulu `auth.users` Supabase).
 * - `auth_links`: link undangan dan reset password sekali pakai (dulu generate_link Supabase).
 * - `realtime_signals`: versi per topik yang dicek browser (dulu Supabase Realtime).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table public.users alter column id set default gen_random_uuid()');
        DB::statement('alter table public.users add column email text not null');
        // Null = undangan belum dibuka: akun belum bisa login sampai password dibuat lewat link.
        DB::statement('alter table public.users add column password text');
        DB::statement('create unique index users_email_lower_unique on public.users (lower(email))');

        DB::statement(<<<'SQL'
            create table public.auth_links (
                token_hash text primary key,
                user_id uuid not null references public.users(id) on delete cascade,
                type text not null check (type in ('invite', 'recovery')),
                expires_at timestamptz not null,
                used_at timestamptz,
                created_at timestamptz not null default now()
            )
            SQL);
        DB::statement('create index auth_links_user_idx on public.auth_links (user_id)');

        DB::statement(<<<'SQL'
            create table public.realtime_signals (
                topic text primary key,
                version bigint not null default 1,
                updated_at timestamptz not null default now()
            )
            SQL);
        // Sama dengan tabel bisnis lain: RLS aktif tanpa policy, hanya server (pemilik tabel) yang mengakses.
        DB::statement('alter table public.auth_links enable row level security');
        DB::statement('alter table public.realtime_signals enable row level security');
        // Dipanggil di dalam transaksi bisnis: versi baru terlihat hanya bila transaksi commit.
        DB::statement(<<<'SQL'
            create function public.signal_topic(p_topic text) returns void
            language sql as $$
                insert into public.realtime_signals as s (topic) values (p_topic)
                on conflict (topic) do update set version = s.version + 1, updated_at = now();
            $$
            SQL);
        DB::statement('revoke all on function public.signal_topic(text) from public');
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.signal_topic(text)');
        DB::statement('drop table if exists public.realtime_signals');
        DB::statement('drop table if exists public.auth_links');
        DB::statement('drop index if exists public.users_email_lower_unique');
        DB::statement('alter table public.users drop column if exists password');
        DB::statement('alter table public.users drop column if exists email');
        DB::statement('alter table public.users alter column id drop default');
    }
};
