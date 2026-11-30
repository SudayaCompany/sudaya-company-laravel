<?php

namespace App\Services\Orders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * QRIS dinamis + deteksi lunas otomatis lewat APIQris (https://apiqris.com/dokumentasi). Dana tetap
 * masuk ke QRIS merchant; APIQris membuat QR bernominal + kode unik dan mengirim webhook saat lunas.
 * Tanpa API key, atau bila APIQris gagal dihubungi, aplikasi memakai QRIS statis + konfirmasi kasir.
 */
final class Apiqris
{
    /** Batas APIQris: nominal minimal Rp1.000, masa berlaku 5–1440 menit. */
    private const MIN_AMOUNT = 1000;

    public static function enabled(): bool
    {
        return filled(config('services.apiqris.key'));
    }

    /**
     * Tagihan QRIS untuk pesanan QRIS yang menunggu dibayar. Disimpan di baris payments (provider_*):
     * dipakai ulang selama nominal sama dan belum kedaluwarsa; total berubah (harga permintaan di luar
     * menu) → tagihan baru dengan order_id baru.
     *
     * @return array{qris: string, amount: int, expiresAt: string}|null null = pakai QRIS statis
     */
    public function invoice(string $orderId): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        $row = DB::selectOne(
            "select o.id, o.total, o.expires_at, p.id as payment_id, p.provider, p.provider_payload, p.expires_at as invoice_expires_at
             from orders o join payments p on p.order_id = o.id and p.status = 'pending' and p.method = 'qris'
             where o.id = ? and o.payment_status = 'pending' order by p.created_at limit 1",
            [$orderId],
        );
        $total = (int) ($row->total ?? 0);
        if ($row === null || $total < self::MIN_AMOUNT) {
            return null;
        }
        $stored = $row->provider === 'apiqris' ? json_decode((string) $row->provider_payload, true) : null;
        if (is_array($stored) && ($stored['amount'] ?? null) === $total && strtotime((string) $row->invoice_expires_at) > time() + 60) {
            return self::view($stored);
        }

        try {
            $minutes = $row->expires_at === null ? 1440 : max(5, min(1440, (int) ceil((strtotime($row->expires_at) - time()) / 60)));
            $response = Http::withToken((string) config('services.apiqris.key'))->acceptJson()->timeout(8)
                ->post(rtrim((string) config('services.apiqris.base_url'), '/').'/invoices', [
                    'amount' => $total,
                    // Total ikut di order_id: tagihan lama (nominal lama) tidak dipakai ulang oleh APIQris.
                    'order_id' => "{$row->id}-{$total}",
                    'expired_minutes' => $minutes,
                    'callback_url' => url('/webhooks/apiqris'),
                ]);
            $data = $response->json();
            if (! $response->successful() || ! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['qris_string'] ?? null)
                || ($data['amount'] ?? null) !== $total || ! is_int($data['total_amount'] ?? null) || ! is_string($data['expires_at'] ?? null)) {
                Log::warning('apiqris_invoice_rejected', ['order' => $row->id, 'status' => $response->status(), 'error' => $data['error']['code'] ?? null]);

                return null;
            }
        } catch (Throwable $error) {
            Log::warning('apiqris_invoice_failed', ['order' => $row->id, 'exception' => $error::class]);

            return null;
        }

        $invoice = ['id' => $data['id'], 'amount' => $total, 'uniqueCode' => (int) ($data['unique_code'] ?? 0), 'totalAmount' => $data['total_amount'], 'qris' => $data['qris_string'], 'expiresAt' => $data['expires_at']];
        DB::table('payments')->where('id', $row->payment_id)->where('status', 'pending')->update([
            'provider' => 'apiqris',
            'provider_reference' => $invoice['id'],
            'provider_payload' => json_encode($invoice),
            'expires_at' => $invoice['expiresAt'],
            'updated_at' => DB::raw('now()'),
        ]);

        return self::view($invoice);
    }

    /** Tanda tangan webhook: HMAC-SHA256(secret, "t.body") = v1, umur maksimal 5 menit. */
    public static function verify(?string $header, string $body, ?int $now = null): bool
    {
        $secret = (string) config('services.apiqris.webhook_secret');
        if ($secret === '' || $header === null) {
            return false;
        }
        parse_str(str_replace(',', '&', $header), $sig);
        $t = $sig['t'] ?? null;
        $v1 = $sig['v1'] ?? null;
        if (! is_string($t) || ! ctype_digit($t) || ! is_string($v1) || abs(($now ?? time()) - (int) $t) > 300) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', "{$t}.{$body}", $secret), strtolower($v1));
    }

    /** @return array{qris: string, amount: int, expiresAt: string} amount = yang dibayar pelanggan (termasuk kode unik) */
    private static function view(array $invoice): array
    {
        return ['qris' => $invoice['qris'], 'amount' => $invoice['totalAmount'], 'expiresAt' => $invoice['expiresAt']];
    }
}
