<?php

namespace App\Services\Attendance;

use App\Exceptions\AccessException;
use App\Models\User;
use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Services\Catalog\CatalogInput;
use App\Support\Access\AccessScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Absensi harian GPS + foto selfie (M7-lite, keputusan owner 8–9 November: opsi A).
 * Diport dari referensi Next.js `lib/attendance/engine.ts`, dengan verifikasi wajah
 * diganti foto selfie di bucket privat. Absen yang gagal geofence tidak pernah
 * dilonggarkan diam-diam; staf mengajukan koreksi yang diputuskan Manager/Owner.
 */
final class AttendanceEngine
{
    /** Metode absen harian (enum `attendance_method`, migration 2026_11_09_000001). */
    public const METHOD = 'gps_selfie';

    /** Versi kebijakan absensi GPS + selfie yang dicatat di tiap absen. */
    public const POLICY_VERSION = '2026-11-09';

    /** Keputusan owner 9 November (G4): akurasi GPS maksimal 30 m bila belum diatur. */
    public const DEFAULT_MAX_ACCURACY = 30;

    /** Keputusan owner 9 November (G4): radius awal 30 m saat lokasi outlet pertama kali diatur. */
    public const DEFAULT_RADIUS = 30;

    /** Jam kerja bila belum diatur (keputusan owner 28 Desember 2026); selisihnya = minimal kerja per hari. */
    public const DEFAULT_WORK_START = '08:30';

    public const DEFAULT_WORK_END = '17:00';

    /** Cut off rekap bila belum diatur: akhir bulan. */
    public const DEFAULT_CUTOFF_DAY = 31;

    /** Sesi terbuka lebih lama dari ini dianggap lupa absen pulang: hanya bisa ditutup lewat koreksi. */
    public const MAX_OPEN_HOURS = 16;

    private const OPEN_MESSAGE = 'Anda masih tercatat masuk. Absen pulang dulu sebelum absen masuk lagi.';

    /** Absen masuk sekali per hari (24 November 2026); kerja lewat jam pulang diajukan sebagai tambahan jam. */
    private const DONE_TODAY_MESSAGE = 'Anda sudah absen hari ini. Bila masih bekerja setelah absen pulang, ajukan tambahan jam kerja di Riwayat absen.';

    /** Keputusan owner 12 November 2026, ditegakkan server sejak 17 November: selfie absen selalu punya pembanding. */
    public const FACE_REQUIRED_MESSAGE = 'Daftarkan foto wajah dulu sebelum absen.';

    private const OVERLAP_MESSAGE = 'Waktu koreksi bertumpuk dengan absen lain.';

    /** Akhir sesi di SQL: sesi yang lupa ditutup berakhir di batas sesi, bukan tak hingga. */
    private const SESSION_END = "coalesce(check_out_at, check_in_at + interval '".self::MAX_OPEN_HOURS." hours')";

    public function __construct(private AuditLogger $audit, private AttendancePhotoStorage $photos) {}

    // --- Profil & status staf -----------------------------------------------------------

    /** @return array{maxAccuracy: int, policyVersion: string, workStart: string, workEnd: string, minMinutes: int, cutoffDay: int} */
    public function settings(string $companyId): array
    {
        $row = DB::table('attendance_settings')->where('company_id', $companyId)->first(['max_gps_accuracy_meter', 'work_start_time', 'work_end_time', 'cutoff_day']);
        $workStart = substr($row->work_start_time ?? self::DEFAULT_WORK_START, 0, 5);
        $workEnd = substr($row->work_end_time ?? self::DEFAULT_WORK_END, 0, 5);

        return [
            'maxAccuracy' => $row === null ? self::DEFAULT_MAX_ACCURACY : (int) $row->max_gps_accuracy_meter,
            'policyVersion' => self::POLICY_VERSION,
            'workStart' => $workStart,
            'workEnd' => $workEnd,
            'minMinutes' => (int) CarbonImmutable::parse($workStart)->diffInMinutes(CarbonImmutable::parse($workEnd)),
            'cutoffDay' => (int) ($row->cutoff_day ?? self::DEFAULT_CUTOFF_DAY),
        ];
    }

    /**
     * Rentang tanggal satu periode rekap. Periode dinamai menurut bulan cut off-nya: cut off 25,
     * periode 2026-12 = 26 November s.d. 25 Desember. Bulan yang lebih pendek berakhir di hari terakhirnya.
     *
     * @return array{0: string, 1: string}
     */
    public static function period(string $month, int $cutoffDay): array
    {
        $first = CarbonImmutable::parse("{$month}-01");
        $end = fn (CarbonImmutable $m) => $m->setDay(min($cutoffDay, $m->daysInMonth));

        return [$end($first->subMonth())->addDay()->toDateString(), $end($first)->toDateString()];
    }

    /** Periode rekap (YYYY-MM) yang memuat satu tanggal. */
    public static function periodOf(string $date, int $cutoffDay): string
    {
        $month = substr($date, 0, 7);

        return $date <= self::period($month, $cutoffDay)[1] ? $month : CarbonImmutable::parse("{$month}-01")->addMonth()->format('Y-m');
    }

