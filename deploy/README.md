# Panduan Setup & Deployment Si-BankSampah ke VPS UNM

Folder ini berisi konfigurasi untuk men-deploy **Si-BankSampah** ke VPS Ubuntu/Debian memakai Nginx, PHP-FPM, PostgreSQL, Supervisor (`queue:work`), dan Cron (`schedule:run`).

VPS UNM yang dipakai berada di belakang NAT. Karena itu aplikasi tidak otomatis publik hanya dengan menyalakan Nginx: domain dan/atau port forwarding/reverse proxy provider harus sudah mengarahkan trafik publik ke port 80/443 VPS.

## 1. Isi Folder `deploy/`

* `.env.production.example` — template `.env` produksi (`APP_DEBUG=false`, PostgreSQL, session/cache database, cookie secure untuk HTTPS).
* `nginx.conf` — virtual host Nginx ke `/var/www/bank-sampah/public` dengan PHP-FPM socket khusus dan batas upload `8M`.
* `supervisor-worker.conf` — daemon `queue:work database` untuk pengiriman bukti transfer WhatsApp/Fonnte.
* `setup-vps.sh` — provisioning awal VPS: paket OS, PHP, Composer, PostgreSQL, aplikasi, Nginx, queue worker, scheduler, firewall, dan certbot opsional.
* `deploy.sh` — update produksi: maintenance mode → `git pull` → composer install → migrate → optimize → reload/health check.
* `backup-production.sh` — backup database dan bukti transfer dengan retensi 14 hari; dipasang otomatis ke cron oleh setup.
* `verify-production.sh` — pemeriksaan pasca-deployment tanpa mengubah server.

## 2. Persiapan Sebelum Go-Live

Pastikan hal berikut sebelum menjalankan setup:

1. **Kode terbaru sudah ter-push** ke repository `https://github.com/Eunnaaa/bank-sampah.git`, termasuk folder `deploy/` ini.
2. **Akses SSH VPS aktif**. Alias lokal yang tersedia:
   ```bash
   ssh vps-unm
   ```
3. **Domain sudah dipilih** dan DNS/reverse proxy provider sudah mengarah ke VPS. Untuk Let's Encrypt, `http://domain-anda.com` port 80 harus benar-benar sampai ke VPS sebelum certbot dijalankan.
4. **Token Fonnte tersedia** jika pengiriman bukti transfer WhatsApp ingin aktif. Jangan commit token ini ke git.
5. Database produksi awal dalam rencana ini adalah **mulai kosong**. Setup hanya menjalankan migrasi; akun pengurus pertama dibuat setelahnya lewat `bank-sampah:init`.

## 3. Deployment Awal

Masuk ke VPS sebagai `root`:

```bash
ssh vps-unm
git clone https://github.com/Eunnaaa/bank-sampah.git /var/www/bank-sampah
cd /var/www/bank-sampah
```

Masukkan token Fonnte tanpa menuliskannya langsung di command/history:

```bash
read -s -p "FONNTE_TOKEN: " FONNTE_TOKEN; echo; export FONNTE_TOKEN
```

Jalankan setup dengan domain dan email certbot Anda:

```bash
DOMAIN=domain-anda.com \
CERTBOT_EMAIL=email-anda@example.com \
ENABLE_CERTBOT=1 \
ENABLE_QUEUE_WORKER=1 \
bash deploy/setup-vps.sh
```

Keterangan:

* `DOMAIN` diisi nama domain saja, tanpa `https://`.
* `ENABLE_CERTBOT=1` membuat `APP_URL=https://domain-anda.com`, memasang certbot, dan mengalihkan HTTP ke HTTPS.
* `ENABLE_QUEUE_WORKER=1` membuat `QUEUE_CONNECTION=database` dan mengaktifkan Supervisor worker. Sejak optimasi performa ini adalah **default** (`ENABLE_QUEUE_WORKER` tidak perlu ditulis); dengan queue database, pengiriman WhatsApp bukti transfer tidak lagi menahan worker PHP-FPM selama panggilan API Fonnte. Detail audit dan pengukuran: `docs/PERFORMANCE.md`.
* Jika token Fonnte tidak diekspor, aplikasi tetap berjalan tetapi bukti transfer tidak dikirim otomatis ke WhatsApp.

Setelah setup selesai, buat akun pengurus pertama secara interaktif:

```bash
cd /var/www/bank-sampah
php artisan bank-sampah:init
```

Lalu verifikasi:

```bash
bash deploy/verify-production.sh
```

Terakhir uji dari luar VPS, bukan hanya dari dalam server:

```bash
curl -I https://domain-anda.com/up
```

## 4. Reverse Proxy / NAT dan `TRUSTED_PROXIES`

Jika provider meneruskan trafik lewat reverse proxy, aplikasi dapat melihat IP proxy sebagai IP pengunjung. Untuk rate limiting dan audit IP yang akurat, isi `TRUSTED_PROXIES` di `/var/www/bank-sampah/.env` dengan IP/CIDR proxy yang sebenarnya, misalnya:

```env
TRUSTED_PROXIES=10.10.0.1/32
```

Jangan memakai `TRUSTED_PROXIES=*` kecuali seluruh akses memang hanya bisa datang melalui proxy terpercaya. Setelah mengubah `.env`:

```bash
cd /var/www/bank-sampah
php artisan optimize
```

Untuk mengetahui IP proxy, bandingkan akses publik dengan log Nginx/server setelah deployment.

## 5. Update Aplikasi Berikutnya

Setelah perubahan sudah ter-push ke `main`, jalankan di VPS:

```bash
cd /var/www/bank-sampah
bash deploy/deploy.sh
```

Skrip akan masuk maintenance mode, menarik kode, memasang dependency produksi, menjalankan migrasi, membangun ulang cache, memperbaiki permission, reload PHP-FPM, lalu mengecek `/up`.

## 6. Backup Harian Database + Bukti Transfer

`setup-vps.sh` otomatis memasang cron harian pukul 02:17 yang menjalankan:

```bash
bash /var/www/bank-sampah/deploy/backup-production.sh
```

Backup disimpan di `/var/backups/bank-sampah`:

* `db-YYYY-MM-DD-HHMMSS.dump` — dump PostgreSQL format custom;
* `bukti-transfer-YYYY-MM-DD-HHMMSS.tar.gz` — arsip bukti transfer jika folder sudah ada.

Retensi default 14 hari. Untuk mengubahnya, set `RETENTION_DAYS` pada cron atau jalankan manual:

```bash
RETENTION_DAYS=30 bash /var/www/bank-sampah/deploy/backup-production.sh
```

Uji restore database secara berkala ke database terpisah sebelum benar-benar dibutuhkan.

## 7. Catatan Operasional Penting

* Jangan menghapus atau mengganti `APP_KEY` setelah data produksi berjalan. Data rekening pencairan terenkripsi bergantung pada kunci ini.
* `php artisan queue:work` wajib aktif jika `QUEUE_CONNECTION=database`; tanpa worker, pengiriman WhatsApp akan menumpuk di tabel `jobs`.
* Cron Laravel wajib aktif untuk pembersihan kode kedaluwarsa dan penyelesaian jadwal.
* Dengan RAM 512 MiB, jangan menambah worker PHP-FPM/queue tanpa memantau pemakaian memori.
* `deploy/verify-production.sh` boleh dijalankan kapan pun untuk audit cepat service, permission, migrasi, scheduler, queue, dan HTTP health check.
