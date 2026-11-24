<?php

return [
    // Header yang ditimpa reverse proxy tepercaya, mis. X-Real-IP di Nginx.
    // Kosong berarti IP client tidak diketahui, dan rate limit hanya per email.
    'trusted_ip_header' => env('TRUSTED_IP_HEADER'),

    // Hanya untuk uji lewat tunnel (cloudflared di 127.0.0.1) agar https dikenali. Production
    // kosong: Nginx langsung melayani TLS, header X-Forwarded-* dari pengunjung tidak dipercaya.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Folder backup harian database (`php artisan sudaya:backup`, 02.30 WIB lewat scheduler).
    // Dibaca `sudaya:doctor` (backup terbaru < 26 jam). Kosong = backup tidak dijadwalkan.
    'backup_dir' => env('BACKUP_DIR'),

    // Program pg_dump/pg_restore (versi mayor ≥ server PostgreSQL, di VPS 17). Isi path lengkap
    // bila bukan yang ada di PATH, mis. /usr/lib/postgresql/17/bin/pg_dump.
    'pg_dump' => env('PG_DUMP_BINARY', 'pg_dump'),
    'pg_restore' => env('PG_RESTORE_BINARY', 'pg_restore'),
    'psql' => env('PSQL_BINARY', 'psql'),
];
