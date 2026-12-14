<?php

namespace Tests\E2E;

use App\Services\Audit\AuditContext;
use App\Services\Cash\CashSessions;
use App\Services\Catalog\CatalogAdmin;
use App\Services\Catalog\MenuImageStorage;
use App\Services\Orders\CheckoutLimits;
use GuzzleHttp\Cookie\SetCookie;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Tests\Live\LiveContext;
use Tests\Unit\QrisTest;

/**
 * Pesanan meja kantor lewat HTTP sungguhan: admin mengunggah QRIS (biaya antar dihapus 11 November
 * 2026) → pelanggan pesan dari QR meja (nama, lantai, bagian, catatan, request di luar menu):
 * QRIS dikonfirmasi kasir; antar ke meja + tunai langsung masuk Pesanan masuk kasir dan kasir
 * menerima uang di meja (bayar saat diantar). Sejak 12 November 2026 barista hanya absen.
 */
class DeskFlowTest extends ServerTestCase
{
    protected function fixtures(LiveContext $ctx): array
    {
        $this->app->instance(MenuImageStorage::class, new class implements MenuImageStorage
        {
            public function upload(string $path, string $bytes, string $contentType): void {}

            public function remove(array $paths): void {}
        });
        $A = $ctx->createCompany('e2edesk');
        $users = [
            'admin' => $ctx->createUser($A, [['role' => 'super_admin']], true, 'E2E Admin Meja'),
            'cashier' => $ctx->createUser($A, [['role' => 'cashier', 'outlet' => 'outlet']], true, 'E2E Kasir Meja'),
            'barista' => $ctx->createUser($A, [['role' => 'barista', 'outlet' => 'outlet']], true, 'E2E Barista Meja'),
        ];
        $admin = $ctx->load($users['admin']['id']);
        $audit = new AuditContext('127.0.0.1', 'phpunit');
        $catalog = app(CatalogAdmin::class);
        $cat = $catalog->createCategory($admin, $A['brandId'], ['name' => 'Coffee'], $audit)['id'];
        $latte = $catalog->createProduct($admin, $A['brandId'], ['name' => 'Latte Kantor', 'categoryId' => $cat, 'basePrice' => '24000', 'isActive' => true, 'modifierGroupIds' => []], null, $audit)['id'];
        DB::table('outlet_tables')->insert(['company_id' => $A['id'], 'outlet_id' => $A['outletId'], 'number' => 'L2-07']);
        // Laci kas outlet terbuka: uang tunai yang diterima barista dicatat di sini.
        app(CashSessions::class)->open($ctx->load($users['cashier']['id']), ['outletId' => $A['outletId'], 'openingAmount' => 100_000], $audit);

        return ['A' => $A, ...$users, 'latte' => $latte];
    }

    private function f(string $key): mixed
    {
        return static::$fixture[$key];
    }

    private function flash(Browser $browser, ResponseInterface $response): array
    {
        $this->assertSame(302, $response->getStatusCode(), (string) $response->getBody());

        return Browser::page($browser->get(Browser::location($response)))['flash'] ?? [];
    }

    /** Kunci rate limit checkout milik run ini, agar dibersihkan. */
    private function trackLimits(Browser $guest): void
    {
        $outlet = $this->f('A')['outletCode'];
        foreach (["checkout:outlet:{$outlet}", "checkout-replay:outlet:{$outlet}"] as $key) {
            $this->ctx()->trackRateLimitKey($key);
        }
        $device = $guest->jar->getCookieByName(CheckoutLimits::DEVICE_COOKIE);
        if ($device instanceof SetCookie) {
            $id = CookieValuePrefix::remove(Crypt::decryptString(urldecode($device->getValue())));
            $this->ctx()->trackRateLimitKey("checkout:device:{$id}");
            $this->ctx()->trackRateLimitKey("checkout-replay:device:{$id}");
        }
    }

