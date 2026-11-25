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

## 0. Amankan login SSH (sekali, sebelum langkah lain)

Diuji di Ubuntu 26.04 (24 November 2026). IP VPS dan nama user server simpan di password manager, jangan ditulis di repo ini (publik).

1. Di laptop (PowerShell), buat kunci khusus VPS ini. **Jangan menimpa** `id_ed25519` yang sudah ada (bisa dipakai GitHub/server lain):

   ```powershell
   ssh-keygen -t ed25519 -f "$env:USERPROFILE\.ssh\sudaya_vps" -C "sudaya-vps"
   ```

2. Login sebagai root (password dari penyedia VPS), update, buat user sudo. Nama `admin` tidak bisa dipakai (grup `admin` sudah ada di Ubuntu) dan `sudaya` dipakai aplikasi; contoh di sini `ops`. Jalankan `adduser` sendirian karena ia meminta password:

   ```sh
   ssh root@<ip-vps>
   apt-get update && apt-get -y upgrade      # layar "sshd_config ... modified": pilih "keep the local version"
   adduser ops
   usermod -aG sudo ops
   timedatectl set-timezone Asia/Jakarta
   ```

3. Dari laptop (terminal baru, biarkan sesi root terbuka), pasang kunci ke `ops`:

   ```powershell
   Get-Content "$env:USERPROFILE\.ssh\sudaya_vps.pub" | ssh root@<ip-vps> "install -d -m 700 -o ops -g ops /home/ops/.ssh && cat >> /home/ops/.ssh/authorized_keys && chown ops:ops /home/ops/.ssh/authorized_keys && chmod 600 /home/ops/.ssh/authorized_keys"
   ```

4. Tambahkan di `C:\Users\<nama>\.ssh\config` (blok lain biarkan; nama `Host` harus unik dan letakkan di atas `Host *` bila ada):

   ```
   Host sudaya
       HostName <ip-vps>
       User ops
       IdentityFile ~/.ssh/sudaya_vps
       IdentitiesOnly yes
   ```

   Uji `ssh sudaya` (yang diminta hanya passphrase kunci) lalu `sudo whoami` → `root`. **Jangan lanjut sebelum ini berhasil.**

5. Matikan login root dan login password. Nama file diawali `01-` karena sshd memakai nilai pertama, dan image cloud sering punya `50-cloud-init.conf` berisi `PasswordAuthentication yes`:

   ```sh
   sudo tee /etc/ssh/sshd_config.d/01-sudaya.conf >/dev/null <<'EOF'
   PermitRootLogin no
   PasswordAuthentication no
   KbdInteractiveAuthentication no
   PubkeyAuthentication yes
   MaxAuthTries 3
   EOF
   sudo sshd -t && sudo systemctl restart ssh
   sudo sshd -T | grep -Ei 'permitrootlogin|passwordauthentication'   # keduanya harus "no"
   ```

   Uji `ssh sudaya` di terminal baru sebelum menutup sesi lama. Port SSH biarkan 22 (di Ubuntu 24.04+ port diatur lewat socket systemd).

6. Blokir IP yang menebak password: `sudo apt-get install -y fail2ban && sudo systemctl enable --now fail2ban`.

Bila terkunci di luar: pakai konsol web di panel penyedia VPS.

## 1. DNS (Cloudflare)

Domain dikelola di Cloudflare. Di **DNS → Records** buat dua record **A**: `@` dan `www` ke IP VPS, **Proxy status: DNS only (awan abu-abu)** selama langkah 2–4. Cek dari VPS: `getent hosts <domain>` dan `getent hosts www.<domain>` harus menampilkan IP VPS. Record `www` yang lupa dibuat membuat certbot gagal (`NXDOMAIN looking up A for www...`).

## 2. Siapkan server (sekali)

Login SSH ke VPS sebagai user dengan sudo, lalu (ganti `prod` dengan branch rilis yang dipakai; `deploy.sh` selalu mengambil branch ini):

