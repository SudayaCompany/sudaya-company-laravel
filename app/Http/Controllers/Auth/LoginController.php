<?php

namespace App\Http\Controllers\Auth;

use App\Models\User;
use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\AccessLoader;
use App\Services\Security\LoginLimits;
use App\Support\Access\RouteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController
{
    private const NOTICES = [
        'link' => 'Link undangan tidak valid atau sudah kedaluwarsa. Minta admin membuat undangan baru.',
    ];

    public function __construct(
        private LoginLimits $limits,
        private AccessLoader $access,
        private AuditLogger $audit,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $next = $request->query('next');
        $user = $request->user();

        if ($user !== null) {
            $destination = $user->isStaffActive() ? RouteAccess::postLogin($user->grants(), $next) : null;
            if ($destination !== null) {
                return redirect($destination);
            }

            // Sudah login tapi tidak bisa masuk: tampilkan alasan, jangan redirect (mencegah loop).
            return Inertia::render('auth/login', ['reason' => $this->refusal($user)]);
        }

        return Inertia::render('auth/login', [
            'next' => RouteAccess::safeNext($next),
            'notice' => self::NOTICES[$request->query('error')] ?? null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'email' => ['required', 'string', 'email:rfc'],
            'password' => ['required', 'string', 'max:128'],
            'next' => ['nullable', 'string', 'max:512'],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Password wajib diisi.',
        ]);
        $email = strtolower($input['email']);

        $context = AuditContext::fromRequest($request);
        $attempt = $this->limits->begin($email, $context->ip);
        if (! $attempt['ok']) {
            $this->fail(LoginLimits::message($attempt['retryAfterSeconds']));
        }

        $user = $this->access->userByEmail($email);
        if (! $this->passwordMatches($user, $input['password'])) {
            $this->limits->recordFailure($email, $attempt, $context);
            $this->fail('Email atau password salah.');
        }
        $this->limits->release($attempt);

        // Password benar, tapi wajib aktif sebagai staf dan punya akses.
        $destination = $user->isStaffActive() ? RouteAccess::postLogin($user->grants(), $input['next'] ?? null) : null;
        if ($destination === null) {
            $this->fail($this->refusal($user));
        }

        if (Hash::needsRehash($user->password)) {
            DB::table('users')->where('id', $user->id)->update(['password' => Hash::make($input['password'])]);
        }
        Auth::login($user);
        // Id sesi baru setelah login (anti session fixation).
        $request->session()->regenerate();

        $this->audit->record([
            'company_id' => $user->company_id,
            'actor_id' => $user->id,
            'action' => 'auth.login',
            'entity_type' => 'user',
            'entity_id' => $user->id,
        ], $context);
        $this->limits->rememberNetwork($email, $context->ip);

        return redirect($destination);
    }

    private function refusal(?User $user): string
    {
        if ($user === null) {
            return 'Akun ini belum terdaftar sebagai staf Sudaya.';
        }

        return $user->isStaffActive()
            ? 'Akun Anda belum memiliki akses. Hubungi admin.'
            : 'Akun Anda dinonaktifkan. Hubungi admin.';
    }

    /** Hash tetap dicek walau akun tidak ada, agar waktu respons tidak membocorkan email terdaftar. */
    private function passwordMatches(?User $user, string $password): bool
    {
        static $dummy = null;
        $hash = $user?->password ?? ($dummy ??= Hash::make('sudaya-dummy-password'));

        return Hash::check($password, $hash) && $user?->password !== null;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['form' => $message]);
    }
}