    /**
     * Jam kerja satu karyawan pada satu tanggal: telat, jam pulang paling cepat, dan selisih dari minimal kerja.
     * Datang lebih awal tetap pulang sesuai jam pulang; datang telat, jam pulang ikut mundur.
     *
     * @param  Collection<int, object>  $sessions  sesi pada tanggal yang sama (tidak kosong)
     * @param  array{workStart: string, minMinutes: int}  $settings
     * @return array{complete: bool, minutes: int, lateMinutes: int, dueOutAt: string, extraMinutes: int, shortMinutes: int}
     */
    public static function day(Collection $sessions, string $timezone, array $settings): array
    {
        $first = $sessions->sortBy(fn ($s) => CarbonImmutable::parse($s->check_in_at)->getTimestamp())->first();
        $in = CarbonImmutable::parse($first->check_in_at);
        $start = CarbonImmutable::parse("{$first->business_date} {$settings['workStart']}", $timezone);
        $complete = $sessions->every(fn ($s) => $s->check_out_at !== null);
        $minutes = (int) $sessions->sum('working_minutes');

        return [
            'complete' => $complete,
            'minutes' => $minutes,
            'lateMinutes' => max(0, intdiv($in->getTimestamp() - $start->getTimestamp(), 60)),
            'dueOutAt' => $in->max($start)->addMinutes($settings['minMinutes'])->toIso8601String(),
            'extraMinutes' => $complete ? max(0, $minutes - $settings['minMinutes']) : 0,
            'shortMinutes' => $complete ? max(0, $settings['minMinutes'] - $minutes) : 0,
        ];
    }

    /**
     * Jumlah dari hasil day() per tanggal. Hari yang belum absen pulang tidak ikut dihitung di jam minimum.
     *
     * @param  Collection<string, array<string, mixed>>  $days
     * @return array{days: int, minutes: int, minMinutes: int, extraMinutes: int, shortMinutes: int, lateDays: int, lateMinutes: int}
     */
    public static function totals(Collection $days, int $minMinutes): array
    {
        return [
            'days' => $days->count(),
            'minutes' => (int) $days->sum('minutes'),
            'minMinutes' => $days->where('complete', true)->count() * $minMinutes,
            'extraMinutes' => (int) $days->sum('extraMinutes'),
            'shortMinutes' => (int) $days->sum('shortMinutes'),
            'lateDays' => $days->where('lateMinutes', '>', 0)->count(),
            'lateMinutes' => (int) $days->sum('lateMinutes'),
        ];
    }

    /** Data karyawan yang ditautkan ke akun login actor, beserta outlet-nya. */
    public function self(User $actor): ?object
    {
        return DB::table('employees')
            ->join('outlets', 'outlets.id', '=', 'employees.outlet_id')
            ->where('employees.user_id', $actor->id)
            ->where('employees.company_id', $actor->company_id)
            ->first([
                'employees.id', 'employees.company_id', 'employees.brand_id', 'employees.outlet_id', 'employees.employee_code',
                'employees.full_name', 'employees.position', 'employees.is_active',
                'outlets.name as outlet_name', 'outlets.is_active as outlet_active', 'outlets.timezone',
                'outlets.latitude', 'outlets.longitude', 'outlets.attendance_radius_meter as radius',
            ]);
    }

    /** Ringkasan untuk halaman Absen staf (tanpa data karyawan lain). */
    public function state(User $actor): array
    {
        $employee = $this->self($actor);
        $settings = $this->settings($actor->company_id);
        if ($employee === null) {
            return ['employee' => null, 'settings' => $settings];
        }
        $today = DB::selectOne('select (now() at time zone ?)::date::text as d', [$employee->timezone])->d;
        $open = $this->open($employee->id);
        $sessions = DB::table('attendances')
            ->where('employee_id', $employee->id)
            ->whereIn('business_date', [$today, $open->business_date ?? $today])
            ->orderBy('check_in_at')
            ->get(['id', 'business_date', 'check_in_at', 'check_out_at', 'working_minutes', 'check_in_method', 'check_out_method'])
            ->groupBy('business_date');
        $current = $sessions[$open->business_date ?? $today] ?? null;
        $unfinished = DB::table('attendances')->where('employee_id', $employee->id)->whereNull('check_out_at')
            ->when($open !== null, fn ($q) => $q->where('id', '<>', $open->id))
            ->orderBy('business_date')->pluck('business_date')->all();

        return [
            'employee' => [
                'id' => $employee->id,
                'code' => $employee->employee_code,
                'fullName' => $employee->full_name,
                'position' => $employee->position,
                'outletName' => $employee->outlet_name,
                'timezone' => $employee->timezone,
                'isActive' => (bool) $employee->is_active && (bool) $employee->outlet_active,
                'geofenceReady' => $employee->latitude !== null && $employee->longitude !== null,
                'radius' => (int) $employee->radius,
            ],
            'settings' => $settings,
            'businessDate' => $today,
            'checkedInToday' => $this->checkedInToday($employee),
            'face' => ($face = self::activeFace($employee->id)) === null ? null : ['registeredAt' => self::iso($face->created_at)],
            'open' => $open === null ? null : [
                'id' => $open->id,
                'checkInAt' => self::iso($open->check_in_at),
                'businessDate' => $open->business_date,
                'fromEarlierDay' => $open->business_date !== $today,
            ],
            'day' => $current === null ? null : self::day($current, $employee->timezone, $settings),
            'unfinishedDates' => $unfinished,
            'unfinishedMonth' => $unfinished === [] ? null : self::periodOf($unfinished[0], $settings['cutoffDay']),
            'today' => ($sessions[$today] ?? collect())->map(fn ($s) => [
                'id' => $s->id,
                'checkInAt' => self::iso($s->check_in_at),
                'checkOutAt' => self::iso($s->check_out_at),
                'workingMinutes' => $s->working_minutes === null ? null : (int) $s->working_minutes,
                'manual' => $s->check_in_method === 'manual_correction' || $s->check_out_method === 'manual_correction',
            ])->all(),
            'outsideDuty' => ($duty = OutsideDuty::active($employee->id)) === null ? null : ['location' => $duty->location, 'endsAt' => self::iso($duty->ends_at)],
            'pendingCorrections' => DB::table('attendance_corrections')
                ->join('approvals', 'approvals.id', '=', 'attendance_corrections.approval_id')
                ->where('attendance_corrections.employee_id', $employee->id)
                ->where('approvals.status', 'pending')
                ->count(),
        ];
    }

