<?php

namespace App\Console\Commands;

use App\Services\Auth\AdminBootstrap;
use App\Services\Auth\BootstrapRefused;
use App\Services\Seed\InitialData;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Menyiapkan Super Admin pertama. Password diketik tersembunyi (tidak masuk riwayat shell),
 * atau lewat env SUDAYA_ADMIN_PASSWORD untuk skrip.
 */
class AdminBootstrapCommand extends Command
{
    private const MIN_PASSWORD = 12;

    protected $signature = 'sudaya:admin-bootstrap {--email= : Email Super Admin} {--name= : Nama lengkap}';

    protected $description = 'Membuat Super Admin pertama (email + password)';

    public function handle(AdminBootstrap $bootstrap): int
    {
        $email = strtolower(trim((string) ($this->option('email') ?: $this->ask('Email Super Admin'))));
        $name = trim((string) ($this->option('name') ?: $this->ask('Nama lengkap')));
        $password = (string) (getenv('SUDAYA_ADMIN_PASSWORD') ?: $this->secret('Password (minimal '.self::MIN_PASSWORD.' karakter)'));

        $validator = Validator::make(compact('email', 'name', 'password'), [
            'email' => ['required', 'email:rfc'],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'password' => ['required', 'string', 'min:'.self::MIN_PASSWORD, 'max:128'],
        ]);
        if ($validator->fails()) {
            $this->error(implode(' ', $validator->errors()->all()));

            return self::FAILURE;
        }

        try {
            $result = $bootstrap->run(InitialData::TARGET['company']['code'], $email, $name, $password);
        } catch (BootstrapRefused $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info($result['status'] === 'created'
            ? "Super Admin {$result['companyName']} dibuat. Login di /login dengan {$email}."
            : 'Akun ini sudah menjadi Super Admin.');

        return self::SUCCESS;
    }
}
