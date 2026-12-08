# Audit & Optimasi Performa — Si-BankSampah

Dokumen ini merangkum audit performa untuk VPS produksi kecil (1 vCPU, 512 MiB RAM), perubahan yang dilakukan, hasil pengukuran sebelum/sesudah, serta prosedur deployment dan rollback. Tidak ada dependency baru, tidak ada Redis/Octane, dan tidak ada perubahan pada UI, CSP, SRI, autentikasi, isolasi tenant, locking, idempotency, pembulatan FIFO, reversal, maupun integritas pembukuan.

## 1. Metodologi pengukuran

Benchmark dijalankan oleh `tests/Benchmark/PerformanceBenchTest.php` terhadap database **testing terisolasi** (`bank_sampah_testing`) yang di-seed deterministik oleh `tests/Benchmark/BenchmarkDataset.php` dengan volume realistis 6 bulan operasional:

* 152 profil (150 nasabah), 12 komoditas
* 5.148 transaksi (4.200 setoran ±6% dikoreksi, 700 penarikan beragam status payout, penjualan + reversal)
* 8.915 item transaksi, 45 penjualan pengepul (132 item, alokasi FIFO tercatat), 12 stok opname
* 3.000 log audit, 80 pengajuan setoran

Metrik: median waktu wall, jumlah query, dan total waktu query per endpoint/service. Benchmark **tidak** masuk test suite default (hanya dijalankan eksplisit) karena membangun dataset besar:

```bash
vendor/bin/phpunit tests/Benchmark/PerformanceBenchTest.php
# baseline tersimpan di docs/benchmarks/bench-before.json, hasil terakhir di docs/benchmarks/bench-results.json
```

Catatan interpretasi: angka diukur dalam proses phpunit lokal tanpa opcache produksi; angka absolut di VPS akan berbeda, tetapi rasio sebelum/sesudah merefleksikan perbaikan nyata karena bottleneck-nya adalah query PostgreSQL.

## 2. Temuan audit & perubahan

### 2.1 InventoryService FIFO — bottleneck utama (1,3 detik → ±0,2 detik)

**Temuan.** `getInventorySummary()` menjalankan ±76 query per pemuatan: untuk setiap komoditas, lot setoran, penjualan, dan opname dimuat ulang lewat scope `forTenant` berbasis `whereHas` bersarang dua-tiga level (`transaction_items → transactions → profiles`). PostgreSQL mengevaluasi rantai `EXISTS` per baris untuk ±9.000 item — total ±17 ribu evaluasi per pemuatan. Dipakai oleh dashboard admin, halaman penjualan pengepul, dan stok opname.

**Perbaikan.** Seluruh query layer ditulis ulang memakai join eksplisit satu kali scan (single-pass):

* Agregat masuk/keluar: `JOIN transactions JOIN profiles` / `JOIN offtaker_sales` — baris-per-baris setara scope lama karena relasi many-to-one tidak pernah menduplikasi baris.
* Lot FIFO, penjualan aktif, dan penyesuaian dimuat **sekali per tenant** dalam 4 query, dikelompokkan per komoditas di PHP, lalu algoritma FIFO yang sama persis (urutan lot, rekonstruksi rentang terpakai, resolusi legacy, pembulatan `priceForWeight`) berjalan dalam memori.
* Cek reversal memakai anti-join `LEFT JOIN … WHERE rev.id IS NULL`; aman terhadap duplikasi karena `reversal_of_id` berindeks unik di kedua tabel.
* Urutan FIFO dipertahankan byte-identik: `inventory_sequence IS NOT NULL` asc, `inventory_sequence`, `created_at`, `id`; lot surplus opname tetap di belakang lot setoran.

**Jaminan kebenaran.** `tests/Feature/InventoryServiceGoldenTest.php` membandingkan output implementasi baru terhadap *golden master* yang ditangkap dari implementasi asli (fixture deterministik: lot multi-harga, penjualan beralokasi eksplisit, penjualan legacy tanpa alokasi, susut dengan/tanpa alokasi, surplus, koreksi setoran, koreksi penjualan) — identik byte-per-byte. Test invariant pembukuan `modal setoran = modal terjual + nilai susut + modal sisa stok` juga dipertahankan. Regenerasi golden hanya boleh terhadap implementasi yang terbukti benar: `GOLDEN_WRITE=1 vendor/bin/phpunit --filter InventoryServiceGoldenTest`.

### 2.2 PublicController — caching berbasis tenant dengan invalidasi

