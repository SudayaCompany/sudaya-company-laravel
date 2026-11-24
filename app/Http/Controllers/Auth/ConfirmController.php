<?php

namespace App\Http\Controllers\Auth;

use App\Services\Auth\AccessLoader;
use App\Services\Auth\AuthLinks;
use App\Support\Access\RouteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Menukar token dari link undangan atau reset password menjadi sesi login. */
class ConfirmController
{
    private const FAILED = '/login?error=link';

    public function __invoke(Request $request, AuthLinks $links, AccessLoader $access): RedirectResponse
    {
        $token = $request->query('token');
        if (! is_string($token) || $token === '' || strlen($token) > 128) {
            return redirect(self::FAILED);
        }

        $userId = $links->consume($token);
        $user = $userId === null ? null : $access->currentUser($userId);
        if ($user === null || ! $user->isStaffActive()) {
            return redirect(self::FAILED);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect($this->destination($request->query('next')));
    }

    /** Tujuan yang diizinkan setelah verifikasi link (anti open redirect). */
    private function destination(mixed $next): string
    {
        return $next === '/auth/set-password' ? $next : (RouteAccess::safeNext($next) ?? '/login');
    }
}
