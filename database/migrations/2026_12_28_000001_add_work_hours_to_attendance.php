<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Jam kerja (keputusan owner 28 Desember 2026): masuk 08.30, pulang 17.00; selisihnya = minimal kerja per hari.
 * Sesi terbuka kini unik per karyawan per tanggal, agar lupa absen pulang kemarin tidak mengunci absen hari ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table attendance_settings
            add column work_start_time time not null default '08:30',
            add column work_end_time time not null default '17:00',
            add constraint attendance_settings_work_hours_valid check (work_end_time > work_start_time)");
        DB::statement('create unique index attendances_one_open_per_employee_date on attendances (employee_id, business_date) where check_out_at is null');
        DB::statement('drop index if exists attendances_one_open_per_employee');
    }

    public function down(): void
    {
        DB::statement('create unique index attendances_one_open_per_employee on attendances (employee_id) where check_out_at is null');
        DB::statement('drop index if exists attendances_one_open_per_employee_date');
        DB::statement('alter table attendance_settings drop constraint attendance_settings_work_hours_valid, drop column work_start_time, drop column work_end_time');
    }
};