**Temuan.** Beranda publik menjalankan 4 query per hit (tenant, kategori aktif, total bulan berjalan, agregat kuantitas per satuan), termasuk join ber-scope bersarang. Ini halaman paling publik dan paling sering dihit.

**Perbaikan.** `app/Services/PublicSiteCache.php` — cache-aside `remember()` dengan **kunci berversi per tenant** (`pub:{tenant}:v{versi}:{kunci}`). Driver cache database tidak mendukung tags, jadi invalidasi dilakukan dengan menaikkan penghitung versi tenant: seluruh kunci lama menjadi yatim dan kedaluwarsa sendiri (TTL backstop 1 hari). Kunci beranda menyertakan bulan (`home:Y-m`) agar total berganti sendiri saat pergantian bulan.

Invalidasi dipasang eksplisit di seluruh titik mutasi yang memengaruhi konten publik:

* `RecordDepositAction` (juga dipakai persetujuan pengajuan setoran) — setelah transaksi berhasil.
* `ReverseDepositAction` — koreksi setoran mengubah total bulan berjalan.
* `CategoryController` — store/update/updatePrice/destroy/toggleStatus.

Invalidasi yang tidak perlu (misal replay idempoten) tidak berbahaya — hanya memicu satu komputasi ulang — sedangkan invalidasi yang terlewat berarti data basi; karena itu pemanggilan tanpa syarat. Objek tenant sendiri sengaja **tidak** di-cache agar perubahan jadwal operasional langsung terlihat. Isolasi tenant: kunci memuat tenant id; uji `test_invalidation_is_scoped_per_tenant` membuktikan invalidasi tidak bocor antar tenant.

**Kontrak serialisasi (pelajaran insiden deploy).** Payload cache harus berupa array/skalar polos — objek Eloquent tidak boleh masuk cache. Driver database menserialisasi nilai dengan `serialize()`, dan objek model berseri terbukti gagal di-unserialize di PHP-FPM produksi (objek `__PHP_Incomplete_Class`, HTTP 500 pada beranda) meskipun round-trip yang sama berhasil di CLI. Driver array pada pengujian tidak pernah menserialisasi, sehingga cacat semacam ini tidak pernah terlihat di test. Kontroler menyimpan `toArray()` dan menyusun ulang model dengan `WasteCategory::hydrate()` saat membaca — perilaku view identik karena instance hasil hydrate adalah model utuh (method seperti `sortingGuide()` tetap bekerja). Uji `test_cached_payloads_survive_database_driver_serialization` mengunci kontrak ini.

### 2.3 AdminDashboardController — konsolidasi agregat

* Statistik profil (jumlah nasabah, total saldo, PIN aktif, registrasi pending, petugas aktif): 4 query menjadi **1 query** agregat kondisional satu scan.
* Statistik payout (nominal pending + hitungan tunggakan >2 hari): 2 query menjadi **1 query**.
* Manfaat terbesar tetap datang dari perbaikan InventoryService (2.1) karena dashboard memuat ringkasan inventaris.

### 2.4 ResidentDashboardController

Dievaluasi untuk konsolidasi agregat, tetapi **dibiarkan apa adanya** setelah ditemukan bahwa scope `posted()` justru mengecualikan transaksi payout pending — menggabungkan nominal pending ke agregat arus kas (yang memakai `posted()`) akan selalu menghasilkan nol. Regression test `test_dashboard_shows_pending_payout_amount_even_though_pending_is_not_posted` ditambahkan untuk mengunci perilaku ini. Perbaikan waktu query dashboard warga pada benchmark datang dari efek keseluruhan skema join/Indeks, bukan perubahan controller.

### 2.5 ReportController / ekspor

* Ekspor buku besar CSV: chunk `lazy(200)` menjadi `lazy(1000)` — jumlah query turun ±5× dengan tetap streaming memori-aman (chunk kecil, eager load per chunk). PDF tetap dibatasi 1.000 transaksi dan menggunakan renderer yang sama.

### 2.6 Database queue untuk SendTransferProofWhatsApp

**Temuan.** Job sudah `ShouldQueueAfterCommit` dengan `tries=1` (disengaja karena Fonnte tidak punya kunci idempotency), tetapi `.env.production.example` merekomendasikan `QUEUE_CONNECTION=sync`. Dengan sync, panggilan HTTP Fonnte (timeout hingga 60 detik) berjalan **di dalam request web** penyelesaian pencairan — menahan satu dari hanya 4 worker PHP-FPM di VPS kecil.

