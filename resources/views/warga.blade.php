@extends('layouts.app')

@section('content')
<main class="warga-page">
    <!-- Hero Banner Portal Informasi -->
    <section class="public-hero warga-hero">
        <div class="hero-orbit orbit-one"></div>
        <div class="hero-orbit orbit-two"></div>
        <div class="public-hero-inner">
            <div class="hero-copy">
                <div class="public-eyebrow">
                    <span><x-icon name="recycle" size="16" /></span> Portal Informasi &amp; Edukasi Warga
                </div>
                <h1>Portal Informasi<br><em>Si-BankSampah.</em></h1>
                <p>Pusat informasi lengkap tentang sistem pengelolaan bank sampah digital tingkat RT/RW: mulai dari panduan pemilahan, alur penimbangan, jenis tabungan, keamanan pencairan kas, hingga arsitektur transparansi data.</p>
                <div class="hero-cta-row">
                    @if(session('resident_id') || (auth()->check() && auth()->user()->role === 'resident'))
                        <a class="public-primary-cta" href="{{ route('warga.dashboard') }}">
                            <span><x-icon name="credit-card" size="18" /></span> Dashboard Saldo Warga <span>→</span>
                        </a>
                    @elseif(auth()->check() && in_array(auth()->user()->role, ['admin', 'officer']))
                        <a class="public-primary-cta" href="{{ route('admin.dashboard') }}">
                            <span><x-icon name="shield" size="18" /></span> Panel Pengurus <span>→</span>
                        </a>
                    @else
                        <a class="public-primary-cta" href="{{ route('login') }}">
                            <span><x-icon name="credit-card" size="18" /></span> Masuk Akun Warga <span>→</span>
                        </a>
                        <a class="public-text-cta" href="{{ route('register') }}">Daftar nasabah baru <span>→</span></a>
                    @endif
                </div>
                <div class="trust-row">
                    <span><x-icon name="shield" size="16" /> Transparansi Kas RT</span>
                    <span><x-icon name="scale" size="16" /> Penimbangan Real-Time</span>
                    <span><x-icon name="leaf" size="16" /> Jejak Reduksi CO2</span>
                </div>
            </div>

            <div class="hero-visual" aria-hidden="true">
                <div class="visual-disc disc-a"></div>
                <div class="visual-disc disc-b"></div>
                <div class="hero-card hero-card-main">
                    <div class="card-top">
                        <span class="card-leaf"><x-icon name="users" size="16" /></span>
                        <span>Ekosistem Digital RT/RW</span>
                        <i></i>
                    </div>
                    <strong>{{ auth()->user() ? "RT ".auth()->user()->rt." / RW ".auth()->user()->rw : "Warga RT/RW" }}</strong>
                    <small>Pencatatan, Tabungan &amp; Ekonomi Sirkular</small>
                    <div class="card-spark"><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
                </div>
                <div class="hero-card hero-card-float">
                    <span><x-icon name="scale" size="20" /></span>
                    <div>
                        <strong>Pos Penimbangan</strong>
                        <small>Struk digital &amp; audit terbuka</small>
                    </div>
                </div>
                <div class="hero-stamp" aria-label="Status warga aktif pilah">
                    <span>WARGA</span>
                    <strong>AKTIF</strong>
                    <small>PILAH</small>
                </div>
            </div>
        </div>
    </section>

    <!-- 4 Langkah Praktis Pemilahan Sampah -->
    <section class="steps-section">
        <div class="steps-grid">
            <article class="step-card">
                <span class="step-num">01</span>
                <h3><x-icon name="trash" size="18" /> Pilah dari Sumber</h3>
                <p>Pisahkan sampah anorganik (plastik, botol, kardus, kaleng, minyak jelantah) dari sampah organik dapur sejak di rumah.</p>
            </article>
            <article class="step-card">
                <span class="step-num">02</span>
                <h3><x-icon name="sparkles" size="18" /> Bersihkan &amp; Keringkan</h3>
                <p>Bilas sisa cairan pada botol atau kemasan plastik, dan pastikan kardus tidak basah agar harga jual maksimal.</p>
            </article>
            <article class="step-card">
                <span class="step-num">03</span>
                <h3><x-icon name="scale" size="18" /> Setor ke Pos RT</h3>
                <p>Ajukan setoran dari portal warga atau bawa langsung sampah pilahan pada jadwal penimbangan di pos bank sampah RT.</p>
            </article>
            <article class="step-card">
                <span class="step-num">04</span>
                <h3><x-icon name="credit-card" size="18" /> Saldo Otomatis Masuk</h3>
                <p>Petugas menimbang secara transparan, nominal langsung tercatat ke tabungan warga, dan struk digital dapat dikirim ke WhatsApp.</p>
            </article>
        </div>
    </section>

    <!-- Tentang Project Si-BankSampah -->
    <section class="info-portal-section" aria-labelledby="about-project-title">
        <span class="section-label">TENTANG PROJECT</span>
        <h2 id="about-project-title">Apa Itu Si-BankSampah?</h2>
        <p class="info-portal-lead">
            <strong>Si-BankSampah</strong> adalah sistem informasi manajemen bank sampah berbasis web untuk tingkat Rukun Tetangga (RT) dan Rukun Warga (RW). Platform ini menggantikan buku catatan kertas dengan pencatatan digital yang akurat, menjaga integritas saldo tabungan warga, mengelola stok gudang hingga penjualan ke pengepul, dan menyediakan pelaporan kas yang dapat diaudit secara terbuka.
        </p>

        <div class="info-grid-3">
            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="coins" size="20" /></span>
                    <span class="info-card-badge">Akurasi Finansial</span>
                </div>
                <h3>Harga Terkunci &amp; Anti-Selisih</h3>
                <p>Setiap transaksi memakai harga katalog pada saat penimbangan berlangsung (<em>price snapshot</em>) sehingga perubahan tarif berikutnya tidak mengubah saldo historis. Perhitungan memakai aritmatika bilangan bulat <em>fixed-point</em> agar bebas galat pembulatan desimal.</p>
            </article>

            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="shield" size="20" /></span>
                    <span class="info-card-badge">Audit &amp; Koreksi</span>
                </div>
                <h3>Jejak Transaksi Tidak Pernah Dihapus</h3>
                <p>Kesalahan catat setoran atau penjualan diselesaikan lewat entri koreksi berlawanan (<em>reversal</em>), bukan menghapus histori. Seluruh perubahan saldo, harga, penerbitan kunci, dan aktivitas pengurus terekam dalam log audit <em>append-only</em>.</p>
            </article>

            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="leaf" size="20" /></span>
                    <span class="info-card-badge">Dampak Ekologis</span>
                </div>
                <h3>Tabungan Sekaligus Pengurangan Emisi</h3>
                <p>Selain menambah saldo tabungan keluarga, setiap 1 kg sampah anorganik terpilah yang berhasil diselamatkan dari pembuangan terbuka dihitung setara dengan estimasi pengurangan emisi karbon sekitar <strong>2,9 kg CO<sub>2</sub></strong>.</p>
            </article>
        </div>
    </section>

    <!-- Ekosistem Peran & Fitur Lengkap -->
    <section class="info-portal-section" aria-labelledby="roles-features-title">
        <span class="section-label">FITUR &amp; PERAN PENGGUNA</span>
        <h2 id="roles-features-title">Bagaimana Sistem Ini Bekerja untuk Setiap Peran</h2>
        <p class="info-portal-lead">
            Si-BankSampah membagi akses secara jelas antara warga nasabah, petugas lapangan di pos timbang, dan pengurus RT pengelola kas serta gudang.
        </p>

        <div class="info-grid-3">
            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="user" size="20" /></span>
                    <span class="info-card-badge">Portal Nasabah</span>
                </div>
                <h3>Warga / Nasabah</h3>
                <p>Akses mandiri menggunakan nomor WhatsApp dan PIN 4 digit dari rumah maupun di posko RT.</p>
                <ul class="info-list">
                    <li><x-icon name="check" size="15" /><span><strong>Kartu QR Digital:</strong> pindai cepat oleh petugas saat menyetor sampah.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Ajukan Setoran &amp; Jadwal:</strong> rencanakan setoran dan pantau jadwal penimbangan RT.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Buku Mutasi &amp; Hak Data:</strong> cek riwayat lengkap, unduh salinan data pribadi (UU PDP), dan kirim struk ke WhatsApp.</span></li>
                </ul>
            </article>

            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="scale" size="20" /></span>
                    <span class="info-card-badge">Operasional Pos</span>
                </div>
                <h3>Petugas Lapangan</h3>
                <p>Bertugas di pos timbang saat hari penimbangan rutin berlangsung.</p>
                <ul class="info-list">
                    <li><x-icon name="check" size="15" /><span><strong>Timbang &amp; Setujui:</strong> proses antrean pengajuan warga atau catat setoran langsung dengan subtotal otomatis.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Struk Digital Instan:</strong> cetak bukti transaksi atau kirim rincian setoran ke WhatsApp nasabah.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Penerbit Kunci Pencairan:</strong> verifikasi identitas warga secara tatap muka untuk menerbitkan kunci pencairan.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Direktori &amp; Stok:</strong> melihat daftar nasabah unit RT/RW dan memantau persediaan gudang.</span></li>
                </ul>
            </article>

            <article class="info-card">
                <div class="info-card-head">
                    <span class="info-card-icon"><x-icon name="bar-chart" size="20" /></span>
                    <span class="info-card-badge">Administrasi &amp; Kas</span>
                </div>
                <h3>Pengurus RT (Admin)</h3>
                <p>Mengelola kebijakan, keuangan unit bank sampah, serta pelaporan warga.</p>
                <ul class="info-list">
                    <li><x-icon name="check" size="15" /><span><strong>Katalog &amp; Jadwal:</strong> atur komoditas aktif, tarif beli (kg/liter/unit), dan jadwal pengepulan.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Gudang FIFO &amp; Pengepul:</strong> catat penjualan B2B ke pengepul, laba kotor, serta stok opname susut/lebih.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Buku Kas &amp; Pencairan:</strong> pantau kas fisik, titipan warga, dana bebas RT, dan setujui pencairan.</span></li>
                    <li><x-icon name="check" size="15" /><span><strong>Ekspor Pembukuan:</strong> unduh workbook Excel (<code>.xlsx</code> 10 sheet), CSV, Buku Besar PDF, dan Log Audit.</span></li>
                </ul>
            </article>
        </div>
    </section>

    <!-- Alur Pencairan Tunai & Keamanan Ganda -->
    <section class="info-portal-section" aria-labelledby="withdrawal-flow-title">
        <span class="section-label">KEAMANAN PENCAIRAN</span>
        <h2 id="withdrawal-flow-title">Alur Pencairan Saldo Tunai dengan Otorisasi Ganda</h2>
        <p class="info-portal-lead">
            Penarikan saldo warga dilindungi oleh pemisahan wewenang antara pengurus dan petugas lapangan, kunci pencairan terenkripsi, serta kode ambil sekali pakai yang berlaku 10 menit.
        </p>

        <div class="info-flow-grid">
            <article class="info-flow-step">
                <span class="step-num">1</span>
                <strong>Ajukan &amp; Tahan Saldo</strong>
                <p>Warga mengajukan nominal pencairan memakai PIN di portal nasabah. Setelah pengurus memeriksa kecukupan kas dan menyetujui, saldo ditahan sementara.</p>
            </article>
            <article class="info-flow-step">
                <span class="step-num">2</span>
                <strong>Verifikasi Tatap Muka</strong>
                <p>Untuk pencairan pertama, petugas lapangan memeriksa identitas warga secara langsung dan menerbitkan Kunci Pencairan (ditampilkan satu kali).</p>
            </article>
            <article class="info-flow-step">
                <span class="step-num">3</span>
                <strong>Buat Kode Ambil 10 Menit</strong>
                <p>Di pos RT, warga memasukkan PIN dan Kunci Pencairan untuk menghasilkan kode ambil acak sementara yang berlaku 10 menit.</p>
            </article>
            <article class="info-flow-step">
                <span class="step-num">4</span>
                <strong>Penyerahan &amp; Bukti Kas</strong>
                <p>Pengurus memverifikasi kode ambil, menyerahkan uang tunai, dan mencatat status selesai sehingga bukti terbit dan buku kas RT otomatis diperbarui.</p>
            </article>
        </div>
    </section>

    @if(auth()->user()?->isOfficer())
    <!-- Direktori Warga Terdaftar -->
    <section class="directory-section">
        <div class="section-heading">
            <div>
                <span class="section-label">DIREKTORI INTERNAL RT</span>
                <h2>Daftar Nasabah Terdaftar</h2>
                <p>Warga yang berpartisipasi aktif dalam gerakan bank sampah swadaya lingkungan.</p>
            </div>
            <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                <span class="live-indicator"><x-icon name="users" size="16" /> {{ $residents->total() }} Nasabah Terdaftar</span>
                <form action="{{ route('warga') }}" method="GET" class="directory-search">
                    <span><x-icon name="search" size="16" /></span>
                    <input type="text" name="q" value="{{ $search ?? '' }}" placeholder="Cari nama atau blok rumah...">
                    <button type="submit">Cari</button>
                    @if(!empty($search))
                        <a href="{{ route('warga') }}" style="color: #64748b; font-size: 16px; font-weight: 700; text-decoration: none; padding: 0 4px;" title="Reset pencarian">&times;</a>
                    @endif
                </form>
            </div>
        </div>

        <div class="directory-grid">
            @forelse($residents as $res)
            <div class="resident-card">
                <div class="resident-avatar">{{ strtoupper(substr($res->full_name, 0, 1)) }}</div>
                <div class="resident-meta">
                    <strong>{{ $res->full_name }}</strong>
                    <span>RT {{ $res->rt }} / RW {{ $res->rw }} · {{ $res->house_number }}</span>
                </div>
                <a href="{{ route('warga.dashboard') }}" class="btn-check-balance" title="Buka Dashboard Nasabah">
                    <span><x-icon name="credit-card" size="14" /> Dashboard Warga</span>
                </a>
            </div>
            @empty
            <div class="empty-state">
                <span style="display: block; margin-bottom: 8px;"><x-icon name="search" size="36" /></span>
                <strong>Tidak ditemukan nasabah yang sesuai.</strong>
                <p style="margin: 4px 0 0; color: #64748b;">Coba cari dengan kata kunci nama nasabah atau nomor blok rumah lainnya.</p>
            </div>
            @endforelse
        </div>

        @if($residents->hasPages())
        <div class="pagination-wrapper">
            {{ $residents->links() }}
        </div>
        @endif
    </section>
    @elseif(auth()->check())
    <section class="directory-section">
        <h2>Direktori Warga</h2>
        <p>Direktori nasabah hanya dapat dibuka oleh petugas dan pengurus RT.</p>
        <a href="{{ route('warga.dashboard') }}" class="primary-button">Buka Dashboard Saya</a>
    </section>
    @else
    <section class="directory-section">
        <h2>Direktori Warga</h2>
        <p>Direktori nasabah hanya dapat dibuka oleh petugas dan pengurus RT.</p>
        <a href="{{ route('login') }}" class="primary-button">Masuk Akun</a>
    </section>
    @endif

    <!-- Banner Tautan Resmi -->
    <section class="info-portal-section info-portal-banner-wrap" aria-label="Dokumen dan Katalog">
        <div class="public-balance-banner info-portal-banner">
            <div class="balance-banner-icon"><x-icon name="book-open" size="28" /></div>
            <div>
                <span class="section-label">DOKUMEN &amp; KATALOG</span>
                <h2>Lihat Harga Beli &amp; Syarat Operasional</h2>
                <p>Cek tarif terbaru di Beranda atau pelajari aturan penimbangan, tabungan, dan perlindungan data pribadi warga.</p>
            </div>
            <div class="info-banner-actions">
                <a href="{{ route('home') }}#harga" class="public-banner-link">Katalog Harga →</a>
                <a href="{{ route('terms') }}" class="public-banner-link">Syarat &amp; Ketentuan →</a>
            </div>
        </div>
    </section>
</main>
@endsection
