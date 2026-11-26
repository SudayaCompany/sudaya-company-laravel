<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Link undangan dan reset password sekali pakai. Database hanya menyimpan hash token,
 * jadi isi tabel yang bocor tidak bisa dipakai untuk masuk.
 */
final class AuthLinks
{
    /** Sama dengan masa berlaku link Supabase Auth sebelumnya. */
    public const TTL_SECONDS = 24 * 60 * 60;

    /** Dari APP_URL, bukan header Host, supaya link tidak bisa diarahkan ke domain lain. */
    public static function confirmUrl(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/auth/confirm?'.http_build_query([
            'token' => $token,
            'next' => '/auth/set-password',
        ]);
    }

    /** Membuat link baru; link lama yang belum dipakai untuk user dan jenis ini dibatalkan. */
    public function create(string $userId, string $type): string
    {
        $token = Str::random(48);
        DB::transaction(function () use ($userId, $type, $token) {
            DB::table('auth_links')->where('user_id', $userId)->where('type', $type)->whereNull('used_at')->delete();
            DB::table('auth_links')->insert([
                'token_hash' => self::hash($token),
                'user_id' => $userId,
                'type' => $type,
                'expires_at' => now()->addSeconds(self::TTL_SECONDS),
            ]);
        });

        return $token;
    }

    /** Cek tanpa memakai token: dipanggil saat GET, yang juga dibuka bot preview WhatsApp/Telegram. */
    public function usable(string $token): bool
    {
        return DB::table('auth_links')->where('token_hash', self::hash($token))
            ->whereNull('used_at')->where('expires_at', '>', now())->exists();
    }

    /** Menandai link terpakai secara atomik. Null bila tidak ada, kedaluwarsa, atau sudah dipakai. */
    public function consume(string $token): ?string
    {
        $row = DB::selectOne(
            'update auth_links set used_at = now()
             where token_hash = ? and used_at is null and expires_at > now()
             returning user_id',
            [self::hash($token)],
        );

        return $row?->user_id;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