    // --- Absen masuk / pulang -----------------------------------------------------------

    /** @return array{id: string, checkInAt: string|null, distance: float|null, lateMinutes: int, dueOutAt: string} */
    public function checkIn(User $actor, array $raw, mixed $photo, AuditContext $context): array
    {
        $employee = $this->requireSelf($actor, 'attendance.checkin');
        if ($this->open($employee->id) !== null) {
            throw new AccessException('conflict', self::OPEN_MESSAGE);
        }
        $this->requireFace($employee);
        $position = AttendanceInput::position($raw);
        $settings = $this->settings($actor->company_id);
        $outlet = ['latitude' => self::coord($employee->latitude), 'longitude' => self::coord($employee->longitude), 'radius' => (int) $employee->radius];
        // Tugas luar disetujui & sedang berlangsung: radius outlet tidak berlaku (GPS tetap dicatat).
        $duty = OutsideDuty::active($employee->id);
        $decision = $this->checkLocation($actor, $employee, $position, $outlet, $settings, 'check_in', $context, $duty !== null);
        $image = AttendancePhotos::read($photo);
        // Setelah lokasi & foto divalidasi (pesan kesalahan input tetap spesifik), sebelum foto diunggah.
        if ($this->checkedInToday($employee)) {
            throw new AccessException('conflict', self::DONE_TODAY_MESSAGE);
        }
        $businessDate = DB::selectOne('select (now() at time zone ?)::date::text as d', [$employee->timezone])->d;
        $path = AttendancePhotos::path($employee->company_id, $employee->id, $businessDate, $image['ext']);
        $this->photos->upload($path, $image['bytes'], $image['contentType']);

        try {
            return DB::transaction(function () use ($actor, $employee, $position, $decision, $path, $settings, $context, $duty) {
                // Kunci baris karyawan: dua absen masuk bersamaan tidak bisa sama-sama lolos cek harian.
                DB::table('employees')->where('id', $employee->id)->lockForUpdate()->first(['id']);
                if ($this->checkedInToday($employee)) {
                    throw new AccessException('conflict', self::DONE_TODAY_MESSAGE);
                }
                // Tanggal bisnis dan jam masuk memakai now() yang sama (awal transaksi).
                $row = DB::selectOne(
                    'insert into attendances (company_id, brand_id, outlet_id, employee_id, business_date, status, policy_version,
                        check_in_method, check_in_latitude, check_in_longitude, check_in_accuracy_meter, check_in_distance_meter,
                        check_in_photo_path, check_in_device, check_in_ip, outside_duty_request_id)
                     values (?, ?, ?, ?, (now() at time zone ?)::date, \'checked_in\', ?, ?::attendance_method, ?, ?, ?, ?, ?, ?, ?, ?)
                     returning id, business_date, check_in_at, check_out_at, working_minutes',
                    [
                        $employee->company_id, $employee->brand_id, $employee->outlet_id, $employee->id, $employee->timezone,
                        $settings['policyVersion'], self::METHOD, $position['latitude'], $position['longitude'], $position['accuracy'],
                        $decision['distance'], $path, $context->userAgent === null ? null : mb_substr($context->userAgent, 0, 512),
                        $context->ip === null ? null : substr($context->ip, 0, 64), $duty?->id,
                    ],
                );
                $this->audit->record([
                    ...$this->auditBase($employee, $actor),
                    'action' => 'attendance.check_in',
                    'entity_type' => 'attendance',
                    'entity_id' => $row->id,
                    'after' => ['method' => self::METHOD, 'distanceMeter' => self::round1($decision['distance']), 'accuracyMeter' => (int) round($position['accuracy']), 'outsideDutyRequestId' => $duty?->id],
                ], $context);

                $day = self::day(collect([$row]), $employee->timezone, $settings);

                return ['id' => $row->id, 'checkInAt' => self::iso($row->check_in_at), 'distance' => self::round1($decision['distance']), 'lateMinutes' => $day['lateMinutes'], 'dueOutAt' => $day['dueOutAt']];
            });
        } catch (Throwable $error) {
            $this->discard($path);
            if ($error instanceof QueryException && $error->getCode() === '23505') {
                throw new AccessException('conflict', self::OPEN_MESSAGE);
            }
            throw $error;
        }
    }

