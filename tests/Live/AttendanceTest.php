<?php

namespace Tests\Live;

use App\Exceptions\AccessException;
use App\Http\Controllers\Admin\EmployeeController;
use App\Services\Attendance\AttendanceAdmin;
use App\Services\Attendance\AttendanceEngine;
use App\Services\Attendance\AttendancePhotoStorage;
use App\Services\Attendance\Employees;
use App\Services\Audit\AuditContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * M7-lite: absensi GPS + selfie (keputusan owner 8–9 November), koreksi, papan & rekap,
 * data karyawan, pengaturan lokasi, retensi foto, izin, dan isolasi tenant.
 */
class AttendanceTest extends LiveTestCase
{
    /** Titik outlet uji; 0,0001° lintang ≈ 11,1 m. */
    private const LAT = -6.914744;

    private const LNG = 107.609810;

    /** Penyimpanan foto palsu bersama (di memori) untuk seluruh test di kelas ini. */
    public static array $stored = [];

    protected function fixtures(LiveContext $ctx): array
    {
        $A = $ctx->createCompany('atta');
        $B = $ctx->createCompany('attb');
        $users = [
            'adminA' => $ctx->createUser($A, [['role' => 'super_admin']]),
            'ownerA' => $ctx->createUser($A, [['role' => 'owner']]),
            'managerA' => $ctx->createUser($A, [['role' => 'manager', 'outlet' => 'outlet']]),
            'cashierA' => $ctx->createUser($A, [['role' => 'cashier', 'outlet' => 'outlet']]),
            'baristaA' => $ctx->createUser($A, [['role' => 'barista', 'outlet' => 'outlet']]),
            'loneA' => $ctx->createUser($A, [['role' => 'cashier', 'outlet' => 'outlet']]),
            'superB' => $ctx->createUser($B, [['role' => 'super_admin']]),
            'cashierB' => $ctx->createUser($B, [['role' => 'cashier', 'outlet' => 'outlet']]),
        ];
        DB::table('outlets')->where('id', $A['outletId'])->update(['latitude' => self::LAT, 'longitude' => self::LNG, 'attendance_radius_meter' => 30]);
        DB::table('outlets')->where('id', $B['outletId'])->update(['latitude' => self::LAT, 'longitude' => self::LNG, 'attendance_radius_meter' => 30]);
        $employee = fn (array $company, string $user, string $code, string $name) => DB::table('employees')->insertGetId([
            'company_id' => $company['id'], 'brand_id' => $company['brandId'], 'outlet_id' => $company['outletId'],
            'user_id' => $users[$user]['id'], 'employee_code' => $code, 'full_name' => $name,
        ]);

        $staff = [
            'empCashier' => $employee($A, 'cashierA', 'QA-KSR', 'Kasir Absen QA'),
            'empBarista' => $employee($A, 'baristaA', 'QA-BRS', 'Barista Absen QA'),
            'empB' => $employee($B, 'cashierB', 'QB-KSR', 'Kasir Tenant B'),
        ];
        // Absen wajib foto wajah terdaftar; barista mendaftar sendiri di test foto wajah.
        $ctx->registerFace($staff['empCashier']);
        $ctx->registerFace($staff['empB']);

        return ['A' => $A, 'B' => $B, ...$users, ...$staff];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(AttendancePhotoStorage::class, new class implements AttendancePhotoStorage
        {
            public function upload(string $path, string $bytes, string $contentType): void
            {
                AttendanceTest::$stored[$path] = $bytes;
            }

            public function download(string $path): ?string
            {
                return AttendanceTest::$stored[$path] ?? null;
            }

            public function remove(array $paths): void
            {
                foreach ($paths as $path) {
                    unset(AttendanceTest::$stored[$path]);
                }
            }
        });
    }

    private function audit(): AuditContext
    {
        return new AuditContext('127.0.0.1', 'phpunit');
    }

    private function actor(string $name)
    {
        return $this->ctx()->load(static::$fixture[$name]['id']);
    }

    private function engine(): AttendanceEngine
    {
        return app(AttendanceEngine::class);
    }

    /** Posisi uji: $dLat derajat lintang dari titik outlet. */
    private function at(float $dLat = 0.0001, float $accuracy = 10, int $ageMs = 1_000): array
    {
        return ['latitude' => (string) (self::LAT + $dLat), 'longitude' => (string) self::LNG, 'accuracy' => (string) $accuracy, 'ageMs' => (string) $ageMs];
    }

    private function selfie(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('selfie.jpg', "\xFF\xD8\xFF\xE0".str_repeat('x', 2048));
    }

    private function expectAccess(string $reason, callable $call, ?string $pattern = null): void
    {
        try {
            $call();
            $this->fail("diharapkan AccessException {$reason}");
        } catch (AccessException $error) {
            $this->assertSame($reason, $error->reason, $error->getMessage());
            if ($pattern !== null) {
                $this->assertMatchesRegularExpression($pattern, $error->getMessage());
            }
        }
    }

    private function local(string $relative, string $company = 'A'): string
    {
        $tz = DB::table('outlets')->where('id', static::$fixture[$company]['outletId'])->value('timezone');

        return CarbonImmutable::now($tz)->modify($relative)->format('Y-m-d\TH:i');
    }

    public function test_absen_masuk_dan_pulang_dengan_gps_dan_selfie(): void
    {
        $A = static::$fixture['A'];
        $in = $this->engine()->checkIn($this->actor('cashierA'), $this->at(0.0001, 12), $this->selfie(), $this->audit());
        $row = DB::table('attendances')->where('id', $in['id'])->first();
        $this->assertSame([AttendanceEngine::METHOD, 'checked_in'], [$row->check_in_method, $row->status]);
        $this->assertSame(static::$fixture['empCashier'], $row->employee_id);
        $this->assertEqualsWithDelta(11.1, (float) $row->check_in_distance_meter, 0.2);
        $this->assertSame(12.0, (float) $row->check_in_accuracy_meter);
        $this->assertSame(AttendanceEngine::POLICY_VERSION, $row->policy_version);
        $this->assertStringStartsWith("selfie/{$A['id']}/".static::$fixture['empCashier'].'/', $row->check_in_photo_path);
        $this->assertArrayHasKey($row->check_in_photo_path, self::$stored);
        $this->assertSame('phpunit', $row->check_in_device);
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.check_in', $in['id']));

        $state = $this->engine()->state($this->actor('cashierA'));
        $this->assertSame($in['id'], $state['open']['id']);
        $this->assertFalse($state['open']['fromEarlierDay']);
        $this->assertTrue($state['employee']['geofenceReady']);
        $this->assertSame(['maxAccuracy' => 30, 'policyVersion' => AttendanceEngine::POLICY_VERSION, 'workStart' => '08:30', 'workEnd' => '17:00', 'minMinutes' => 510, 'cutoffDay' => 31], $state['settings']);

        $this->expectAccess('conflict', fn () => $this->engine()->checkIn($this->actor('cashierA'), $this->at(), $this->selfie(), $this->audit()), '/masih tercatat masuk/');

        // Jam kerja dihitung DB: mundurkan jam masuk 125 menit.
        DB::table('attendances')->where('id', $in['id'])->update(['check_in_at' => DB::raw("now() - interval '125 minutes'")]);
        $out = $this->engine()->checkOut($this->actor('cashierA'), $this->at(-0.0002, 8), $this->selfie(), $this->audit());
        $this->assertContains($out['workingMinutes'], [124, 125]);
        $row = DB::table('attendances')->where('id', $in['id'])->first();
        $this->assertSame(['checked_out', AttendanceEngine::METHOD], [$row->status, $row->check_out_method]);
        $this->assertNotNull($row->check_out_photo_path);
        $this->assertNotSame($row->check_in_photo_path, $row->check_out_photo_path);
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.check_out', $in['id']));
        $this->expectAccess('conflict', fn () => $this->engine()->checkOut($this->actor('cashierA'), $this->at(), $this->selfie(), $this->audit()), '/belum absen masuk/');
    }

