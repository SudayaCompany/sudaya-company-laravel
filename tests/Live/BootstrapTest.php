<?php

namespace Tests\Live;

use App\Services\Auth\AdminBootstrap;
use App\Services\Auth\BootstrapRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Padanan tests/integration/bootstrap.test.ts: Super Admin pertama dibuat dari CLI dengan password. */
class BootstrapTest extends LiveTestCase
{
    protected function fixtures(LiveContext $ctx): array
    {
        return ['company' => $ctx->createCompany('boot')];
    }

    private function bootstrap(): AdminBootstrap
    {
        return app(AdminBootstrap::class);
    }

    public function test_membuat_super_admin_pertama_idempotent(): void
    {
        $company = static::$fixture['company'];
        $email = $this->ctx()->newEmail();
        $password = LiveContext::newPassword();

        $created = $this->bootstrap()->run($company['code'], strtoupper($email), 'Admin Pertama', $password);
        $this->assertSame('created', $created['status']);
        $again = $this->bootstrap()->run($company['code'], $email, 'Admin Pertama', 'password-lain-diabaikan');
        $this->assertSame(['already_super_admin', $created['userId']], [$again['status'], $again['userId']]);

        $user = DB::table('users')->where('id', $created['userId'])->first(['company_id', 'email', 'password']);
        $this->assertSame([$company['id'], $email], [$user->company_id, $user->email]);
        $this->assertTrue(Hash::check($password, $user->password), 'password tidak berubah saat diulang');
        $roles = DB::table('user_roles')->where('user_id', $created['userId'])->get();
        $this->assertCount(1, $roles);
        $this->assertSame($company['roles']['super_admin'], $roles[0]->role_id);
        $this->assertNull($roles[0]->outlet_id);

        $audit = DB::table('audit_logs')->where('company_id', $company['id'])->where('action', 'auth.bootstrap_super_admin')->get();
        $this->assertCount(1, $audit);
        $this->assertNull($audit[0]->actor_id);
        $this->assertSame($created['userId'], $audit[0]->entity_id);
    }

    public function test_menolak_akun_lain_bila_sudah_ada_super_admin(): void
    {
        $company = static::$fixture['company'];
        $other = $this->ctx()->newEmail();

        $this->assertRefused(fn () => $this->bootstrap()->run($company['code'], $other, 'Penyusup', LiveContext::newPassword()));
        $this->assertFalse(DB::table('users')->where('email', $other)->exists());
    }

    public function test_menolak_akun_yang_terdaftar_di_company_lain(): void
    {
        $otherCompany = $this->ctx()->createCompany('boot2');
        $staff = $this->ctx()->createUser(static::$fixture['company'], [['role' => 'barista', 'outlet' => 'outlet']]);

        $this->assertRefused(fn () => $this->bootstrap()->run($otherCompany['code'], $staff['email'], 'x', LiveContext::newPassword()), 'company lain');
    }

    public function test_menolak_company_yang_belum_di_seed(): void
    {
        $email = $this->ctx()->newEmail();

        $this->assertRefused(fn () => $this->bootstrap()->run("missing-{$this->ctx()->runId}", $email, 'x', LiveContext::newPassword()), 'db:seed');
        $this->assertFalse(DB::table('users')->where('email', $email)->exists());
    }

    private function assertRefused(callable $call, ?string $message = null): void
    {
        try {
            $call();
            $this->fail('bootstrap tidak ditolak');
        } catch (BootstrapRefused $error) {
            if ($message !== null) {
                $this->assertStringContainsString($message, $error->getMessage());
            }
        }
    }
}
