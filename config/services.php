<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // APK Android aplikasi staf (Trusted Web Activity), opsional setelah domain production ada.
    // sha256 = sidik jari sertifikat penandatangan APK; pisahkan dengan koma bila lebih dari satu.
    'android' => [
        'package' => env('ANDROID_APP_PACKAGE'),
        'sha256' => env('ANDROID_APP_SHA256'),
    ],

    // Web Push: notifikasi pesanan baru saat aplikasi kasir tertutup. Kosong = kunci dibuat otomatis
    // sekali di storage/app/private (folder storage dipakai bersama antar-rilis di VPS).
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT'),
    ],

    // QRIS dinamis + lunas otomatis (APIQris). Key kosong = QRIS statis + konfirmasi kasir.
    'apiqris' => [
        'key' => env('APIQRIS_KEY'),
        'webhook_secret' => env('APIQRIS_WEBHOOK_SECRET'),
        'base_url' => env('APIQRIS_BASE_URL', 'https://app.apiqris.com/v1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
