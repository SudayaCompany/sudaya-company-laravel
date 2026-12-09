<?php

namespace App\Http\Controllers;

use App\Services\Catalog\Storefront;
use App\Services\Customers\Feedback;
use App\Services\Site\SiteContent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman depan Sudaya Coffee (publik). Data outlet dan konten situs (tentang, program, pelatihan,
 * sedekah, kontak) dimuat sebagai deferred prop: halaman tampil seketika, dan bila database tidak
 * terjangkau halaman tetap tampil.
 */
class HomeController
{
    public function __invoke(Request $request, Storefront $storefront, Feedback $feedback): Response
    {
        $outlet = $request->query('outlet');
        $code = is_string($outlet) ? strtoupper($outlet) : null;

        return Inertia::render('home', [
            'cafe' => Inertia::defer(fn () => $this->cafe($storefront, $feedback, $code), rescue: true),
            // Database tidak terjangkau: konten bawaan tetap tampil (tanpa kontak).
            'site' => Inertia::defer(fn () => SiteContent::forPublic(rescue(fn () => $this->brandId($storefront, $code), null, false)), rescue: true),
        ]);
    }

    /** Brand outlet yang dibuka (atau outlet default); tanpa outlet aktif, brand pertama. */
    private function brandId(Storefront $storefront, ?string $code): ?string
    {
        $code ??= $storefront->defaultOutletCode();
        $menu = $code === null ? null : $storefront->cached($code);

        return $menu['brand']['id'] ?? DB::table('brands')->orderBy('created_at')->value('id');
    }

    /** Data asli dari menu outlet `?outlet=`, atau outlet aktif tunggal (sama dengan QR tanpa ?outlet=). */
    private function cafe(Storefront $storefront, Feedback $feedback, ?string $code): ?array
    {
        $code ??= $storefront->defaultOutletCode();
        $menu = $code === null ? null : $storefront->cached($code);
        if ($menu === null) {
            return null;
        }
        // Halaman depan hanya menampilkan bestseller; menu lengkap tetap ada di halaman pesan.
        $featured = collect($menu['products'])
            ->filter(fn ($p) => $p['isAvailable'] && ($p['isBestseller'] ?? false))
            ->map(fn ($p) => [
                'id' => $p['id'],
                'name' => $p['name'],
                'imageUrl' => $p['imageUrl'],
            ])
            ->values()
            ->all();
        $location = DB::table('outlets')
            ->where('code', $menu['outlet']['code'])
            ->first(['address', 'latitude', 'longitude']);

        return [
            'outlet' => [
                'code' => $menu['outlet']['code'],
                'name' => $menu['outlet']['name'],
                'address' => $location?->address,
                'latitude' => $location?->latitude === null ? null : (float) $location->latitude,
                'longitude' => $location?->longitude === null ? null : (float) $location->longitude,
            ],
            'featured' => $featured,
            'feedback' => $feedback->publicSummary($menu['outlet']['id']),
        ];
    }
}
