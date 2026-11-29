# Si-BankSampah

Aplikasi bank sampah RT/RW untuk pendaftaran warga, penimbangan sampah, tabungan, pencairan, persediaan gudang, dan penjualan ke pengepul. Pengurus dapat mengoreksi setoran dan penjualan dari panel administrasi. Laporan, bukti transaksi, dan log audit menyimpan jejak pencatatan.

## Instalasi lokal

Gunakan PHP 8.5 dengan ekstensi PDO PostgreSQL, Composer, dan PostgreSQL.

1. Salin `.env.example` ke `.env`. Buat basis data PostgreSQL lokal, lalu isi konfigurasi `DB_*` di `.env`. Atur `APP_PUBLIC_TENANT_CODE` untuk memilih unit yang tampil di beranda.
2. Jalankan `composer setup` untuk memasang dependensi, menyiapkan kunci aplikasi, dan menjalankan migrasi. Setup ulang menggunakan kunci aplikasi yang sudah ada.
3. Jalankan `php artisan bank-sampah:init` secara interaktif untuk menyiapkan akun pengurus pertama. Untuk uji coba terpisah, `php artisan db:seed` menyediakan data demo di lingkungan lokal atau testing.
4. Jalankan `composer dev`, lalu masuk sebagai pengurus untuk mengatur katalog dan jadwal. Pengurus dapat menambahkan petugas dan mengirimkan tautan aktivasi kepada warga.

## Verifikasi

Siapkan basis data PostgreSQL terpisah bernama `bank_sampah_testing` dengan akun yang memiliki izin migrasi. Jalankan `composer test`. GitHub Actions juga menjalankan `composer audit` dan `vendor/bin/pint --test` pada setiap push ke `main` dan setiap pull request.

Untuk instalasi produksi, gunakan basis data operasional tersendiri, `APP_ENV=production`, `APP_DEBUG=false`, dan `APP_URL` yang memakai HTTPS. Cookie sesi otomatis hanya dikirim lewat HTTPS di produksi. Jika aplikasi berada di belakang proxy atau load balancer, isi `TRUSTED_PROXIES` dengan alamat proxy tersebut agar pembatasan percobaan login dan log audit memakai IP pengguna yang sebenarnya. Pertahankan `APP_KEY` saat memperbarui aplikasi agar data pencairan yang terenkripsi tetap terbaca.

## Otorisasi pencairan

Operator yang memiliki akses terminal dan terpisah dari pengurus pencairan memverifikasi identitas warga secara langsung. Jalankan `php artisan bank-sampah:issue-withdrawal-key UUID_WARGA` dan serahkan kunci yang ditampilkan sekali itu langsung kepada warga. Gunakan proses yang sama untuk mengganti kunci yang hilang. PIN dan kunci pencairan sama-sama diperlukan untuk membuat kode persetujuan.

Jalankan `php artisan schedule:run` setiap menit melalui penjadwal server agar persetujuan kedaluwarsa dibersihkan. Saat memperbarui instalasi lama, migrasi membatalkan kode persetujuan yang belum dipakai. Pencairan yang sudah dicatat tetap dapat ditinjau di panel pengurus.

## Cadangan data

Basis data menyimpan saldo dan riwayat keuangan warga, jadi cadangkan setiap hari.

1. Jadwalkan pencadangan harian lewat cron atau penjadwal tugas server, misalnya `pg_dump --format=custom --file=/srv/cadangan/bank_sampah-2026-11-27.dump bank_sampah`. Ganti tanggal pada nama berkas sesuai hari pencadangan.
2. Salin berkas cadangan ke penyimpanan di luar server aplikasi. Simpan cadangan harian selama 14 hari dan satu cadangan per bulan selama setahun.
3. Simpan `APP_KEY` di tempat aman yang terpisah dari berkas cadangan. Tanpa kunci yang sama, tujuan pencairan yang terenkripsi tidak bisa dibaca setelah data dipulihkan.
4. Uji pemulihan sebulan sekali ke basis data terpisah: `createdb bank_sampah_uji_pulih`, lalu `pg_restore --no-owner --dbname=bank_sampah_uji_pulih /srv/cadangan/bank_sampah-2026-11-27.dump`. Periksa bahwa saldo warga dan laporan bulan terakhir sesuai.
5. Berkas cadangan berisi data pribadi warga. Batasi aksesnya hanya untuk pengurus yang bertanggung jawab atas server.
