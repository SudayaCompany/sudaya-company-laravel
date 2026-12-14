<?php

namespace App\Http\Controllers\Pos;

use App\Services\Audit\AuditContext;
use App\Services\Orders\OrderWorkflow;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Aksi kasir dan manager pada order: bayar tunai, batal, putuskan pembatalan,
 * refund, dan status produksi. Izin dan aturan diperiksa di OrderWorkflow;
 * AccessException tampil sebagai pesan error tanpa mengubah data.
 */
class OrderActionController
{
    public function __construct(private OrderWorkflow $workflow) {}

    public function pay(Request $request, string $order): RedirectResponse
    {
        $paid = $this->workflow->confirmCash($request->user(), ['orderId' => $order, 'tenderedAmount' => $request->input('tenderedAmount')], AuditContext::fromRequest($request));
        Inertia::flash('success', $paid['alreadyPaid']
            ? "Sudah lunas sebelumnya ({$paid['orderNumber']})."
            : "Pembayaran dikonfirmasi. Nomor antrean {$paid['orderNumber']}, kembalian ".Money::rupiah($paid['change']).'.');

        return back();
    }

    /** QRIS statis outlet: kasir menekan setelah dana terlihat masuk di aplikasi bank/QRIS. */
    public function confirmQris(Request $request, string $order): RedirectResponse|JsonResponse
    {
        $paid = $this->workflow->confirmQris($request->user(), ['orderId' => $order], AuditContext::fromRequest($request));
        if ($request->expectsJson()) {
            // Terminal kasir (dialog QRIS) membaca nomor antrean langsung dari respons.
            return response()->json(['ok' => true, 'orderNumber' => $paid['orderNumber']])->header('Cache-Control', 'no-store');
        }
        Inertia::flash('success', $paid['alreadyPaid'] ? "Sudah lunas sebelumnya ({$paid['orderNumber']})." : "Pembayaran QRIS dikonfirmasi. Nomor antrean {$paid['orderNumber']}.");

        return back();
    }

    /** Open bill rapat: satu pembayaran untuk semua pesanan belum lunas dari satu ruang rapat. */
    public function payMeetingBill(Request $request): RedirectResponse
    {
        $paid = $this->workflow->settleMeetingBill($request->user(), $request->only(['orderIds', 'method', 'tenderedAmount']), AuditContext::fromRequest($request));
        Inertia::flash('success', "Tagihan rapat {$paid['tableNumber']} lunas: {$paid['count']} pesanan, ".Money::rupiah($paid['total'])
            .($paid['change'] === null ? ' (QRIS).' : ', kembalian '.Money::rupiah($paid['change']).'.'));

        return back();
    }

    /** Permintaan di luar menu: kasir mengisi harga (atau tidak tersedia) sebelum pembayaran diterima. */
    public function customRequest(Request $request, string $order): RedirectResponse
    {
        $result = $this->workflow->priceCustomRequest($request->user(), [
            'orderId' => $order,
            'action' => $request->input('action'),
            'price' => $request->input('price'),
        ], AuditContext::fromRequest($request));
        Inertia::flash('success', $result['status'] === 'declined'
            ? 'Permintaan ditandai tidak tersedia. Total sekarang '.Money::rupiah($result['total']).'.'
            : 'Harga permintaan '.Money::rupiah($result['price']).' disimpan. Total sekarang '.Money::rupiah($result['total']).'; pembayaran bisa diterima.');

        return back();
    }

    /** Admin: koreksi pesanan yang uangnya sudah diterima tetapi tercatat belum dibayar/kedaluwarsa. */
    public function correctPayment(Request $request, string $order): RedirectResponse
    {
        $this->workflow->correctPayment($request->user(), ['orderId' => $order, 'method' => $request->input('method'), 'reason' => $request->input('reason')], AuditContext::fromRequest($request));
        Inertia::flash('success', 'Pembayaran dikoreksi menjadi lunas.');

        return back();
    }

    public function cancel(Request $request, string $order): RedirectResponse
    {
        $result = $this->workflow->cancel($request->user(), ['orderId' => $order, 'reason' => $request->input('reason')], AuditContext::fromRequest($request));
        Inertia::flash('success', $result['result'] === 'cancelled' ? 'Pesanan dibatalkan.' : 'Pembatalan diajukan, menunggu persetujuan Manager.');

        return back();
    }

    public function decide(Request $request, string $approval): RedirectResponse
    {
        $result = $this->workflow->decideCancellation($request->user(), [
            'approvalId' => $approval,
            'approve' => $request->input('approve'),
            'note' => $request->input('note'),
        ], AuditContext::fromRequest($request));
        Inertia::flash('success', $result['approved'] ? 'Pembatalan disetujui.' : 'Pembatalan ditolak.');

        return back();
    }

    public function refund(Request $request, string $order): RedirectResponse
    {
        $result = $this->workflow->refundCash($request->user(), ['orderId' => $order], AuditContext::fromRequest($request));
        Inertia::flash('success', 'Refund tunai '.Money::rupiah($result['amount']).' tercatat.');

        return back();
    }

    public function status(Request $request, string $order): RedirectResponse
    {
        $this->workflow->updateStatus($request->user(), ['orderId' => $order, 'from' => $request->input('from'), 'to' => $request->input('to')], AuditContext::fromRequest($request));

        return back();
    }
}
