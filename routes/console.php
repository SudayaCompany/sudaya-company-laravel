<?php

use App\Services\System\SystemHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Dulu pg_cron di Supabase. Fungsi SQL-nya idempotent (FOR UPDATE SKIP LOCKED), jadi aman
// bila suatu menit terlewat: order kedaluwarsa ikut diproses di menit berikutnya.
Schedule::call(fn () => DB::select('select public.expire_pending_orders(500)'))->name('sudaya-expire-pending-orders')->everyMinute()->withoutOverlapping();
Schedule::call(fn () => DB::delete('delete from public.rate_limit_counters where expires_at < now()'))->name('sudaya-prune-rate-limits')->everyTenMinutes();
// Topik order guest hanya dipakai selama order berjalan; link undangan/reset kedaluwarsa tidak berguna.
Schedule::call(function () {
    DB::delete("delete from public.realtime_signals where updated_at < now() - interval '2 days'");
    DB::delete("delete from public.auth_links where expires_at < now() - interval '7 days'");
})->name('sudaya-prune-signals')->timezone('Asia/Jakarta')->dailyAt('03:30');

// Retensi foto absen 90 hari (keputusan owner 9 November). Server butuh cron tiap menit:
// `* * * * * php /path/artisan schedule:run`.
Schedule::command('sudaya:purge-attendance-photos')->timezone('Asia/Jakarta')->dailyAt('03:15')->withoutOverlapping();

// Tanda bahwa cron schedule:run benar-benar berjalan, dibaca `sudaya:doctor`.
Schedule::call(fn () => touch(storage_path(SystemHealth::HEARTBEAT)))->name('sudaya-heartbeat')->everyFiveMinutes();

// Backup harian database 02.30 WIB (pg_dump), hanya bila BACKUP_DIR diisi. Disimpan 14 hari.
Schedule::command('sudaya:backup')->timezone('Asia/Jakarta')->dailyAt('02:30')
    ->when(fn () => (string) config('sudaya.backup_dir') !== '')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/backup.log'));
