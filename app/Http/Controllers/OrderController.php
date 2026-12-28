<?php

namespace App\Http\Controllers;

use App\Services\Catalog\Storefront;
use App\Services\Outlets\OutletInput;
use App\Services\Outlets\OutletSettings;
use App\Services\Security\ClientIp;
use App\Services\Security\RateLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Menu customer. Publik: guest boleh melihat menu tanpa login (PRD §32). */
class OrderController
{
    /** Hitung ulang keranjang per IP per menit (dipanggil tiap isi keranjang berubah). */
    private const QUOTE_LIMIT_PER_MINUTE = 300;

    /** Cadangan bila IP tepercaya tidak diketahui (tanpa proxy tepercaya): per outlet. */
    private const QUOTE_UNKNOWN_IP_PER_OUTLET = 300;

    public function show(Request $request, Storefront $storefront): Response
    {
        // QR meja: /order?outlet=SDY01&table=T03 (PRD §110).
        $rawTable = $request->query('table');
        // Pola dan bentuk baku sama dengan daftar meja admin (nama boleh berspasi, mis. MEJA BPH).
        $table = is_string($rawTable) ? OutletInput::tableName($rawTable) : null;
        $table = $table !== null && preg_match(OutletInput::TABLE_PATTERN, $table) === 1 ? $table : null;
        $outletCode = is_string($request->query('outlet')) ? $request->query('outlet') : $storefront->defaultOutletCode();

        if ($outletCode === null) {
            return Inertia::render('order/index', ['notice' => 'scan']);
        }
        $menu = $storefront->cached($outletCode);
        if ($menu === null) {
            return Inertia::render('order/index', ['notice' => 'not_found']);
        }
        if (! OutletSettings::isOpen($menu['outlet']['id'])) {
            return Inertia::render('order/index', ['notice' => 'closed', 'outletName' => $menu['outlet']['name']]);
        }
        // QR meja hanya sah untuk meja terdaftar dan aktif (EXT-026). Pemeriksaan ulang ada di checkout.
        if ($rawTable !== null && ($table === null || ! OutletSettings::isActiveTable($menu['outlet']['id'], $table))) {
            return Inertia::render('order/index', ['notice' => 'table_unknown', 'outletName' => $menu['outlet']['name']]);
        }

        // Channel dicatat untuk laporan: QR meja, QR kasir (?src=qr), atau web.
        $channel = $table !== null ? 'qr_table' : ($request->query('src') === 'qr' ? 'qr_counter' : 'website');

        return Inertia::render('order/index', [
            'storefront' => $menu,
            'table' => $table,
            'channel' => $channel,
            'meeting' => $table !== null && OutletSettings::isMeetingTable($menu['outlet']['id'], $table),
        ]);
    }

    /**
     * Kiosk publik di outlet: /kiosk?outlet=SDY01. Tidak ada tautan ke area staf
     * atau admin dan tidak menyimpan token order (perangkat dipakai bersama).
     */
    public function kiosk(Request $request, Storefront $storefront): Response
    {
        $outletCode = is_string($request->query('outlet')) ? $request->query('outlet') : $storefront->defaultOutletCode();
        $menu = $outletCode === null ? null : $storefront->cached($outletCode);
        if ($menu !== null && ! OutletSettings::isOpen($menu['outlet']['id'])) {
            return Inertia::render('kiosk/index', ['notice' => 'closed']);
        }

        return Inertia::render('kiosk/index', $menu === null
            ? ['notice' => $outletCode === null ? 'unconfigured' : 'not_found']
            : ['storefront' => $menu]);
    }

    /**
     * Harga keranjang dihitung di server dari data terbaru di DB (bukan cache),
     * supaya harga, sold out, dan stok selalu akurat.
     */
    public function quote(Request $request, Storefront $storefront, RateLimits $limits): JsonResponse
    {
        $input = Storefront::quoteInput($request->json()->all());
        if ($input === null) {
            return response()->json(['ok' => false, 'error' => 'Data keranjang tidak valid.']);
        }

        $ip = ClientIp::trusted($request);
        $rules = $ip !== null
            ? [['key' => "quote:ip:{$ip}", 'limit' => self::QUOTE_LIMIT_PER_MINUTE, 'windowSeconds' => 60]]
            : [['key' => 'quote:outlet:'.strtoupper(trim($input['outlet'])), 'limit' => self::QUOTE_UNKNOWN_IP_PER_OUTLET, 'windowSeconds' => 60]];
        if (! $limits->consume($rules)['ok']) {
            return response()->json(['ok' => false, 'error' => 'Terlalu banyak permintaan. Coba lagi sebentar lagi.'], 429);
        }

        $menu = $storefront->load($input['outlet'], withStock: true);
        if ($menu === null) {
            return response()->json(['ok' => false, 'error' => 'Outlet tidak ditemukan.']);
        }

        return response()->json(Storefront::quote($menu, $input['lines']));
    }
}
