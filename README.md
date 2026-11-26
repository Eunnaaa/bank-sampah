# Si-BankSampah

Aplikasi bank sampah RT/RW untuk pendaftaran warga, penimbangan sampah, tabungan, pencairan, persediaan gudang, dan penjualan ke pengepul. Pengurus dapat mengoreksi setoran dan penjualan dari panel administrasi. Laporan, bukti transaksi, dan log audit menyimpan jejak pencatatan.

## Instalasi lokal

Gunakan PHP 8.5 dengan ekstensi PDO PostgreSQL, Composer, PostgreSQL, serta Node.js 22.12 atau lebih baru.

1. Salin `.env.example` ke `.env`. Buat basis data PostgreSQL lokal, lalu isi konfigurasi `DB_*` di `.env`. Atur `APP_PUBLIC_TENANT_CODE` untuk memilih unit yang tampil di beranda.
2. Jalankan `composer setup` untuk memasang dependensi, menyiapkan kunci aplikasi, menjalankan migrasi, dan membangun aset. Setup ulang menggunakan kunci aplikasi yang sudah ada.
3. Jalankan `php artisan bank-sampah:init` secara interaktif untuk menyiapkan akun pengurus pertama. Untuk uji coba terpisah, `php artisan db:seed` menyediakan data demo di lingkungan lokal atau testing.
4. Jalankan `composer dev`, lalu masuk sebagai pengurus untuk mengatur katalog dan jadwal. Pengurus dapat menambahkan petugas dan mengirimkan tautan aktivasi kepada warga.

## Verifikasi

Siapkan basis data PostgreSQL terpisah bernama `bank_sampah_testing` dengan akun yang memiliki izin migrasi. Jalankan `composer test` dan `npm run build`.

Untuk instalasi produksi, gunakan basis data operasional tersendiri, `APP_ENV=production`, `APP_DEBUG=false`, dan `APP_URL` yang memakai HTTPS. Cookie sesi otomatis hanya dikirim lewat HTTPS di produksi. Jika aplikasi berada di belakang proxy atau load balancer, isi `TRUSTED_PROXIES` dengan alamat proxy tersebut agar pembatasan percobaan login dan log audit memakai IP pengguna yang sebenarnya. Pertahankan `APP_KEY` saat memperbarui aplikasi agar data pencairan yang terenkripsi tetap terbaca.