    private function checkout(Browser $guest, array $overrides): array
    {
        $response = $guest->json('/order/checkout', ['outlet' => $this->f('A')['outletCode'], 'channel' => 'qr_table', 'checkout' => [
            'idempotencyKey' => (string) Str::uuid(), 'type' => 'dine_in', 'tableNumber' => 'L2-07', 'customerName' => 'Sari',
            'customerPhone' => '081298765432', 'floor' => '2', 'area' => 'HRD', 'department' => 'Fundraising', 'paymentMethod' => 'qris',
            'customRequest' => 'Teh tarik 1 gelas',
            'lines' => [['productId' => $this->f('latte'), 'modifierIds' => [], 'quantity' => 2, 'notes' => 'Less sugar, Less ice']],
            ...$overrides,
        ]]);
        $this->trackLimits($guest);
        $body = json_decode((string) $response->getBody(), true) ?? [];
        $this->assertSame([true, 48_000], [$body['ok'] ?? null, $body['total'] ?? null], (string) $response->getBody());

        return $body;
    }

    public function test_admin_unggah_qris_tanpa_biaya_antar(): void
    {
        $outletId = $this->f('A')['outletId'];
        $admin = $this->login($this->f('admin'));
        $page = Browser::page($admin->get("/admin/outlets/{$outletId}"));
        $this->assertNull($page['props']['outlet']['qrisImageUrl']);
        $this->assertArrayNotHasKey('deliveryFee', $page['props']['outlet']);

        // Payload persis seperti browser (FormData: boolean menjadi "0").
        $png = "\x89PNG\r\n\x1a\n".str_repeat('q', 256);
        $flash = $this->flash($admin, $admin->multipart("/admin/outlets/{$outletId}/ordering", ['removeQris' => '0', 'qrisPayload' => QrisTest::staticQris()], ['qris' => ['name' => 'qris.png', 'bytes' => $png, 'type' => 'image/png']]));
        $this->assertSame('QRIS outlet disimpan; nominal pesanan terisi otomatis saat pelanggan scan.', $flash['success'] ?? null);
        $this->assertNotNull(Browser::page($admin->get("/admin/outlets/{$outletId}"))['props']['outlet']['qrisImageUrl']);
        $this->assertSame(403, $this->login($this->f('cashier'))->get("/admin/outlets/{$outletId}")->getStatusCode());
    }

    public function test_kasir_terima_qris_di_kasir(): void
    {
        $cashier = $this->login($this->f('cashier'));
        $this->assertTrue(Browser::page($cashier->get('/pos'))['props']['qrisEnabled']);
        $created = $cashier->json('/pos/orders', ['outletId' => $this->f('A')['outletId'], 'checkout' => [
            'idempotencyKey' => (string) Str::uuid(), 'type' => 'takeaway', 'paymentMethod' => 'qris',
            'lines' => [['productId' => $this->f('latte'), 'modifierIds' => [], 'quantity' => 1]],
        ], 'tenderedAmount' => null]);
        $body = json_decode((string) $created->getBody(), true);
        $this->assertSame([201, null], [$created->getStatusCode(), $body['orderNumber']], (string) $created->getBody());
        // QR bernominal untuk ditunjukkan ke pelanggan (tag 54 = 24000).
        $this->assertStringContainsString('540524000', $body['qris']['payload']);

        $paid = $cashier->json("/pos/orders/{$body['orderId']}/confirm-qris", []);
        $result = json_decode((string) $paid->getBody(), true);
        $this->assertTrue($result['ok'], (string) $paid->getBody());
        $this->assertNotNull($result['orderNumber']);
        $payment = DB::table('payments')->where('order_id', $body['orderId'])->where('status', 'paid')->first();
        // QRIS tidak masuk laci kas.
        $this->assertSame(['qris', null], [$payment->method, $payment->cash_session_id]);
    }

