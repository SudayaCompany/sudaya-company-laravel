<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Versi sinyal per topik, dicek browser tiap beberapa detik (pengganti Supabase Realtime).
 * Tidak berisi data: bila versi berubah, halaman memuat ulang props lewat route berizin.
 * Topik guest diturunkan dari hash token order, jadi tidak bisa ditebak.
 */
class SignalController
{
    private const TOPIC = '/^(outlet-orders:[0-9a-f-]{36}|order:[0-9a-f]{40})$/';

    public function __invoke(Request $request): JsonResponse
    {
        $topic = $request->query('topic');
        if (! is_string($topic) || preg_match(self::TOPIC, $topic) !== 1) {
            return response()->json(['error' => 'topic'], 422);
        }
        $version = (int) DB::table('realtime_signals')->where('topic', $topic)->value('version');

        return response()->json(['version' => $version])->header('Cache-Control', 'no-store');
    }
}
