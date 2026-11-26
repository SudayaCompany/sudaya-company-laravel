<?php

namespace App\Http\Controllers\Admin;

use App\Services\Audit\AuditContext;
use App\Services\Auth\AccessAdmin;
use App\Services\Auth\AuthLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Input divalidasi ulang di AccessAdmin, dan actor selalu diambil dari sesi, bukan dari body. */
class UserController
{
    public function __construct(private AccessAdmin $admin) {}

    public function index(Request $request): Response
    {
        $actor = $request->user();

        return Inertia::render('admin/users', [
            'users' => $this->admin->listCompanyUsers($actor),
            'roles' => $this->admin->listCompanyRoles($actor),
            'outlets' => $this->admin->listCompanyOutlets($actor),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $result = $this->admin->inviteStaff($request->user(), $request->all(), AuditContext::fromRequest($request));
        Inertia::flash('link', AuthLinks::confirmUrl($result['token']));

        return $this->done('Undangan dibuat.');
    }

    public function assignRole(Request $request): RedirectResponse
    {
        $this->admin->assignRole($request->user(), $request->all(), AuditContext::fromRequest($request));

        return $this->done('Peran ditambahkan.');
    }

    public function revokeRole(Request $request): RedirectResponse
    {
        $this->admin->revokeRole($request->user(), $request->all(), AuditContext::fromRequest($request));

        return $this->done('Peran dicabut.');
    }

    public function setActive(Request $request): RedirectResponse
    {
        $this->admin->setUserActive($request->user(), $request->all(), AuditContext::fromRequest($request));

        return $this->done('Status akun diperbarui.');
    }

    public function update(Request $request): RedirectResponse
    {
        $this->admin->updateUser($request->user(), $request->all(), AuditContext::fromRequest($request));

        return $this->done('Data akun disimpan.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->admin->deleteUser($request->user(), $request->all(), AuditContext::fromRequest($request));

        return $this->done('Akun dihapus.');
    }

    public function recovery(Request $request): RedirectResponse
    {
        $token = $this->admin->createRecoveryLink($request->user(), $request->all(), AuditContext::fromRequest($request));
        Inertia::flash('link', AuthLinks::confirmUrl($token));

        return $this->done('Link reset password dibuat.');
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('success', $message);

        return back();
    }
}