    /** @return array{id: string, checkOutAt: string|null, workingMinutes: int, extraMinutes: int, shortMinutes: int} */
    public function checkOut(User $actor, array $raw, mixed $photo, AuditContext $context): array
    {
        $employee = $this->requireSelf($actor, 'attendance.checkout');
        $open = $this->open($employee->id) ?? throw new AccessException('conflict', 'Anda belum absen masuk hari ini. Lupa absen pulang di hari sebelumnya? Ajukan jam pulangnya di Riwayat absen.');
        $this->requireFace($employee);
        $position = AttendanceInput::position($raw);
        $settings = $this->settings($actor->company_id);
        // Geofence mengikuti outlet tempat sesi dibuka.
        $sessionOutlet = DB::table('outlets')->where('id', $open->outlet_id)->first(['latitude', 'longitude', 'attendance_radius_meter']);
        $outlet = ['latitude' => self::coord($sessionOutlet->latitude), 'longitude' => self::coord($sessionOutlet->longitude), 'radius' => (int) $sessionOutlet->attendance_radius_meter];
        $outsideDuty = OutsideDuty::active($employee->id) !== null || $open->outside_duty_request_id !== null;
        $decision = $this->checkLocation($actor, $employee, $position, $outlet, $settings, 'check_out', $context, $outsideDuty);
        $image = AttendancePhotos::read($photo);
        $path = AttendancePhotos::path($employee->company_id, $employee->id, $open->business_date, $image['ext']);
        $this->photos->upload($path, $image['bytes'], $image['contentType']);

        try {
            return DB::transaction(function () use ($actor, $employee, $open, $position, $decision, $path, $settings, $context) {
                // Kondisional: dua absen pulang bersamaan → hanya satu yang mengubah baris.
                $row = DB::selectOne(
                    "update attendances set status = 'checked_out', check_out_at = now(), check_out_method = ?::attendance_method,
                        check_out_latitude = ?, check_out_longitude = ?, check_out_accuracy_meter = ?, check_out_distance_meter = ?,
                        check_out_photo_path = ?, check_out_device = ?, check_out_ip = ?,
                        working_minutes = floor(extract(epoch from (now() - check_in_at)) / 60)::int, updated_at = now()
                     where id = ? and check_out_at is null
                     returning id, check_out_at, working_minutes",
                    [
                        self::METHOD, $position['latitude'], $position['longitude'], $position['accuracy'], $decision['distance'], $path,
                        $context->userAgent === null ? null : mb_substr($context->userAgent, 0, 512),
                        $context->ip === null ? null : substr($context->ip, 0, 64), $open->id,
                    ],
                ) ?? throw new AccessException('conflict', 'Sesi ini sudah tercatat pulang.');
                $this->audit->record([
                    ...$this->auditBase($employee, $actor),
                    'action' => 'attendance.check_out',
                    'entity_type' => 'attendance',
                    'entity_id' => $row->id,
                    'after' => ['method' => self::METHOD, 'workingMinutes' => (int) $row->working_minutes, 'distanceMeter' => self::round1($decision['distance']), 'accuracyMeter' => (int) round($position['accuracy'])],
                ], $context);

                $sessions = DB::table('attendances')->where('employee_id', $employee->id)->where('business_date', $open->business_date)
                    ->get(['business_date', 'check_in_at', 'check_out_at', 'working_minutes']);
                $day = self::day($sessions, $employee->timezone, $settings);

                return ['id' => $row->id, 'checkOutAt' => self::iso($row->check_out_at), 'workingMinutes' => (int) $row->working_minutes, 'extraMinutes' => $day['extraMinutes'], 'shortMinutes' => $day['shortMinutes']];
            });
        } catch (Throwable $error) {
            $this->discard($path);
            throw $error;
        }
    }

    /**
     * Cek lokasi tanpa mencatat apa pun, untuk pratinjau di HP. Keputusan sah tetap saat kirim.
     *
     * @return array{ok: bool, reason: string|null, message: string|null, distance: float|null, accuracy: int, radius: int, maxAccuracy: int}
     */
    public function preview(User $actor, array $raw): array
    {
        $employee = $this->requireSelf($actor, 'attendance.checkin');
        $position = AttendanceInput::position($raw);
        $settings = $this->settings($actor->company_id);
        $open = $this->open($employee->id);
        $source = $open === null ? $employee : DB::table('outlets')->where('id', $open->outlet_id)->first(['latitude', 'longitude', 'attendance_radius_meter as radius']);
        $outsideDuty = OutsideDuty::active($employee->id) !== null || ($open?->outside_duty_request_id ?? null) !== null;
        $decision = Geofence::evaluate($position, ['latitude' => self::coord($source->latitude), 'longitude' => self::coord($source->longitude), 'radius' => (int) $source->radius], $settings['maxAccuracy'], $outsideDuty);

        return [...$decision, 'distance' => self::round1($decision['distance']), 'accuracy' => (int) round($position['accuracy']), 'radius' => (int) $source->radius, 'maxAccuracy' => $settings['maxAccuracy']];
    }

    // --- Koreksi absen ------------------------------------------------------------------

