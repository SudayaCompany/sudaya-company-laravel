<?php

namespace App\Http\Controllers\Pos;

use App\Exceptions\AccessException;
use App\Services\Audit\AuditContext;
use App\Services\Cash\CashSessions;
use App\Services\Catalog\MenuImages;
use App\Services\Catalog\Storefront;
use App\Services\Orders\Apiqris;
use App\Services\Orders\OrderEngine;
use App\Services\Orders\OrderWorkflow;
use App\Services\Orders\Qris;
use App\Services\Outlets\OutletSettings;
use App\Support\Access\AccessScope;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Terminal kasir. Harga di layar perkiraan; harga sah dihitung order engine. */
class PosController
{
    public function __construct(private OrderEngine $orders, private OrderWorkflow $workflow, private Apiqris $apiqris) {}

    public function index(Request $request, Storefront $storefront): Response
    {
        [$outlets, $outlet] = PosOutlet::resolve($this->orders, $request, 'order.create');
        // Data langsung dari DB (tanpa cache) agar status sold out selalu terbaru.
        $menu = $storefront->load($outlet['code']);

        return Inertia::render('pos/index', [
            'outlet' => ['id' => $outlet['id'], 'name' => $outlet['name']],
            'outlets' => array_map(fn ($o) => ['id' => $o['id'], 'name' => $o['name']], $outlets),
            'categories' => $menu['categories'] ?? [],
            'products' => $menu['products'] ?? [],
            'canConfirmCash' => $request->user()->can('payment.confirm_cash', AccessScope::outlet($outlet['id'])),
            'cashSessionOpen' => CashSessions::hasOpen($outlet['id']),
            'storeOpen' => OutletSettings::isOpen($outlet['id']),
            'qrisEnabled' => DB::table('outlets')->where('id', $outlet['id'])->whereNotNull('qris_image_path')->exists(),
        ]);
    }

    /** Buka/tutup toko: saat tutup, menu QR tidak bisa dibuka dan pesanan pelanggan ditolak. */
    public function setOpen(Request $request, OutletSettings $settings): RedirectResponse
    {
        $result = $settings->setOpen($request->user(), $request->input('outletId'), $request->input('isOpen'), AuditContext::fromRequest($request));
        Inertia::flash('success', $result['isOpen'] ? 'Toko dibuka. Pelanggan bisa memesan lewat QR.' : 'Toko ditutup. Pesanan lewat QR dihentikan.');

        return back();
    }

    /**
     * Membuat order POS, lalu (opsional) langsung membayar tunai. Bila pembayaran
     * gagal, order tetap tersimpan sebagai belum dibayar dan kasir diberi tahu.
     *
     * Terminal POS memanggil endpoint ini sebagai JSON: hasilnya (nomor antrean,
     * kembalian) langsung di respons, tidak lewat flash sesi yang bisa terambil oleh
     * reload tab lain di sesi yang sama (mis. KDS di tablet kasir).
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $outletId = $request->input('outletId');
        $context = AuditContext::fromRequest($request);
        $created = $this->orders->create('pos', ['id' => is_string($outletId) ? $outletId : ''], $request->user(), $request->input('checkout'), $context);

        $placed = [
            'orderId' => $created['orderId'],
            'reference' => $created['reference'],
            'total' => $created['total'],
            'replayed' => $created['replayed'],
            'orderNumber' => null,
            'change' => null,
            'warning' => null,
            'qris' => null,
        ];
        $tendered = $request->input('tenderedAmount');
        if ($tendered !== null && $request->user()->can('payment.confirm_cash', AccessScope::outlet($outletId))) {
            if (is_numeric($tendered) && (int) $tendered < $created['total']) {
                // Harga berubah sejak ditampilkan: order disimpan, belum dibayar.
                $placed['warning'] = 'Total terbaru '.Money::rupiah($created['total']).' melebihi uang diterima. Pesanan disimpan sebagai belum dibayar.';
            } else {
                try {
                    $paid = $this->workflow->confirmCash($request->user(), ['orderId' => $created['orderId'], 'tenderedAmount' => $tendered], $context);
                    $placed['orderNumber'] = $paid['orderNumber'];
                    $placed['change'] = $paid['change'];
                } catch (AccessException $error) {
                    // Order sudah tersimpan; pembayaran gagal (mis. sesi kas belum dibuka).
                    $placed['warning'] = "Pesanan disimpan sebagai belum dibayar: {$error->getMessage()}";
                }
            }
        }
        // QRIS di kasir: tampilkan QR bernominal ke pelanggan; kasir konfirmasi setelah dana masuk.
        if ($request->input('checkout.paymentMethod') === 'qris') {
            $placed['qris'] = $this->qris($created['orderId'], $created['total']);
        }
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, ...$placed], $created['replayed'] ? 200 : 201)->header('Cache-Control', 'no-store');
        }
        Inertia::flash('placed', $placed);

        return back();
    }

    /** @return array{payload: ?string, imageUrl: ?string, amount: ?int}|null */
    private function qris(string $orderId, int $total): ?array
    {
        $row = DB::selectOne(
            "select o.qris_image_path, o.qris_payload from orders r join outlets o on o.id = r.outlet_id where r.id = ? and r.payment_status <> 'paid'",
            [$orderId],
        );
        if ($row === null || $row->qris_image_path === null) {
            return null;
        }

        $invoice = $this->apiqris->invoice($orderId);

        return [
            'payload' => $invoice['qris'] ?? ($row->qris_payload !== null && $total > 0 ? Qris::withAmount($row->qris_payload, $total) : null),
            'imageUrl' => MenuImages::url($row->qris_image_path),
            // APIQris: pelanggan membayar total + kode unik; lunas terdeteksi otomatis.
            'amount' => $invoice['amount'] ?? null,
        ];
    }
}
