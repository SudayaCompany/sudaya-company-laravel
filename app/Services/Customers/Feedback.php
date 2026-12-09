<?php

namespace App\Services\Customers;

use App\Exceptions\AccessException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ulasan pelanggan dari dua pintu: halaman status pesanan (orders.feedback_*) dan QR ulasan
 * outlet (outlet_feedback, tanpa pesanan). Admin melihat keduanya dalam satu daftar.
 */
final class Feedback
{
    private const OUTLET_CODE = '/^[A-Za-z0-9_-]{1,32}$/';

    /**
     * Validasi bintang + komentar, dipakai kedua pintu.
     *
     * @return array{rating: int, comment: string|null}
     */
    public static function input(mixed $rating, mixed $comment): array
    {
        $rating = filter_var($rating, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        $comment = is_string($comment) ? trim($comment) : '';
        if ($rating === false) {
            throw new AccessException('invalid', 'Pilih bintang 1 sampai 5.');
        }
        if (! mb_check_encoding($comment, 'UTF-8') || mb_strlen($comment) > 500) {
            throw new AccessException('invalid', 'Komentar maksimal 500 karakter.');
        }

        return ['rating' => $rating, 'comment' => $comment === '' ? null : $comment];
    }

    /** Outlet aktif dari kode QR; null bila kode tidak dikenal. */
    public function outlet(mixed $code): ?object
    {
        if (! is_string($code) || preg_match(self::OUTLET_CODE, $code) !== 1) {
            return null;
        }

        return DB::table('outlets')->where('code', strtoupper($code))->where('is_active', true)->first(['id', 'company_id', 'code', 'name']);
    }

    /** Ulasan dari QR ulasan outlet (publik, tanpa login). */
    public function submit(mixed $outletCode, mixed $rating, mixed $comment, mixed $name): void
    {
        $outlet = $this->outlet($outletCode) ?? throw AccessException::notFound();
        $input = self::input($rating, $comment);
        $name = is_string($name) ? trim($name) : '';
        if (! mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 80) {
            throw new AccessException('invalid', 'Nama maksimal 80 karakter.');
        }
        DB::table('outlet_feedback')->insert([
            'company_id' => $outlet->company_id,
            'outlet_id' => $outlet->id,
            'rating' => $input['rating'],
            'comment' => $input['comment'],
            'customer_name' => $name === '' ? null : $name,
        ]);
    }

    /**
     * Ringkasan rating yang aman ditampilkan di halaman publik.
     *
     * @return array{count: int, average: float|null}
     */
    public function publicSummary(string $outletId): array
    {
        $ratings = DB::table('orders')
            ->where('outlet_id', $outletId)
            ->whereNotNull('feedback_rating')
            ->select('feedback_rating as rating')
            ->unionAll(DB::table('outlet_feedback')->where('outlet_id', $outletId)->select('rating'));
        $summary = DB::query()->fromSub($ratings, 'feedback')
            ->selectRaw('count(*) as count, avg(rating) as average')
            ->first();

        return [
            'count' => (int) $summary->count,
            'average' => $summary->average === null ? null : round((float) $summary->average, 1),
        ];
    }

    /** Rata-rata + sebaran bintang semua ulasan outlet, dan 100 ulasan terbaru dari kedua pintu. */
    public function list(User $actor, array $outlet): array
    {
        $all = fn () => DB::query()->fromSub(
            DB::table('orders')->where('company_id', $actor->company_id)->where('outlet_id', $outlet['id'])->whereNotNull('feedback_rating')
                ->selectRaw("id, order_number, customer_name, feedback_rating as rating, feedback_comment as comment, feedback_at as at, 'order' as source")
                ->unionAll(DB::table('outlet_feedback')->where('company_id', $actor->company_id)->where('outlet_id', $outlet['id'])
                    ->selectRaw("id, null as order_number, customer_name, rating, comment, created_at as at, 'qr' as source")),
            'f',
        );
        $stars = $all()->selectRaw('rating, count(*) as n')->groupBy('rating')->pluck('n', 'rating');
        $count = (int) $stars->sum();

        return [
            'count' => $count,
            'average' => $count === 0 ? null : round($stars->map(fn ($n, $r) => $n * $r)->sum() / $count, 1),
            'stars' => array_map(fn ($r) => (int) ($stars[$r] ?? 0), [1, 2, 3, 4, 5]),
            'recent' => $all()->orderByDesc('at')->limit(100)->get()->map(fn ($r) => [
                'id' => $r->id,
                'orderNumber' => $r->order_number,
                'name' => $r->customer_name ?? 'Tanpa nama',
                'rating' => (int) $r->rating,
                'comment' => $r->comment,
                'source' => $r->source,
                'at' => date(DATE_ATOM, strtotime($r->at)),
            ])->all(),
        ];
    }
}
