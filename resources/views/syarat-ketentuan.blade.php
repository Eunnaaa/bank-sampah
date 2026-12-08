@extends('layouts.app')

@section('content')
<main class="terms-page">
    <section class="terms-hero">
        <div class="terms-hero-inner">
            <span class="terms-badge">Dokumen Operasional Resmi</span>
            <h1>Syarat &amp; Ketentuan</h1>
            <p>Ketentuan operasional, standar penimbangan, hak nasabah, dan transparansi pengelolaan bank sampah di lingkungan warga.</p>
        </div>
    </section>

    <section class="terms-content">
        <div class="terms-grid">
            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">01</span>
                    <h2>Ketentuan Umum &amp; Keanggotaan</h2>
                </div>
                <p>Layanan Bank Sampah terbuka bagi seluruh warga di lingkungan RT/RW yang dilayani serta komunitas binaan yang telah terdaftar dalam basis data resmi.</p>
                <ul>
                    <li>Setiap kepala keluarga/rumah tangga berhak memiliki 1 nomor rekening nasabah berbasis nomor telepon seluler aktif.</li>
                    <li>Warga wajib menjaga kerahasiaan 4-digit PIN keamanan untuk mengakses portal saldo mandiri.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">02</span>
                    <h2>Kriteria &amp; Pemilahan Sampah</h2>
                </div>
                <p>Sampah yang dapat disetorkan harus memenuhi standar mutu dan kebersihan dasar:</p>
                <ul>
                    @forelse($guidedCategories as $category)
                        <li><strong>{{ $category->name }}:</strong> {{ $category->sortingGuide() }}</li>
                    @empty
                        <li><strong>Plastik &amp; Botol:</strong> Bersih dari sisa cairan manis/minyak dan dikempeskan bila memungkinkan.</li>
                        <li><strong>Kardus &amp; Kertas:</strong> Kering, tidak terkena air, minyak, atau lumpur.</li>
                        <li><strong>Minyak Jelantah:</strong> Bebas endapan makanan berat dan dikemas dalam wadah tertutup rapat.</li>
                    @endforelse
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">03</span>
                    <h2>Standar Penimbangan &amp; Transparansi</h2>
                </div>
                <p>Penimbangan dilakukan secara terbuka di hadapan nasabah menggunakan timbangan yang telah dikalibrasi berkala oleh pengurus.</p>
                <ul>
                    <li>Hasil timbangan dicatat digital secara real-time ke dalam sistem buku kas RT.</li>
                    <li>Nasabah berhak menerima rincian bukti setoran digital via WhatsApp seketika setelah penimbangan selesai.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">04</span>
                    <h2>Penetapan Harga &amp; Saldo Tabungan</h2>
                </div>
                <p>Harga per unit mengacu pada katalog harga resmi yang berlaku pada saat transaksi dicatat.</p>
                <ul>
                    <li>Perubahan harga di masa mendatang tidak mempengaruhi nilai saldo dari transaksi yang telah berhasil dicatat.</li>
                    <li>Saldo tabungan tidak dikenakan biaya administrasi bulanan dan tidak memiliki masa kedaluwarsa selama program beroperasi.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">05</span>
                    <h2>Pencairan Saldo Tabungan</h2>
                </div>
                <p>Nasabah dapat mengajukan pencairan tunai di Pos RT, atau transfer ke rekening atas namanya, melalui menu Pencairan.</p>
                <ul>
                    <li>Nasabah memasukkan nominal dan PIN. Pengurus memeriksa saldo dan ketersediaan kas sebelum menyetujui pengajuan.</li>
                    <li>Saldo ditahan setelah pengajuan disetujui. Nasabah dapat mengambil uang tunai pada jam layanan Pos RT.</li>
                    <li>Nasabah membawa identitas dan membuat kode ambil sekali pakai dengan PIN dan kunci pencairan. Kode berlaku 10 menit.</li>
                    <li>Bukti terbit setelah pengurus mengonfirmasi penyerahan uang tunai. Pembatalan mengembalikan saldo yang ditahan.</li>
                    <li>Rekening transfer baru dapat dipakai setelah petugas memverifikasinya secara langsung dengan kartu identitas nasabah. Pengurus mengunggah bukti transfer yang dapat dilihat nasabah di riwayat pencairan.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">06</span>
                    <h2>Perlindungan Data Pribadi (UU PDP)</h2>
                </div>
                <p>Pengurus berkomitmen melindungi data pribadi warga mencakup nama, nomor WhatsApp, nomor rumah, dan catatan transaksi.</p>
                <ul>
                    <li>Data warga digunakan semata-mata untuk keperluan operasional bank sampah dan pencatatan buku kas warga RT.</li>
                    <li>Data tidak diperjualbelikan atau dibagikan kepada pihak ketiga komersial.</li>
                    <li>Warga dapat mengunduh salinan datanya kapan saja dari menu Profil di portal warga.</li>
                    <li>Setelah menonaktifkan akun, warga dapat meminta pengurus RT menghapus identitasnya. Catatan nominal transaksi tetap disimpan tanpa nama untuk keperluan pembukuan.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">07</span>
                    <h2>Audit &amp; Transparansi Kas</h2>
                </div>
                <p>Setoran dan pencairan baru disimpan bersama perubahan saldo dan log audit digital agar dapat ditelusuri. Jika pencatatan audit gagal, perubahan saldo dibatalkan.</p>
                <ul>
                    <li>Pengurus menyajikan laporan rekapitulasi secara transparan dalam musyawarah warga RT secara berkala.</li>
                </ul>
            </article>

            <article class="terms-card">
                <div class="terms-card-header">
                    <span class="terms-num">08</span>
                    <h2>Penyelesaian Kendala &amp; Perubahan</h2>
                </div>
                <p>Apabila terdapat selisih penimbangan atau kendala akses akun, nasabah dapat menghubungi petugas piket atau Ketua RT setempat untuk penelusuran buku besar.</p>
            </article>
        </div>
    </section>
</main>
@endsection