```sh
sudo apt-get update && sudo apt-get install -y git
git clone -b prod https://github.com/SudayaCompany/sudaya-company-laravel.git ~/sudaya
sudo DOMAIN=<domain> BRANCH=prod bash ~/sudaya/deploy/scripts/provision.sh
```

Branch tersimpan di `/var/www/sudaya/deploy.conf` (`BRANCH=`). Di Ubuntu 26.04 PHP 8.5 datang dari repo Ubuntu sendiri; PPA `ondrej/php` yang ikut ditambahkan sudah dibekukan dan boleh dihapus: `sudo add-apt-repository --remove ppa:ondrej/php`.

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

### Nyalakan proxy Cloudflare (setelah HTTPS jalan)

1. Ubah record `@` dan `www` menjadi **Proxied (awan oranye)**.
2. **SSL/TLS → Overview: Full (strict)**. Jangan *Flexible*: halaman berputar redirect tanpa henti.
3. **Wajib**: beri tahu Nginx IP asli pengunjung. Tanpa ini semua pengunjung terlihat sebagai IP Cloudflare, sehingga batas login dan batas pesanan bisa mengunci semua orang sekaligus:

```sh
{ echo "# IP asli pengunjung di belakang Cloudflare"
  for ip in $(curl -fsS https://www.cloudflare.com/ips-v4) $(curl -fsS https://www.cloudflare.com/ips-v6); do echo "set_real_ip_from $ip;"; done
  echo "real_ip_header CF-Connecting-IP;"; } | sudo tee /etc/nginx/conf.d/cloudflare-realip.conf >/dev/null
sudo nginx -t && sudo systemctl reload nginx
```

Header hanya dipercaya dari IP Cloudflare, jadi tidak bisa dipalsukan pengunjung. Daftar IP Cloudflare sesekali berubah: ulangi perintah ini beberapa bulan sekali.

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

**Tidak perlu `git pull` di VPS.** `sudaya-deploy` sendiri mengunduh kode terbaru dari GitHub (branch di `/var/www/sudaya/deploy.conf`), membangun rilis baru di folder terpisah, lalu baru mengaktifkannya. Folder `~/sudaya` di VPS hanya dipakai `provision.sh` dan tidak perlu diperbarui.

### Auto deploy (setelah pengecekan GitHub Actions lulus)

```
laptop: git push origin prod
   → GitHub Actions (.github/workflows/ci.yml): Pint, TypeScript, build, test Unit/Feature, test Live di PostgreSQL 17
       ├─ gagal → berhenti, VPS tidak berubah (tanda ✗ merah di tab Actions GitHub)
       └─ lulus → commit didorong ke branch `deploy`
   → VPS: cron tiap 5 menit `sudaya-deploy --auto` melihat commit baru di `deploy` → rilis
```

Menyalakan (sekali):

1. Push kode yang berisi workflow ini ke `prod`, tunggu tab **Actions** di GitHub hijau. Branch `deploy` dibuat otomatis. Bila langkah "Majukan branch deploy" gagal karena izin: GitHub → Settings → Actions → General → Workflow permissions → **Read and write permissions**.
2. Di VPS:

```sh
sudo sed -i 's/^BRANCH=.*/BRANCH=deploy/' /var/www/sudaya/deploy.conf
sudo sudaya-deploy          # sekali manual: memasang skrip dan cron auto deploy versi baru
```

Setelah itu cukup `git push origin prod`; perubahan tayang ±5 menit setelah tanda hijau.

**Repo private**: cron tidak bisa mengetik username/password GitHub, jadi VPS memakai *deploy key* (kunci SSH baca-saja khusus repo ini):

```sh
sudo -u sudaya mkdir -p -m 700 /var/www/sudaya/.ssh
sudo -u sudaya ssh-keygen -t ed25519 -N "" -C "sudaya-vps-deploy" -f /var/www/sudaya/.ssh/id_ed25519
sudo cat /var/www/sudaya/.ssh/id_ed25519.pub
```

