<?php

namespace App\Http\Controllers\Admin;

use App\Services\Auth\AccessLoader;
use App\Services\Customers\Feedback;
use App\Support\Access\AccessScope;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Ulasan pelanggan (hanya-baca, customer.view): dari halaman status pesanan dan QR ulasan. */
class FeedbackController
{
    public function __construct(private Feedback $feedback, private AccessLoader $access) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        [$outlets, $outlet] = $this->outlets($request);

        return Inertia::render('admin/feedback/index', [
            'outlets' => array_map(fn ($o) => ['id' => $o['id'], 'name' => $o['name']], $outlets),
            'outlet' => ['id' => $outlet['id'], 'code' => $outlet['code'], 'name' => $outlet['name'], 'timezone' => $outlet['timezone']],
            'feedback' => $this->feedback->list($user, $outlet),
        ]);
    }

    /** Stiker QR ulasan outlet untuk dicetak. */
    public function qr(Request $request): Response
    {
        [, $outlet] = $this->outlets($request);

        return Inertia::render('admin/feedback/qr', ['outlet' => ['id' => $outlet['id'], 'code' => $outlet['code'], 'name' => $outlet['name']]]);
    }

    /** Outlet yang boleh dilihat (customer.view) + outlet terpilih dari ?outlet=. */
    private function outlets(Request $request): array
    {
        $user = $request->user();
        $outlets = array_values(array_filter($this->access->accessibleOutlets($user), fn ($o) => $user->can('customer.view', AccessScope::outlet($o['id']))));
        abort_if($outlets === [], 403);

        return [$outlets, array_values(array_filter($outlets, fn ($o) => $o['id'] === $request->query('outlet')))[0] ?? $outlets[0]];
    }
}
