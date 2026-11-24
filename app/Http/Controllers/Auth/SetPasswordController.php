<?php

namespace App\Http\Controllers\Auth;

use App\Services\Audit\AuditContext;
use App\Services\Audit\AuditLogger;
use App\Support\Access\RouteAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class SetPasswordController
{
    private const MIN_LENGTH = 12;

    public function show(Request $request): Response
    {
        return Inertia::render('auth/set-password', ['fullName' => $request->user()->full_name]);
    }

    public function store(Request $request, AuditLogger $audit): RedirectResponse
    {
        $input = $request->validate([
            'password' => ['required', 'string', 'min:'.self::MIN_LENGTH, 'max:128'],
            'password_confirmation' => ['required', 'string', 'same:password'],
        ], [
            'password.required' => 'Password minimal '.self::MIN_LENGTH.' karakter.',
            'password.min' => 'Password minimal '.self::MIN_LENGTH.' karakter.',
            'password_confirmation.required' => 'Konfirmasi password tidak sama.',
            'password_confirmation.same' => 'Konfirmasi password tidak sama.',
        ]);

        $user = $request->user();
        DB::table('users')->where('id', $user->id)->update(['password' => Hash::make($input['password']), 'updated_at' => DB::raw('now()')]);
        $audit->record([
            'company_id' => $user->company_id,
            'actor_id' => $user->id,
            'action' => 'auth.password_set',
            'entity_type' => 'user',
            'entity_id' => $user->id,
        ], AuditContext::fromRequest($request));

        return redirect(RouteAccess::landing($user->grants()) ?? '/login');
    }
}
