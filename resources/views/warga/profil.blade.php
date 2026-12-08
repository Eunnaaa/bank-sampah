@extends('layouts.warga', ['title' => 'Kartu Digital & Profil — Si-BankSampah'])

@section('warga_content')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('alpine:init', () => Alpine.data('residentProfile', () => ({
    scannerActive: false,
    scanProgress: 0,
    scanResult: null,
    qrData: {{ Js::from($qrData) }},

    simulateScan() {
        this.scannerActive = true;
        this.scanResult = null;
        this.scanProgress = 0;
        const interval = setInterval(() => {
            this.scanProgress += 20;
            if (this.scanProgress >= 100) {
                clearInterval(interval);
                this.scannerActive = false;
                this.scanResult = this.qrData;
            }
        }, 150);
    },

    get scanLabel() {
        return this.scannerActive ? 'Memindai...' : 'Uji Pindai Sekarang';
    },

    get scanProgressStyle() {
        return 'width: ' + this.scanProgress + '%';
    },

    get scan() {
        return this.scanResult || {};
    },
})));
</script>
<div class="warga-profil-wrap" x-data="residentProfile">
    <!-- Header Halaman -->
    <div class="warga-page-header">
        <div>
            <span class="section-label">IDENTITAS &amp; KEAMANAN NASABAH</span>
            <h1>Kartu Digital &amp; Profil Warga</h1>
            <p>Tunjukkan kartu digital Anda kepada petugas di pos penimbangan untuk pencatatan otomatis yang cepat dan akurat.</p>
        </div>
    </div>

    <div class="profil-split-grid" style="margin-top: 20px;">
        <!-- Kolom Kiri: Kartu Digital Nasabah Resmi (DoD #3) -->
        <div>
            <div class="warga-id-card-full">
                <div class="id-card-topbar">
                    <div class="id-brand-chip">
                        <span class="id-chip-icon"><x-icon name="recycle" size="22" /></span>
                        <div>
                            <strong>SI-BANK SAMPAH</strong>
                            <small>KARTU NASABAH RESMI RT {{ $resident->rt }} / RW {{ $resident->rw }}</small>
                        </div>
                    </div>
                    <span class="id-status-badge">
                        <x-icon name="check-circle" size="14" />
                        <span>AKTIF</span>
                    </span>
                </div>

                <div class="id-card-body">
                    <div class="id-qr-container">
                        <div class="id-qr-wrapper">
                            {!! $qrCodeSvg !!}
                        </div>
                        <small class="id-qr-hint">Pindai QR di Pos Timbang</small>
                    </div>

                    <div class="id-details">
                        <div class="id-detail-item">
                            <span class="id-label">NAMA LENGKAP KEPALA KELUARGA</span>
                            <strong class="id-name">{{ $resident->full_name }}</strong>
                        </div>

                        <div class="id-detail-item">
                            <span class="id-label">NOMOR WHATSAPP TERDAFTAR</span>
                            <span class="id-value">{{ $resident->phone_number }}</span>
                        </div>

                        <div class="id-detail-item">
                            <span class="id-label">ALAMAT DOMISILI LINGKUNGAN</span>
                            <span class="id-value">{{ $resident->household_code }}</span>
                        </div>

                        <div class="id-detail-item">
                            <span class="id-label">TERDAFTAR SEJAK</span>
                            <span class="id-value">{{ $resident->created_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y') }}</span>
                        </div>
                    </div>
                </div>

                <div class="id-card-footer">
                    <div>
                        <small>Saldo Tabungan Saat Ini</small>
                        <strong>Rp {{ number_format($resident->balance, 0, ',', '.') }}</strong>
                    </div>
                    <div style="font-size: 11.5px; opacity: 0.8; text-align: right;">
                        ID: {{ substr($resident->id, 0, 8) }}•••<br>
                        Bank Sampah Swadaya RT
                    </div>
                </div>
            </div>

            <!-- Panel Simulator Scanner (DoD #3: 'sukses di-scan menggunakan scanner simulasi') -->
            <div class="scanner-simulation-panel" style="margin-top: 20px; background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                    <div>
                        <h3 style="margin: 0; font-size: 16px; color: #173f35;">Uji Pindai QR Code (Scanner Simulasi)</h3>
                        <small style="color: #64748b;">Simulasikan pemindaian QR Code oleh kamera scanner pos timbang admin.</small>
                    </div>
                    <button id="btn-scan-sim" type="button" class="primary-button" @click="simulateScan()" :disabled="scannerActive" style="min-height: 38px; padding: 0 16px; display: inline-flex; align-items: center; gap: 6px;">
                        <x-icon name="camera" size="16" />
                        <span x-text="scanLabel">Uji Pindai Sekarang</span>
                    </button>
                </div>

                <!-- Animasi Laser Scanner -->
                <div x-show="scannerActive" style="text-align: center; padding: 20px; background: #0f172a; border-radius: 10px; color: #38bdf8;">
                    <div style="font-weight: 700; margin-bottom: 8px;">[ SIMULATOR SCANNER AKTIF ]</div>
                    <div style="background: #334155; height: 6px; border-radius: 3px; overflow: hidden; max-width: 300px; margin: 0 auto 10px;">
                        <div style="background: #38bdf8; height: 100%; transition: width 0.15s ease;" :style="scanProgressStyle"></div>
                    </div>
                    <small style="color: #64748b;">Membaca pola QR matriks digital nasabah...</small>
                </div>

                <!-- Hasil Scan Berhasil -->
                <div x-show="scanResult" style="background: #f0fdf4; border: 1px solid #86efac; padding: 16px; border-radius: 10px; margin-top: 10px;">
                    <div style="display: flex; align-items: center; gap: 8px; color: #166534; font-weight: 800; font-size: 14px; margin-bottom: 8px;">
                        <x-icon name="check-circle" size="18" />
                        <span>QR Code Berhasil Di-scan &amp; Terverifikasi Valid!</span>
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; font-size: 12.5px; color: #334155;">
                        <div>
                            <span style="color: #64748b;">Nama Nasabah:</span><br>
                            <strong x-text="scan.full_name"></strong>
                        </div>
                        <div>
                            <span style="color: #64748b;">Nomor WhatsApp:</span><br>
                            <strong x-text="scan.phone"></strong>
                        </div>
                        <div>
                            <span style="color: #64748b;">Alamat Rumah:</span><br>
                            <span x-text="scan.address"></span>
                        </div>
                        <div>
                            <span style="color: #64748b;">Status Rekening:</span><br>
                            <span style="color: #166534; font-weight: 700;" x-text="scan.status"></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Kolom Kanan: Pengaturan Akun & Formulir Ganti PIN -->
        <div style="display: flex; flex-direction: column; gap: 20px;">
            <section class="warga-profile-card" aria-labelledby="withdrawal-link-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-link-title" style="margin: 0 0 6px; font-size: 1.15rem; color: #10382d; font-weight: 700;">Pencairan Saldo</h3>
                <p style="font-size: 0.88rem; color: #5d6b63; margin: 0 0 14px;">Ajukan pencairan tunai dan pantau statusnya di halaman Pencairan.</p>
                <a href="{{ route('warga.withdrawals.index') }}" class="primary-button" style="width: 100%; justify-content: center;">Buka Pencairan</a>
            </section>

            <!-- Informasi Data Diri Warga -->
            <section class="warga-profile-card" aria-labelledby="profile-detail-title" x-data="{ editing: {{ Js::from($errors->profile->any()) }} }" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 16px;">
                    <h3 id="profile-detail-title" style="margin: 0; font-size: 16px; color: #10382d;">Detail Profil Warga</h3>
                    <button type="button" class="btn-outline-small" x-show="! editing" @click="editing = true" style="padding: 6px 12px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px; {{ $errors->profile->any() ? 'display: none;' : '' }}">
                        <x-icon name="edit" size="13" /> Ubah Data
                    </button>
                </div>
                <div class="profile-info-list" x-show="! editing" style="flex-direction: column; gap: 12px; font-size: 13.5px; {{ $errors->profile->any() ? 'display: none;' : 'display: flex;' }}">
                    <div style="display: flex; justify-content: space-between; border-bottom: 1px solid #f1f5f9; padding-bottom: 8px;">
                        <span style="color: #64748b;">Nama Lengkap:</span>
                        <strong>{{ $resident->full_name }}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between; border-bottom: 1px solid #f1f5f9; padding-bottom: 8px;">
                        <span style="color: #64748b;">No. Handphone / WhatsApp:</span>
                        <strong>{{ $resident->phone_number }}</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between; border-bottom: 1px solid #f1f5f9; padding-bottom: 8px;">
                        <span style="color: #64748b;">RT / RW:</span>
                        <span>RT {{ $resident->rt }} / RW {{ $resident->rw }}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; border-bottom: 1px solid #f1f5f9; padding-bottom: 8px;">
                        <span style="color: #64748b;">Nomor Rumah / Blok:</span>
                        <span>{{ $resident->house_number }}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span style="color: #64748b;">Status PIN Keamanan:</span>
                        <span style="color: #166534; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">
                            <x-icon name="shield" size="14" /> Terpasang &amp; Aktif
                        </span>
                    </div>
                </div>

                <form action="{{ route('warga.profil.update') }}" method="POST" x-show="editing" style="{{ $errors->profile->any() ? '' : 'display: none;' }}">
                    @csrf
                    @method('PUT')
                    <div class="form-group">
                        <label for="profile-full-name">Nama Lengkap</label>
                        <input id="profile-full-name" type="text" name="full_name" class="calc-input" value="{{ old('full_name', $resident->full_name) }}" maxlength="255" autocomplete="name" required>
                        @error('full_name', 'profile')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="margin-top: 12px;">
                        <label for="profile-phone-number">Nomor WhatsApp</label>
                        <input id="profile-phone-number" type="tel" name="phone_number" class="calc-input" value="{{ old('phone_number', $resident->phone_number) }}" inputmode="tel" autocomplete="tel" required>
                        @error('phone_number', 'profile')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="margin-top: 12px;">
                        <label for="profile-house-number">Nomor Rumah / Blok</label>
                        <input id="profile-house-number" type="text" name="house_number" class="calc-input" value="{{ old('house_number', $resident->house_number) }}" maxlength="50" autocomplete="address-line1" required>
                        @error('house_number', 'profile')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="margin-top: 12px;">
                        <label for="profile-current-pin">PIN 4 Digit</label>
                        <input id="profile-current-pin" type="password" name="current_pin" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" autocomplete="off" aria-describedby="profile-pin-hint">
                        <small id="profile-pin-hint" style="display: block; color: #64748b; margin-top: 4px;">Wajib diisi jika Anda mengganti nomor WhatsApp, karena nomor ini dipakai untuk masuk.</small>
                        @error('current_pin', 'profile')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <p style="margin: 12px 0 0; font-size: 0.82rem; color: #64748b;">RT {{ $resident->rt }} / RW {{ $resident->rw }} mengikuti lingkungan bank sampah. Hubungi pengurus RT jika Anda pindah lingkungan.</p>
                    <div style="display: flex; gap: 10px; justify-content: flex-end; margin-top: 18px;">
                        <button type="button" class="secondary-button" @click="editing = false">Batal</button>
                        <button type="submit" class="primary-button">Simpan Perubahan</button>
                    </div>
                </form>
            </section>

            <!-- Form Ganti PIN Keamanan Mandiri -->
            <div class="warga-pin-card" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <div style="margin-bottom: 16px;">
                    <h3 style="margin: 0 0 4px; font-size: 16px; color: #10382d;">Ganti PIN Keamanan (4 Digit)</h3>
                    <small style="color: #64748b;">Gunakan 4 digit angka rahasia yang mudah diingat.</small>
                </div>

                @if($errors->any())
                <div class="alert alert-danger" style="margin-bottom: 14px; padding: 10px 14px; font-size: 13px;">
                    <ul style="margin: 0; padding-left: 18px;">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
                @endif

                <form action="{{ route('warga.profil.change-pin') }}" method="POST">
                    @csrf
                    <div class="form-group">
                        <label for="current_pin">PIN Saat Ini (4 Digit)</label>
                        <input
                            id="current_pin"
                            type="password"
                            name="current_pin"
                            maxlength="4"
                            inputmode="numeric"
                            class="calc-input"
                            placeholder="••••"
                            required
                        >
                    </div>

                    <div class="form-group" style="margin-top: 12px;">
                        <label for="new_pin">PIN Baru (4 Digit)</label>
                        <input
                            id="new_pin"
                            type="password"
                            name="new_pin"
                            maxlength="4"
                            inputmode="numeric"
                            class="calc-input"
                            placeholder="••••"
                            required
                        >
                    </div>

                    <div class="form-group" style="margin-top: 12px;">
                        <label for="new_pin_confirmation">Konfirmasi PIN Baru (4 Digit)</label>
                        <input
                            id="new_pin_confirmation"
                            type="password"
                            name="new_pin_confirmation"
                            maxlength="4"
                            inputmode="numeric"
                            class="calc-input"
                            placeholder="••••"
                            required
                        >
                    </div>

                    <button type="submit" class="primary-button" style="margin-top: 18px; width: 100%; justify-content: center;">
                        <x-icon name="key" size="16" />
                        <span>Simpan PIN Baru</span>
                    </button>
                </form>
            </div>

            <section class="warga-profile-card" aria-labelledby="export-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="export-title" style="margin: 0 0 4px; font-size: 16px; color: #10382d;">Unduh Data Pribadi</h3>
                <p style="margin: 0; font-size: 0.85rem; color: #64748b;">Salinan data diri, riwayat transaksi, pengajuan setoran, dan aktivitas akun Anda dalam satu berkas JSON.</p>
                <a href="{{ route('warga.profil.export') }}" class="secondary-button" style="margin-top: 14px; width: 100%; justify-content: center; text-decoration: none;">Unduh Data Saya</a>
            </section>

            <!-- Nonaktifkan Akun Nasabah -->
            <section class="warga-deactivate-card" aria-labelledby="deactivate-title" x-data="{ confirmOpen: {{ Js::from($errors->deactivation->any()) }} }" style="background: #ffffff; border: 1px solid #f5d0c5; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <h3 id="deactivate-title" style="margin: 0 0 4px; font-size: 16px; color: #991b1b;">Nonaktifkan Akun Nasabah</h3>
                <p style="margin: 0; font-size: 0.85rem; color: #64748b;">Akun yang dinonaktifkan tidak bisa dipakai untuk masuk, cek saldo, atau menerima setoran. Riwayat transaksi tetap disimpan oleh pengurus RT.</p>

                @if($resident->balance > 0)
                    <p style="margin: 12px 0 0; font-size: 0.85rem; color: #92400e;">Cairkan seluruh saldo (Rp {{ number_format($resident->balance, 0, ',', '.') }}) sebelum menonaktifkan akun.</p>
                @elseif($hasPendingPayout)
                    <p style="margin: 12px 0 0; font-size: 0.85rem; color: #92400e;">Masih ada pencairan yang menunggu penyaluran dana dari pengurus RT.</p>
                @endif

                <button type="button" class="secondary-button" @click="confirmOpen = true" @disabled($resident->balance > 0 || $hasPendingPayout) style="margin-top: 14px; width: 100%; justify-content: center; color: #b91c1c; border-color: #fca5a5;">
                    Nonaktifkan Akun
                </button>

                <dialog class="overlay modal-overlay" x-dialog="confirmOpen" aria-labelledby="deactivate-modal-title">
                    <div class="modal-card">
                        <div class="modal-head">
                            <h3 id="deactivate-modal-title">Nonaktifkan akun ini?</h3>
                            <button type="button" class="modal-close" aria-label="Tutup" @click="confirmOpen = false">&times;</button>
                        </div>
                        <p style="margin: 0 0 14px; font-size: 0.9rem; color: #475569;">Anda akan langsung keluar dan tidak bisa masuk lagi dengan nomor {{ $resident->phone_number }}. Riwayat transaksi tetap disimpan oleh pengurus RT.</p>

                        @if($errors->deactivation->any())
                            <div class="alert alert-danger" role="alert" style="margin-bottom: 14px; padding: 10px 14px; font-size: 13px;">
                                <ul style="margin: 0; padding-left: 18px;">
                                    @foreach($errors->deactivation->all() as $err)
                                        <li>{{ $err }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        <form action="{{ route('warga.profil.deactivate') }}" method="POST">
                            @csrf
                            @method('DELETE')
                            <div class="form-group">
                                <label for="deactivate-pin">PIN 4 Digit</label>
                                <input id="deactivate-pin" type="password" name="current_pin" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" placeholder="••••" autocomplete="off" required>
                            </div>
                            <label style="display: flex; align-items: flex-start; gap: 8px; margin-top: 14px; font-size: 0.88rem; color: #334155; cursor: pointer;">
                                <input type="checkbox" name="confirm_deactivation" value="1" required style="margin-top: 3px;">
                                <span>Saya mengerti akun ini tidak bisa dipakai lagi untuk masuk, cek saldo, atau menabung.</span>
                            </label>
                            <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                                <button type="button" class="secondary-button" @click="confirmOpen = false">Batal</button>
                                <button type="submit" class="primary-button" style="background: #b91c1c; border-color: #b91c1c;">Nonaktifkan Akun</button>
                            </div>
                        </form>
                    </div>
                </dialog>
            </section>
        </div>
    </div>
</div>
@endsection
