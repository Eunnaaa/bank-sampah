# Si-BankSampah

Aplikasi bank sampah RT/RW untuk pendaftaran warga, penimbangan sampah, tabungan, pencairan, persediaan gudang, dan penjualan ke pengepul. Pengurus dapat mengoreksi setoran dan penjualan dari panel administrasi. Laporan, bukti transaksi, dan log audit menyimpan jejak pencatatan.

## Instalasi lokal

Gunakan PHP 8.5 dengan ekstensi PDO PostgreSQL, Composer, dan PostgreSQL.

1. Salin `.env.example` ke `.env`. Buat basis data PostgreSQL lokal, lalu isi konfigurasi `DB_*` di `.env`. Atur `APP_PUBLIC_TENANT_CODE` untuk memilih unit yang tampil di beranda.
2. Jalankan `composer setup` untuk memasang dependensi, menyiapkan kunci aplikasi, dan menjalankan migrasi. Setup ulang menggunakan kunci aplikasi yang sudah ada.
3. Jalankan `php artisan bank-sampah:init` secara interaktif untuk menyiapkan akun pengurus pertama. Untuk uji coba terpisah, `php artisan db:seed` menyediakan data demo di lingkungan lokal atau testing. Sebagai alternatif migrasi, `database/bank_sampah.sql` berisi struktur basis data beserta data demo yang dapat diimpor ke basis data kosong dengan `psql -d bank_sampah -f database/bank_sampah.sql`.
4. Jalankan `composer dev`, lalu masuk sebagai pengurus untuk mengatur katalog dan jadwal. Pengurus dapat menambahkan petugas dan mengirimkan tautan aktivasi kepada warga.

## Verifikasi

Siapkan basis data PostgreSQL terpisah bernama `bank_sampah_testing` dengan akun yang memiliki izin migrasi. Jalankan `composer test`. GitHub Actions juga menjalankan `composer audit` dan `vendor/bin/pint --test` pada setiap push ke `main` dan setiap pull request.

Untuk instalasi produksi, gunakan basis data operasional tersendiri, `APP_ENV=production`, `APP_DEBUG=false`, dan `APP_URL` yang memakai HTTPS. Cookie sesi otomatis hanya dikirim lewat HTTPS di produksi. Jika aplikasi berada di belakang proxy atau load balancer, isi `TRUSTED_PROXIES` dengan alamat proxy tersebut agar pembatasan percobaan login dan log audit memakai IP pengguna yang sebenarnya. Pertahankan `APP_KEY` saat memperbarui aplikasi agar data pencairan yang terenkripsi tetap terbaca.

Isi `SESSION_ENCRYPT=true` agar kode persetujuan dan kunci pencairan yang sempat disimpan di sesi tidak tersimpan sebagai teks biasa di tabel `sessions`. Gunakan `LOG_LEVEL=warning` atau lebih tinggi di produksi. Jika `APP_KEY` harus diganti, pindahkan kunci lama ke `APP_PREVIOUS_KEYS` agar data terenkripsi yang sudah ada tetap terbaca. Alpine.js dan huruf disajikan dari `public/js` dan `public/fonts`, jadi peramban warga tidak perlu menghubungi CDN pihak ketiga.

## Akun pengurus

Jika pengurus lupa kata sandi atau tidak bisa masuk, operator menjalankan `php artisan bank-sampah:reset-admin-password NOMOR_WHATSAPP` secara interaktif. Semua sesi pengurus tersebut dikeluarkan. Untuk menambah pengurus kedua atau pengganti, jalankan `php artisan bank-sampah:add-admin`. Kedua perintah tercatat di log audit.

## Operasional bank sampah