    public function test_lokasi_dan_foto_tidak_valid_ditolak_tanpa_menyimpan(): void
    {
        $A = static::$fixture['A'];
        $before = [DB::table('attendances')->where('company_id', $A['id'])->count(), count(self::$stored)];
        $reject = fn (array $position, string $pattern) => $this->expectAccess('invalid', fn () => $this->engine()->checkIn($this->actor('cashierA'), $position, $this->selfie(), $this->audit()), $pattern);

        $reject($this->at(0.0005), '/^Anda di luar area absen \(56 m dari outlet, batas 30 m\)\.$/');
        $reject($this->at(0, 31), '/Akurasi GPS ±31 m melebihi batas ±30 m/');
        $reject($this->at(0, 10, 200_000), '/cache/');
        $reject(['latitude' => 'abc', 'longitude' => '1', 'accuracy' => '5', 'ageMs' => '0'], '/Lokasi GPS wajib dikirim/');
        $reject(['latitude' => '95', 'longitude' => '1', 'accuracy' => '5', 'ageMs' => '0'], '/Lokasi tidak valid/');
        $this->assertSame(3, $this->ctx()->countAudit($A['id'], 'attendance.location_rejected'));

        $this->expectAccess('invalid', fn () => $this->engine()->checkIn($this->actor('cashierA'), $this->at(), null, $this->audit()), '/Foto selfie wajib/');
        $fake = UploadedFile::fake()->createWithContent('selfie.jpg', '<?php echo 1;');
        $this->expectAccess('invalid', fn () => $this->engine()->checkIn($this->actor('cashierA'), $this->at(), $fake, $this->audit()), '/Format foto/');
        $this->assertSame($before, [DB::table('attendances')->where('company_id', $A['id'])->count(), count(self::$stored)]);

        // Akun tanpa data karyawan, dan pengaturan batas akurasi yang lebih longgar.
        $this->expectAccess('forbidden', fn () => $this->engine()->checkIn($this->actor('loneA'), $this->at(), $this->selfie(), $this->audit()), '/belum terhubung/');
        app(AttendanceAdmin::class)->updateAccuracy($this->actor('adminA'), '40', $this->audit());
        $this->assertSame(40, $this->engine()->settings($A['id'])['maxAccuracy']);
        $preview = $this->engine()->preview($this->actor('cashierA'), $this->at(0.0001, 35));
        $this->assertTrue($preview['ok']);
        $this->assertSame([35, 30, 40], [$preview['accuracy'], $preview['radius'], $preview['maxAccuracy']]);
        app(AttendanceAdmin::class)->updateAccuracy($this->actor('adminA'), '30', $this->audit());
        $this->expectAccess('forbidden', fn () => app(AttendanceAdmin::class)->updateAccuracy($this->actor('managerA'), '50', $this->audit()));
        $this->expectAccess('invalid', fn () => app(AttendanceAdmin::class)->updateAccuracy($this->actor('adminA'), '2', $this->audit()));
    }

