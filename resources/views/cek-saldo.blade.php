@extends('layouts.app')

@section('content')
<main class="balance-page" x-data="{
    showPin: false,
    showChangePin: false
}">
    <section class="balance-search-hero">
        <div class="balance-search-inner">
            <div class="public-eyebrow">
                <span><x-icon name="credit-card" size="16" /></span> Layanan mandiri warga
            </div>
            <h1>Cek saldo<br><em>tabungan sampah.</em></h1>
            <p>Masukkan nomor WhatsApp dan 4 digit PIN keamanan Anda untuk melihat saldo dan riwayat setoran.</p>

            @if(session('error'))
            <div class="alert alert-danger" style="margin-bottom: 20px;">
                <span><x-icon name="alert-triangle" size="16" /></span> {{ session('error') }}
            </div>
            @endif

            @if(session('success'))
            <div class="alert alert-success" style="margin-bottom: 20px;">
                <span><x-icon name="check" size="16" /></span> {{ session('success') }}
            </div>
            @endif

            <!-- Form Cek Saldo -->
            <form class="balance-search-form" action="{{ route('balance.search') }}" method="POST">
                @csrf
                <div class="balance-field-group">
                    <label for="phone" class="balance-label">Nomor WhatsApp terdaftar</label>
                    <div class="balance-input-row">
                        <span class="balance-prefix">+62</span>
                        <input
                            id="phone"
                            name="phone"
                            type="tel"
                            value="{{ old('phone') }}"
                            placeholder="812 3456 7890"
                            required
                        >
                    </div>
                </div>

                <div class="balance-field-group">
                    <label for="resident-pin" class="balance-label">
                        <span><x-icon name="key" size="16" /> PIN Keamanan Warga (4 Digit)</span>
                    </label>
                    <div class="balance-input-row">
                        <span class="balance-prefix"><x-icon name="lock" size="16" /></span>
                        <input
                            id="resident-pin"
                            name="pin"
                            :type="showPin ? 'text' : 'password'"
                            inputmode="numeric"
                            maxlength="4"
                            placeholder="••••"
                            required
                        >
                        <button type="button" class="pin-toggle-btn" @click="showPin = !showPin">
                            <span x-text="showPin ? 'Sembunyikan' : 'Lihat'"></span>
                        </button>
                    </div>
                </div>

                <button type="submit" class="balance-submit-button">
                    <span><x-icon name="search" size="16" /></span>
                    <span>Cari Saldo Tabungan</span>
                    <span>→</span>
                </button>
            </form>
        </div>
    </section>

    <!-- Kartu Hasil Saldo Nasabah -->
    @if(isset($result) && $result)
    <section class="balance-result-section">
        <div class="balance-result-wrap">
            <!-- Kartu Saldo Hijau Forest -->
            <div class="resident-balance-card">
                <div class="balance-card-background"><x-icon name="recycle" size="140" /></div>
                <div class="balance-card-top">
                    <span>REKENING WARGA</span>
                    <button type="button" @click="showChangePin = true" style="background: none; border: none; color: #d8efde; cursor: pointer; font-size: 13px; font-weight: 700; text-decoration: underline;">
                        <x-icon name="key" size="14" /> Ganti PIN
                    </button>
                </div>
                <p>Saldo Tabungan Tersedia</p>
                <strong>Rp {{ number_format($result->balance, 0, ',', '.') }}</strong>
                <div class="balance-card-owner">
                    <span><x-icon name="user" size="16" /></span>
                    <div>
                        <small>{{ $result->full_name }}</small>
                        <b>{{ $result->household_code }} · {{ $result->phone_number }}</b>
                    </div>
                </div>
            </div>

            <!-- Kartu Riwayat Mutasi Transaksi -->
            <div class="balance-history-card">
                <div class="history-card-head">
                    <div>
                        <span class="section-label">BUKU MUTASI</span>
                        <h2>Riwayat Transaksi Terkini</h2>
                    </div>
                    <span class="history-count">{{ count($transactions) }} Transaksi</span>
                </div>

                <div class="history-list">
                    @forelse($transactions as $tx)
                    <div class="history-item">
                        <div class="history-icon">
                            @if($tx->type === 'deposit')
                                <x-icon name="deposit" size="18" />
                            @else
                                <x-icon name="withdrawal" size="18" />
                            @endif
                        </div>
                        <div class="history-description">
                            <strong>{{ $tx->reversal_of_id ? $tx->reversalLabel() : ($tx->type === 'deposit' ? 'Setoran Sampah Terpilah' : $tx->withdrawalChannelLabel()) }}</strong>
                            <span>{{ $tx->posted_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }} · Petugas: {{ $tx->officer?->full_name ?? 'Petugas RT' }}</span>
                            @if($tx->items->count() > 0)
                            <span style="font-size: 11.5px; color: #2e7d32;">
                                @foreach($tx->items as $it)
                                    {{ $it->category?->name }} ({{ $it->weight }} {{ $it->category?->unit }}){{ !$loop->last ? ' · ' : '' }}
                                @endforeach
                            </span>
                            @endif
                        </div>
                        <div class="history-value">
                            <strong style="color: {{ $tx->increasesBalance() ? '#1b5e20' : '#c62828' }};">
                                {{ $tx->increasesBalance() ? '+' : '-' }}Rp {{ number_format(abs($tx->total_amount), 0, ',', '.') }}
                            </strong>
                            <span>{{ $tx->increasesBalance() ? 'Kredit Masuk' : 'Debit Keluar' }}</span>
                        </div>
                    </div>
                    @empty
                    <div class="no-history">Belum ada riwayat mutasi transaksi tercatat.</div>
                    @endforelse
                </div>
            </div>
        </div>

        <!-- Modal Ganti PIN -->
        <dialog class="overlay modal-overlay" x-dialog="showChangePin" aria-labelledby="change-pin-title">
            <div class="modal-card">
                <div class="modal-head">
                    <h3 id="change-pin-title">Ganti PIN Mandiri</h3>
                    <button type="button" class="modal-close" aria-label="Tutup" @click="showChangePin = false">&times;</button>
                </div>
                <form action="{{ route('balance.change-pin') }}" method="POST">
                    @csrf
                    <input type="hidden" name="resident_id" value="{{ $result->id }}">
                    <div class="form-group">
                        <label for="change-pin-current-pin">PIN Saat Ini (4 Digit)</label>
                        <input autofocus id="change-pin-current-pin" type="password" name="current_pin" maxlength="4" class="calc-input" required>
                    </div>
                    <div class="form-group" style="margin-top: 10px;">
                        <label for="change-pin-new-pin">PIN Baru (4 Digit)</label>
                        <input id="change-pin-new-pin" type="password" name="new_pin" maxlength="4" class="calc-input" required>
                    </div>
                    <div class="form-group" style="margin-top: 10px;">
                        <label for="change-pin-new-pin-confirmation">Ulangi PIN Baru</label>
                        <input id="change-pin-new-pin-confirmation" type="password" name="new_pin_confirmation" maxlength="4" class="calc-input" required>
                    </div>
                    <div class="modal-actions" style="margin-top: 20px;">
                        <button type="button" class="secondary-button" @click="showChangePin = false">Batal</button>
                        <button type="submit" class="primary-button">Simpan PIN Baru</button>
                    </div>
                </form>
            </div>
        </dialog>
    </section>
    @else
    <!-- Panduan & FAQ Layanan Cek Saldo Mandiri (Saat Belum Ada Pencarian) -->
    <section class="balance-guide-section">
        <div class="guide-section-header">
            <span class="section-label">PANDUAN LAYANAN MANDIRI</span>
            <h2>Kemudahan Cek Saldo &amp; Tabungan Warga</h2>
            <p>Akses informasi saldo dan catatan setoran sampah terpilah Anda secara aman, cepat, dan transparan dari rumah.</p>
        </div>

        <div class="guide-features-grid">
            <div class="guide-feature-card">
                <div class="guide-feature-icon"><x-icon name="smartphone" size="24" /></div>
                <h3>1. No. WhatsApp Terdaftar</h3>
                <p>Gunakan nomor handphone yang Anda daftarkan saat pertama kali menyetor sampah pilahan di pos timbang RT.</p>
            </div>

            <div class="guide-feature-card">
                <div class="guide-feature-icon"><x-icon name="lock" size="24" /></div>
                <h3>2. PIN Keamanan 4 Digit</h3>
                <p>PIN rahasia menjaga keamanan data dan privasi saldo tabungan Anda. Jaga kerahasiaannya dengan baik.</p>
            </div>

            <div class="guide-feature-card">
                <div class="guide-feature-icon"><x-icon name="home" size="24" /></div>
                <h3>3. Aktivasi Mandiri Perdana</h3>
                <p>Nasabah baru yang belum memiliki PIN membuat PIN sendiri dengan membuka tautan undangan sekali pakai dari pengurus RT.</p>
            </div>
        </div>

        <div class="guide-section-header" style="margin-bottom: 24px;">
            <span class="section-label">PERTANYAAN UMUM</span>
            <h2>Informasi Bantuan Nasabah</h2>
        </div>

        <div class="guide-faq-grid">
            <div class="guide-faq-card">
                <h4><x-icon name="help-circle" size="16" /> Bagaimana jika saya lupa PIN 4 digit?</h4>
                <p>Pengurus RT atau administrator bank sampah dapat membantu mengatur ulang PIN Anda melalui sistem dasbor pengurus dengan cepat dan aman.</p>
            </div>

            <div class="guide-faq-card">
                <h4><x-icon name="help-circle" size="16" /> Kapan saldo tabungan bisa dicairkan?</h4>
                <p>Pencairan uang tunai dapat dilakukan kapan saja melalui bendahara pada jadwal penimbangan rutin atau acara pencairan bersama warga.</p>
            </div>

            <div class="guide-faq-card">
                <h4><x-icon name="help-circle" size="16" /> Apakah ada potongan biaya administrasi?</h4>
                <p>Sama sekali tidak ada! Rekening bank sampah warga 100% bebas biaya bulanan dan saldo Anda tidak memiliki masa kedaluwarsa.</p>
            </div>

            <div class="guide-faq-card">
                <h4><x-icon name="help-circle" size="16" /> Apakah ada bukti resmi saat menimbang?</h4>
                <p>Setiap penimbangan langsung dicatat ke sistem dan petugas mengirimkan struk digital resmi langsung ke nomor WhatsApp Anda.</p>
            </div>
        </div>

        <div class="guide-contact-banner">
            <div class="guide-contact-copy">
                <h3><x-icon name="home" size="20" /> Butuh Bantuan Rekening atau Pendaftaran Baru?</h3>
                <p>Kunjungi pos bank sampah sesuai jadwal RT Anda atau hubungi pengurus setempat.</p>
            </div>
            <div class="guide-contact-badge">
                <span><x-icon name="map-pin" size="14" /> Pos Bank Sampah RT</span>
            </div>
        </div>
    </section>
    @endif
</main>
@endsection