    /** Staf mengajukan koreksi (lupa absen masuk, pulang, atau keduanya; tambahan jam); berlaku setelah disetujui. */
    public function requestCorrection(User $actor, array $raw, AuditContext $context): array
    {
        $input = AttendanceInput::correction($raw);
        $employee = $this->requireSelf($actor, 'attendance.checkin');
        $tz = $employee->timezone;
        $checkOut = $input['checkOut'] === null ? null : $this->localTime($input['checkOut'], $tz);
        $checkIn = null;
        $attendanceId = null;

        if ($input['kind'] === 'missing_check_out') {
            $session = DB::table('attendances')->where('id', $input['attendanceId'])->where('employee_id', $employee->id)->first(['id', 'check_in_at', 'check_out_at', 'business_date', 'working_minutes'])
                ?? throw AccessException::notFound();
            // Sesi yang terlanjur ditutup keesokan harinya (lebih dari batas sesi) masih boleh dikoreksi.
            if ($session->check_out_at !== null && $session->working_minutes <= self::MAX_OPEN_HOURS * 60) {
                throw new AccessException('conflict', 'Sesi ini sudah punya jam pulang.');
            }
            if ($checkOut['future']) {
                throw new AccessException('invalid', 'Jam pulang tidak boleh di masa depan.');
            }
            if (CarbonImmutable::parse($checkOut['at'])->lessThanOrEqualTo(CarbonImmutable::parse($session->check_in_at))) {
                throw new AccessException('invalid', 'Jam pulang harus setelah jam masuk.');
            }
            if (CarbonImmutable::parse($checkOut['at'])->getTimestamp() - CarbonImmutable::parse($session->check_in_at)->getTimestamp() > 24 * 3600) {
                throw new AccessException('invalid', 'Durasi satu sesi maksimal 24 jam.');
            }
            $businessDate = $session->business_date;
            $attendanceId = $session->id;
        } elseif ($input['kind'] === 'extra_hours') {
            $session = DB::table('attendances')->where('id', $input['attendanceId'])->where('employee_id', $employee->id)->first(['id', 'check_in_at', 'check_out_at', 'business_date'])
                ?? throw AccessException::notFound();
            if ($session->check_out_at === null) {
                throw new AccessException('conflict', 'Sesi ini belum absen pulang. Absen pulang dulu.');
            }
            if ($checkOut['future']) {
                throw new AccessException('invalid', 'Jam selesai tidak boleh di masa depan.');
            }
            $until = CarbonImmutable::parse($checkOut['at']);
            if ($until->lessThanOrEqualTo(CarbonImmutable::parse($session->check_out_at))) {
                throw new AccessException('invalid', 'Jam selesai harus setelah jam absen pulang.');
            }
            if ($until->getTimestamp() - CarbonImmutable::parse($session->check_in_at)->getTimestamp() > 24 * 3600) {
                throw new AccessException('invalid', 'Durasi satu sesi maksimal 24 jam.');
            }
            $businessDate = $session->business_date;
            $attendanceId = $session->id;
        } elseif ($input['kind'] === 'missing_check_in') {
            $checkIn = $this->localTime($input['checkIn'], $tz);
            if ($checkIn['future']) {
                throw new AccessException('invalid', 'Jam masuk tidak boleh di masa depan.');
            }
            if (CarbonImmutable::parse($checkIn['at'])->addHours(self::MAX_OPEN_HOURS)->isPast()) {
                throw new AccessException('invalid', 'Untuk hari yang sudah lewat, ajukan jam masuk dan jam pulang sekaligus.');
            }
            if ($this->open($employee->id) !== null) {
                throw new AccessException('conflict', 'Masih ada sesi yang belum absen pulang. Ajukan jam pulang untuk sesi itu dulu.');
            }
            $businessDate = $checkIn['date'];
        } else {
            $checkIn = $this->localTime($input['checkIn'], $tz);
            if ($checkIn['future'] || $checkOut['future']) {
                throw new AccessException('invalid', 'Waktu absen tidak boleh di masa depan.');
            }
            $minutes = (CarbonImmutable::parse($checkOut['at'])->getTimestamp() - CarbonImmutable::parse($checkIn['at'])->getTimestamp()) / 60;
            if ($minutes <= 0) {
                throw new AccessException('invalid', 'Jam pulang harus setelah jam masuk.');
            }
            if ($minutes > 24 * 60) {
                throw new AccessException('invalid', 'Durasi satu sesi maksimal 24 jam.');
            }
            $businessDate = $checkIn['date'];
        }

        return DB::transaction(function () use ($actor, $employee, $input, $checkIn, $checkOut, $attendanceId, $businessDate, $context) {
            $pending = DB::table('attendance_corrections')
                ->join('approvals', 'approvals.id', '=', 'attendance_corrections.approval_id')
                ->where('attendance_corrections.employee_id', $employee->id)
                ->where('approvals.status', 'pending')
                ->when(
                    $attendanceId !== null,
                    fn ($q) => $q->where('attendance_corrections.attendance_id', $attendanceId),
                    fn ($q) => $q->whereIn('attendance_corrections.kind', ['missing_attendance', 'missing_check_in'])->where('attendance_corrections.business_date', $businessDate),
                )
                ->exists();
            if ($pending) {
                throw new AccessException('conflict', 'Koreksi serupa masih menunggu persetujuan.');
            }
            $correctionId = DB::table('attendance_corrections')->insertGetId([
                'company_id' => $employee->company_id,
                'brand_id' => $employee->brand_id,
                'outlet_id' => $employee->outlet_id,
                'employee_id' => $employee->id,
                'kind' => $input['kind'],
                'business_date' => $businessDate,
                'attendance_id' => $attendanceId,
                'requested_check_in_at' => $checkIn['at'] ?? null,
                'requested_check_out_at' => $checkOut['at'] ?? null,
                'reason' => $input['reason'],
                'created_by' => $actor->id,
            ]);
            $approvalId = DB::table('approvals')->insertGetId([
                'company_id' => $employee->company_id,
                'brand_id' => $employee->brand_id,
                'outlet_id' => $employee->outlet_id,
                'type' => 'attendance_correction',
                'reference_id' => $correctionId,
                'reason' => $input['reason'],
                'requested_by' => $actor->id,
            ]);
            DB::table('attendance_corrections')->where('id', $correctionId)->update(['approval_id' => $approvalId]);
            $this->audit->record([
                ...$this->auditBase($employee, $actor),
                'action' => 'attendance.correction_requested',
                'entity_type' => 'attendance_correction',
                'entity_id' => $correctionId,
                'after' => ['kind' => $input['kind'], 'businessDate' => $businessDate, 'checkInAt' => $checkIn['at'] ?? null, 'checkOutAt' => $checkOut['at'] ?? null, 'attendanceId' => $attendanceId, 'approvalId' => $approvalId],
                'reason' => $input['reason'],
            ], $context);

            return ['correctionId' => $correctionId, 'approvalId' => $approvalId];
        });
    }

