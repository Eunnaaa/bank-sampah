@extends('layouts.admin')

@section('admin_content')
<div class="help-page">
    <div class="page-header">
        <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: #15803d; background: #dcfce7; padding: 2px 8px; border-radius: 6px;">
                    PUSAT BANTUAN &amp; SOP · RT {{ auth()->user()->rt ?? '05' }} / RW {{ auth()->user()->rw ?? '08' }}
                </span>
            </div>
            <h1>SOP &amp; Panduan Operasional Petugas</h1>
            <p>Pedoman standar operasional bank sampah, tata cara penimbangan, dan referensi kepatuhan RT/RW.</p>
        </div>
    </div>

    <div class="terms-grid" style="margin-top: 24px;">
        <article class="terms-card">
            <div class="terms-card-header">
                <span class="terms-num">01</span>
                <h2>SOP Penimbangan Sampah Lapangan</h2>
            </div>
            <p>Langkah baku yang harus dipatuhi oleh setiap petugas pencatat saat pos bank sampah beroperasi:</p>
            <ul>
                <li>Pastikan jarum atau layar timbangan digital berada tepat di angka 0.00 sebelum meletakkan karung/wadah.</li>
                <li>Verifikasi identitas warga nasabah melalui nomor rumah atau WhatsApp di portal petugas.</li>
                <li>Pilih jenis komoditas yang tepat. Bila terdapat kontaminasi kotoran/basah berlebih, minta warga menyortirnya terlebih dahulu.</li>
                <li>Setelah transaksi tersimpan, klik <strong>Kirim Struk WhatsApp</strong> untuk menyampaikan bukti digital langsung ke ponsel warga.</li>
            </ul>
        </article>

        <article class="terms-card">
            <div class="terms-card-header">
                <span class="terms-num">02</span>
                <h2>SOP Pencairan Saldo</h2>
            </div>
            <p>Pengajuan dicairkan tunai di Pos RT, atau ditransfer ke rekening warga yang sudah diverifikasi petugas.</p>
            <ul>
                <li>Petugas memeriksa identitas dan menerbitkan kunci pencairan dari menu Warga.</li>
                <li>Warga mengajukan nominal dengan PIN. Pengurus menyetujui pengajuan di menu Pencairan setelah memeriksa uang tunai yang tersedia dan pecahannya. Persetujuan menahan saldo.</li>
                <li>Di pos, periksa identitas warga dan minta kode ambil sekali pakai yang ia buat dengan PIN dan kunci pencairan. Kode berlaku 10 menit.</li>
                <li>Hitung uang bersama warga dan pilih <strong>Tandai Sudah Diserahkan</strong> saat menyerahkan dana. Jika batal, pilih alasan agar saldo dikembalikan.</li>
                <li>Untuk rekening transfer, petugas mencocokkan kartu identitas warga dengan buku tabungan atau aplikasi bank, lalu memilih <strong>Verifikasi Rekening</strong> di menu Warga.</li>
                <li>Untuk pencairan transfer, kirim dana ke rekening yang tertera, lalu unggah bukti transfer dan pilih <strong>Tandai Sudah Ditransfer</strong>. Catat biaya transfer bank sebagai biaya di Buku Kas.</li>
            </ul>
        </article>

        <article class="terms-card">
            <div class="terms-card-header">
                <span class="terms-num">03</span>
                <h2>Koreksi Transaksi</h2>
            </div>
            <ul>
                <li>Untuk memperbaiki setoran, buka <strong>Laporan</strong>, pilih <strong>Koreksi</strong> pada setoran terkait, lalu isi alasannya.</li>
                <li>Untuk memperbaiki penjualan, buka nota di menu <strong>Penjualan</strong>. Pastikan barang sudah kembali ke gudang atau masih tersedia sebelum memilih <strong>Balik Penjualan</strong>.</li>
                <li>Jika stok setoran sudah terjual, koreksi penjualan terkait terlebih dahulu. Mulai dari penjualan terbaru untuk komoditas itu.</li>
            </ul>
        </article>

        <article class="terms-card">
            <div class="terms-card-header">
                <span class="terms-num">04</span>
                <h2>Referensi Kebijakan &amp; Kepatuhan</h2>
            </div>
            <p>Seluruh aturan main operasional, hak perlindungan data warga sesuai UU PDP, dan pembagian hasil mengacu pada dokumen resmi:</p>
            <div style="margin-top: 14px;">
                <a href="{{ route('terms') }}" target="_blank" class="btn-outline-small" style="display: inline-flex; align-items: center; gap: 6px;">
                    <x-icon name="file-text" size="14" /> Buka Dokumen Syarat &amp; Ketentuan Resmi <span>↗</span>
                </a>
            </div>
        </article>
    </div>
</div>
@endsection
