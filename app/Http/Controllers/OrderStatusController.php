<?php

namespace App\Http\Controllers;

use App\Services\Orders\GuestTokens;
use App\Services\Orders\OrderEngine;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Status pesanan guest. Token akses ada di cookie HttpOnly per order, jadi status
 * hanya bisa dibuka dari perangkat dan browser yang dipakai saat memesan.
 */
class OrderStatusController
{
    public function __invoke(Request $request, OrderEngine $orders, string $order): Response
    {
        return $this->render($request, 'order/status', $this->view($request, $orders, $order));
    }

    /** Invoice digital pelanggan: hanya untuk pesanan lunas, dibuka dari perangkat yang sama. */
    public function invoice(Request $request, OrderEngine $orders, string $order): Response
    {
        $view = $this->view($request, $orders, $order);

        return $this->render($request, 'order/invoice', ['order' => ($view['order']['paymentStatus'] ?? null) === 'paid' ? $view['order'] : null]);
    }

    /** @return array{order: array<string, mixed>|null} */
    private function view(Request $request, OrderEngine $orders, string $order): array
    {
        $token = $request->cookie(GuestTokens::cookieName($order));

        return ['order' => $orders->guestOrder($order, is_string($token) ? $token : null)];
    }

    /** @param array<string, mixed> $props */
    private function render(Request $request, string $page, array $props): Response
    {
        return Inertia::render($page, $props)
            ->toResponse($request)
            // Detail pesanan tidak boleh bocor lewat referrer ke pihak ketiga.
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private');
    }
}
