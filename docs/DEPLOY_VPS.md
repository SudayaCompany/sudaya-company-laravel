# Deploy ke VPS: dari server kosong sampai web live

Untuk Super Admin/pengelola teknis Sudaya Coffee. Panduan ini memakai paket di folder [`deploy/`](../deploy/): **satu VPS Ubuntu yang menjalankan semuanya** (Nginx, PHP-FPM, PostgreSQL, foto), tanpa layanan luar. Semua perintah bisa disalin apa adanya; ganti bagian `<...>`.

Perawatan rutin setelah web live ada di [PANDUAN_SUPERADMIN.md](PANDUAN_SUPERADMIN.md).

## Gambaran

```
Pelanggan / staf (HP, tablet, laptop)
        │ https://<domain>
        ▼
VPS Ubuntu (Jakarta/Singapura)
  Nginx ── foto menu (/storage) dan aset tampilan
    └─ PHP-FPM → aplikasi Laravel (/var/www/sudaya/current)
         ├─ PostgreSQL 17 (localhost saja): data bisnis + akun login staf
         ├─ /var/www/sudaya/shared/storage/app: foto menu, foto absen, bukti stok
         └─ cron: scheduler Laravel (kedaluwarsa pesanan tiap menit, backup 02.30, hapus foto absen > 90 hari)
```

Sejak 23 November 2026 (keputusan owner) aplikasi tidak memakai Supabase lagi: login staf memakai password di database sendiri, foto disimpan di disk VPS, dan pesanan baru tampil lewat sinyal yang dicek browser tiap 3 detik.

## Yang perlu disiapkan

| Butir | Rekomendasi | Catatan |
|---|---|---|
| VPS | **2 vCPU, RAM 4 GB, SSD 60–80 GB, Ubuntu 24.04 LTS** tanpa panel (cPanel/aaPanel tidak perlu) | Minimum 2 vCPU / 2 GB (swap dibuat otomatis, deploy lebih lambat). Region Jakarta atau Singapura. Akses SSH root/sudo |
| Domain | Mis. `sudayacoffee.com` / `.id` | Akses ke pengaturan DNS |
| Penyimpanan di luar VPS | Laptop kantor, Google Drive, atau object storage | Untuk salinan backup mingguan. **Wajib**: database dan foto ada di satu server |
| Password manager | Menyimpan password Super Admin, `.env` server | Jangan kirim kunci lewat chat atau commit ke Git (repo GitHub ini **publik**) |

Undangan staf dan reset password tidak memakai email: aplikasi membuat **tautan sekali pakai** (berlaku 24 jam) yang disalin admin dan dikirim lewat WhatsApp. Jadi SMTP tidak perlu diatur.

## 1. DNS

Di pengelola domain, buat record **A** `@` dan `www` ke IP VPS. Tunggu sampai `ping <domain>` menunjukkan IP VPS (biasanya beberapa menit, bisa sampai beberapa jam).

## 2. Siapkan server (sekali)

Login SSH ke VPS sebagai user dengan sudo, lalu:

```sh
sudo apt-get update && sudo apt-get install -y git
git clone https://github.com/SudayaCompany/sudaya-company-laravel.git ~/sudaya
sudo DOMAIN=<domain> bash ~/sudaya/deploy/scripts/provision.sh
```

Skrip ini (aman diulang) memasang Nginx, PHP 8.5, **PostgreSQL 17** (database `sudaya` dengan password acak, hanya bisa diakses dari server ini), Node.js 22, Composer, certbot, firewall (hanya SSH/HTTP/HTTPS), update keamanan otomatis, user `sudaya`, folder `/var/www/sudaya`, file `.env` production dengan `APP_KEY` dan `DB_URL` yang sudah terisi, cron Laravel, dan tiga perintah:

