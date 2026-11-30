<?php

namespace App\Http\Controllers;

use App\Exceptions\AccessException;
use App\Services\Audit\AuditContext;
use App\Services\Orders\Apiqris;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhook APIQris (POST /webhooks/apiqris, tanpa CSRF/login). Hanya request bertanda tangan sah yang
 * diproses. Balas 2xx untuk event yang sudah ditangani, termasuk yang tidak bisa dilunasi, supaya
 * APIQris tidak mengirim ulang terus; kasusnya tercatat di log aktivitas.
 */
class ApiqrisWebhookController
{
    public function __invoke(Request $request, OrderWorkflow $workflow): Response
    {
        $body = $request->getContent();
        if (! Apiqris::verify($request->header('X-APIQris-Signature'), $body)) {
            return response()->noContent(401);
        }
        $event = json_decode($body, true);
        if (! is_array($event) || ($event['event'] ?? null) !== 'invoice.paid' || ($event['status'] ?? 'paid') !== 'paid') {
            return response()->noContent();
        }
        // order_id tagihan = "<uuid pesanan>-<total>".
        $orderId = substr(is_string($event['order_id'] ?? null) ? $event['order_id'] : '', 0, 36);
        try {
            $workflow->confirmQrisFromProvider($orderId, $event['amount'] ?? null, $event['id'] ?? null, $event['total_amount'] ?? null, new AuditContext(null, 'APIQris-Webhook'));
        } catch (AccessException $error) {
            Log::warning('apiqris_paid_unsettled', ['order' => $orderId, 'reason' => $error->reason]);
        }

        return response()->noContent();
    }
}