**Perbaikan.**

* `deploy/.env.production.example`: `QUEUE_CONNECTION=database` menjadi default dengan komentar alasan.
* `deploy/setup-vps.sh`: `ENABLE_QUEUE_WORKER` kini default `1` (worker Supervisor `queue:work database --memory=96 --timeout=60` aktif). Opt-out tetap tersedia untuk RAM sangat kritis dengan konsekuensi harus kembali ke `sync`.
* Tanpa `FONNTE_TOKEN`, job keluar lebih dulu tanpa melakukan apa pun sehingga antrean tidak menumpuk pekerjaan berarti.

### 2.7 Asset versioning tanpa npm/Vite

**Temuan.** Nginx menyajikan `css/js` dengan `Cache-Control: immutable` 7 hari, tetapi URL aset tidak pernah berubah — deploy perubahan CSS/JS berisiko menampilkan aset basi sampai 7 hari.

**Perbaikan.** `app/Support/VersionedAsset.php` menambahkan `?v=<mtime-hex>` pada URL aset. `git pull` hanya menulis ulang berkas yang berubah, jadi mtime berubah tepat ketika konten berubah; URL baru memaksa unduhan ulang meski header immutable. Biaya runtime hanya satu `filemtime` per berkas per proses (dimemoisasi) — tanpa query database/cache. Diterapkan ke `css/app.css`, `css/fonts.css`, `js/alpine-csp-3.17.5.min.js`, `js/auth-login.js` di semua layout. Atribut `integrity` SRI tidak berubah dan tetap valid karena SRI memvalidasi konten, bukan URL; nonce CSP tidak terpengaruh. Font memang sudah ber-nama-hash.

## 3. Hasil pengukuran

Dataset benchmark (lihat §1). Wall = median waktu wall ms; Q = jumlah query; Qt = total waktu query ms.

| Endpoint / service | Sebelum wall (Q/Qt) | Sesudah wall (Q/Qt) | Perubahan |
| --- | --- | --- | --- |
| service.inventory_summary | 1327 (76/1057) | 189 (8/153) | **7,0× lebih cepat, query 76→8** |
| admin.dashboard | 1389 (94/1105) | 264 (23/207) | **5,3× lebih cepat, query 94→23** |
| admin.sales.inventory | 1342 (85/1059) | 204 (17/157) | **6,6× lebih cepat, query 85→17** |
| service.fifo_sale_costs | 33 (8/16) | 14 (6/12) | 2,3× lebih cepat |
| public.home | 14,7 (4/7,3) | 6,9 (1/0,3) | **2,1× lebih cepat, query 4→1** (cache hit; miss pertama ±15 ms) |
| public.terms | 1,8 (2/0,6) | 1,4 (1/0,2) | cache hit, query 2→1 |
| resident.dashboard | 25,4 (17/14,6) | 16,8 (16/5,6) | 1,5× lebih cepat, waktu query turun 62% |
| admin.reports.month | 20,5 (10/7,2) | 21,3 (10/7,5) | tidak berubah (sudah efisien) |
| admin.reports.all | 33,1 (10/19,4) | 33,5 (10/19,0) | tidak berubah (sudah efisien) |
| export.ledger_csv | 475 (79/233) | 325 (19/99) | **1,5× lebih cepat, query 79→19** |
| admin.weighing | 9,9 (5/1,6) | 10,8 (5/1,7) | tidak berubah (sudah efisien) |
| admin.audit_log | 9,4 (4/4,2) | 7,4 (4/2,0) | sedikit lebih cepat |
| resident.riwayat | 13,7 (8/4,8) | 13,5 (8/4,6) | tidak berubah (sudah efisien) |

Sisa biaya `inventory_summary` (±190 ms pada 8.900 item) didominasi sort ±8.000 baris lot di PostgreSQL (±36 ms) dan hidrasi/pembangunan struktur lot di PHP — keduanya linier terhadap volume dan masih jauh di dalam budget untuk halaman admin. Pengurangan lebih lanjut dimungkinkan dengan memfilter lot yang sudah habis di SQL, tetapi tidak dikejar karena menambah risiko deviasi FIFO tanpa kebutuhan nyata pada volume produksi.

Angka sesudah diisi dari `docs/benchmarks/bench-after.json` — lihat berkas tersebut untuk data lengkap termasuk min/max.

## 4. Regression testing

