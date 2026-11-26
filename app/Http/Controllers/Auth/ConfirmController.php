<?php

namespace App\Http\Controllers\Auth;

use App\Services\Auth\AccessLoader;
use App\Services\Auth\AuthLinks;
use App\Support\Access\RouteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Menukar token dari link undangan atau reset password menjadi sesi login.
 * GET hanya menampilkan tombol; token baru dipakai saat POST. Aplikasi chat membuka
 * link otomatis untuk preview, jadi bila GET langsung memakai token, link sudah hangus
 * sebelum diketuk karyawan.
 */
class ConfirmController
{
    private const FAILED = '/login?error=link';

    public function show(Request $request, AuthLinks $links): Response|RedirectResponse
    {
        $token = $this->token($request);
        if ($token === null || ! $links->usable($token)) {
            return redirect(self::FAILED);
        }

        return Inertia::render('auth/confirm', ['token' => $token, 'next' => $this->destination($request->query('next'))]);
    }

    public function store(Request $request, AuthLinks $links, AccessLoader $access): RedirectResponse
    {
        $token = $this->token($request);
        $userId = $token === null ? null : $links->consume($token);
        $user = $userId === null ? null : $access->currentUser($userId);
        if ($user === null || ! $user->isStaffActive()) {
            return redirect(self::FAILED);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect($this->destination($request->input('next')));
    }

    private function token(Request $request): ?string
    {
        $token = $request->input('token');

        return is_string($token) && $token !== '' && strlen($token) <= 128 ? $token : null;
    }

    /** Tujuan yang diizinkan setelah verifikasi link (anti open redirect). */
    private function destination(mixed $next): string
    {
        return $next === '/auth/set-password' ? $next : (RouteAccess::safeNext($next) ?? '/login');
    }
}
