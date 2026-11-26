<?php

namespace App\Services\Auth;

use App\Services\Audit\AuditLogger;
use App\Support\Access\Rbac;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class AdminBootstrap
{
    private const ALREADY_HAS_ADMIN = 'Company ini sudah memiliki Super Admin. Tambahkan admin lain lewat menu Pengguna di /admin/users.';

    public function __construct(private AuditLogger $audit) {}

    /**
     * Membuat Super Admin pertama sebuah company (akun baru dengan password ini), atau
     * menaikkan akun staf yang sudah ada dengan email ini; password akun lama tidak diubah.
     * Menolak jika company sudah punya Super Admin lain, supaya perintah ini tidak bisa
     * dipakai untuk memperluas hak akses akun lain.
     *
     * @return array{status: 'created'|'already_super_admin', companyName: string, userId: string}
     */
    public function run(string $companyCode, string $email, string $fullName, #[\SensitiveParameter] string $password): array
    {
        $email = strtolower(trim($email));

        return DB::transaction(function () use ($companyCode, $email, $fullName, $password) {
            DB::select("select pg_advisory_xact_lock(hashtext('sudaya:admin-bootstrap'))");

            $company = DB::table('companies')->where('code', $companyCode)->first(['id', 'name']);
            if ($company === null) {
                throw new BootstrapRefused("Company \"{$companyCode}\" belum ada. Jalankan \"php artisan db:seed\" dulu.");
            }

            $roleId = DB::table('roles')
                ->where('company_id', $company->id)
                ->where('code', Rbac::SUPER_ADMIN_ROLE)
                ->value('id');
            if ($roleId === null) {
                throw new BootstrapRefused('Role '.Rbac::SUPER_ADMIN_ROLE.' belum ada. Jalankan "php artisan db:seed" dulu.');
            }

            $existing = DB::table('users')->whereRaw('lower(email) = ?', [$email])->first(['id', 'company_id', 'is_active']);
            $admins = DB::table('user_roles')->where('role_id', $roleId)->whereNull('outlet_id')->pluck('user_id');
            if ($existing !== null && $admins->contains($existing->id)) {
                return ['status' => 'already_super_admin', 'companyName' => $company->name, 'userId' => $existing->id];
            }
            if ($admins->isNotEmpty()) {
                throw new BootstrapRefused(self::ALREADY_HAS_ADMIN);
            }

            if ($existing !== null && $existing->company_id !== $company->id) {
                throw new BootstrapRefused('Akun ini sudah terdaftar di company lain.');
            }
            if ($existing !== null && ! $existing->is_active) {
                throw new BootstrapRefused('Akun ini berstatus nonaktif.');
            }

            $userId = $existing->id ?? DB::table('users')->insertGetId([
                'company_id' => $company->id,
                'full_name' => $fullName,
                'email' => $email,
                'password' => Hash::make($password),
            ]);
            DB::table('user_roles')->insertOrIgnore(['user_id' => $userId, 'role_id' => $roleId, 'outlet_id' => null]);

            $this->audit->record([
                'company_id' => $company->id,
                'actor_id' => null,
                'action' => 'auth.bootstrap_super_admin',
                'entity_type' => 'user',
                'entity_id' => $userId,
                'after' => ['role' => Rbac::SUPER_ADMIN_ROLE, 'outletId' => null],
                'reason' => 'php artisan sudaya:admin-bootstrap',
            ]);

            return ['status' => 'created', 'companyName' => $company->name, 'userId' => $userId];
        });
    }
}