Tempel isinya di GitHub → repo → **Settings → Deploy keys → Add deploy key** (judul `VPS sudaya`, **jangan** centang *Allow write access*). Lalu:

```sh
sudo -u sudaya sh -c 'ssh-keyscan -t ed25519 github.com >> /var/www/sudaya/.ssh/known_hosts'
sudo -u sudaya ssh -T git@github.com    # harus "successfully authenticated"
sudo -u sudaya git --git-dir=/var/www/sudaya/repo.git remote set-url origin git@github.com:SudayaCompany/sudaya-company-laravel.git
sudo sed -i 's#^REPO_URL=.*#REPO_URL=git@github.com:SudayaCompany/sudaya-company-laravel.git#' /var/www/sudaya/deploy.conf
sudo sudaya-deploy --auto; echo "exit $?"   # tanpa pertanyaan login, "exit 0"
```

Pertama kali menyalakan auto deploy di server yang dipasang sebelum 25 November 2026, cron perlu dipasang manual sekali: `sudo install -m 644 /var/www/sudaya/current/deploy/cron.sudaya /etc/cron.d/sudaya`.

- **Log**: `sudo tail -n 50 /var/log/sudaya-deploy.log` (hanya terisi saat ada rilis).
- **Migration baru tidak pernah dijalankan otomatis.** Auto deploy berhenti, mencatat commit itu sebagai gagal, dan tidak mencoba ulang. Baca isi migration-nya, lalu `ssh sudaya` → `sudo sudaya-deploy --migrate`.
- Rilis yang gagal cek kesehatan otomatis dibatalkan dan tidak dicoba ulang; perbaiki kode lalu push commit baru.
- **Mematikan sementara** (mis. hari ramai): `sudo sed -i 's/^BRANCH=.*/BRANCH=prod/' /var/www/sudaya/deploy.conf`. Kembalikan ke `deploy` untuk menyalakan lagi.
- Dengan auto deploy, **setiap push ke `prod` yang lulus langsung tayang**. Coba-coba di branch lain (pull request juga dicek, tapi tidak dirilis).

### Deploy manual

```sh
ssh sudaya
sudo sudaya-deploy
```

Deploy manual mengambil branch yang tertulis di `deploy.conf` (`deploy` bila auto deploy aktif).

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

- Login SSH hanya dengan kunci, root tidak bisa login, fail2ban aktif (langkah 0). Bila laptop hilang: login lewat konsol web penyedia VPS, hapus baris kunci lama di `/home/ops/.ssh/authorized_keys`, pasang kunci baru.
- Jangan pasang Dokploy/Coolify/Traefik di VPS ini (berebut port 80/443 dengan Nginx). Port yang dibuka Docker menembus `ufw`; bila terpaksa memakai Docker, ikat ke `127.0.0.1`.
- PostgreSQL hanya mendengarkan `localhost` dan port 5432 tidak dibuka di firewall. Jangan membukanya ke internet; untuk melihat data dari laptop pakai SSH tunnel (`ssh -L 5432:127.0.0.1:5432 <user>@<ip-vps>`).
- `.env` hanya bisa dibaca root dan user `sudaya` (640). Bila password database bocor: `sudo -u postgres psql -c "alter role sudaya password '<baru>'"`, ganti di `DB_URL`, `sudo sudaya-artisan optimize`, reload PHP-FPM.
- Foto absen dan bukti stok ada di `shared/storage/app/private` dan hanya keluar lewat halaman berizin; foto menu di `shared/storage/app/public` memang publik.
- Repo GitHub **publik**: jangan pernah commit `.env`, file backup, atau kunci apa pun.
- Folder `tests/` tidak ikut ke server (test otomatis tidak bisa berjalan di production).
