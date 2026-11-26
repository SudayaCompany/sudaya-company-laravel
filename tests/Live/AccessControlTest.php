<?php

namespace Tests\Live;

use App\Exceptions\AccessException;
use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccessAdmin;
use App\Services\Auth\AuthLinks;
use App\Support\Access\Rbac;
use Illuminate\Support\Facades\DB;

/** Padanan tests/integration/access-control.test.ts, ditambah reset password (GL-5). */
class AccessControlTest extends LiveTestCase
{
    protected function fixtures(LiveContext $ctx): array
    {
        $a = $ctx->createCompany('a');
        $b = $ctx->createCompany('b');
        $ctx->createUser($b, [['role' => 'super_admin']]);

        return [
            'A' => $a,
            'B' => $b,
            'superA' => $ctx->createUser($a, [['role' => 'super_admin']]),
            'managerA' => $ctx->createUser($a, [['role' => 'manager', 'outlet' => 'outlet']]),
            'baristaA' => $ctx->createUser($a, [['role' => 'barista', 'outlet' => 'outlet']]),
            'cashierA' => $ctx->createUser($a, [['role' => 'cashier', 'outlet' => 'outlet']]),
            'baristaB' => $ctx->createUser($b, [['role' => 'barista', 'outlet' => 'outlet']]),
        ];
    }

    private function admin(): AccessAdmin
    {
        return app(AccessAdmin::class);
    }

    private function audit(): AuditContext
    {
        return new AuditContext('127.0.0.1', 'phpunit');
    }

    private function actor(string $name)
    {
        return $this->ctx()->load(static::$fixture[$name]['id']);
    }

    private function id(string $name): string
    {
        return static::$fixture[$name]['id'];
    }

    private function expectAccess(string $reason, callable $call): void
    {
        try {
            $call();
            $this->fail("diharapkan AccessException {$reason}");
        } catch (AccessException $error) {
            $this->assertSame($reason, $error->reason, $error->getMessage());
        }
    }

    // --- isolasi company ---------------------------------------------------------

    public function test_user_company_a_tidak_bisa_membaca_user_company_b(): void
    {
        $ids = array_column($this->admin()->listCompanyUsers($this->actor('superA')), 'id');
        $this->assertContains($this->id('baristaA'), $ids);
        $this->assertNotContains($this->id('baristaB'), $ids);
    }

    public function test_tidak_bisa_mengubah_user_company_b(): void
    {
        $A = static::$fixture['A'];
        $this->expectAccess('not_found', fn () => $this->admin()->assignRole($this->actor('superA'), [
            'userId' => $this->id('baristaB'), 'roleId' => $A['roles']['cashier'], 'outletId' => null,
        ], $this->audit()));
        $this->expectAccess('not_found', fn () => $this->admin()->setUserActive($this->actor('superA'), [
            'userId' => $this->id('baristaB'), 'isActive' => false,
        ], $this->audit()));
    }

    public function test_tidak_bisa_memakai_role_atau_outlet_company_b(): void
    {
        $A = static::$fixture['A'];
        $B = static::$fixture['B'];
        $this->expectAccess('not_found', fn () => $this->admin()->assignRole($this->actor('superA'), [
            'userId' => $this->id('cashierA'), 'roleId' => $B['roles']['manager'], 'outletId' => null,
        ], $this->audit()));
        $this->expectAccess('not_found', fn () => $this->admin()->assignRole($this->actor('superA'), [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['barista'], 'outletId' => $B['outletId'],
        ], $this->audit()));
    }

    public function test_audit_log_company_b_tidak_terlihat_dari_company_a(): void
    {
        // Satu baris di tiap company, agar pemeriksaan tidak lolos hanya karena log kosong.
        $logger = app(AuditLogger::class);
        $logger->record(['company_id' => static::$fixture['A']['id'], 'actor_id' => null, 'action' => 'test.isolation', 'entity_type' => 'user', 'entity_id' => $this->id('baristaA')]);
        $logger->record(['company_id' => static::$fixture['B']['id'], 'actor_id' => null, 'action' => 'test.isolation', 'entity_type' => 'user', 'entity_id' => $this->id('baristaB')]);

        $entities = array_column($this->admin()->listAuditLogs($this->actor('superA')), 'entityId');
        $this->assertContains($this->id('baristaA'), $entities);
        $this->assertNotContains($this->id('baristaB'), $entities);
    }

    // --- permission & privilege escalation --------------------------------------

    public function test_barista_tidak_bisa_membaca_daftar_user(): void
    {
        $this->expectAccess('forbidden', fn () => $this->admin()->listCompanyUsers($this->actor('baristaA')));
    }

