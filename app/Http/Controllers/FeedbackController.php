<?php

namespace App\Http\Controllers;

use App\Services\Customers\Feedback;
use App\Services\Security\ClientIp;
use App\Services\Security\RateLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** QR ulasan outlet: /feedback?outlet=SDY01. Publik, tanpa pesanan dan tanpa login. */
class FeedbackController
{
    public function show(Request $request, Feedback $feedback): Response
    {
        $outlet = $feedback->outlet($request->query('outlet'));

        return Inertia::render('feedback/index', [
            'outlet' => $outlet === null ? null : ['code' => $outlet->code, 'name' => $outlet->name],
        ]);
    }

    public function store(Request $request, Feedback $feedback, RateLimits $limits): RedirectResponse
    {
        $outlet = $request->input('outlet');
        $ip = ClientIp::trusted($request);
        // Batas spam: per IP, dan per outlet sebagai cadangan saat IP tidak tepercaya.
        $rules = [['key' => 'feedback:outlet:'.(is_string($outlet) ? strtoupper($outlet) : ''), 'limit' => 200, 'windowSeconds' => 3600]];
        if ($ip !== null) {
            $rules[] = ['key' => "feedback:ip:{$ip}", 'limit' => 5, 'windowSeconds' => 3600];
        }
        if (! $limits->consume($rules)['ok']) {
            Inertia::flash('error', 'Terlalu banyak ulasan dari jaringan ini. Coba lagi nanti.');

            return back();
        }
        $feedback->submit($outlet, $request->input('rating'), $request->input('comment'), $request->input('name'));
        Inertia::flash('success', 'Terima kasih atas ulasannya!');

        return back();
    }
}
