<?php

namespace App\Services\Attendance;

use App\Exceptions\AccessException;
use App\Models\User;
use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccessLoader;
use App\Services\Catalog\CatalogInput;
use App\Support\Access\AccessScope;
use App\Support\Spreadsheet\XlsxWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sisi admin absensi: papan kehadiran harian, rekap periode + ekspor, foto berizin, dan
 * pengaturan lokasi absen. Semua query dibatasi company actor dan outlet yang diizinkan.
 */
final class AttendanceAdmin
{
    public function __construct(
        private AccessLoader $access,
        private AuditLogger $audit,
        private AttendancePhotoStorage $photos,
        private AttendanceEngine $engine,
    ) {}

    /** Outlet yang boleh dilihat dengan izin tertentu. */
    public function outlets(User $actor, string $permission): array
    {
        return array_values(array_filter(
            $this->access->accessibleOutlets($actor),
            fn (array $o) => $actor->can($permission, AccessScope::outlet($o['id'])),
        ));
    }

    /**
     * Kehadiran satu outlet pada satu tanggal: semua karyawan aktif + sesi absennya.
     *
     * @param  array{id: string, timezone: string}  $outlet
     */
    public function board(User $actor, array $outlet, ?string $date): array
    {
        $this->assertAt($actor, 'attendance.view', $outlet['id']);
        $today = CarbonImmutable::now($outlet['timezone'])->toDateString();
        $date ??= $today;
        $employees = DB::table('employees')
            ->where('company_id', $actor->company_id)
            ->where('outlet_id', $outlet['id'])
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get(['id', 'employee_code', 'full_name', 'position']);
        $sessions = DB::table('attendances')
            ->where('company_id', $actor->company_id)
            ->where('outlet_id', $outlet['id'])
            ->where('business_date', $date)
            ->orderBy('check_in_at')
            ->get(['id', 'employee_id', 'business_date', 'check_in_at', 'check_out_at', 'working_minutes', 'check_in_method', 'check_out_method',
                'check_in_distance_meter', 'check_out_distance_meter', 'check_in_accuracy_meter', 'check_in_photo_path', 'check_out_photo_path'])
            ->groupBy('employee_id');

        $faces = DB::table('face_enrollments')->whereIn('employee_id', $employees->pluck('id'))
            ->where('provider', AttendanceEngine::FACE_PROVIDER)->whereNull('revoked_at')->pluck('employee_id')->flip();
        $settings = $this->engine->settings($actor->company_id);
        $rows = $employees->map(function ($e) use ($sessions, $faces, $outlet, $settings) {
            $mine = ($sessions[$e->id] ?? collect())->values();
            $open = $mine->first(fn ($s) => $s->check_out_at === null);

            return [
                'id' => $e->id,
                'code' => $e->employee_code,
                'fullName' => $e->full_name,
                'hasFace' => isset($faces[$e->id]),
                'position' => $e->position,
                'status' => $open !== null ? 'working' : ($mine->isEmpty() ? 'absent' : 'done'),
                'day' => $mine->isEmpty() ? null : AttendanceEngine::day($mine, $outlet['timezone'], $settings),
                'sessions' => $mine->map(fn ($s) => [
                    'id' => $s->id,
                    'checkInAt' => AttendanceEngine::iso($s->check_in_at),
                    'checkOutAt' => AttendanceEngine::iso($s->check_out_at),
                    'workingMinutes' => $s->working_minutes === null ? null : (int) $s->working_minutes,
                    'manual' => $s->check_in_method === 'manual_correction' || $s->check_out_method === 'manual_correction',
                    'checkInDistance' => $s->check_in_distance_meter === null ? null : (int) round((float) $s->check_in_distance_meter),
                    'checkOutDistance' => $s->check_out_distance_meter === null ? null : (int) round((float) $s->check_out_distance_meter),
                    'hasCheckInPhoto' => $s->check_in_photo_path !== null,
                    'hasCheckOutPhoto' => $s->check_out_photo_path !== null,
                ])->all(),
            ];
        })->all();

        return [
            'date' => $date,
            'isToday' => $date === $today,
            'rows' => $rows,
            'counts' => [
                'working' => count(array_filter($rows, fn ($r) => $r['status'] === 'working')),
                'done' => count(array_filter($rows, fn ($r) => $r['status'] === 'done')),
                'absent' => count(array_filter($rows, fn ($r) => $r['status'] === 'absent')),
            ],
        ];
    }