- **Manajemen Sampah**: menu ini berisi katalog komoditas dan harga beli. Petugas dan pengurus dapat memperbarui harga beli; setiap perubahan tercatat di log audit. Hanya pengurus yang dapat menambah, mengubah, menonaktifkan, atau menghapus komoditas. Pengurus juga dapat mengisi kondisi sampah yang diterima dan cara menyiapkannya. Warga melihat panduan ini saat memilih komoditas di Ajukan Setoran, dan halaman Syarat & Ketentuan menampilkannya untuk RT publik. Ambang siap angkut diisi dalam satuan komoditas, misalnya 30 kg kardus atau 20 liter jelantah. Gudang menandai Siap Angkut saat stok mencapai ambang itu. Komoditas yang pernah dipakai dalam setoran, penjualan, opname, atau pengajuan setoran warga hanya dinonaktifkan, tidak dihapus.
- **Stok opname**: di menu Gudang & Pengepul, pengurus mencatat berat hasil timbang ulang. Susut dihapus dari stok paling lama beserta nilai modalnya. Kelebihan stok masuk tanpa modal.
- **Buku Kas RT**: kas fisik dihitung dari penjualan ke pengepul dan pemasukan manual, dikurangi pencairan yang disalurkan dan biaya operasional. Halaman ini juga menunjukkan titipan warga dan dana bebas RT.
- **Tabungan Hari Raya** hanya dapat dicairkan pada periode yang dibuka pengurus di menu Pencairan. Warga bertabungan **Sedekah** dapat menyedekahkan saldonya ke kas RT dengan PIN.
- **Perangkat pos**: centang "Perangkat bersama" saat masuk agar sesi warga keluar otomatis setelah 3 menit tidak aktif. Struk setoran dan bukti pencairan dapat dicetak dari panel.
- **RT baru**: jalankan `php artisan bank-sampah:add-tenant` untuk membuat bank sampah RT lain beserta pengurus pertamanya.
- **Jadwal dan petugas penimbangan**: saat menambah jadwal di menu Jadwal, pengurus dapat memilih petugas bertugas. Di halaman Ajukan Setoran, warga memilih jadwal (lengkap dengan nama petugasnya) atau datang di jam layanan pos. Di halaman Timbang, petugas dapat menyaring antrean ke "Jadwal saya". Petugas yang dinonaktifkan dilepas dari jadwal yang belum berjalan.

## Otorisasi pencairan

Petugas memverifikasi identitas warga secara langsung, lalu menerbitkan kunci pencairan dari menu Warga di panel dengan tombol *Terbitkan Kunci* (atau *Ganti Kunci* untuk kunci yang hilang). Hanya akun petugas yang dapat menerbitkan kunci. Pengurus bisa mengatur ulang PIN warga, jadi setiap reset PIN atau aktivasi ulang akun oleh pengurus otomatis membatalkan kunci pencairan warga tersebut. Warga harus kembali ke petugas untuk mendapat kunci baru. Pemisahan ini hanya berlaku jika akun petugas dipegang orang lain. Pengurus juga dapat membuat akun petugas, dan setiap pembuatan akun petugas, penerbitan kunci, serta reset PIN tercatat di log audit, jadi periksa log tersebut secara berkala. Kunci ditampilkan sekali dan harus diserahkan langsung kepada warga. PIN dan kunci pencairan sama-sama diperlukan untuk membuat kode persetujuan.

Untuk RT yang belum memiliki petugas, operator dengan akses terminal dapat menjalankan `php artisan bank-sampah:issue-withdrawal-key UUID_WARGA`.

Warga mengisi nominal dan PIN di menu Pencairan untuk mengajukan uang tunai. Pengurus memeriksa saldo dan kas tersedia, lalu menyetujui pengajuan untuk menahan saldo. Warga mengambil uang di Pos RT saat jam layanan. Di pos, warga membuat kode ambil dengan PIN dan kunci pencairan, lalu menunjukkan kode dan identitas kepada pengurus. Pengurus mencatat penyerahan uang untuk menerbitkan bukti. Pengurus memilih alasan jika menolak atau membatalkan pengajuan. Pembatalan dana yang sudah ditahan mengembalikan saldo warga.

Jalankan `php artisan schedule:run` setiap menit melalui penjadwal server agar kode ambil kedaluwarsa dibersihkan. Pencairan transfer dan dompet digital yang sudah ditahan sebelum peralihan dapat diselesaikan atau dibatalkan dari panel pengurus. Penyelesaiannya juga memerlukan bukti transfer.

## Pencairan transfer bank

Warga mengisi rekening atas namanya (bank, nomor rekening, nama pemilik) dengan PIN di menu Pencairan. Rekening baru bisa dipakai setelah petugas memverifikasinya di menu Warga, saat warga hadir membawa kartu identitas dan buku tabungan atau aplikasi bank. Pengurus tidak dapat memverifikasi rekening. Jadi orang yang hanya mengetahui PIN warga tidak bisa mengalihkan dana ke rekening lain. Setiap penggantian rekening harus diverifikasi ulang. Jika RT belum memiliki petugas, pencairan hanya tersedia tunai.