    /**
     * Koreksi yang menunggu keputusan di satu outlet (untuk kotak Persetujuan).
     *
     * @param  array{id: string, timezone: string}  $outlet
     */
    public function pendingCorrections(User $actor, array $outlet): array
    {
        $scope = AccessScope::outlet($outlet['id']);
        if (! $actor->can('approval.view', $scope)) {
            throw AccessException::forbidden();
        }
        $mayDecide = $actor->can('approval.approve', $scope) || $actor->can('approval.reject', $scope);

        return DB::table('approvals')
            ->join('attendance_corrections', 'attendance_corrections.id', '=', 'approvals.reference_id')
            ->join('employees', 'employees.id', '=', 'attendance_corrections.employee_id')
            ->leftJoin('attendances', 'attendances.id', '=', 'attendance_corrections.attendance_id')
            ->where('approvals.company_id', $actor->company_id)
            ->where('approvals.outlet_id', $outlet['id'])
            ->where('approvals.type', 'attendance_correction')
            ->where('approvals.status', 'pending')
            ->orderBy('approvals.created_at')
            ->limit(100)
            ->get([
                'approvals.id', 'approvals.reason', 'approvals.requested_by', 'approvals.created_at',
                'attendance_corrections.kind', 'attendance_corrections.business_date', 'attendance_corrections.requested_check_in_at',
                'attendance_corrections.requested_check_out_at', 'attendances.check_in_at as session_check_in_at',
                'employees.full_name', 'employees.employee_code',
            ])
            ->map(fn ($r) => [
                'id' => $r->id,
                'kind' => $r->kind,
                'employeeName' => $r->full_name,
                'employeeCode' => $r->employee_code,
                'businessDate' => $r->business_date,
                'checkInAt' => self::iso($r->requested_check_in_at ?? $r->session_check_in_at),
                'checkOutAt' => self::iso($r->requested_check_out_at),
                'reason' => $r->reason,
                'createdAt' => self::iso($r->created_at),
                'canDecide' => $mayDecide && $r->requested_by !== $actor->id,
            ])->all();
    }