    public function test_pesan_qris_dari_meja_dikonfirmasi_barista(): void
    {
        $guest = $this->browser();
        $menu = Browser::page($guest->get("/order?outlet={$this->f('A')['outletCode']}&table=L2-07"));
        $this->assertTrue($menu['props']['storefront']['outlet']['qrisAvailable']);
        $this->assertArrayNotHasKey('deliveryFee', $menu['props']['storefront']['outlet']);

        $body = $this->checkout($guest, []);
        $status = Browser::page($guest->get("/order/status/{$body['orderId']}"))['props']['order'];
        $this->assertSame(['qris', false, 'Lantai 2 · HRD', 48_000, 'pending_payment'], [$status['paymentMethod'], $status['payOnDelivery'], $status['locationNote'], $status['total'], $status['status']]);
        // Permintaan di luar menu (keputusan owner 17 November 2026): baris tanpa harga; QRIS belum
        // tampil sampai kasir mengisi harganya (total final dulu, baru bayar).
        $this->assertSame(['text' => 'Teh tarik 1 gelas', 'status' => 'pending', 'price' => null], $status['customRequest']);
        $this->assertNull($status['qrisImageUrl']);
        $this->assertNull(Browser::page($guest->get("/order/status/{$body['orderId']}/invoice"))['props']['order'], 'invoice belum ada sebelum lunas');
        $this->assertSame([null, 'Teh tarik 1 gelas'], array_values((array) DB::table('orders')->where('id', $body['orderId'])->first(['notes', 'custom_request'])));

        $barista = $this->login($this->f('cashier'));
        $detail = Browser::page($barista->get("/pos/orders/{$body['orderId']}"))['props'];
        $this->assertSame('pending', $detail['order']['customRequest']['status']);
        $blocked = $this->flash($barista, $barista->post("/pos/orders/{$body['orderId']}/confirm-qris"));
        $this->assertStringContainsString('Isi dulu harga permintaan', $blocked['error'] ?? '');
        // Akun barista (absen saja) tidak bisa mengisi harga.
        $this->assertSame(403, $this->login($this->f('barista'))->post("/pos/orders/{$body['orderId']}/custom-request", ['action' => 'price', 'price' => 12_000])->getStatusCode());
        $barista->get("/pos/orders/{$body['orderId']}");
        $priced = $this->flash($barista, $barista->post("/pos/orders/{$body['orderId']}/custom-request", ['action' => 'price', 'price' => '12000']));
        $this->assertSame('Harga permintaan Rp 12.000 disimpan. Total sekarang Rp 60.000; pembayaran bisa diterima.', $priced['success'] ?? null);
        $status = Browser::page($guest->get("/order/status/{$body['orderId']}"))['props']['order'];
        $this->assertSame([60_000, 'priced', 12_000], [$status['total'], $status['customRequest']['status'], $status['customRequest']['price']]);
        $this->assertNotNull($status['qrisImageUrl'], 'QRIS tampil setelah total final');

        // Kasir menandai QRIS diterima setelah cek dana (total final).
        $barista->get("/pos/orders/{$body['orderId']}");
        $flash = $this->flash($barista, $barista->post("/pos/orders/{$body['orderId']}/confirm-qris"));
        $this->assertStringStartsWith('Pembayaran QRIS dikonfirmasi. Nomor antrean', $flash['success'] ?? '');
        $this->assertSame(60_000, (int) DB::table('payments')->where('order_id', $body['orderId'])->where('status', 'paid')->value('amount'));

        $kds = Browser::page($barista->get('/kds'));
        $card = collect($kds['props']['orders'])->firstWhere('id', $body['orderId']);
        $this->assertNotNull($card, 'pesanan lunas tampil di layar barista');
        $this->assertSame(['qr_table', 'dine_in', 'L2-07', 'Lantai 2 · HRD', '081298765432', 'paid', false], [$card['channel'], $card['type'], $card['tableNumber'], $card['locationNote'], $card['customerPhone'], $card['paymentStatus'], $card['payOnDelivery']]);
        $this->assertTrue($kds['props']['canTakePayment']);

        $after = Browser::page($guest->get("/order/status/{$body['orderId']}"))['props']['order'];
        $this->assertSame(['queued', null], [$after['status'], $after['qrisImageUrl']]);

        // Invoice digital setelah lunas, hanya dari perangkat pemesan.
        $invoice = Browser::page($guest->get("/order/status/{$body['orderId']}/invoice"));
        $this->assertSame('order/invoice', $invoice['component']);
        $this->assertSame([60_000, 'qris', 'L2-07'], [$invoice['props']['order']['total'], $invoice['props']['order']['paymentMethod'], $invoice['props']['order']['tableNumber']]);
        $this->assertNotNull($invoice['props']['order']['paidAt']);
        $this->assertNull(Browser::page($this->browser()->get("/order/status/{$body['orderId']}/invoice"))['props']['order'], 'perangkat lain tidak bisa membuka invoice');
    }

