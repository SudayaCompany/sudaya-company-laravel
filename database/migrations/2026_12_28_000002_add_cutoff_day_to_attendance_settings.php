<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Tanggal cut off rekap absensi per bulan. 31 = akhir bulan (perilaku lama), jadi default tidak mengubah rekap. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table attendance_settings
            add column cutoff_day smallint not null default 31,
            add constraint attendance_settings_cutoff_day_range check (cutoff_day between 1 and 31)');
    }

    public function down(): void
    {
        DB::statement('alter table attendance_settings drop constraint attendance_settings_cutoff_day_range, drop column cutoff_day');
    }
};