Setelah rekening terverifikasi, warga dapat memilih metode transfer saat mengajukan pencairan. Pengurus menyetujui pengajuan untuk menahan saldo, mentransfer dana di luar aplikasi, lalu mengunggah bukti transfer (JPG, PNG, atau PDF, maksimal 2 MB) beserta nomor referensi. Bukti wajib diunggah sebelum pencairan ditandai selesai. Bukti disimpan di `storage/app/private/bukti-transfer` dan hanya bisa dibuka oleh pengurus RT tersebut dan warga pemilik transaksi. Nomor rekening disimpan terenkripsi. Setelah pencairan selesai, nomor rekening hanya tampil tersamar (4 digit terakhir).

Saat pengurus menandai pencairan transfer sudah ditransfer, bukti transfer dan rinciannya otomatis dikirim ke WhatsApp warga lewat [Fonnte](https://fonnte.com). Isi `FONNTE_TOKEN` di `.env` dengan token perangkat Fonnte. Pengiriman file memerlukan paket Fonnte yang mendukung parameter `file`. Pengiriman berjalan di antrean, jadi jalankan `php artisan queue:work` terus-menerus, misalnya lewat Supervisor di server. Riwayat pencairan menampilkan status pengiriman, dan pengurus dapat menekan **Kirim Ulang ke WhatsApp** jika gagal. Pengiriman tidak diulang otomatis supaya warga tidak menerima pesan ganda. Jika `FONNTE_TOKEN` kosong, tidak ada pesan yang dikirim.

Di Aturan Pencairan, pengurus dapat mengisi nominal minimum per pencairan dan nominal minimum khusus transfer. Pengecualian untuk mencairkan seluruh sisa saldo tidak berlaku pada minimum transfer, karena sisa kecil tetap bisa dicairkan tunai. Transfer mengurangi kas RT yang sama dengan pencairan tunai. Biaya transfer bank dicatat sebagai biaya di Buku Kas.

## Cadangan data

Basis data menyimpan saldo dan riwayat keuangan warga, jadi cadangkan setiap hari.

1. Jadwalkan pencadangan harian lewat cron atau penjadwal tugas server, misalnya `pg_dump --format=custom --file=/srv/cadangan/bank_sampah-2026-11-27.dump bank_sampah`. Ganti tanggal pada nama berkas sesuai hari pencadangan.
2. Salin berkas cadangan ke penyimpanan di luar server aplikasi. Simpan cadangan harian selama 14 hari dan satu cadangan per bulan selama setahun.
3. Simpan `APP_KEY` di tempat aman yang terpisah dari berkas cadangan. Tanpa kunci yang sama, tujuan pencairan yang terenkripsi tidak bisa dibaca setelah data dipulihkan.
4. Uji pemulihan sebulan sekali ke basis data terpisah: `createdb bank_sampah_uji_pulih`, lalu `pg_restore --no-owner --dbname=bank_sampah_uji_pulih /srv/cadangan/bank_sampah-2026-11-27.dump`. Periksa bahwa saldo warga dan laporan bulan terakhir sesuai.
5. Cadangkan juga folder `storage/app/private/bukti-transfer` bersama basis data, karena bukti transfer tidak tersimpan di basis data.
6. Berkas cadangan berisi data pribadi warga. Batasi aksesnya hanya untuk pengurus yang bertanggung jawab atas server.

## Proses latar belakang

Dua proses harus berjalan terus selain server web:

- **Antrean**, untuk mengirim bukti transfer ke WhatsApp. Lokal: `composer queue`. Server: jalankan `php artisan queue:work --tries=1` lewat Supervisor atau systemd agar hidup kembali saat mati, dan jalankan `php artisan queue:restart` setiap kali kode diperbarui.
- **Penjadwal**, untuk membersihkan kode ambil kedaluwarsa dan menandai jadwal yang sudah lewat. Lokal: `composer scheduler`. Server: tambahkan cron `* * * * * cd /path/ke/aplikasi && php artisan schedule:run >> /dev/null 2>&1`.