    public function test_antar_ke_meja_tunai_dibayar_ke_kasir_saat_diantar(): void
    {
        $guest = $this->browser();
        $guest->get("/order?outlet={$this->f('A')['outletCode']}&table=L2-07");
        $body = $this->checkout($guest, ['paymentMethod' => 'cash', 'customRequest' => null]);

        $status = Browser::page($guest->get("/order/status/{$body['orderId']}"))['props']['order'];
        $this->assertSame(['queued', 'pending', true], [$status['status'], $status['paymentStatus'], $status['payOnDelivery']]);
        $this->assertNotNull($status['orderNumber'], 'nomor antrean langsung terbit');

        $barista = $this->login($this->f('cashier'));
        $kds = Browser::page($barista->get('/kds'));
        $card = collect($kds['props']['orders'])->firstWhere('id', $body['orderId']);
        $this->assertSame(['queued', 'pending', true, 48_000], [$card['status'], $card['paymentStatus'], $card['payOnDelivery'], $card['total']]);

        foreach ([['queued', 'preparing'], ['preparing', 'ready']] as [$from, $to]) {
            $barista->get('/kds');
            $this->flash($barista, $barista->post("/kds/orders/{$body['orderId']}/status", ['from' => $from, 'to' => $to]));
        }
        $barista->get('/kds');
        $blocked = $this->flash($barista, $barista->post("/kds/orders/{$body['orderId']}/status", ['from' => 'ready', 'to' => 'completed']));
        $this->assertStringContainsString('Terima pembayaran dulu', $blocked['error'] ?? '');

        // Detail pesanan untuk kasir menampilkan form terima tunai; kasir juga yang membuka kas.
        $detail = Browser::page($barista->get("/pos/orders/{$body['orderId']}"));
        $this->assertTrue($detail['props']['flags']['canConfirmCash']);
        $this->assertTrue($detail['props']['flags']['canOpenCash']);
        // Akun barista (absen saja) tidak bisa membuka maupun memproses pesanan.
        $onlyAttendance = $this->login($this->f('barista'));
        $this->assertSame(403, $onlyAttendance->get("/pos/orders/{$body['orderId']}")->getStatusCode());
        $this->assertSame(403, $onlyAttendance->post("/pos/orders/{$body['orderId']}/pay", ['tenderedAmount' => 50_000])->getStatusCode());
        $this->assertTrue($detail['props']['order']['payOnDelivery']);
        $flash = $this->flash($barista, $barista->post("/pos/orders/{$body['orderId']}/pay", ['tenderedAmount' => 50_000]));
        $this->assertNotEmpty($flash['success'] ?? null, json_encode($flash));

        $row = DB::table('orders')->where('id', $body['orderId'])->first(['status', 'payment_status']);
        $this->assertSame(['ready', 'paid'], [$row->status, $row->payment_status]);
        $payment = DB::table('payments')->where('order_id', $body['orderId'])->first(['method', 'status', 'tendered_amount', 'change_amount', 'cash_session_id']);
        $this->assertSame(['cash', 'paid', 50_000, 2_000], [$payment->method, $payment->status, (int) $payment->tendered_amount, (int) $payment->change_amount]);
        $this->assertNotNull($payment->cash_session_id);

        $barista->get('/kds');
        $this->flash($barista, $barista->post("/kds/orders/{$body['orderId']}/status", ['from' => 'ready', 'to' => 'completed']));
        $this->assertSame('completed', DB::table('orders')->where('id', $body['orderId'])->value('status'));
    }