Seluruh pengujian berjalan di database testing terisolasi `bank_sampah_testing` (dijaga hard-guard di `tests/TestCase.php`), bukan produksi.

* `tests/Feature/InventoryServiceGoldenTest.php` — golden-master FIFO + invariant pembukuan.
* `tests/Feature/PublicSiteCacheTest.php` — hit/miss cache, invalidasi setoran & kategori, isolasi tenant.
* `tests/Feature/AssetVersioningTest.php` — format URL berversi + SRI utuh.
* Suite lengkap: 493 test / 2.601 assertion — hijau.
* Assertion keamanan CSP/SRI di `AuditRegressionTest` disesuaikan dengan format URL berversi tanpa mengendurkan maksud pengujian (regex tetap menuntut `integrity="sha384-"` melekat pada aset berversi).

## 5. Deployment ke produksi

Tidak ada migrasi database baru dan tidak ada dependency baru pada perubahan ini. Prosedur memakai tooling yang sudah ada:

```bash
# di VPS
cd /var/www/bank-sampah
bash deploy/deploy.sh
```

`deploy.sh` sudah mencakup: maintenance mode → git pull → composer install → `optimize:clear` → migrate (no-op) → `optimize` → `queue:restart` → reload PHP-FPM → health check `/up`. Dua hal tambahan khusus perubahan ini:

1. **Queue worker.** Bila worker belum pernah diaktifkan, jalankan ulang provisioning bagian supervisor atau set `ENABLE_QUEUE_WORKER=1` saat setup; pastikan `.env` produksi memakai `QUEUE_CONNECTION=database`. Verifikasi: `supervisorctl status` dan `php artisan queue:monitor database:default`. Jika memilih tetap `sync` (tanpa worker), pengiriman WhatsApp berjalan dalam request web — perilaku lama, bukan regresi.
2. **Cache publik** memakai cache store database yang sudah ada; tidak ada langkah tambahan. Entri basi kedaluwarsa sendiri maksimal 24 jam; invalidasi berjalan otomatis dari titik mutasi.

Verifikasi pasca-deploy:

```bash
bash deploy/verify-production.sh
curl -sI https://domain-anda/ | grep -i cache   # security headers utuh
# buka beranda dua kali — pemuatan kedua harus lebih cepat (cache hit)
# buka dashboard admin — tidak lagi berdetik-detik
```

## 6. Rollback

Perubahan bersifat backward-compatible penuh (tanpa migrasi, tanpa perubahan kontrak data):

```bash
cd /var/www/bank-sampah
php artisan down
git revert <rentang-commit-optimasi>   # atau: git checkout <commit-sebelumnya> -- .
composer install --no-dev --optimize-autoloader
php artisan optimize:clear && php artisan optimize
php artisan queue:restart || true
php artisan up
```

Catatan rollback:

* Cache publik berversi tidak meninggalkan state berbahaya; entri yatim kedaluwarsa sendiri. Bila ragu: `php artisan cache:clear`.
* Bila ingin mematikan worker kembali: set `QUEUE_CONNECTION=sync` di `.env` dan `ENABLE_QUEUE_WORKER=0` lalu jalankan ulang bagian supervisor `setup-vps.sh` (atau `supervisorctl stop bank-sampah-worker:*`). Antrean database yang tersisa tidak hilang dan akan diproses bila worker dinyalakan lagi.
* Asset versioning murni additif — rollback cukup mengembalikan template; URL lama tanpa `?v` tetap dilayani Nginx seperti sebelumnya.

## 7. Batasan & keputusan sadar

* Ringkasan inventaris sengaja **tidak** di-cache: berubah pada setiap setoran sehingga hit-rate rendah dan risiko basi tinggi; perhitungan ulang sudah cukup cepat.
* `EnsureCredentialsAreCurrent` dan penghitungan notifikasi warga tidak di-cache — kesegaran kredensial adalah fitur keamanan.
* Scope `forTenant` generik tidak diubah; hanya jalur panas inventory yang memakai join eksplisit. Denormalisasi `tenant_id` ke `transactions`/`transaction_items` dievaluasi dan **ditolak** karena risiko isolasi tenant bila ada satu titik tulis yang terlewat tidak sebanding dengan keuntungannya saat ini.
* Memori ringkasan inventaris tumbuh linier terhadap jumlah item tenant (±9000 item ≈ beberapa MB sekali proses) — masih jauh di bawah budget worker PHP-FPM; bila volume tumbuh satu orde lagi, saring lot yang sudah habis di SQL.