| Perintah | Fungsi |
|---|---|
| `sudo sudaya-deploy` | Rilis versi terbaru dari GitHub tanpa mengganggu outlet |
| `sudo sudaya-rollback` | Kembali ke rilis sebelumnya |
| `sudo sudaya-artisan <perintah>` | Menjalankan `php artisan` aplikasi, mis. `sudo sudaya-artisan sudaya:doctor` |

`.env` ada di `/var/www/sudaya/shared/.env` dan tidak perlu diubah untuk deploy pertama. Jangan mengganti `APP_KEY` setelah web dipakai: semua staf akan ter-logout.

## 3. Deploy pertama dan pasang database

```sh
sudo sudaya-deploy --first
```

Yang terjadi: kode diunduh dari GitHub → Composer → build tampilan → link foto menu (`public/storage`) → **schema database dipasang dari nol** (`migrate`: tabel, fungsi, trigger) → data awal (company, brand, outlet SDY01, 6 peran, 41 izin) → rilis diaktifkan → dicek `/up` dan `/api/health`. Pemasangan schema hanya berjalan di database kosong; database yang setengah jadi ditolak tanpa perubahan.

## 4. HTTPS

```sh
sudo certbot --nginx -d <domain> -d www.<domain> --redirect -m <email-admin>
```

Sertifikat diperpanjang otomatis oleh certbot. Cek: buka `https://<domain>`, ikon gembok tampil, dan `http://` dialihkan ke `https://`.

## 5. Super Admin pertama

```sh
sudo sudaya-artisan sudaya:admin-bootstrap --email=<email> --name="<nama lengkap>"
```

Password diketik saat diminta (minimal 12 karakter, tidak tampil di layar dan tidak tersimpan di riwayat shell). Perintah ini hanya bisa sekali: Super Admin berikutnya diundang dari aplikasi (Admin → Staf).

## 6. Data asli

```sh
sudo sudaya-artisan sudaya:menu-asli
```

22 menu dari file owner masuk **aktif** dengan deskripsi dan kategori berurutan, tampil **"Harga menyusul"** (belum bisa dipesan) sampai harganya diisi. Harga bisa diisi admin satu per satu di Admin → Menu, atau dimasukkan ke data perintah ini (kolom `price` di `app/Console/Commands/RealMenuCommand.php`) lalu `sudo sudaya-artisan sudaya:menu-asli --sync`; harga yang sudah diisi admin tidak pernah ditimpa. Lalu login di `https://<domain>/login` dan isi lewat Admin (urutan di [PANDUAN_PENGGUNA.md](PANDUAN_PENGGUNA.md) §Persiapan):

1. **Outlet**: nama, alamat, koordinat & radius absen, daftar meja, gambar QRIS.
2. **Menu**: isi harga menu bertanda **Belum diisi** (ikon pensil), foto, dan sesuaikan deskripsi bila perlu.
3. **Konten situs**: kontak WhatsApp/Instagram/email, info pelatihan, tautan program Sahabat Berbagi.
4. **Staf**: undang tiap karyawan dengan perannya; kirim tautan undangan lewat WhatsApp. Susunan akun awal (keputusan owner 12 November 2026): **Admin** untuk pilar, **Kasir** untuk HP/laptop milik Sudaya (pusat pesanan), dan **2 Barista** (absen saja). Barista mendaftarkan foto wajah saat pertama membuka absen.
5. Daftarkan meja di **Admin → Outlet & meja**, lalu **Cetak QR meja** dan tempel stiker di tiap meja.
6. Di HP/laptop kasir: login akun Kasir, pasang aplikasi Sudaya, buka **Pesanan masuk**, ketuk **aktifkan suara & notifikasi** lalu pilih **Izinkan** notifikasi, dan pasangkan printer struk Bluetooth ([PANDUAN_PENGGUNA.md](PANDUAN_PENGGUNA.md) §Kasir). Uji notifikasi saat aplikasi tertutup: kunci layar HP kasir, kirim pesanan dari QR meja, notifikasi **Pesanan baru** harus muncul. Kunci notifikasi (VAPID) dibuat otomatis sekali di `/var/www/sudaya/shared/storage/app/private/webpush-vapid.json`; bila file itu hilang, kunci baru dibuat dan perangkat kasir berlangganan ulang sendiri saat aplikasi dibuka.