    /** Meja rapat (25 November 2026): langsung diproses, invoice langsung terbit, dibayar setelah rapat. */
    public function test_meja_rapat_invoice_langsung_terbit_dibayar_setelah_rapat(): void
    {
        $A = $this->f('A');
        $admin = $this->login($this->f('admin'));
        $admin->get("/admin/outlets/{$A['outletId']}");
        $this->flash($admin, $admin->post("/admin/outlets/{$A['outletId']}/tables", ['numbers' => 'Ruang Rapat 1', 'isMeeting' => true]));
        $tables = collect(Browser::page($admin->get("/admin/outlets/{$A['outletId']}"))['props']['tables']);
        $this->assertTrue($tables->firstWhere('number', 'RUANG RAPAT 1')['isMeeting']);
        $this->assertFalse($tables->firstWhere('number', 'L2-07')['isMeeting'], 'meja lama tetap personal');

        $guest = $this->browser();
        $this->assertTrue(Browser::page($guest->get("/order?outlet={$A['outletCode']}&table=RUANG%20RAPAT%201"))['props']['meeting']);
        $this->assertFalse(Browser::page($this->browser()->get("/order?outlet={$A['outletCode']}&table=L2-07"))['props']['meeting']);
        // Tanpa lantai/bagian meja: cukup nama ruang rapat.
        $body = $this->checkout($guest, ['tableNumber' => 'RUANG RAPAT 1', 'floor' => null, 'area' => null, 'paymentMethod' => 'cash', 'customRequest' => null]);

        $status = Browser::page($guest->get("/order/status/{$body['orderId']}"))['props']['order'];
        $this->assertSame(['queued', 'pending', true, true], [$status['status'], $status['paymentStatus'], $status['payOnDelivery'], $status['meeting']]);
        $invoice = Browser::page($guest->get("/order/status/{$body['orderId']}/invoice"))['props']['order'];
        $this->assertSame([48_000, 'pending', 'RUANG RAPAT 1', null], [$invoice['total'], $invoice['paymentStatus'], $invoice['tableNumber'], $invoice['paidAt']], 'invoice belum lunas langsung terbit');
        $this->assertNull(Browser::page($this->browser()->get("/order/status/{$body['orderId']}/invoice"))['props']['order'], 'perangkat lain tidak bisa membuka invoice');

        $cashier = $this->login($this->f('cashier'));
        $card = collect(Browser::page($cashier->get('/kds'))['props']['orders'])->firstWhere('id', $body['orderId']);
        $this->assertSame(['pending', true], [$card['paymentStatus'], $card['meeting']]);
        foreach ([['queued', 'preparing'], ['preparing', 'ready']] as [$from, $to]) {
            $cashier->get('/kds');
            $this->flash($cashier, $cashier->post("/kds/orders/{$body['orderId']}/status", ['from' => $from, 'to' => $to]));
        }
        $cashier->get('/kds');
        $blocked = $this->flash($cashier, $cashier->post("/kds/orders/{$body['orderId']}/status", ['from' => 'ready', 'to' => 'completed']));
        $this->assertStringContainsString('Terima pembayaran dulu', $blocked['error'] ?? '', 'tagihan rapat tetap terlacak sampai dibayar');

        $this->assertTrue(Browser::page($cashier->get("/pos/orders/{$body['orderId']}"))['props']['order']['meeting']);
        $this->flash($cashier, $cashier->post("/pos/orders/{$body['orderId']}/pay", ['tenderedAmount' => 50_000]));
        $paid = Browser::page($guest->get("/order/status/{$body['orderId']}/invoice"))['props']['order'];
        $this->assertSame('paid', $paid['paymentStatus']);
        $this->assertNotNull($paid['paidAt']);

        // Admin bisa mengembalikan meja ke personal.
        $tableId = $tables->firstWhere('number', 'RUANG RAPAT 1')['id'];
        $admin->get("/admin/outlets/{$A['outletId']}");
        $this->flash($admin, $admin->post("/admin/outlet-tables/{$tableId}", ['isMeeting' => false], method: 'PATCH'));
        $this->assertFalse((bool) DB::table('outlet_tables')->where('id', $tableId)->value('is_meeting'));
    }