    /** Manager/Owner memutuskan koreksi. Disetujui → sesi bermetode `manual_correction`. */
    public function decideCorrection(User $actor, array $raw, AuditContext $context): array
    {
        $approvalId = CatalogInput::uuid($raw['approvalId'] ?? null);
        $approve = $raw['approve'] ?? null;
        if (! is_bool($approve)) {
            throw new AccessException('invalid', 'Input tidak valid.');
        }
        $note = is_string($raw['note'] ?? null) && trim($raw['note']) !== '' ? mb_substr(trim($raw['note']), 0, 300) : null;
        $approval = DB::table('approvals')->where('id', $approvalId)->where('company_id', $actor->company_id)->where('type', 'attendance_correction')->first()
            ?? throw AccessException::notFound();
        if (! $actor->can($approve ? 'approval.approve' : 'approval.reject', AccessScope::outlet($approval->outlet_id))) {
            throw AccessException::forbidden();
        }
        if ($approval->requested_by === $actor->id) {
            throw AccessException::forbidden('Anda tidak bisa memutuskan pengajuan Anda sendiri.');
        }

        return DB::transaction(function () use ($actor, $approval, $approve, $note, $context) {
            $decided = DB::selectOne(
                "update approvals set status = ?::approval_status, decided_by = ?, decision_note = ?, decided_at = clock_timestamp(), updated_at = now()
                 where id = ? and status = 'pending' returning id",
                [$approve ? 'approved' : 'rejected', $actor->id, $note, $approval->id],
            );
            if ($decided === null) {
                throw new AccessException('conflict', 'Pengajuan ini sudah diputuskan.');
            }
            $correction = DB::selectOne('select * from attendance_corrections where id = ? for update', [$approval->reference_id])
                ?? throw AccessException::notFound();
            $base = [
                'company_id' => $approval->company_id,
                'brand_id' => $approval->brand_id,
                'outlet_id' => $approval->outlet_id,
                'actor_id' => $actor->id,
                'entity_type' => 'attendance_correction',
                'entity_id' => $correction->id,
                'reason' => $note,
            ];
            if (! $approve) {
                $this->audit->record([...$base, 'action' => 'attendance.correction_rejected', 'after' => ['approvalId' => $approval->id]], $context);

                return ['approved' => false, 'attendanceId' => null];
            }

            // Kunci baris karyawan seperti absen masuk: cek tumpang tindih tidak balapan dengan absen baru.
            DB::table('employees')->where('id', $correction->employee_id)->lockForUpdate()->first(['id']);
            if ($correction->kind === 'missing_check_out') {
                $session = DB::table('attendances')->where('id', $correction->attendance_id)->first(['check_in_at']);
                $this->assertNoOverlap($correction, $session->check_in_at);
                $row = DB::selectOne(
                    "update attendances set status = 'checked_out', check_out_at = ?::timestamptz, check_out_method = 'manual_correction',
                        working_minutes = floor(extract(epoch from (?::timestamptz - check_in_at)) / 60)::int, updated_at = now()
                     where id = ? and (check_out_at is null or working_minutes > ?) and check_in_at < ?::timestamptz returning id",
                    [$correction->requested_check_out_at, $correction->requested_check_out_at, $correction->attendance_id, self::MAX_OPEN_HOURS * 60, $correction->requested_check_out_at],
                ) ?? throw new AccessException('conflict', 'Sesi sudah ditutup atau jam pulang tidak valid.');
                $attendanceId = $row->id;
            } elseif ($correction->kind === 'extra_hours') {
                // Perpanjang jam pulang; rentang tambahan tidak boleh menabrak sesi lain milik karyawan.
                $session = DB::table('attendances')->where('id', $correction->attendance_id)->first(['check_out_at']);
                $this->assertNoOverlap($correction, $session->check_out_at);
                $row = DB::selectOne(
                    "update attendances set check_out_at = ?::timestamptz, check_out_method = 'manual_correction',
                        working_minutes = floor(extract(epoch from (?::timestamptz - check_in_at)) / 60)::int, updated_at = now()
                     where id = ? and check_out_at is not null and check_out_at < ?::timestamptz returning id",
                    [$correction->requested_check_out_at, $correction->requested_check_out_at, $correction->attendance_id, $correction->requested_check_out_at],
                ) ?? throw new AccessException('conflict', 'Jam pulang sesi ini sudah berubah. Ajukan ulang bila perlu.');
                $attendanceId = $row->id;
            } elseif ($correction->kind === 'missing_check_in') {
                // Sesi terbuka sejak jam masuk: tidak boleh ada sesi sampai tanggal itu yang berakhir setelahnya.
                // Absen di hari-hari berikutnya tidak menghalangi persetujuan yang terlambat.
                $overlap = DB::table('attendances')
                    ->where('employee_id', $correction->employee_id)
                    ->where('business_date', '<=', $correction->business_date)
                    ->whereRaw(self::SESSION_END.' > ?::timestamptz', [$correction->requested_check_in_at])
                    ->exists();
                if ($overlap) {
                    throw new AccessException('conflict', self::OVERLAP_MESSAGE);
                }
                $row = DB::selectOne(
                    "insert into attendances (company_id, brand_id, outlet_id, employee_id, business_date, status, policy_version, check_in_at, check_in_method)
                     values (?, ?, ?, ?, ?, 'checked_in', ?, ?::timestamptz, 'manual_correction')
                     returning id",
                    [
                        $correction->company_id, $correction->brand_id, $correction->outlet_id, $correction->employee_id, $correction->business_date,
                        self::POLICY_VERSION, $correction->requested_check_in_at,
                    ],
                );
                $attendanceId = $row->id;
                DB::table('attendance_corrections')->where('id', $correction->id)->update(['attendance_id' => $attendanceId, 'updated_at' => DB::raw('now()')]);
            } else {
                $this->assertNoOverlap($correction, $correction->requested_check_in_at);
                $row = DB::selectOne(
                    "insert into attendances (company_id, brand_id, outlet_id, employee_id, business_date, status, policy_version,
                        check_in_at, check_in_method, check_out_at, check_out_method, working_minutes)
                     values (?, ?, ?, ?, ?, 'checked_out', ?, ?::timestamptz, 'manual_correction', ?::timestamptz, 'manual_correction',
                        floor(extract(epoch from (?::timestamptz - ?::timestamptz)) / 60)::int)
                     returning id",
                    [
                        $correction->company_id, $correction->brand_id, $correction->outlet_id, $correction->employee_id, $correction->business_date,
                        self::POLICY_VERSION, $correction->requested_check_in_at, $correction->requested_check_out_at,
                        $correction->requested_check_out_at, $correction->requested_check_in_at,
                    ],
                );
                $attendanceId = $row->id;
                DB::table('attendance_corrections')->where('id', $correction->id)->update(['attendance_id' => $attendanceId, 'updated_at' => DB::raw('now()')]);
            }
            $this->audit->record([
                ...$base,
                'action' => 'attendance.correction_approved',
                'after' => ['approvalId' => $approval->id, 'attendanceId' => $attendanceId, 'kind' => $correction->kind, 'method' => 'manual_correction'],
            ], $context);

            return ['approved' => true, 'attendanceId' => $attendanceId];
        });
    }

    // --- Riwayat staf -------------------------------------------------------------------

    /** Riwayat absen milik sendiri per periode rekap (default periode berjalan, zona waktu outlet). */
    public function history(User $actor, ?string $month): array
    {
        $employee = $this->self($actor) ?? throw new AccessException('forbidden', 'Akun Anda belum terhubung ke data karyawan. Hubungi admin.');
        if (! $actor->can('attendance.checkin', AccessScope::outlet($employee->outlet_id))) {
            throw AccessException::forbidden();
        }
        $settings = $this->settings($actor->company_id);
        $month ??= self::periodOf(CarbonImmutable::now($employee->timezone)->toDateString(), $settings['cutoffDay']);
        [$from, $to] = self::period($month, $settings['cutoffDay']);
        $rows = DB::table('attendances')
            ->where('employee_id', $employee->id)
            ->whereBetween('business_date', [$from, $to])
            ->orderByDesc('business_date')->orderByDesc('check_in_at')
            ->get(['id', 'business_date', 'check_in_at', 'check_out_at', 'working_minutes', 'check_in_method', 'check_out_method']);
        $days = $rows->groupBy('business_date')->map(fn (Collection $sessions) => self::day($sessions, $employee->timezone, $settings));

        return [
            'month' => $month,
            'from' => $from,
            'to' => $to,
            'timezone' => $employee->timezone,
            'rows' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'businessDate' => $r->business_date,
                'checkInAt' => self::iso($r->check_in_at),
                'checkOutAt' => self::iso($r->check_out_at),
                'workingMinutes' => $r->working_minutes === null ? null : (int) $r->working_minutes,
                'manual' => $r->check_in_method === 'manual_correction' || $r->check_out_method === 'manual_correction',
                'day' => $days[$r->business_date],
            ])->all(),
            'minMinutes' => $settings['minMinutes'],
            'totals' => self::totals($days, $settings['minMinutes']),
        ];
    }

    // --- Bantuan ------------------------------------------------------------------------

    /** Foto wajah terdaftar (keputusan owner 12 November 2026): pembanding selfie absen yang diperiksa admin. */
    public const FACE_PROVIDER = 'photo';

    /**
     * Absen masuk/pulang hanya setelah foto wajah terdaftar, sama seperti aplikasi yang menampilkan
     * pendaftaran wajah sebelum tombol absen (sebelumnya hanya aplikasi yang mewajibkan).
     */
    private function requireFace(object $employee): void
    {
        if (self::activeFace($employee->id) === null) {
            throw new AccessException('conflict', self::FACE_REQUIRED_MESSAGE);
        }
    }

    public static function activeFace(string $employeeId): ?object
    {
        return DB::table('face_enrollments')->where('employee_id', $employeeId)->where('provider', self::FACE_PROVIDER)
            ->whereNull('revoked_at')->orderByDesc('created_at')->first(['id', 'external_face_id', 'created_at']);
    }

    /**
     * Karyawan mendaftarkan foto wajahnya sekali dengan persetujuan eksplisit (data pribadi). Menggantinya
     * hanya lewat reset admin, agar foto pembanding tidak bisa ditukar sendiri.
     */
    public function enrollFace(User $actor, mixed $photo, bool $consent, AuditContext $context): array
    {
        $employee = $this->requireSelf($actor, 'attendance.checkin');
        if (! $consent) {
            throw new AccessException('invalid', 'Centang persetujuan penyimpanan foto wajah dulu.');
        }
        if (self::activeFace($employee->id) !== null) {
            throw new AccessException('conflict', 'Foto wajah sudah terdaftar. Minta admin meresetnya bila perlu diganti.');
        }
        $image = AttendancePhotos::read($photo);
        $path = "faces/{$employee->company_id}/{$employee->id}/".Str::uuid().".{$image['ext']}";
        $this->photos->upload($path, $image['bytes'], $image['contentType']);

        try {
            DB::transaction(function () use ($actor, $employee, $path, $context) {
                $row = DB::selectOne(
                    'insert into face_enrollments (employee_id, provider, external_face_id, consent_at, created_by) values (?, ?, ?, now(), ?) returning id',
                    [$employee->id, self::FACE_PROVIDER, $path, $actor->id],
                );
                $this->audit->record([
                    ...$this->auditBase($employee, $actor),
                    'action' => 'attendance.face_enrolled',
                    'entity_type' => 'employee',
                    'entity_id' => $employee->id,
                    'after' => ['faceEnrollmentId' => $row->id, 'consent' => true],
                ], $context);
            });
        } catch (Throwable $error) {
            $this->discard($path);
            throw $error;
        }

        return ['registered' => true];
    }

    public function requireSelf(User $actor, string $permission): object
    {
        $employee = $this->self($actor) ?? throw new AccessException('forbidden', 'Akun Anda belum terhubung ke data karyawan. Hubungi admin.');
        if (! $actor->can($permission, AccessScope::outlet($employee->outlet_id))) {
            throw AccessException::forbidden();
        }
        if (! $employee->is_active) {
            throw new AccessException('forbidden', 'Status karyawan Anda nonaktif. Hubungi admin.');
        }
        if (! $employee->outlet_active) {
            throw new AccessException('forbidden', 'Outlet Anda sedang nonaktif.');
        }

        return $employee;
    }

    /** Sudah punya sesi absen dengan tanggal bisnis hari ini (zona outlet), termasuk sesi hasil koreksi. */
    private function checkedInToday(object $employee): bool
    {
        return DB::table('attendances')
            ->where('employee_id', $employee->id)
            ->whereRaw('business_date = (now() at time zone ?)::date', [$employee->timezone])
            ->exists();
    }

    /** Sesi yang sedang berjalan; yang lebih lama dari batas sesi dianggap lupa absen pulang. */
    private function open(string $employeeId): ?object
    {
        return DB::table('attendances')->where('employee_id', $employeeId)->whereNull('check_out_at')
            ->whereRaw("check_in_at > now() - interval '".self::MAX_OPEN_HOURS." hours'")
            ->orderByDesc('check_in_at')
            ->first(['id', 'outlet_id', 'business_date', 'check_in_at', 'outside_duty_request_id']);
    }

    /** Rentang $from sampai jam pulang yang diajukan tidak boleh menabrak sesi lain milik karyawan. */
    private function assertNoOverlap(object $correction, string $from): void
    {
        $overlap = DB::table('attendances')
            ->where('employee_id', $correction->employee_id)
            ->when($correction->attendance_id !== null, fn ($q) => $q->where('id', '<>', $correction->attendance_id))
            ->whereRaw('check_in_at < ?::timestamptz', [$correction->requested_check_out_at])
            ->whereRaw(self::SESSION_END.' > ?::timestamptz', [$from])
            ->exists();
        if ($overlap) {
            throw new AccessException('conflict', self::OVERLAP_MESSAGE);
        }
    }

    /** Geofence; penolakan dicatat di log aktivitas (tanpa foto). */
    private function checkLocation(User $actor, object $employee, array $position, array $outlet, array $settings, string $purpose, AuditContext $context, bool $outsideDuty): array
    {
        $decision = Geofence::evaluate($position, $outlet, $settings['maxAccuracy'], $outsideDuty);
        if (! $decision['ok']) {
            $this->audit->record([
                ...$this->auditBase($employee, $actor),
                'action' => 'attendance.location_rejected',
                'entity_type' => 'employee',
                'entity_id' => $employee->id,
                'after' => ['purpose' => $purpose, 'reason' => $decision['reason'], 'accuracyMeter' => (int) round($position['accuracy']), 'distanceMeter' => self::round1($decision['distance'])],
            ], $context);
            throw new AccessException('invalid', $decision['message']);
        }

        return $decision;
    }

    /** Waktu lokal outlet → timestamptz (ISO) + tanggal lokal + apakah di masa depan. */
    private function localTime(string $local, string $timezone): array
    {
        $row = DB::selectOne(
            'select (?::timestamp at time zone ?) as at, (?::timestamp)::date::text as d, (?::timestamp at time zone ?) > now() as future',
            [$local, $timezone, $local, $local, $timezone],
        );

        return ['at' => CarbonImmutable::parse($row->at)->toIso8601String(), 'date' => $row->d, 'future' => (bool) $row->future];
    }

    private function discard(string $path): void
    {
        try {
            $this->photos->remove([$path]);
        } catch (Throwable) {
            // Foto yatim dibersihkan oleh retensi; kegagalan hapus tidak menutupi error asli.
        }
    }

    private function auditBase(object $employee, User $actor): array
    {
        return ['company_id' => $employee->company_id, 'brand_id' => $employee->brand_id, 'outlet_id' => $employee->outlet_id, 'actor_id' => $actor->id];
    }

    private static function coord(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private static function round1(?float $value): ?float
    {
        return $value === null ? null : round($value, 1);
    }

    public static function iso(?string $timestamp): ?string
    {
        return $timestamp === null ? null : CarbonImmutable::parse($timestamp)->toIso8601String();
    }
}