    public function test_koreksi_lupa_pulang_dan_lupa_absen(): void
    {
        $A = static::$fixture['A'];
        $barista = $this->actor('baristaA');
        $this->ctx()->registerFace(static::$fixture['empBarista']);
        $session = $this->engine()->checkIn($barista, $this->at(), $this->selfie(), $this->audit())['id'];
        DB::table('attendances')->where('id', $session)->update(['check_in_at' => DB::raw("now() - interval '3 hours'")]);

        $this->expectAccess('invalid', fn () => $this->engine()->requestCorrection($barista, ['kind' => 'missing_check_out', 'attendanceId' => $session, 'checkOut' => $this->local('+2 hours'), 'reason' => 'lupa pulang'], $this->audit()), '/masa depan/');
        $this->expectAccess('invalid', fn () => $this->engine()->requestCorrection($barista, ['kind' => 'missing_check_out', 'attendanceId' => $session, 'checkOut' => $this->local('-5 hours'), 'reason' => 'lupa pulang'], $this->audit()), '/setelah jam masuk/');
        $this->expectAccess('invalid', fn () => $this->engine()->requestCorrection($barista, ['kind' => 'missing_check_out', 'attendanceId' => $session, 'checkOut' => $this->local('-1 hour'), 'reason' => 'ab'], $this->audit()), '/minimal 3/');

        $lupaPulang = $this->engine()->requestCorrection($barista, ['kind' => 'missing_check_out', 'attendanceId' => $session, 'checkOut' => $this->local('-1 hour'), 'reason' => 'HP mati saat pulang'], $this->audit());
        $this->expectAccess('conflict', fn () => $this->engine()->requestCorrection($barista, ['kind' => 'missing_check_out', 'attendanceId' => $session, 'checkOut' => $this->local('-1 hour'), 'reason' => 'HP mati saat pulang'], $this->audit()), '/masih menunggu/');

        $inbox = $this->engine()->pendingCorrections($this->actor('managerA'), ['id' => $A['outletId'], 'timezone' => 'Asia/Jakarta']);
        $this->assertCount(1, $inbox);
        $this->assertSame(['missing_check_out', 'Barista Absen QA', true], [$inbox[0]['kind'], $inbox[0]['employeeName'], $inbox[0]['canDecide']]);
        $this->expectAccess('forbidden', fn () => $this->engine()->pendingCorrections($this->actor('cashierA'), ['id' => $A['outletId'], 'timezone' => 'Asia/Jakarta']));
        $this->expectAccess('forbidden', fn () => $this->engine()->decideCorrection($this->actor('cashierA'), ['approvalId' => $lupaPulang['approvalId'], 'approve' => true], $this->audit()));
        $this->expectAccess('not_found', fn () => $this->engine()->decideCorrection($this->actor('superB'), ['approvalId' => $lupaPulang['approvalId'], 'approve' => true], $this->audit()));

        $this->assertSame(['approved' => true, 'attendanceId' => $session], $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $lupaPulang['approvalId'], 'approve' => true], $this->audit()));
        $row = DB::table('attendances')->where('id', $session)->first();
        $this->assertSame(['checked_out', 'manual_correction', AttendanceEngine::METHOD], [$row->status, $row->check_out_method, $row->check_in_method]);
        $this->assertEqualsWithDelta(120, (int) $row->working_minutes, 1);
        $this->expectAccess('conflict', fn () => $this->engine()->decideCorrection($this->actor('ownerA'), ['approvalId' => $lupaPulang['approvalId'], 'approve' => false], $this->audit()), '/sudah diputuskan/');

        // Lupa absen sama sekali (kemarin 08.00–16.00), disetujui Owner.
        $yesterday = $this->local('-1 day');
        $date = substr($yesterday, 0, 10);
        $lupaAbsen = $this->engine()->requestCorrection($barista, ['kind' => 'missing_attendance', 'checkIn' => "{$date}T08:00", 'checkOut' => "{$date}T16:00", 'reason' => 'GPS rusak'], $this->audit());
        $result = $this->engine()->decideCorrection($this->actor('ownerA'), ['approvalId' => $lupaAbsen['approvalId'], 'approve' => true, 'note' => 'ok'], $this->audit());
        $made = DB::table('attendances')->where('id', $result['attendanceId'])->first();
        $this->assertSame([$date, 'manual_correction', 'manual_correction', 480], [$made->business_date, $made->check_in_method, $made->check_out_method, (int) $made->working_minutes]);
        $this->assertNull($made->check_in_photo_path);

        // Bertumpuk dengan sesi yang sudah ada → ditolak saat diputuskan; ditolak manager → tanpa sesi.
        $overlap = $this->engine()->requestCorrection($barista, ['kind' => 'missing_attendance', 'checkIn' => "{$date}T12:00", 'checkOut' => "{$date}T18:00", 'reason' => 'salah catat'], $this->audit());
        $this->expectAccess('conflict', fn () => $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $overlap['approvalId'], 'approve' => true], $this->audit()), '/bertumpuk/');
        $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $overlap['approvalId'], 'approve' => false, 'note' => 'sudah ada'], $this->audit());
        $this->assertSame('rejected', DB::table('approvals')->where('id', $overlap['approvalId'])->value('status'));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.correction_rejected'));
        $this->assertSame(2, $this->ctx()->countAudit($A['id'], 'attendance.correction_approved'));

        $history = $this->engine()->history($barista, null);
        $this->assertGreaterThanOrEqual(1, count($history['rows']));
        $this->assertTrue(collect($history['rows'])->contains(fn ($r) => $r['manual']));
    }

    public function test_papan_rekap_ekspor_dan_foto_berizin(): void
    {
        $A = static::$fixture['A'];
        $outlet = ['id' => $A['outletId'], 'name' => 'Outlet Absen QA', 'timezone' => DB::table('outlets')->where('id', $A['outletId'])->value('timezone')];
        $admin = app(AttendanceAdmin::class);

        $board = $admin->board($this->actor('ownerA'), $outlet, null);
        $this->assertTrue($board['isToday']);
        $byName = collect($board['rows'])->keyBy('fullName');
        $this->assertSame('done', $byName['Kasir Absen QA']['status']);
        $this->assertTrue($byName['Kasir Absen QA']['sessions'][0]['hasCheckInPhoto']);
        $this->assertSame('done', $byName['Barista Absen QA']['status']);
        $this->assertSame(['working' => 0, 'done' => 2, 'absent' => 0], $board['counts']);
        $this->expectAccess('forbidden', fn () => $admin->board($this->actor('cashierA'), $outlet, null));

        $from = CarbonImmutable::now($outlet['timezone'])->subDays(3)->toDateString();
        $to = CarbonImmutable::now($outlet['timezone'])->toDateString();
        $report = collect($admin->report($this->actor('ownerA'), $outlet, $from, $to)['rows'])->keyBy('fullName');
        $this->assertSame(2, $report['Barista Absen QA']['days']);
        $this->assertSame(2, $report['Barista Absen QA']['manual']);
        // Jam kerja rekap = jumlah menit sesi di database (koreksi -1 jam dibulatkan ke menit: 119 + 480).
        $this->assertSame((int) DB::table('attendances')->where('employee_id', static::$fixture['empBarista'])->sum('working_minutes'), $report['Barista Absen QA']['minutes']);
        $this->assertContains($report['Barista Absen QA']['minutes'], [599, 600]);
        $this->assertSame(1, $report['Kasir Absen QA']['days']);
        $this->expectAccess('invalid', fn () => $admin->report($this->actor('ownerA'), $outlet, '2026-01-01', '2026-06-01'), '/62 hari/');
        $this->expectAccess('forbidden', fn () => $admin->report($this->actor('cashierA'), $outlet, $from, $to));

        $file = $admin->exportReport($this->actor('ownerA'), $outlet, $from, $to);
        $this->assertMatchesRegularExpression('/^absensi-outlet-absen-qa-\d{4}-\d{2}-\d{2}-sd-\d{4}-\d{2}-\d{2}\.xlsx$/', $file['filename']);
        $path = tempnam(sys_get_temp_dir(), 'attx');
        file_put_contents($path, $file['bytes']);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('Barista Absen QA', $sheet);
        $this->assertStringContainsString('Jam kerja (menit)', $sheet);

        $sessionId = $byName['Kasir Absen QA']['sessions'][0]['id'];
        $photo = $admin->photo($this->actor('ownerA'), $sessionId, 'in');
        $this->assertSame('image/jpeg', $photo['contentType']);
        $this->assertStringStartsWith("\xFF\xD8\xFF", $photo['bytes']);
        $this->expectAccess('forbidden', fn () => $admin->photo($this->actor('cashierA'), $sessionId, 'in'));
        $this->expectAccess('not_found', fn () => $admin->photo($this->actor('superB'), $sessionId, 'in'));

        // Tenant lain tidak melihat karyawan atau absen company A.
        $boardB = $admin->board($this->actor('superB'), ['id' => static::$fixture['B']['outletId'], 'timezone' => $outlet['timezone']], null);
        $this->assertSame(['Kasir Tenant B'], array_column($boardB['rows'], 'fullName'));
        $leak = $admin->board($this->actor('superB'), $outlet, null);
        $this->assertSame([], $leak['rows']);
    }

    public function test_absen_sekali_sehari_dan_tambahan_jam_kerja(): void
    {
        $A = static::$fixture['A'];
        $cashier = $this->actor('cashierA');
        // Sesi kasir hari ini (test pertama) dimundurkan: masuk 4 jam lalu, pulang 3 jam lalu.
        $session = DB::table('attendances')->where('employee_id', static::$fixture['empCashier'])->whereNotNull('check_out_at')->orderByDesc('check_in_at')->value('id');
        DB::table('attendances')->where('id', $session)->update([
            'check_in_at' => DB::raw("now() - interval '4 hours'"),
            'check_out_at' => DB::raw("now() - interval '3 hours'"),
            'working_minutes' => 60,
        ]);

        // Absen masuk sekali per hari: setelah pulang, kerja lanjutan diajukan sebagai tambahan jam.
        $this->expectAccess('conflict', fn () => $this->engine()->checkIn($cashier, $this->at(), $this->selfie(), $this->audit()), '/sudah absen hari ini/');
        $extra = fn (string $until) => $this->engine()->requestCorrection($cashier, ['kind' => 'extra_hours', 'attendanceId' => $session, 'checkOut' => $until, 'reason' => 'Lembur tutup toko'], $this->audit());
        $this->expectAccess('invalid', fn () => $extra($this->local('-200 minutes')), '/setelah jam absen pulang/');
        $this->expectAccess('invalid', fn () => $extra($this->local('+1 hour')), '/masa depan/');
        $lembur = $extra($this->local('-1 hour'));
        $this->expectAccess('conflict', fn () => $extra($this->local('-1 hour')), '/masih menunggu/');
        $inbox = collect($this->engine()->pendingCorrections($this->actor('managerA'), ['id' => $A['outletId'], 'timezone' => 'Asia/Jakarta']));
        $this->assertSame('extra_hours', $inbox->firstWhere('id', $lembur['approvalId'])['kind']);

        $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $lembur['approvalId'], 'approve' => true], $this->audit());
        $row = DB::table('attendances')->where('id', $session)->first();
        $this->assertSame('manual_correction', $row->check_out_method);
        $this->assertEqualsWithDelta(180, (int) $row->working_minutes, 1);
    }

    public function test_data_karyawan_dan_tautan_akun(): void
    {
        $A = static::$fixture['A'];
        $employees = app(Employees::class);
        $admin = $this->actor('adminA');
        $base = ['fullName' => 'Karyawan Baru QA', 'outletId' => $A['outletId'], 'position' => 'Barista', 'phone' => '0812 3456 7890', 'joinedAt' => '2026-11-01'];

        $id = $employees->create($admin, [...$base, 'employeeCode' => 'qa-new'], $this->audit());
        $this->assertSame('QA-NEW', DB::table('employees')->where('id', $id)->value('employee_code'));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'employee.created', $id));
        $this->expectAccess('conflict', fn () => $employees->create($admin, [...$base, 'employeeCode' => 'QA-NEW'], $this->audit()), '/Kode karyawan sudah dipakai/');
        $this->expectAccess('conflict', fn () => $employees->create($admin, [...$base, 'employeeCode' => 'QA-DUP', 'userId' => static::$fixture['cashierA']['id']], $this->audit()), '/sudah ditautkan/');
        $this->expectAccess('invalid', fn () => $employees->create($admin, [...$base, 'employeeCode' => 'x'], $this->audit()), '/Kode karyawan/');
        $this->expectAccess('invalid', fn () => $employees->create($admin, [...$base, 'employeeCode' => 'QA-TEL', 'phone' => 'abc'], $this->audit()), '/telepon/');
        $this->expectAccess('invalid', fn () => $employees->create($admin, [...$base, 'employeeCode' => 'QA-OUT', 'outletId' => static::$fixture['B']['outletId']], $this->audit()), '/Outlet tidak ditemukan/');
        $this->expectAccess('forbidden', fn () => $employees->create($this->actor('cashierA'), [...$base, 'employeeCode' => 'QA-KS2'], $this->audit()));

        // Kode kosong → otomatis berurutan; kode bisa dikoreksi lewat ubah, kosong = tetap.
        $auto = $employees->create($admin, [...$base, 'employeeCode' => ''], $this->audit());
        $auto2 = $employees->create($admin, $base, $this->audit());
        $this->assertSame(['K-001', 'K-002'], DB::table('employees')->whereIn('id', [$auto, $auto2])->orderBy('employee_code')->pluck('employee_code')->all());
        $employees->update($admin, $auto, [...$base, 'employeeCode' => 'qa-fix', 'isActive' => true], $this->audit());
        $employees->update($admin, $auto, [...$base, 'isActive' => true], $this->audit());
        $this->assertSame('QA-FIX', DB::table('employees')->where('id', $auto)->value('employee_code'));
        $this->expectAccess('conflict', fn () => $employees->update($admin, $auto2, [...$base, 'employeeCode' => 'QA-FIX', 'isActive' => true], $this->audit()), '/Kode karyawan sudah dipakai/');

        // Tautkan ke akun staf yang belum punya data karyawan, lalu nonaktifkan.
        $options = $employees->formOptions($admin, 'employee.edit', null);
        $this->assertContains(static::$fixture['loneA']['id'], array_column($options['accounts'], 'id'));
        $this->assertNotContains(static::$fixture['cashierA']['id'], array_column($options['accounts'], 'id'));
        $employees->update($admin, $id, [...$base, 'userId' => static::$fixture['loneA']['id'], 'isActive' => true], $this->audit());
        $this->assertSame(static::$fixture['loneA']['id'], DB::table('employees')->where('id', $id)->value('user_id'));
        $employees->update($admin, $id, [...$base, 'userId' => static::$fixture['loneA']['id'], 'isActive' => false], $this->audit());
        $this->assertFalse((bool) DB::table('employees')->where('id', $id)->value('is_active'));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'employee.status_changed', $id));
        $this->expectAccess('forbidden', fn () => $this->engine()->checkIn($this->actor('loneA'), $this->at(), $this->selfie(), $this->audit()), '/nonaktif/');

        // Karyawan yang masih tercatat masuk tidak bisa dinonaktifkan.
        // Absen masuk sekali per hari: sesi kasir sebelumnya dipindah ke kemarin dulu.
        DB::table('attendances')->where('employee_id', static::$fixture['empCashier'])->update(['business_date' => DB::raw('business_date - 1')]);
        $open = $this->engine()->checkIn($this->actor('cashierA'), $this->at(), $this->selfie(), $this->audit())['id'];
        $this->expectAccess('conflict', fn () => $employees->update($admin, static::$fixture['empCashier'], ['fullName' => 'Kasir Absen QA', 'outletId' => $A['outletId'], 'userId' => static::$fixture['cashierA']['id'], 'isActive' => false], $this->audit()), '/masih tercatat masuk/');
        DB::table('attendances')->where('id', $open)->update(['check_out_at' => DB::raw('now()'), 'status' => 'checked_out', 'check_out_method' => 'manual_correction', 'working_minutes' => 0]);

        $list = $employees->list($this->actor('ownerA'), []);
        $this->assertContains('Kasir Absen QA', array_column($list['rows'], 'fullName'));
        $this->assertNotContains('Kasir Tenant B', array_column($list['rows'], 'fullName'));
        $this->assertSame(['Karyawan Baru QA'], array_column($employees->list($this->actor('ownerA'), ['status' => 'inactive'])['rows'], 'fullName'));
        $this->expectAccess('forbidden', fn () => $employees->list($this->actor('cashierA'), []));
        $this->expectAccess('not_found', fn () => $employees->get($this->actor('superB'), $id));
    }

    public function test_karyawan_baru_sekalian_akun_login(): void
    {
        $A = static::$fixture['A'];
        $email = 'karyawan-'.bin2hex(random_bytes(4)).'@example.test';
        $send = function (array $body) {
            $request = Request::create('/admin/employees', 'POST', $body);
            $request->setLaravelSession($this->app['session.store']);
            $request->setUserResolver(fn () => $this->actor('adminA'));

            return app(EmployeeController::class)->store($request);
        };
        $base = ['employeeCode' => 'QA-AKUN', 'fullName' => 'Karyawan Akun QA', 'outletId' => $A['outletId'], 'createAccount' => '1', 'email' => $email, 'roleId' => $A['roles']['cashier']];

        // Data karyawan gagal: akun yang sudah dibuat di langkah yang sama ikut batal.
        $this->expectAccess('invalid', fn () => $send([...$base, 'employeeCode' => 'x']), '/Kode karyawan/');
        $this->assertFalse(DB::table('users')->where('email', $email)->exists());

        $send($base);
        $user = DB::table('users')->where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertSame($user->id, DB::table('employees')->where('company_id', $A['id'])->where('employee_code', 'QA-AKUN')->value('user_id'));
        $this->assertTrue(DB::table('user_roles')->where('user_id', $user->id)->where('role_id', $A['roles']['cashier'])->where('outlet_id', $A['outletId'])->exists());
    }

    public function test_pengaturan_lokasi_outlet(): void
    {
        $A = static::$fixture['A'];
        $admin = app(AttendanceAdmin::class);
        $settings = $admin->settings($this->actor('adminA'));
        $outlet = collect($settings['outlets'])->firstWhere('id', $A['outletId']);
        $this->assertSame([true, 30], [$outlet['configured'], $outlet['radius']]);
        $this->assertTrue($settings['canEditCompany']);

        $this->expectAccess('invalid', fn () => $admin->updateGeofence($this->actor('adminA'), $A['outletId'], ['latitude' => '-6.9', 'longitude' => '', 'radius' => '30'], $this->audit()), '/berpasangan/');
        $this->expectAccess('invalid', fn () => $admin->updateGeofence($this->actor('adminA'), $A['outletId'], ['latitude' => '-6.9', 'longitude' => '107.6', 'radius' => '3'], $this->audit()), '/5–1.000/');
        $this->expectAccess('forbidden', fn () => $admin->updateGeofence($this->actor('managerA'), $A['outletId'], ['latitude' => '-6.9', 'longitude' => '107.6', 'radius' => '30'], $this->audit()));
        $this->expectAccess('not_found', fn () => $admin->updateGeofence($this->actor('superB'), $A['outletId'], ['latitude' => '-6.9', 'longitude' => '107.6', 'radius' => '30'], $this->audit()));
        $this->expectAccess('forbidden', fn () => $admin->settings($this->actor('ownerA')));

        $admin->updateGeofence($this->actor('adminA'), $A['outletId'], ['latitude' => (string) self::LAT, 'longitude' => (string) self::LNG, 'radius' => '50'], $this->audit());
        $this->assertSame(50, (int) DB::table('outlets')->where('id', $A['outletId'])->value('attendance_radius_meter'));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.geofence_changed', $A['outletId']));
        // Radius baru langsung berlaku: 45 m kini diterima.
        $this->assertTrue($this->engine()->preview($this->actor('cashierA'), $this->at(0.0004))['ok']);
        $admin->updateGeofence($this->actor('adminA'), $A['outletId'], ['latitude' => (string) self::LAT, 'longitude' => (string) self::LNG, 'radius' => '30'], $this->audit());
    }

    public function test_retensi_foto_90_hari(): void
    {
        $A = static::$fixture['A'];
        $old = DB::table('attendances')->where('company_id', $A['id'])->whereNotNull('check_in_photo_path')->orderBy('check_in_at')->first();
        $recent = DB::table('attendances')->where('company_id', $A['id'])->whereNotNull('check_in_photo_path')->where('id', '<>', $old->id)->first();
        DB::table('attendances')->where('id', $old->id)->update(['check_in_at' => DB::raw("now() - interval '91 days'"), 'check_out_at' => DB::raw("now() - interval '91 days' + interval '1 hour'")]);

        $this->assertSame(0, Artisan::call('sudaya:purge-attendance-photos'));
        $after = DB::table('attendances')->where('id', $old->id)->first();
        $this->assertNull($after->check_in_photo_path);
        $this->assertNull($after->check_out_photo_path);
        $this->assertArrayNotHasKey($old->check_in_photo_path, self::$stored);
        // Data absen tetap ada; foto yang belum 90 hari tidak tersentuh.
        $this->assertSame($old->business_date, $after->business_date);
        $this->assertSame($recent->check_in_photo_path, DB::table('attendances')->where('id', $recent->id)->value('check_in_photo_path'));
        $this->assertArrayHasKey($recent->check_in_photo_path, self::$stored);
    }

    public function test_foto_wajah_terdaftar_sekali_dicek_admin_dan_bisa_direset(): void
    {
        // Keputusan owner 12 November 2026: absen memakai selfie yang dibandingkan admin dengan foto wajah terdaftar.
        $A = static::$fixture['A'];
        $employee = static::$fixture['empBarista'];
        // Mulai dari barista tanpa wajah (test koreksi di atas memberinya wajah agar bisa absen).
        DB::table('face_enrollments')->where('employee_id', $employee)->delete();
        $this->assertNull($this->engine()->state($this->actor('baristaA'))['face'], 'belum terdaftar');
        // Ditegakkan server sejak 17 November 2026: tanpa wajah terdaftar absen ditolak.
        $this->expectAccess('conflict', fn () => $this->engine()->checkIn($this->actor('baristaA'), $this->at(), $this->selfie(), $this->audit()), '/Daftarkan foto wajah/');
        $this->assertSame(0, DB::table('attendances')->where('employee_id', $employee)->where('status', 'checked_in')->count(), 'tanpa wajah tidak ada sesi masuk');
        $this->expectAccess('invalid', fn () => $this->engine()->enrollFace($this->actor('baristaA'), $this->selfie(), false, $this->audit()), '/persetujuan/');
        $this->assertSame(0, DB::table('face_enrollments')->where('employee_id', $employee)->count(), 'tanpa persetujuan tidak tersimpan');

        $this->engine()->enrollFace($this->actor('baristaA'), $this->selfie(), true, $this->audit());
        $face = DB::table('face_enrollments')->where('employee_id', $employee)->whereNull('revoked_at')->first();
        $this->assertSame([AttendanceEngine::FACE_PROVIDER, static::$fixture['baristaA']['id']], [$face->provider, $face->created_by]);
        $this->assertStringStartsWith("faces/{$A['id']}/{$employee}/", $face->external_face_id);
        $this->assertArrayHasKey($face->external_face_id, self::$stored);
        $this->assertNotNull($face->consent_at);
        $this->assertNotNull($this->engine()->state($this->actor('baristaA'))['face']);
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.face_enrolled', $employee));
        // Tidak bisa ditukar sendiri.
        $this->expectAccess('conflict', fn () => $this->engine()->enrollFace($this->actor('baristaA'), $this->selfie(), true, $this->audit()), '/sudah terdaftar/');

        // Admin membandingkan: tanda di papan + foto terdaftar lewat server; kasir dan tenant lain tidak bisa.
        $admin = app(AttendanceAdmin::class);
        $outlet = ['id' => $A['outletId'], 'timezone' => DB::table('outlets')->where('id', $A['outletId'])->value('timezone')];
        $rows = collect($admin->board($this->actor('ownerA'), $outlet, null)['rows'])->keyBy('fullName');
        // Kasir uji sudah punya wajah dari fixture (absen wajib wajah sejak 17 November); tanda "tanpa wajah" dicek setelah reset.
        $this->assertSame([true, true], [$rows['Barista Absen QA']['hasFace'], $rows['Kasir Absen QA']['hasFace']]);
        $this->assertSame(self::$stored[$face->external_face_id], $admin->facePhoto($this->actor('ownerA'), $employee)['bytes']);
        $this->expectAccess('forbidden', fn () => $admin->facePhoto($this->actor('cashierA'), $employee));
        $this->expectAccess('not_found', fn () => $admin->facePhoto($this->actor('superB'), $employee));
        $this->expectAccess('forbidden', fn () => $admin->resetFace($this->actor('baristaA'), $employee, $this->audit()));

        // Reset admin: foto lama dihapus, tercatat, lalu karyawan mendaftar ulang.
        $admin->resetFace($this->actor('adminA'), $employee, $this->audit());
        $revoked = DB::table('face_enrollments')->where('id', $face->id)->first();
        $this->assertNotNull($revoked->revoked_at);
        $this->assertSame(static::$fixture['adminA']['id'], $revoked->revoked_by);
        $this->assertArrayNotHasKey($face->external_face_id, self::$stored);
        $this->assertNull($admin->facePhoto($this->actor('ownerA'), $employee));
        $this->assertNull($this->engine()->state($this->actor('baristaA'))['face']);
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'attendance.face_reset', $employee));
        $afterReset = collect($admin->board($this->actor('ownerA'), $outlet, null)['rows'])->keyBy('fullName');
        $this->assertSame([false, true], [$afterReset['Barista Absen QA']['hasFace'], $afterReset['Kasir Absen QA']['hasFace']], 'tanda wajah hilang setelah reset');
        $this->engine()->enrollFace($this->actor('baristaA'), $this->selfie(), true, $this->audit());
        $this->assertSame(1, DB::table('face_enrollments')->where('employee_id', $employee)->whereNull('revoked_at')->count());
    }

    // Paling akhir: karyawan tambahan di sini tidak boleh ikut terhitung di test papan/akun sebelumnya.
    public function test_ajukan_absen_masuk_saja_lalu_pulang_biasa(): void
    {
        $A = static::$fixture['A'];
        $user = $this->ctx()->createUser($A, [['role' => 'cashier', 'outlet' => 'outlet']]);
        $lone = $this->ctx()->load($user['id']);
        $employee = DB::table('employees')->insertGetId([
            'company_id' => $A['id'], 'brand_id' => $A['brandId'], 'outlet_id' => $A['outletId'],
            'user_id' => $user['id'], 'employee_code' => 'QA-LUPA', 'full_name' => 'Lupa Masuk QA',
        ]);
        $this->ctx()->registerFace($employee);
        $ask = fn (string $in, string $reason = 'langsung ke supplier') => $this->engine()->requestCorrection($lone, ['kind' => 'missing_check_in', 'checkIn' => $in, 'reason' => $reason], $this->audit());

        $this->expectAccess('invalid', fn () => $ask($this->local('+1 hour')), '/masa depan/');
        $this->expectAccess('invalid', fn () => $ask($this->local('-1 hour'), 'ab'), '/minimal 3/');

        // Lupa absen masuk 2 jam lalu: tanpa jam pulang, disetujui → sesi terbuka bermetode koreksi.
        $request = $ask($this->local('-2 hours'));
        $this->assertNull(DB::table('attendance_corrections')->where('id', $request['correctionId'])->value('requested_check_out_at'));
        $this->expectAccess('conflict', fn () => $ask($this->local('-2 hours')), '/masih menunggu/');
        $inbox = collect($this->engine()->pendingCorrections($this->actor('managerA'), ['id' => $A['outletId'], 'timezone' => 'Asia/Jakarta']))->keyBy('id');
        $this->assertSame(['missing_check_in', null], [$inbox[$request['approvalId']]['kind'], $inbox[$request['approvalId']]['checkOutAt']]);

        $result = $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $request['approvalId'], 'approve' => true], $this->audit());
        $session = DB::table('attendances')->where('id', $result['attendanceId'])->first();
        $this->assertSame(['checked_in', 'manual_correction', null], [$session->status, $session->check_in_method, $session->check_out_at]);
        $this->expectAccess('conflict', fn () => $ask($this->local('-1 hour')), '/belum absen pulang/');

        // Pulang seperti biasa (GPS + selfie) menutup sesi itu.
        $out = $this->engine()->checkOut($lone, $this->at(), $this->selfie(), $this->audit());
        $this->assertSame($result['attendanceId'], $out['id']);
        $this->assertEqualsWithDelta(120, $out['workingMinutes'], 1);

        // Jam masuk sebelum sesi yang sudah tercatat → bertumpuk saat diputuskan.
        $late = $ask($this->local('-3 hours'));
        $this->expectAccess('conflict', fn () => $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $late['approvalId'], 'approve' => true], $this->audit()), '/bertumpuk/');
    }

    /** Karyawan baru dengan akun dan wajah terdaftar, tanpa sesi absen. */
    private function newStaff(string $code): array
    {
        $A = static::$fixture['A'];
        $user = $this->ctx()->createUser($A, [['role' => 'cashier', 'outlet' => 'outlet']]);
        $employee = DB::table('employees')->insertGetId([
            'company_id' => $A['id'], 'brand_id' => $A['brandId'], 'outlet_id' => $A['outletId'],
            'user_id' => $user['id'], 'employee_code' => $code, 'full_name' => "Karyawan {$code}",
        ]);
        $this->ctx()->registerFace($employee);

        return [$this->ctx()->load($user['id']), $employee];
    }

    /** Sesi absen langsung di database, jam lokal outlet. */
    private function seedSession(string $employee, string $date, string $in, ?string $out): string
    {
        $A = static::$fixture['A'];
        $tz = DB::table('outlets')->where('id', $A['outletId'])->value('timezone');
        $at = fn (string $time) => CarbonImmutable::parse("{$date} {$time}", $tz);

        return DB::table('attendances')->insertGetId([
            'company_id' => $A['id'], 'brand_id' => $A['brandId'], 'outlet_id' => $A['outletId'], 'employee_id' => $employee,
            'business_date' => $date, 'status' => $out === null ? 'checked_in' : 'checked_out', 'check_in_method' => AttendanceEngine::METHOD,
            'check_in_at' => $at($in)->toIso8601String(), 'check_out_at' => $out === null ? null : $at($out)->toIso8601String(),
            'check_out_method' => $out === null ? null : AttendanceEngine::METHOD,
            'working_minutes' => $out === null ? null : (int) $at($in)->diffInMinutes($at($out)),
        ]);
    }

    private function approve(array $request): array
    {
        return $this->engine()->decideCorrection($this->actor('managerA'), ['approvalId' => $request['approvalId'], 'approve' => true], $this->audit());
    }

    public function test_lupa_pulang_kemarin_tidak_menghalangi_absen_hari_ini_dan_tetap_bisa_disetujui(): void
    {
        [$staff, $employee] = $this->newStaff('QA-LUPA-PLG');
        $day = fn (int $ago) => substr($this->local("-{$ago} days"), 0, 10);
        $forgotten = $this->seedSession($employee, $day(2), '08:30', null);
        $request = $this->engine()->requestCorrection($staff, ['kind' => 'missing_check_out', 'attendanceId' => $forgotten, 'checkOut' => "{$day(2)}T17:00", 'reason' => 'lupa absen pulang'], $this->audit());

        $state = $this->engine()->state($staff);
        $this->assertNull($state['open']);
        $this->assertSame([$day(2)], $state['unfinishedDates']);
        $this->expectAccess('conflict', fn () => $this->engine()->checkOut($staff, $this->at(), $this->selfie(), $this->audit()), '/belum absen masuk/');
        $today = $this->engine()->checkIn($staff, $this->at(), $this->selfie(), $this->audit())['id'];

        // Kemarin lupa absen sama sekali: sesi lama yang terbuka dan sesi hari ini bukan tumpang tindih.
        $missed = $this->engine()->requestCorrection($staff, ['kind' => 'missing_attendance', 'checkIn' => "{$day(1)}T08:30", 'checkOut' => "{$day(1)}T17:00", 'reason' => 'HP rusak'], $this->audit());
        $this->assertTrue($this->approve($missed)['approved']);

        $this->assertSame($forgotten, $this->approve($request)['attendanceId']);
        $this->assertSame(510, (int) DB::table('attendances')->where('id', $forgotten)->value('working_minutes'));
        $this->assertNull(DB::table('attendances')->where('id', $today)->value('check_out_at'));

        // Jam pulang yang melewati sesi berikutnya tetap ditolak.
        $older = $this->seedSession($employee, $day(4), '08:30', null);
        $this->seedSession($employee, $day(3), '01:00', '02:00');
        $crossing = $this->engine()->requestCorrection($staff, ['kind' => 'missing_check_out', 'attendanceId' => $older, 'checkOut' => "{$day(3)}T01:30", 'reason' => 'lupa absen pulang'], $this->audit());
        $this->expectAccess('conflict', fn () => $this->approve($crossing), '/bertumpuk/');
    }

    public function test_sesi_yang_terlanjur_ditutup_besoknya_bisa_dikoreksi(): void
    {
        [$staff, $employee] = $this->newStaff('QA-TERLANJUR');
        $day = fn (int $ago) => substr($this->local("-{$ago} days"), 0, 10);
        $long = $this->seedSession($employee, $day(3), '08:30', '23:59');
        DB::table('attendances')->where('id', $long)->update(['check_out_at' => DB::raw("check_in_at + interval '24 hours'"), 'working_minutes' => 1440]);
        $this->approve($this->engine()->requestCorrection($staff, ['kind' => 'missing_check_out', 'attendanceId' => $long, 'checkOut' => "{$day(3)}T17:00", 'reason' => 'lupa absen pulang'], $this->audit()));
        $this->assertSame(510, (int) DB::table('attendances')->where('id', $long)->value('working_minutes'));

        // Jam pulang wajar tidak bisa dimundurkan lewat pengajuan ini.
        $normal = $this->seedSession($employee, $day(2), '08:30', '17:00');
        $this->expectAccess('conflict', fn () => $this->engine()->requestCorrection($staff, ['kind' => 'missing_check_out', 'attendanceId' => $normal, 'checkOut' => "{$day(2)}T16:00", 'reason' => 'lupa absen pulang'], $this->audit()), '/sudah punya jam pulang/');
    }

    public function test_lupa_masuk_tetap_bisa_disetujui_setelah_karyawan_absen_di_hari_berikutnya(): void
    {
        [$staff, $employee] = $this->newStaff('QA-LUPA-MSK');
        $yesterday = substr($this->local('-1 day'), 0, 10);
        $request = $this->engine()->requestCorrection($staff, ['kind' => 'missing_check_in', 'checkIn' => $this->local('-5 minutes'), 'reason' => 'lupa absen masuk'], $this->audit());
        // Pengajuan dibuat kemarin, baru diputuskan hari ini setelah karyawan absen masuk lagi.
        $tz = DB::table('outlets')->where('id', static::$fixture['A']['outletId'])->value('timezone');
        $at = CarbonImmutable::now($tz)->subDay()->startOfDay();
        DB::table('attendance_corrections')->where('id', $request['correctionId'])->update(['business_date' => $yesterday, 'requested_check_in_at' => $at->toIso8601String()]);
        $this->engine()->checkIn($staff, $this->at(), $this->selfie(), $this->audit());

        $made = DB::table('attendances')->where('id', $this->approve($request)['attendanceId'])->first();
        $this->assertSame([$yesterday, 'checked_in'], [$made->business_date, $made->status]);

        $old = substr($this->local('-3 days'), 0, 10);
        DB::table('attendances')->where('employee_id', $employee)->whereNull('check_out_at')->update(['check_out_at' => DB::raw('now()'), 'status' => 'checked_out', 'working_minutes' => 0]);
        $this->expectAccess('invalid', fn () => $this->engine()->requestCorrection($staff, ['kind' => 'missing_check_in', 'checkIn' => "{$old}T08:30", 'reason' => 'lupa absen masuk'], $this->audit()), '/jam masuk dan jam pulang/');
    }

    public function test_jam_kerja_telat_minimum_dan_kelebihan(): void
    {
        $A = static::$fixture['A'];
        [$staff, $employee] = $this->newStaff('QA-JAM');
        $admin = app(AttendanceAdmin::class);
        $day = fn (int $ago) => substr($this->local("-{$ago} days"), 0, 10);
        $this->seedSession($employee, $day(4), '08:00', '17:00'); // lebih awal: total 9 jam, lebih 30 menit
        $this->seedSession($employee, $day(3), '09:15', '17:45'); // telat 45 menit, jam kerja pas
        $this->seedSession($employee, $day(2), '08:30', '16:00'); // kurang 1 jam
        $this->seedSession($employee, $day(1), '10:00', null); // telat 90 menit, belum absen pulang

        $outlet = ['id' => $A['outletId'], 'name' => 'QA', 'timezone' => DB::table('outlets')->where('id', $A['outletId'])->value('timezone')];
        $row = collect($admin->report($this->actor('ownerA'), $outlet, $day(4), $day(1))['rows'])->firstWhere('id', $employee);
        $this->assertSame([4, 1500, 1530, 30, 60, 2, 135], [$row['days'], $row['minutes'], $row['minMinutes'], $row['extraMinutes'], $row['shortMinutes'], $row['lateDays'], $row['lateMinutes']]);

        $due = fn (int $ago) => CarbonImmutable::parse(collect($admin->board($this->actor('ownerA'), $outlet, $day($ago))['rows'])->firstWhere('id', $employee)['day']['dueOutAt'])->setTimezone($outlet['timezone'])->format('H:i');
        $this->assertSame(['17:00', '17:45', '17:00', '18:30'], [$due(4), $due(3), $due(2), $due(1)]);

        // Hanya admin company yang mengatur jam; perubahan tidak menyentuh batas akurasi GPS.
        $this->assertSame(['08:30', '17:00', 510], array_values(array_intersect_key($this->engine()->settings($A['id']), array_flip(['workStart', 'workEnd', 'minMinutes']))));
        $this->expectAccess('invalid', fn () => $admin->updateWorkHours($this->actor('adminA'), ['workStart' => '17:00', 'workEnd' => '08:30', 'cutoffDay' => '31'], $this->audit()), '/setelah jam masuk/');
        $this->expectAccess('invalid', fn () => $admin->updateWorkHours($this->actor('adminA'), ['workStart' => '25:00', 'workEnd' => '17:00', 'cutoffDay' => '31'], $this->audit()), '/Jam masuk/');
        $this->expectAccess('forbidden', fn () => $admin->updateWorkHours($this->actor('managerA'), ['workStart' => '08:00', 'workEnd' => '16:00', 'cutoffDay' => '31'], $this->audit()));
        $accuracy = $this->engine()->settings($A['id'])['maxAccuracy'];
        $admin->updateWorkHours($this->actor('adminA'), ['workStart' => '08:00', 'workEnd' => '16:00', 'cutoffDay' => '31'], $this->audit());
        $this->assertSame([$accuracy, 480], [$this->engine()->settings($A['id'])['maxAccuracy'], $this->engine()->settings($A['id'])['minMinutes']]);
        $admin->updateWorkHours($this->actor('adminA'), ['workStart' => '08:30', 'workEnd' => '17:00', 'cutoffDay' => '31'], $this->audit());
    }

    public function test_rekap_dan_riwayat_mengikuti_tanggal_cut_off(): void
    {
        // Periode bersambung tanpa celah, termasuk bulan yang lebih pendek dari tanggal cut off.
        $this->assertSame(['2026-11-26', '2026-12-25'], AttendanceEngine::period('2026-12', 25));
        $this->assertSame(['2026-12-01', '2026-12-31'], AttendanceEngine::period('2026-12', 31));
        $this->assertSame([['2027-01-31', '2027-02-28'], ['2027-03-01', '2027-03-30']], [AttendanceEngine::period('2027-02', 30), AttendanceEngine::period('2027-03', 30)]);
        $this->assertSame(['2026-12', '2027-01', '2026-12'], [AttendanceEngine::periodOf('2026-12-25', 25), AttendanceEngine::periodOf('2026-12-26', 25), AttendanceEngine::periodOf('2026-12-31', 31)]);

        $A = static::$fixture['A'];
        $admin = app(AttendanceAdmin::class);
        [$staff, $employee] = $this->newStaff('QA-CUTOFF');
        $hours = ['workStart' => '08:30', 'workEnd' => '17:00'];
        $this->expectAccess('invalid', fn () => $admin->updateWorkHours($this->actor('adminA'), [...$hours, 'cutoffDay' => '32'], $this->audit()), '/cut off/');
        $admin->updateWorkHours($this->actor('adminA'), [...$hours, 'cutoffDay' => '25'], $this->audit());

        $this->seedSession($employee, '2026-10-25', '08:30', '17:00');
        $this->seedSession($employee, '2026-10-26', '08:30', '17:00');
        $this->seedSession($employee, '2026-11-25', '08:30', '17:00');
        $this->seedSession($employee, '2026-11-26', '08:30', null);
        $history = $this->engine()->history($staff, '2026-11');
        $this->assertSame(['2026-10-26', '2026-11-25', 2], [$history['from'], $history['to'], $history['totals']['days']]);
        $this->assertSame('2026-12', $this->engine()->state($staff)['unfinishedMonth']);

        $outlet = ['id' => $A['outletId'], 'timezone' => 'Asia/Jakarta'];
        [$from, $to] = $admin->period($this->actor('ownerA'), '2026-11', 'Asia/Jakarta');
        $report = $admin->report($this->actor('ownerA'), $outlet, $from, $to);
        $this->assertSame(['2026-11', 2], [$report['period'], collect($report['rows'])->firstWhere('id', $employee)['days']]);
        $this->assertSame('', $admin->report($this->actor('ownerA'), $outlet, '2026-11-01', $to)['period']);

        // Rincian harian: semua tanggal periode tampil, tanggal tanpa absen kosong, hari mendatang tidak ikut.
        $detail = $admin->employeeReport($this->actor('ownerA'), $outlet, $employee, $from, $to);
        $days = collect($detail['days'])->keyBy('date');
        $this->assertSame([31, 2, 510], [$days->count(), $days->whereNotNull('day')->count(), $days['2026-10-26']['day']['minutes']]);
        $this->assertSame([null, []], [$days['2026-10-27']['day'], $days['2026-10-27']['sessions']]);
        $today = substr($this->local('now'), 0, 10);
        $upcoming = $admin->employeeReport($this->actor('ownerA'), $outlet, $employee, $today, substr($this->local('+5 days'), 0, 10));
        $this->assertSame([$today], array_column($upcoming['days'], 'date'));
        $this->expectAccess('forbidden', fn () => $admin->employeeReport($this->actor('cashierA'), $outlet, $employee, $from, $to));
        $this->expectAccess('not_found', fn () => $admin->employeeReport($this->actor('ownerA'), $outlet, static::$fixture['empB'], $from, $to));
        $admin->updateWorkHours($this->actor('adminA'), [...$hours, 'cutoffDay' => '31'], $this->audit());
    }
}