    /** Open bill rapat (13 Desember 2026): semua pesanan satu ruang rapat dilunasi dalam satu pembayaran. */
    public function test_open_bill_rapat_dilunasi_satu_kali_bayar(): void
    {
        $A = $this->f('A');
        DB::table('outlet_tables')->insert(['company_id' => $A['id'], 'outlet_id' => $A['outletId'], 'number' => 'RUANG RAPAT 2', 'is_meeting' => true]);
        $meeting = ['tableNumber' => 'RUANG RAPAT 2', 'floor' => null, 'area' => null, 'paymentMethod' => 'cash', 'customRequest' => null];
        $ids = [
            $this->checkout($this->browser(), $meeting)['orderId'],
            $this->checkout($this->browser(), [...$meeting, 'customerName' => 'Budi'])['orderId'],
        ];

        $cashier = $this->login($this->f('cashier'));
        $bills = fn () => collect(Browser::page($cashier->get('/pos/orders'))['props']['meetingBills'])->firstWhere('tableNumber', 'RUANG RAPAT 2');
        $bill = $bills();
        $this->assertSame([96_000, false], [$bill['total'], $bill['requestPending']]);
        $this->assertEqualsCanonicalizing($ids, array_column($bill['orders'], 'id'));

        // Uang kurang dari total gabungan: ditolak, tidak ada pesanan yang lunas sebagian.
        $short = $this->flash($cashier, $cashier->post('/pos/meeting-bills/pay', ['orderIds' => $ids, 'method' => 'cash', 'tenderedAmount' => 90_000]));
        $this->assertStringContainsString('kurang dari total', $short['error'] ?? '');
        $this->assertSame(2, DB::table('orders')->whereIn('id', $ids)->where('payment_status', 'pending')->count());

        $cashier->get('/pos/orders');
        $paid = $this->flash($cashier, $cashier->post('/pos/meeting-bills/pay', ['orderIds' => $ids, 'method' => 'cash', 'tenderedAmount' => 100_000]));
        $this->assertStringContainsString('2 pesanan', $paid['success'] ?? json_encode($paid));
        $this->assertSame(2, DB::table('orders')->whereIn('id', $ids)->where('payment_status', 'paid')->count());
        $this->assertSame(96_000, (int) DB::table('payments')->whereIn('order_id', $ids)->where('status', 'paid')->where('method', 'cash')->whereNotNull('cash_session_id')->sum('amount'));
        $this->assertNull($bills(), 'tagihan yang sudah lunas hilang dari daftar');

        // Tagihan yang sudah berubah (sudah lunas) tidak bisa dibayar dua kali.
        $again = $this->flash($cashier, $cashier->post('/pos/meeting-bills/pay', ['orderIds' => $ids, 'method' => 'cash', 'tenderedAmount' => 100_000]));
        $this->assertStringContainsString('sudah berubah', $again['error'] ?? '');
    }
}