    /**
     * Rentang periode rekap menurut cut off company (default periode berjalan).
     *
     * @return array{0: string, 1: string}
     */
    public function period(User $actor, ?string $month, string $timezone): array
    {
        $cutoff = $this->engine->settings($actor->company_id)['cutoffDay'];

        return AttendanceEngine::period($month ?? AttendanceEngine::periodOf(CarbonImmutable::now($timezone)->toDateString(), $cutoff), $cutoff);
    }

    /**
     * Rekap per karyawan untuk rentang tanggal (maks 62 hari).
     *
     * @param  array{id: string, timezone: string}  $outlet
     */
    public function report(User $actor, array $outlet, string $from, string $to): array
    {
        $this->assertAt($actor, 'report.attendance', $outlet['id']);
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 62) {
            throw new AccessException('invalid', 'Rentang rekap maksimal 62 hari.');
        }
        $sessions = DB::table('attendances')
            ->where('company_id', $actor->company_id)
            ->where('outlet_id', $outlet['id'])
            ->whereBetween('business_date', [$from, $to])
            ->get(['employee_id', 'business_date', 'check_in_at', 'check_out_at', 'working_minutes', 'check_in_method', 'check_out_method', 'outside_duty_request_id'])
            ->groupBy('employee_id');
        $settings = $this->engine->settings($actor->company_id);
        $employees = DB::table('employees')
            ->where('company_id', $actor->company_id)
            ->where('outlet_id', $outlet['id'])
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $sessions->keys()->all()))
            ->orderBy('full_name')
            ->get(['id', 'employee_code', 'full_name', 'position', 'is_active']);

        $period = AttendanceEngine::periodOf($to, $settings['cutoffDay']);

        return [
            'from' => $from,
            'to' => $to,
            // Kosong bila rentang tanggal dipilih sendiri dan tidak sama dengan satu periode cut off.
            'period' => AttendanceEngine::period($period, $settings['cutoffDay']) === [$from, $to] ? $period : '',
            'minMinutes' => $settings['minMinutes'],
            'rows' => $employees->map(function ($e) use ($sessions, $outlet, $settings) {
                $mine = $sessions[$e->id] ?? collect();
                $days = $mine->groupBy('business_date')->map(fn ($day) => AttendanceEngine::day($day, $outlet['timezone'], $settings));

                return [
                    'id' => $e->id,
                    'code' => $e->employee_code,
                    'fullName' => $e->full_name,
                    'position' => $e->position,
                    'isActive' => (bool) $e->is_active,
                    ...AttendanceEngine::totals($days, $settings['minMinutes']),
                    'sessions' => $mine->count(),
                    'manual' => $mine->filter(fn ($s) => $s->check_in_method === 'manual_correction' || $s->check_out_method === 'manual_correction')->count(),
                    'incomplete' => $mine->whereNull('check_out_at')->count(),
                    'outside' => $mine->whereNotNull('outside_duty_request_id')->count(),
                ];
            })->all(),
        ];
    }

    /**
     * Rincian rekap satu karyawan per tanggal, termasuk tanggal tanpa absen, sampai hari ini.
     * Izin, batas rentang, dan totalnya sama dengan rekap outlet.
     *
     * @param  array{id: string, timezone: string}  $outlet
     */
    public function employeeReport(User $actor, array $outlet, string $employeeId, string $from, string $to): array
    {
        $report = $this->report($actor, $outlet, $from, $to);
        $row = collect($report['rows'])->firstWhere('id', $employeeId) ?? throw AccessException::notFound();
        $settings = $this->engine->settings($actor->company_id);
        $sessions = DB::table('attendances')
            ->where('employee_id', $row['id'])
            ->where('outlet_id', $outlet['id'])
            ->whereBetween('business_date', [$report['from'], $report['to']])
            ->orderBy('check_in_at')
            ->get(['id', 'business_date', 'check_in_at', 'check_out_at', 'working_minutes', 'check_in_method', 'check_out_method', 'outside_duty_request_id'])
            ->groupBy('business_date');
        $last = min($report['to'], CarbonImmutable::now($outlet['timezone'])->toDateString());
        $days = [];
        for ($date = CarbonImmutable::parse($report['from']); $date->toDateString() <= $last; $date = $date->addDay()) {
            $mine = $sessions[$date->toDateString()] ?? null;
            $days[] = [
                'date' => $date->toDateString(),
                'day' => $mine === null ? null : AttendanceEngine::day($mine, $outlet['timezone'], $settings),
                'sessions' => $mine === null ? [] : $mine->map(fn ($s) => [
                    'id' => $s->id,
                    'checkInAt' => AttendanceEngine::iso($s->check_in_at),
                    'checkOutAt' => AttendanceEngine::iso($s->check_out_at),
                    'manual' => $s->check_in_method === 'manual_correction' || $s->check_out_method === 'manual_correction',
                    'outside' => $s->outside_duty_request_id !== null,
                ])->all(),
            ];
        }

        return ['from' => $report['from'], 'to' => $report['to'], 'period' => $report['period'], 'employee' => $row, 'days' => $days];
    }

    /** @return array{filename: string, bytes: string} */
    public function exportReport(User $actor, array $outlet, string $from, string $to): array
    {
        $report = $this->report($actor, $outlet, $from, $to);
        $rows = array_map(fn ($r) => [
            $r['code'], $r['fullName'], $r['position'], $r['days'], $r['sessions'],
            sprintf('%d:%02d', intdiv($r['minutes'], 60), $r['minutes'] % 60), $r['minutes'],
            $r['minMinutes'], $r['extraMinutes'], $r['shortMinutes'], $r['lateDays'], $r['lateMinutes'], $r['manual'], $r['outside'], $r['incomplete'],
            $r['isActive'] ? 'Aktif' : 'Nonaktif',
        ], $report['rows']);
        $header = ['Kode', 'Nama', 'Jabatan', 'Hari hadir', 'Sesi', 'Jam kerja (j:m)', 'Jam kerja (menit)', 'Minimum (menit)', 'Lebih (menit)', 'Kurang (menit)', 'Hari telat', 'Telat (menit)', 'Koreksi manual', 'Sesi tugas luar', 'Belum absen pulang', 'Status karyawan'];
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($outlet['name'] ?? 'outlet')), '-') ?: 'outlet';

        // Data payroll (PRD §60): jam masuk & pulang tiap sesi, waktu lokal outlet.
        $tz = $outlet['timezone'];
        $clock = fn (?string $at) => $at === null ? null : CarbonImmutable::parse($at)->setTimezone($tz)->format('H:i');
        $settings = $this->engine->settings($actor->company_id);
        $sessions = DB::table('attendances')
            ->join('employees', 'employees.id', '=', 'attendances.employee_id')
            ->where('attendances.company_id', $actor->company_id)
            ->where('attendances.outlet_id', $outlet['id'])
            ->whereBetween('attendances.business_date', [$report['from'], $report['to']])
            ->orderBy('attendances.business_date')->orderBy('employees.full_name')->orderBy('attendances.check_in_at')
            ->get(['attendances.business_date', 'attendances.check_in_at', 'attendances.check_out_at', 'attendances.working_minutes',
                'attendances.check_in_method', 'attendances.check_out_method', 'attendances.outside_duty_request_id', 'attendances.employee_id', 'employees.employee_code', 'employees.full_name']);
        $dayOf = fn (object $s) => "{$s->business_date}|{$s->employee_id}";
        $days = $sessions->groupBy($dayOf)->map(fn ($day) => AttendanceEngine::day($day, $tz, $settings));
        // Telat/lebih/kurang dihitung per hari: hanya diisi di sesi pertama tanggal itu agar penjumlahan kolom benar.
        $firstOfDay = $sessions->groupBy($dayOf)->map(fn ($day) => $day->first());
        $details = $sessions->map(function ($s) use ($clock, $days, $dayOf, $firstOfDay) {
            $day = $firstOfDay[$dayOf($s)] === $s ? $days[$dayOf($s)] : null;

            return [
                $s->business_date, $s->employee_code, $s->full_name, $clock($s->check_in_at), $clock($s->check_out_at),
                $s->working_minutes === null ? null : (int) $s->working_minutes,
                $day['lateMinutes'] ?? null, $day['extraMinutes'] ?? null, $day['shortMinutes'] ?? null,
                $s->check_in_method === 'manual_correction' || $s->check_out_method === 'manual_correction' ? 'Koreksi disetujui' : 'GPS + selfie',
                $s->outside_duty_request_id === null ? null : 'Ya',
            ];
        })->all();

        return [
            'filename' => "absensi-{$slug}-{$report['from']}-sd-{$report['to']}.xlsx",
            'bytes' => XlsxWriter::workbook([
                ['name' => 'Rekap absensi', 'header' => $header, 'rows' => $rows, 'widths' => [12, 28, 18, 12, 8, 16, 18, 16, 14, 15, 11, 14, 16, 16, 18, 16]],
                ['name' => 'Detail absen', 'header' => ['Tanggal', 'Kode', 'Nama', 'Jam masuk', 'Jam pulang', 'Jam kerja (menit)', 'Telat (menit)', 'Lebih (menit)', 'Kurang (menit)', 'Metode', 'Tugas luar'],
                    'rows' => $details, 'widths' => [12, 12, 28, 11, 11, 18, 14, 14, 15, 18, 11]],
            ]),
        ];
    }

    /**
     * Foto absen untuk ditampilkan lewat server (bukan URL bucket).
     *
     * @return array{bytes: string, contentType: string}|null null = foto sudah dihapus retensi
     */
    public function photo(User $actor, string $attendanceId, string $side): ?array
    {
        $row = DB::table('attendances')->where('id', $attendanceId)->where('company_id', $actor->company_id)
            ->first(['outlet_id', 'check_in_photo_path', 'check_out_photo_path']) ?? throw AccessException::notFound();
        $this->assertAt($actor, 'attendance.view', $row->outlet_id);
        $path = $side === 'out' ? $row->check_out_photo_path : $row->check_in_photo_path;
        if ($path === null) {
            return null;
        }
        $bytes = $this->photos->download($path);

        return $bytes === null ? null : ['bytes' => $bytes, 'contentType' => AttendancePhotos::contentType($path)];
    }

    // --- Pengaturan ---------------------------------------------------------------------

    /** Lokasi absen per outlet + batas akurasi company. */
    public function settings(User $actor): array
    {
        $outlets = array_map(function (array $o) {
            $row = DB::table('outlets')->where('id', $o['id'])->first(['latitude', 'longitude', 'attendance_radius_meter']);

            return [
                'id' => $o['id'],
                'name' => $o['name'],
                'latitude' => $row->latitude === null ? null : (float) $row->latitude,
                'longitude' => $row->longitude === null ? null : (float) $row->longitude,
                // Lokasi belum pernah diatur → radius awal keputusan owner (30 m), bukan default DB 5 m.
                'radius' => $row->latitude === null ? AttendanceEngine::DEFAULT_RADIUS : (int) $row->attendance_radius_meter,
                'configured' => $row->latitude !== null && $row->longitude !== null,
            ];
        }, $this->outlets($actor, 'settings.manage'));
        if ($outlets === []) {
            throw AccessException::forbidden();
        }

        $settings = $this->engine->settings($actor->company_id);

        return [
            'outlets' => $outlets,
            'maxAccuracy' => $settings['maxAccuracy'],
            'workStart' => $settings['workStart'],
            'workEnd' => $settings['workEnd'],
            'cutoffDay' => $settings['cutoffDay'],
            'canEditCompany' => $actor->can('settings.manage', AccessScope::company()),
        ];
    }

    public function updateGeofence(User $actor, string $outletId, array $raw, AuditContext $context): void
    {
        $input = AttendanceInput::geofence($raw);
        $outlet = DB::table('outlets')->where('id', $outletId)->where('company_id', $actor->company_id)
            ->first(['id', 'brand_id', 'latitude', 'longitude', 'attendance_radius_meter']) ?? throw AccessException::notFound();
        $this->assertAt($actor, 'settings.manage', $outlet->id);
        DB::transaction(function () use ($actor, $outlet, $input, $context) {
            DB::table('outlets')->where('id', $outlet->id)->update([
                'latitude' => $input['latitude'],
                'longitude' => $input['longitude'],
                'attendance_radius_meter' => $input['radius'],
                'updated_at' => DB::raw('now()'),
            ]);
            $this->audit->record([
                'company_id' => $actor->company_id,
                'brand_id' => $outlet->brand_id,
                'outlet_id' => $outlet->id,
                'actor_id' => $actor->id,
                'action' => 'attendance.geofence_changed',
                'entity_type' => 'outlet',
                'entity_id' => $outlet->id,
                'before' => ['latitude' => $outlet->latitude === null ? null : (float) $outlet->latitude, 'longitude' => $outlet->longitude === null ? null : (float) $outlet->longitude, 'radiusMeter' => (int) $outlet->attendance_radius_meter],
                'after' => ['latitude' => $input['latitude'], 'longitude' => $input['longitude'], 'radiusMeter' => $input['radius']],
            ], $context);
        });
    }

    /** Batas akurasi GPS berlaku untuk seluruh company: butuh settings.manage company-wide. */
    public function updateAccuracy(User $actor, mixed $value, AuditContext $context): void
    {
        $accuracy = AttendanceInput::maxAccuracy($value);
        if (! $actor->can('settings.manage', AccessScope::company())) {
            throw AccessException::forbidden();
        }
        DB::transaction(function () use ($actor, $accuracy, $context) {
            $before = $this->engine->settings($actor->company_id)['maxAccuracy'];
            DB::statement(
                'insert into attendance_settings (company_id, max_gps_accuracy_meter, policy_version, updated_by) values (?, ?, ?, ?)
                 on conflict (company_id) do update set max_gps_accuracy_meter = excluded.max_gps_accuracy_meter, updated_by = excluded.updated_by, updated_at = now()',
                [$actor->company_id, $accuracy, AttendanceEngine::POLICY_VERSION, $actor->id],
            );
            $this->audit->record([
                'company_id' => $actor->company_id,
                'actor_id' => $actor->id,
                'action' => 'attendance.settings_changed',
                'entity_type' => 'attendance_settings',
                'before' => ['maxGpsAccuracyMeter' => $before],
                'after' => ['maxGpsAccuracyMeter' => $accuracy],
            ], $context);
        });
    }

    /** Jam masuk & pulang seluruh company (selisihnya = minimal kerja per hari) dan tanggal cut off rekap. */
    public function updateWorkHours(User $actor, array $raw, AuditContext $context): void
    {
        $input = AttendanceInput::workHours($raw);
        if (! $actor->can('settings.manage', AccessScope::company())) {
            throw AccessException::forbidden();
        }
        DB::transaction(function () use ($actor, $input, $context) {
            $before = $this->engine->settings($actor->company_id);
            // Baris baru memakai batas akurasi yang sedang berlaku, bukan default kolom (20 m).
            DB::statement(
                'insert into attendance_settings (company_id, max_gps_accuracy_meter, work_start_time, work_end_time, cutoff_day, policy_version, updated_by) values (?, ?, ?, ?, ?, ?, ?)
                 on conflict (company_id) do update set work_start_time = excluded.work_start_time, work_end_time = excluded.work_end_time, cutoff_day = excluded.cutoff_day, updated_by = excluded.updated_by, updated_at = now()',
                [$actor->company_id, $before['maxAccuracy'], $input['workStart'], $input['workEnd'], $input['cutoffDay'], AttendanceEngine::POLICY_VERSION, $actor->id],
            );
            $this->audit->record([
                'company_id' => $actor->company_id,
                'actor_id' => $actor->id,
                'action' => 'attendance.settings_changed',
                'entity_type' => 'attendance_settings',
                'before' => ['workStart' => $before['workStart'], 'workEnd' => $before['workEnd'], 'cutoffDay' => $before['cutoffDay']],
                'after' => $input,
            ], $context);
        });
    }

    /** Foto wajah terdaftar karyawan untuk dibandingkan dengan selfie absen (hanya lewat server). */
    public function facePhoto(User $actor, string $employeeId): ?array
    {
        $employee = $this->employee($actor, $employeeId);
        $this->assertAt($actor, 'attendance.view', $employee->outlet_id);
        $face = AttendanceEngine::activeFace($employee->id);
        $bytes = $face === null ? null : $this->photos->download($face->external_face_id);

        return $bytes === null ? null : ['bytes' => $bytes, 'contentType' => AttendancePhotos::contentType($face->external_face_id)];
    }

    /**
     * Reset foto wajah (mis. salah foto/ganti orang): karyawan mendaftar ulang saat membuka absen.
     * Foto lama dihapus dari penyimpanan karena tidak dipakai lagi (data pribadi).
     */
    public function resetFace(User $actor, string $employeeId, AuditContext $context): void
    {
        $employee = $this->employee($actor, $employeeId);
        $this->assertAt($actor, 'employee.edit', $employee->outlet_id);
        $paths = DB::transaction(function () use ($actor, $employee, $context) {
            $active = DB::table('face_enrollments')->where('employee_id', $employee->id)->whereNull('revoked_at')
                ->lockForUpdate()->get(['id', 'provider', 'external_face_id']);
            $count = DB::table('face_enrollments')->whereIn('id', $active->pluck('id'))->update([
                'revoked_at' => DB::raw('now()'), 'revoked_by' => $actor->id, 'revoked_reason' => 'Reset oleh admin', 'updated_at' => DB::raw('now()'),
            ]);
            app(AuditLogger::class)->record([
                'company_id' => $employee->company_id,
                'brand_id' => $employee->brand_id,
                'outlet_id' => $employee->outlet_id,
                'actor_id' => $actor->id,
                'action' => 'attendance.face_reset',
                'entity_type' => 'employee',
                'entity_id' => $employee->id,
                'after' => ['revoked' => $count],
            ], $context);

            return $active->where('provider', AttendanceEngine::FACE_PROVIDER)->pluck('external_face_id')->all();
        });
        if ($paths !== []) {
            try {
                $this->photos->remove($paths);
            } catch (Throwable $error) {
                // Reset tetap berlaku; file yatim bisa dibersihkan manual dari bucket.
                report($error);
            }
        }
    }

    private function employee(User $actor, string $employeeId): object
    {
        if (! CatalogInput::isUuid($employeeId)) {
            throw AccessException::notFound();
        }

        return DB::table('employees')->where('id', $employeeId)->where('company_id', $actor->company_id)
            ->first(['id', 'company_id', 'brand_id', 'outlet_id']) ?? throw AccessException::notFound();
    }

    private function assertAt(User $actor, string $permission, string $outletId): void
    {
        if (! $actor->can($permission, AccessScope::outlet($outletId))) {
            throw AccessException::forbidden();
        }
    }
}