## 7. Cek kesehatan dan uji

```sh
sudo sudaya-artisan sudaya:doctor
```

Semua baris harus ✓. Peringatan "Cron Laravel" hilang sendiri ±5 menit setelah deploy; "Backup database" hilang setelah backup pertama (02.30 WIB, atau jalankan `sudo sudaya-artisan sudaya:backup` sekarang). Lalu jalankan skenario UAT di [SUDAYA_OUTLET_UAT.md](SUDAYA_OUTLET_UAT.md) di perangkat outlet, dan pasang aplikasi staf di HP ([APLIKASI_HP.md](APLIKASI_HP.md)).

Disarankan memasang uptime monitor gratis (mis. UptimeRobot) ke `https://<domain>/api/health` tiap 5 menit: Anda dapat notifikasi bila web atau database mati.

Opsional: daftarkan domain di Google Search Console dan kirim `https://<domain>/sitemap.xml` agar halaman depan dan menu cepat muncul di pencarian. Tautan web yang dibagikan di WhatsApp/Instagram otomatis menampilkan judul, deskripsi (dari "tentang" di Konten situs), dan foto program.

## Rilis versi baru

Setelah perubahan kode di-push ke branch `main` GitHub:

```sh
sudo sudaya-deploy
```

- Bila ada migration baru, deploy **berhenti sebelum mengubah apa pun** dan menampilkan nama file-nya. Baca isinya (`database/migrations/<nama>.php` di GitHub), lalu `sudo sudaya-deploy --migrate`.
- Rilis tertentu: `sudo sudaya-deploy --ref <commit-atau-tag>`.
- Bila rilis baru tidak sehat (`/up` atau `/api/health` gagal), deploy otomatis kembali ke rilis sebelumnya.
- Lima rilis terakhir disimpan di `/var/www/sudaya/releases`. Staf tidak ter-logout dan foto tidak hilang karena sesi dan foto disimpan di folder bersama (`shared/storage`).
- Rilis sebaiknya di jam sepi.

## Rollback

```sh
sudo sudaya-rollback              # ke rilis sebelumnya
sudo sudaya-rollback <nama-rilis> # ke rilis tertentu: ls /var/www/sudaya/releases
```

Hanya kode yang kembali. Migration selalu aditif (menambah, tidak menghapus), jadi tidak perlu dibalik.

## Backup

- Otomatis tiap hari 02.30 WIB ke `/var/backups/sudaya` (disimpan 14 hari), dua file:
  - `sudaya-<tanggal>.dump`: database (data bisnis dan akun login staf, tanpa link undangan yang masih berlaku);
  - `sudaya-files-<tanggal>.tar.gz`: foto menu, QRIS, foto absen, dan bukti stok.
- Log: `/var/www/sudaya/shared/storage/logs/backup.log`. Manual: `sudo sudaya-artisan sudaya:backup`.
- **Simpan salinan di luar VPS minimal seminggu sekali.** Semua data ada di satu server: bila VPS rusak atau terhapus, backup di dalamnya ikut hilang. Dari laptop:

```sh
scp <user>@<ip-vps>:/var/backups/sudaya/sudaya-<tanggal>.dump .
scp <user>@<ip-vps>:/var/backups/sudaya/sudaya-files-<tanggal>.tar.gz .
```

File backup berisi data pribadi pelanggan dan staf (termasuk foto wajah absen): simpan di tempat terkunci, jangan dibagikan.

## Restore (darurat: VPS atau database rusak)

Restore hanya ke **database baru yang kosong**. Perintahnya menolak database yang sudah berisi data, jadi tidak bisa menimpa production yang sedang jalan.

1. Siapkan VPS baru (langkah 1–2), lalu pasang kode dan schema **tanpa** data awal:

```sh
sudo sudaya-deploy --schema-only
```

2. Salin kedua file backup ke `/var/backups/sudaya/` di VPS baru, lalu pulihkan database dan foto:

```sh
sudo sudaya-artisan sudaya:restore /var/backups/sudaya/sudaya-<tanggal>.dump
sudo -u sudaya tar -xzf /var/backups/sudaya/sudaya-files-<tanggal>.tar.gz -C /var/www/sudaya/shared/storage/app
sudo sudaya-artisan optimize
sudo systemctl reload php8.5-fpm
sudo sudaya-artisan sudaya:doctor
```

Restore database berjalan dalam satu transaksi: bila gagal, tidak ada data yang masuk. Staf login dengan password lama. Link undangan yang belum dipakai tidak ikut: buat ulang dari Admin → Staf.

## Bila ada masalah

| Gejala | Penyebab umum | Tindakan |
|---|---|---|
| Halaman "502 Bad Gateway" | PHP-FPM mati | `sudo systemctl restart php8.5-fpm`, lalu `sudo sudaya-artisan sudaya:doctor` |
| "Terjadi kesalahan" / error 500 | Lihat log | `sudo tail -n 50 /var/www/sudaya/shared/storage/logs/laravel-$(date +%F).log` |
| Semua halaman error setelah rilis | Rilis bermasalah | `sudo sudaya-rollback` |
| `/api/health` 503 | PostgreSQL mati atau disk penuh | `sudo systemctl status postgresql`, `df -h`; `sudo systemctl restart postgresql` |
| Pesanan QR tidak pernah kedaluwarsa | Cron/scheduler mati | `sudaya:doctor` baris **Kedaluwarsa pesanan** dan **Cron Laravel** |
| Pesanan baru telat tampil di kasir (badge "Cek berkala") | `/api/signal` gagal | Buka `https://<domain>/api/signal?topic=x` (harus 422, bukan 5xx); lihat log Laravel |
| Foto menu tidak tampil | Link `public/storage` hilang | `sudaya:doctor` baris **Link foto menu**; `sudo sudaya-artisan storage:link` |
| Foto tidak bisa diunggah | Folder storage tidak bisa ditulis / disk penuh | `sudaya:doctor` baris **Folder foto**, `df -h` |
| Peringatan "Cron Laravel" | Cron mati | `sudo systemctl restart cron`; cek `/etc/cron.d/sudaya` |
| Disk hampir penuh | Log/backup menumpuk | `sudo du -sh /var/backups/sudaya /var/www/sudaya/shared/storage /var/lib/postgresql`; hapus file lama |
| Sertifikat HTTPS kedaluwarsa | Perpanjangan otomatis gagal | `sudo certbot renew` |
| Ingin menutup sementara (perawatan) | | `sudo sudaya-artisan down` lalu `sudo sudaya-artisan up` |

## Keamanan server

- Login SSH memakai kunci (SSH key), lalu matikan login password (`PasswordAuthentication no` di `/etc/ssh/sshd_config`).
- PostgreSQL hanya mendengarkan `localhost` dan port 5432 tidak dibuka di firewall. Jangan membukanya ke internet; untuk melihat data dari laptop pakai SSH tunnel (`ssh -L 5432:127.0.0.1:5432 <user>@<ip-vps>`).
- `.env` hanya bisa dibaca root dan user `sudaya` (640). Bila password database bocor: `sudo -u postgres psql -c "alter role sudaya password '<baru>'"`, ganti di `DB_URL`, `sudo sudaya-artisan optimize`, reload PHP-FPM.
- Foto absen dan bukti stok ada di `shared/storage/app/private` dan hanya keluar lewat halaman berizin; foto menu di `shared/storage/app/public` memang publik.
- Repo GitHub **publik**: jangan pernah commit `.env`, file backup, atau kunci apa pun.
- Folder `tests/` tidak ikut ke server (test otomatis tidak bisa berjalan di production).
