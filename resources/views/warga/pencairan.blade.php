@extends('layouts.warga', ['title' => 'Pencairan Saldo · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">PENCAIRAN TABUNGAN</span>
            <h1>Pencairan Saldo</h1>
            <p>Ajukan pencairan, lalu ambil uang tunai di Pos RT atau terima transfer ke rekening terverifikasi setelah disetujui pengurus.</p>
        </div>
    </div>

    <div class="withdrawal-split-grid">
        <div style="display: flex; flex-direction: column; gap: 20px;">
            <section class="warga-profile-card" aria-labelledby="withdrawal-title" style="background: #fff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h2 id="withdrawal-title">{{ $activePayout?->payoutStatusLabel() ?? 'Ajukan Pencairan' }}</h2>
                <p>Saldo tersedia <strong>Rp {{ number_format($resident->balance, 0, ',', '.') }}</strong></p>

                @if($errors->any())
                    <ul class="alert alert-danger" role="alert">
                        @foreach($errors->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                @endif

                @if($activePayout)
                    <p><strong>Rp {{ number_format($activePayout->total_amount, 0, ',', '.') }}</strong> · {{ $activePayout->withdrawalChannelLabel() }}</p>
                    @if(! $activePayout->isCashPayout() && $activePayout->maskedPayoutDestination())
                        <p>Rekening tujuan: <strong>{{ $activePayout->maskedPayoutDestination() }}</strong></p>
                    @endif
                    @if($activePayout->payout_approved_at && ! $activePayout->isCashPayout())
                        <p>Saldo sebesar nominal di atas ditahan. Pengurus akan mentransfer dana dan mengunggah bukti transfernya di riwayat pencairan.</p>
                    @elseif($activePayout->payout_approved_at)
                        <p>Saldo sebesar nominal di atas ditahan. Bawa identitas ke Pos RT pada jam layanan.</p>
                        @if($pickupCode)
                            <div class="alert alert-success" role="status">
                                <p>Tunjukkan kode ambil ini kepada pengurus di Pos RT. Kode hanya berlaku sekali selama 10 menit.</p>
                                <strong style="font: 700 1.25rem monospace; overflow-wrap: anywhere;">{{ $pickupCode }}</strong>
                            </div>
                        @elseif($hasActiveCode)
                            <p>Anda masih punya kode ambil aktif. Membuat kode baru menggantikan kode sebelumnya.</p>
                        @endif
                        @if($hasActiveCode)
                            @include('warga.partials.revoke-withdrawal-approval')
                        @endif
                        @if($resident->withdrawal_key_hash && ! $pickupCode)
                            <form method="POST" action="{{ route('warga.withdrawals.authorize') }}" aria-labelledby="withdrawal-title" style="margin-top: 16px;">
                                @csrf
                                <div class="form-group">
                                    <label for="withdrawal-pin">PIN 4 digit</label>
                                    <input id="withdrawal-pin" name="current_pin" type="password" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" required>
                                </div>
                                <div class="form-group" style="margin-top: 12px;">
                                    <label for="withdrawal-key">Kunci pencairan</label>
                                    <input id="withdrawal-key" name="withdrawal_key" type="password" class="calc-input" minlength="32" maxlength="32" autocomplete="off" required>
                                </div>
                                <button type="submit" class="primary-button" style="margin-top: 16px;">Buat Kode Ambil</button>
                            </form>
                        @elseif(! $resident->withdrawal_key_hash)
                            <p>Temui petugas dengan membawa identitas untuk mendapatkan kunci pencairan.</p>
                        @endif
                    @elseif($activePayout->payout_status === \App\Models\Transaction::PAYOUT_REQUESTED)
                        <p>Pengurus akan memeriksa pengajuan Anda. Saldo ditahan setelah pengajuan disetujui.</p>
                    @else
                        <p>Saldo sudah ditahan. Hubungi pengurus untuk menyelesaikan penyaluran ini.</p>
                    @endif
                @elseif($resident->balance > 0)
                    @php($minimumAmount = $tenant->withdrawal_min_amount !== null ? min($tenant->withdrawal_min_amount, (int) $resident->balance) : 1)
                    <form method="POST" action="{{ route('warga.withdrawals.store') }}" aria-labelledby="withdrawal-title">
                        @csrf
                        <div class="form-group">
                            <label for="withdrawal-amount">Nominal (Rp)</label>
                            <input id="withdrawal-amount" name="amount" type="number" class="calc-input" min="{{ $minimumAmount }}" max="{{ $resident->balance }}" step="1" value="{{ old('amount') }}" aria-describedby="withdrawal-amount-help" required>
                            <small id="withdrawal-amount-help" style="display: block; margin-top: 4px; color: #5d6b63;">
                                @if($tenant->withdrawal_min_amount !== null)
                                    Minimal Rp {{ number_format($tenant->withdrawal_min_amount, 0, ',', '.') }}, kecuali mencairkan seluruh sisa saldo.
                                @else
                                    Tidak ada nominal minimum dari pengurus RT.
                                @endif
                                @if($tenant->withdrawal_transfer_min_amount !== null)
                                    Lewat transfer minimal Rp {{ number_format($tenant->withdrawal_transfer_min_amount, 0, ',', '.') }}.
                                @endif
                            </small>
                        </div>
                        @php($hasVerifiedPayoutAccount = $resident->hasVerifiedPayoutAccount())
                        <div class="form-group" style="margin-top: 12px;">
                            <label for="withdrawal-channel">Metode pencairan</label>
                            <select id="withdrawal-channel" name="channel" class="calc-select" style="min-height: 48px; font-size: 1rem;"
                                @unless($hasVerifiedPayoutAccount) aria-describedby="withdrawal-channel-help" @endunless required>
                                <option value="tunai">Tunai di Pos RT</option>
                                @if($hasVerifiedPayoutAccount)
                                    <option value="transfer_bank" @selected(old('channel') === 'transfer_bank')>Transfer Rekening Bank</option>
                                @endif
                            </select>
                            @unless($hasVerifiedPayoutAccount)
                                <small id="withdrawal-channel-help" style="display: block; margin-top: 6px; color: #5d6b63;">Transfer bank tersedia setelah rekening Anda diverifikasi petugas. Lihat kartu Rekening Transfer.</small>
                            @endunless
                        </div>
                        <div class="form-group" style="margin-top: 12px;">
                            <label for="request-pin">PIN 4 digit</label>
                            <input id="request-pin" name="current_pin" type="password" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" required>
                        </div>
                        <button type="submit" class="primary-button" style="margin-top: 16px;">Kirim Pengajuan</button>
                    </form>
                @else
                    <p>Saldo Anda belum tersedia untuk dicairkan.</p>
                @endif
            </section>
        </div>

        <div style="display: flex; flex-direction: column; gap: 20px;">
            <section class="warga-profile-card" aria-labelledby="withdrawal-key-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-key-title" style="margin: 0 0 6px; font-size: 1.05rem; color: #10382d;">Kunci Pencairan</h3>
                @if($resident->withdrawal_key_hash)
                    <p style="margin: 0 0 6px;">
                        @if($resident->withdrawal_key_issued_at)
                            Kunci pencairan aktif sejak {{ $resident->withdrawal_key_issued_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y') }}.
                        @else
                            Kunci pencairan aktif.
                        @endif
                    </p>
                    <p style="margin: 0; font-size: 0.85rem; color: #5d6b63;">Jika kunci hilang, atau tanggal di atas tidak sesuai dengan saat Anda menerimanya, segera minta petugas RT menggantinya.</p>
                @else
                    <p style="margin: 0;">Temui petugas RT dengan membawa kartu identitas untuk mendapatkan kunci pencairan.</p>
                @endif
            </section>

            <section class="warga-profile-card" aria-labelledby="payout-account-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="payout-account-title" style="margin: 0 0 6px; font-size: 1.05rem; color: #10382d;">Rekening Transfer</h3>
                @if($resident->hasVerifiedPayoutAccount())
                    <p style="margin: 0 0 6px;"><strong>{{ $resident->maskedPayoutAccount() }}</strong></p>
                    <p style="margin: 0; font-size: 0.85rem; color: #1f6b4a;">Terverifikasi petugas sejak {{ $resident->payout_account_verified_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y') }}.</p>
                @elseif($resident->isPayoutAccountAwaitingVerification())
                    <p style="margin: 0 0 6px;"><strong>{{ $resident->maskedPayoutAccount() }}</strong></p>
                    <p style="margin: 0; font-size: 0.85rem; color: #7a4b0c;">Menunggu verifikasi. Bawa kartu identitas dan buku tabungan atau aplikasi bank ke petugas RT.</p>
                @else
                    <p style="margin: 0; font-size: 0.88rem; color: #5d6b63;">Daftarkan rekening atas nama Anda agar pencairan bisa ditransfer. Petugas RT memverifikasinya secara langsung.</p>
                @endif

                @if($errors->payoutAccount->any())
                    <ul class="alert alert-danger" role="alert" style="margin-top: 12px;">
                        @foreach($errors->payoutAccount->all() as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                @endif

                <details @if($resident->payout_account_number === null || $errors->payoutAccount->any()) open @endif style="margin-top: 12px;">
                    <summary style="cursor: pointer; font-weight: 600; color: #10382d;">{{ $resident->payout_account_number === null ? 'Isi data rekening' : 'Ganti rekening' }}</summary>
                    @if($resident->payout_account_number !== null)
                        <p style="margin: 8px 0 0; font-size: 0.85rem; color: #7a4b0c;">Rekening baru harus diverifikasi ulang oleh petugas sebelum dapat dipakai.</p>
                    @endif
                    <form method="POST" action="{{ route('warga.payout-account.update') }}" style="margin-top: 10px;">
                        @csrf
                        @method('PUT')
                        <div class="form-group">
                            <label for="payout-bank">Bank</label>
                            <select id="payout-bank" name="payout_bank" class="calc-select" required>
                                <option value="">Pilih bank</option>
                                @foreach(\App\Services\DisbursementService::BANKS as $code => $bankName)
                                    <option value="{{ $code }}" @selected(old('payout_bank') === $code)>{{ $bankName }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group" style="margin-top: 10px;">
                            <label for="payout-account-number">Nomor rekening</label>
                            <input id="payout-account-number" name="payout_account_number" class="calc-input" inputmode="numeric" maxlength="30" autocomplete="off" value="{{ old('payout_account_number') }}" required>
                        </div>
                        <div class="form-group" style="margin-top: 10px;">
                            <label for="payout-account-holder">Nama pemilik rekening</label>
                            <input id="payout-account-holder" name="payout_account_holder" class="calc-input" maxlength="100" autocomplete="off" value="{{ old('payout_account_holder', $resident->full_name) }}" required>
                        </div>
                        <div class="form-group" style="margin-top: 10px;">
                            <label for="payout-account-pin">PIN 4 digit</label>
                            <input id="payout-account-pin" name="current_pin" type="password" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" required>
                        </div>
                        <button type="submit" class="secondary-button" style="margin-top: 12px;">Kirim untuk Verifikasi</button>
                    </form>
                </details>
            </section>

            @if($tenant->withdrawal_min_amount !== null || $tenant->withdrawal_daily_limit !== null || $tenant->withdrawal_transfer_min_amount !== null)
            <section class="warga-profile-card" aria-labelledby="withdrawal-rules-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-rules-title" style="margin: 0 0 6px; font-size: 1.05rem; color: #10382d;">Aturan Pencairan RT</h3>
                <ul style="margin: 0; padding-left: 18px;">
                    @if($tenant->withdrawal_min_amount !== null)
                        <li>Minimal Rp {{ number_format($tenant->withdrawal_min_amount, 0, ',', '.') }} per pencairan, kecuali untuk mencairkan seluruh sisa saldo.</li>
                    @endif
                    @if($tenant->withdrawal_transfer_min_amount !== null)
                        <li>Pencairan lewat transfer minimal Rp {{ number_format($tenant->withdrawal_transfer_min_amount, 0, ',', '.') }}.</li>
                    @endif
                    @if($tenant->withdrawal_daily_limit !== null)
                        <li>Paling banyak Rp {{ number_format($tenant->withdrawal_daily_limit, 0, ',', '.') }} per hari. Sisa batas hari ini: Rp {{ number_format($remainingToday, 0, ',', '.') }}</li>
                    @endif
                </ul>
            </section>
            @endif

            @if($resident->savings_type === 'eid')
            <section class="warga-profile-card" aria-labelledby="eid-title" style="background: #fdf3dc; border: 1px solid #f1dcae; border-radius: 18px; padding: 22px; color: #7a4b0c;">
                <h3 id="eid-title" style="margin: 0 0 6px; font-size: 1.05rem;">Tabungan Hari Raya</h3>
                <p style="margin: 0;">
                    @if($tenant->eid_withdrawal_opens_on && $tenant->eid_withdrawal_closes_on)
                        Saldo dapat dicairkan pada {{ $tenant->eid_withdrawal_opens_on->translatedFormat('d M Y') }} s.d. {{ $tenant->eid_withdrawal_closes_on->translatedFormat('d M Y') }}.
                    @else
                        Periode pencairan belum dibuka. Pengurus RT akan mengumumkannya menjelang hari raya.
                    @endif
                </p>
            </section>
            @endif

            @if($resident->savings_type === 'charity')
            <section class="warga-profile-card" aria-labelledby="donation-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="donation-title" style="margin: 0 0 6px; font-size: 1.05rem; color: #10382d;">Sedekah Saldo ke Kas RT</h3>
                <p style="margin: 0 0 12px; font-size: 0.88rem; color: #5d6b63;">Saldo yang disedekahkan menjadi dana kas RT dan tidak bisa dicairkan kembali.</p>
                <form method="POST" action="{{ route('warga.donations.store') }}" style="display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end;">
                    @csrf
                    <div class="form-group" style="flex: 1 1 140px;">
                        <label for="donation-amount">Nominal (Rp)</label>
                        <input id="donation-amount" type="number" name="amount" min="1" max="{{ $resident->balance }}" step="1" class="calc-input" required>
                        @error('amount', 'donation')<p role="alert" style="color: #b91c1c; font-size: 0.82rem; margin: 4px 0 0;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="flex: 1 1 120px;">
                        <label for="donation-pin">PIN</label>
                        <input id="donation-pin" type="password" name="current_pin" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" class="calc-input" required>
                        @error('current_pin', 'donation')<p role="alert" style="color: #b91c1c; font-size: 0.82rem; margin: 4px 0 0;">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="primary-button" data-confirm-click="Sedekahkan saldo ini ke kas RT? Saldo tidak bisa dikembalikan.">Sedekahkan</button>
                </form>
            </section>
            @endif

            <section class="warga-profile-card" aria-labelledby="withdrawal-history-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-history-title" style="margin: 0 0 12px; font-size: 1.05rem; color: #10382d;">Riwayat Pencairan</h3>
                @forelse($withdrawals as $withdrawal)
                    @php($cancelled = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_CANCELLED)
                    @php($rejected = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_REJECTED)
                    @php($pending = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_PENDING)
                    <div style="display: flex; justify-content: space-between; gap: 12px; padding: 12px 0; border-top: 1px solid #e5e9e5;">
                        <div>
                            <strong style="color: #10382d;">Rp {{ number_format($withdrawal->total_amount, 0, ',', '.') }}</strong>
                            <span style="color: #5d6b63; font-size: 0.85rem;"> · {{ $withdrawal->withdrawalChannelLabel() }}</span>
                            @if(! $withdrawal->isCashPayout() && $withdrawal->maskedPayoutDestination())
                                <small style="display: block; color: #5d6b63;">Ke {{ $withdrawal->maskedPayoutDestination() }}</small>
                            @endif
                            <small style="display: block; color: #5d6b63;">Diproses {{ $withdrawal->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                            @if($cancelled)
                                <small style="display: block; color: #8f2d1c;">
                                    Dibatalkan{{ $withdrawal->payout_cancelled_at ? ' '.$withdrawal->payout_cancelled_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') : '' }}. Saldo sudah dikembalikan.
                                    Alasan: {{ $withdrawal->payout_cancellation_reason ?? 'tidak dicatat' }}
                                </small>
                            @elseif($rejected)
                                <small style="display: block; color: #8f2d1c;">{{ $withdrawal->payout_cancellation_reason }}</small>
                            @elseif($pending)
                                <small style="display: block; color: #7a4b0c;">Saldo ditahan sampai pengurus menyerahkan dana.</small>
                            @elseif($withdrawal->payout_paid_at)
                                <small style="display: block; color: #1f6b4a;">Dana {{ $withdrawal->isCashPayout() ? 'diserahkan' : 'ditransfer' }} {{ $withdrawal->payout_paid_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                                @if($withdrawal->payout_reference)
                                    <small style="display: block; color: #5d6b63;">No. referensi: {{ $withdrawal->payout_reference }}</small>
                                @endif
                                @if($withdrawal->payout_proof_path)
                                    <a href="{{ route('warga.withdrawals.proof', $withdrawal->id) }}" target="_blank" rel="noopener" style="font-size: 0.85rem;">Lihat bukti transfer</a>
                                @endif
                            @endif
                        </div>
                        <span style="align-self: flex-start; white-space: nowrap; font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 999px; {{ ($cancelled || $rejected) ? 'color: #8f2d1c; background: #fbe9e4;' : ($pending ? 'color: #7a4b0c; background: #fdf3dc;' : 'color: #1f6b4a; background: #e7f5ec;') }}">{{ $withdrawal->payoutStatusLabel() }}</span>
                    </div>
                @empty
                    <p style="margin: 0; color: #5d6b63;">Belum ada pencairan.</p>
                @endforelse
                @if($withdrawals->hasPages())
                    {{ $withdrawals->links() }}
                @endif
            </section>
        </div>
    </div>
</div>
@endsection