    public function test_barista_tidak_bisa_menaikkan_dirinya_menjadi_super_admin(): void
    {
        $A = static::$fixture['A'];
        $this->expectAccess('forbidden', fn () => $this->admin()->assignRole($this->actor('baristaA'), [
            'userId' => $this->id('baristaA'), 'roleId' => $A['roles']['super_admin'], 'outletId' => null,
        ], $this->audit()));
        $this->assertSame(1, DB::table('user_roles')->where('user_id', $this->id('baristaA'))->count());
    }

    public function test_barista_tidak_bisa_menonaktifkan_user_lain(): void
    {
        $this->expectAccess('forbidden', fn () => $this->admin()->setUserActive($this->actor('baristaA'), [
            'userId' => $this->id('cashierA'), 'isActive' => false,
        ], $this->audit()));
    }

    public function test_tidak_bisa_mengubah_akses_akun_sendiri(): void
    {
        $this->expectAccess('forbidden', fn () => $this->admin()->setUserActive($this->actor('superA'), [
            'userId' => $this->id('superA'), 'isActive' => false,
        ], $this->audit()));
    }

    public function test_manager_outlet_dengan_user_manage_hanya_memberi_role_yang_ia_punya(): void
    {
        $A = static::$fixture['A'];
        $this->admin()->setRolePermission($this->actor('superA'), [
            'roleId' => $A['roles']['manager'], 'permissionCode' => 'user.manage', 'granted' => true,
        ], $this->audit());
        $manager = $this->actor('managerA');

        // Super Admin punya permission yang tidak dimiliki manager.
        $this->expectAccess('forbidden', fn () => $this->admin()->assignRole($manager, [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['super_admin'], 'outletId' => $A['outletId'],
        ], $this->audit()));
        // Scope company-wide padahal grant manager hanya outlet.
        $this->expectAccess('forbidden', fn () => $this->admin()->assignRole($manager, [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['barista'], 'outletId' => null,
        ], $this->audit()));
        // Barista di outlet sendiri: diizinkan.
        $this->admin()->assignRole($manager, [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId'],
        ], $this->audit());
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'rbac.role_assigned', $this->id('cashierA')));

        // Role yang sama kedua kali: konflik, bukan duplikat.
        $this->expectAccess('conflict', fn () => $this->admin()->assignRole($manager, [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId'],
        ], $this->audit()));
    }

    public function test_input_tidak_valid_ditolak_validasi(): void
    {
        $A = static::$fixture['A'];
        $this->expectAccess('invalid', fn () => $this->admin()->assignRole($this->actor('superA'), [
            'userId' => 'bukan-uuid', 'roleId' => $A['roles']['barista'], 'outletId' => null,
        ], $this->audit()));
        // outletId wajib dikirim, null berarti semua outlet.
        $this->expectAccess('invalid', fn () => $this->admin()->assignRole($this->actor('superA'), [
            'userId' => $this->id('cashierA'), 'roleId' => $A['roles']['barista'],
        ], $this->audit()));
    }

    public function test_super_admin_terakhir_tidak_bisa_dicabut(): void
    {
        $A = static::$fixture['A'];
        // Role kustom dengan semua permission untuk actor non-super-admin.
        $customId = DB::table('roles')->insertGetId(['company_id' => $A['id'], 'code' => 'custom_all', 'name' => 'Custom All']);
        DB::table('role_permissions')->insert(array_map(fn ($code) => ['role_id' => $customId, 'permission_code' => $code], Rbac::codes()));
        $helper = $this->ctx()->createUser($A, []);
        DB::table('user_roles')->insert(['user_id' => $helper['id'], 'role_id' => $customId, 'outlet_id' => null]);

        $superGrant = DB::table('user_roles')->where('user_id', $this->id('superA'))->where('role_id', $A['roles']['super_admin'])->value('id');
        $this->expectAccess('conflict', fn () => $this->admin()->revokeRole($this->ctx()->load($helper['id']), [
            'userRoleId' => $superGrant,
        ], $this->audit()));

        // Role yang dipegang sendiri tidak bisa diubah permission-nya.
        $this->expectAccess('forbidden', fn () => $this->admin()->setRolePermission($this->ctx()->load($helper['id']), [
            'roleId' => $customId, 'permissionCode' => 'kds.view', 'granted' => false,
        ], $this->audit()));
    }

    // --- status & permission tercatat di audit log -------------------------------

    public function test_menonaktifkan_dan_mengaktifkan_user(): void
    {
        $A = static::$fixture['A'];
        $this->admin()->setUserActive($this->actor('superA'), [
            'userId' => $this->id('baristaA'), 'isActive' => false, 'reason' => 'test',
        ], $this->audit());
        $this->assertFalse((bool) DB::table('users')->where('id', $this->id('baristaA'))->value('is_active'));
        // Akun nonaktif langsung tertolak: guard memuat ulang user di setiap request.
        $this->assertFalse($this->actor('baristaA')->isStaffActive());

        $this->admin()->setUserActive($this->actor('superA'), [
            'userId' => $this->id('baristaA'), 'isActive' => true,
        ], $this->audit());
        $this->assertSame(2, $this->ctx()->countAudit($A['id'], 'user.status_changed', $this->id('baristaA')));

        // Status yang sama tidak menulis audit ulang.
        $this->admin()->setUserActive($this->actor('superA'), [
            'userId' => $this->id('baristaA'), 'isActive' => true,
        ], $this->audit());
        $this->assertSame(2, $this->ctx()->countAudit($A['id'], 'user.status_changed', $this->id('baristaA')));
    }

    public function test_permission_super_admin_terkunci(): void
    {
        $A = static::$fixture['A'];
        $this->expectAccess('forbidden', fn () => $this->admin()->setRolePermission($this->actor('superA'), [
            'roleId' => $A['roles']['super_admin'], 'permissionCode' => 'kds.view', 'granted' => false,
        ], $this->audit()));
    }

    public function test_grant_dan_revoke_permission_role(): void
    {
        $A = static::$fixture['A'];
        // Barista (absen saja sejak 12 November 2026) tidak memegang kds.view secara default.
        $input = ['roleId' => $A['roles']['barista'], 'permissionCode' => 'kds.view'];
        $this->admin()->setRolePermission($this->actor('superA'), [...$input, 'granted' => true], $this->audit());
        $this->admin()->setRolePermission($this->actor('superA'), [...$input, 'granted' => false], $this->audit());
        $this->assertGreaterThanOrEqual(1, $this->ctx()->countAudit($A['id'], 'rbac.permission_granted'));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'rbac.permission_revoked'));

        $this->expectAccess('invalid', fn () => $this->admin()->setRolePermission($this->actor('superA'), [
            ...$input, 'permissionCode' => 'DROP TABLE', 'granted' => true,
        ], $this->audit()));
        // Sama dengan Next.js: permission yang tidak dipegang actor ditolak sebelum dicek keberadaannya.
        $this->expectAccess('forbidden', fn () => $this->admin()->setRolePermission($this->actor('superA'), [
            ...$input, 'permissionCode' => 'tidak.ada', 'granted' => true,
        ], $this->audit()));
    }

    // --- undang staf -------------------------------------------------------------

    public function test_membuat_undangan_menghubungkan_role_dan_menolak_email_duplikat(): void
    {
        $A = static::$fixture['A'];
        $input = ['email' => $this->ctx()->newEmail(), 'fullName' => 'Staf Undangan', 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId']];

        $result = $this->admin()->inviteStaff($this->actor('superA'), $input, $this->audit());
        $this->assertGreaterThan(30, strlen($result['token']));
        $user = DB::table('users')->where('id', $result['userId'])->first(['company_id', 'email', 'password']);
        $this->assertSame([$A['id'], $input['email'], null], [$user->company_id, $user->email, $user->password], 'password baru dibuat staf lewat link');
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'user.invited', $result['userId']));
        $this->assertStringNotContainsString($result['token'], (string) DB::table('audit_logs')->where('entity_id', $result['userId'])->value('after'));
        // Database hanya menyimpan hash token.
        $this->assertFalse(DB::table('auth_links')->where('token_hash', $result['token'])->exists());
        $this->assertSame($result['userId'], app(AuthLinks::class)->consume($result['token']));

        $this->expectAccess('conflict', fn () => $this->admin()->inviteStaff($this->actor('superA'), [
            ...$input, 'email' => strtoupper($input['email']),
        ], $this->audit()));
    }

    public function test_barista_tidak_bisa_mengundang_staf(): void
    {
        $A = static::$fixture['A'];
        $this->expectAccess('forbidden', fn () => $this->admin()->inviteStaff($this->actor('baristaA'), [
            'email' => $this->ctx()->newEmail(), 'fullName' => 'Staf Baru', 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId'],
        ], $this->audit()));
    }

    public function test_hapus_akun_hanya_bila_belum_pernah_dipakai(): void
    {
        $A = static::$fixture['A'];
        $invited = $this->admin()->inviteStaff($this->actor('superA'), [
            'email' => $this->ctx()->newEmail(), 'fullName' => 'Salah Buat', 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId'],
        ], $this->audit());
        $row = collect($this->admin()->listCompanyUsers($this->actor('superA')))->firstWhere('id', $invited['userId']);
        $this->assertTrue($row['deletable']);

        // Barista tidak boleh menghapus akun.
        $this->expectAccess('forbidden', fn () => $this->admin()->deleteUser($this->actor('baristaA'), ['userId' => $invited['userId']], $this->audit()));

        $this->admin()->deleteUser($this->actor('superA'), ['userId' => $invited['userId']], $this->audit());
        $this->assertFalse(DB::table('users')->where('id', $invited['userId'])->exists());
        $this->assertFalse(DB::table('auth_links')->where('user_id', $invited['userId'])->exists(), 'link undangan ikut terhapus');
        $this->assertTrue(DB::table('audit_logs')->where('action', 'user.deleted')->where('entity_id', $invited['userId'])->exists());

        // Akun yang pernah jadi pelaku (mis. sudah login) hanya bisa dinonaktifkan.
        app(AuditLogger::class)->record([
            'company_id' => $A['id'], 'actor_id' => $this->id('cashierA'), 'action' => 'auth.login', 'entity_type' => 'user', 'entity_id' => $this->id('cashierA'),
        ], $this->audit());
        $this->expectAccess('conflict', fn () => $this->admin()->deleteUser($this->actor('superA'), ['userId' => $this->id('cashierA')], $this->audit()));
        $this->assertTrue(DB::table('users')->where('id', $this->id('cashierA'))->exists());
    }

    public function test_ubah_nama_dan_email_akun(): void
    {
        $A = static::$fixture['A'];
        $invited = $this->admin()->inviteStaff($this->actor('superA'), [
            'email' => $this->ctx()->newEmail(), 'fullName' => 'Salah Ketik', 'roleId' => $A['roles']['barista'], 'outletId' => $A['outletId'],
        ], $this->audit());
        $email = $this->ctx()->newEmail();
        $edit = fn (string $actor, array $values) => $this->admin()->updateUser($this->actor($actor), ['userId' => $invited['userId'], 'fullName' => 'Nama Benar', 'email' => $email, ...$values], $this->audit());

        $this->expectAccess('forbidden', fn () => $edit('baristaA', []));
        $this->expectAccess('invalid', fn () => $edit('superA', ['email' => 'bukan-email']));
        // Email akun lain (beda huruf besar/kecil tetap dianggap sama) ditolak.
        $this->expectAccess('conflict', fn () => $edit('superA', ['email' => strtoupper(static::$fixture['cashierA']['email'])]));
        $this->expectAccess('forbidden', fn () => $this->admin()->updateUser($this->actor('superA'), ['userId' => $this->id('superA'), 'fullName' => 'Saya', 'email' => $email], $this->audit()));

        $edit('superA', ['email' => '  '.strtoupper($email).' ']);
        $row = DB::table('users')->where('id', $invited['userId'])->first();
        $this->assertSame(['Nama Benar', $email], [$row->full_name, $row->email]);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'user.updated')->where('entity_id', $invited['userId'])->exists());
    }

    public function test_link_sekali_pakai_kedaluwarsa_dan_link_baru_membatalkan_yang_lama(): void
    {
        $links = app(AuthLinks::class);
        $userId = $this->id('managerA');

        $first = $links->create($userId, 'recovery');
        $second = $links->create($userId, 'recovery');
        $this->assertNull($links->consume($first), 'link lama yang belum dipakai dibatalkan');
        $this->assertSame($userId, $links->consume($second));
        $this->assertNull($links->consume($second), 'link hanya bisa dipakai sekali');

        $expired = $links->create($userId, 'invite');
        DB::table('auth_links')->where('user_id', $userId)->where('type', 'invite')->update(['expires_at' => now()->subMinute()]);
        $this->assertNull($links->consume($expired));
        $this->assertNull($links->consume('token-palsu'));
    }

    // --- reset password oleh admin (GL-5) ---------------------------------------

    public function test_link_reset_password_hanya_untuk_akun_yang_didominasi(): void
    {
        $A = static::$fixture['A'];
        $token = $this->admin()->createRecoveryLink($this->actor('superA'), ['userId' => $this->id('cashierA')], $this->audit());
        $this->assertGreaterThan(30, strlen($token));
        $this->assertSame(1, $this->ctx()->countAudit($A['id'], 'user.recovery_link_created', $this->id('cashierA')));
        $this->assertSame($this->id('cashierA'), app(AuthLinks::class)->consume($token));

        $this->expectAccess('forbidden', fn () => $this->admin()->createRecoveryLink($this->actor('baristaA'), ['userId' => $this->id('cashierA')], $this->audit()));
        $this->expectAccess('forbidden', fn () => $this->admin()->createRecoveryLink($this->actor('superA'), ['userId' => $this->id('superA')], $this->audit()));
        $this->expectAccess('not_found', fn () => $this->admin()->createRecoveryLink($this->actor('superA'), ['userId' => $this->id('baristaB')], $this->audit()));
    }
}
