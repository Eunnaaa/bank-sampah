@extends('layouts.warga', ['title' => 'Pencairan Saldo · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">PENCAIRAN TABUNGAN</span>
            <h1>Pencairan Saldo</h1>
            <p>Buat kode persetujuan untuk pengurus RT, lalu pantau sampai dana diserahkan kepada Anda.</p>
        </div>
    </div>

    <div class="withdrawal-split-grid">
        <div style="display: flex; flex-direction: column; gap: 20px;">
            <section class="warga-profile-card" aria-labelledby="withdrawal-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;" x-data="{ channel: {{ Js::from(old('channel', 'tunai')) }} }">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px;">
                    <h3 id="withdrawal-title" style="margin: 0; font-size: 1.15rem; color: #10382d; font-weight: 700;">Persetujuan Penarikan Saldo</h3>
                    <span style="background: #e8f5e9; color: #166534; font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 999px;">
                        Saldo: Rp {{ number_format($resident->balance, 0, ',', '.') }}
                    </span>
                </div>
                <p style="font-size: 0.88rem; color: #64748b; margin-top: 0; margin-bottom: 16px;">
                    Pilih metode dan nominal, lalu verifikasi dengan PIN dan kunci pencairan Anda. Berikan kode persetujuan yang terbit kepada bendahara RT.
                </p>

                @if(session('withdrawal_code'))
                    <div class="alert alert-success" role="status" style="border-left: 4px solid #16a34a; background: #f0fdf4; padding: 16px; border-radius: 12px; margin-bottom: 18px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                            <span style="font-weight: 700; color: #166534;">Otorisasi Berhasil Diterbitkan</span>
                            <span style="background: #dcfce7; color: #15803d; font-size: 0.75rem; font-weight: 700; padding: 2px 8px; border-radius: 999px;">Aktif 10 Menit</span>
                        </div>
                        <p style="margin: 4px 0;">Anda menyetujui pencairan <strong>Rp {{ number_format(session('withdrawal_amount'), 0, ',', '.') }}</strong>.</p>
                        @if(session('withdrawal_channel_label'))
                            <p style="margin: 4px 0; color: #166534; font-size: 0.88rem;">Metode: <strong>{{ session('withdrawal_channel_label') }}</strong></p>
                        @endif
                        <div style="margin: 12px 0; background: #ffffff; border: 2px dashed #86efac; border-radius: 10px; padding: 12px; text-align: center;">
                            <small style="color: #64748b; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; display: block; margin-bottom: 4px;">Kode Otorisasi (Tunjukkan ke Pengurus)</small>
                            <span style="font-family: monospace; font-size: 1.6rem; font-weight: 800; letter-spacing: 0.15em; color: #15803d; user-select: all;">{{ session('withdrawal_code') }}</span>
                            <p style="margin: 4px 0 0; font-size: 0.8rem; color: #64748b;">Kode: <strong>{{ session('withdrawal_code') }}</strong></p>
                        </div>
                        <p style="margin: 0 0 10px; font-size: 0.82rem; color: #15803d;">Berlaku 10 menit, sekali pakai. Kode baru membatalkan kode sebelumnya.</p>
                        @include('warga.partials.revoke-withdrawal-approval')
                    </div>
                @elseif($activeApproval)
                    <div class="alert" role="status" style="border-left: 4px solid #d89c33; background: #fdf3dc; color: #7a4b0c; padding: 14px 16px; border-radius: 12px; margin-bottom: 18px;">
                        <strong style="display: block; margin-bottom: 4px;">Kode persetujuan aktif</strong>
                        <p style="margin: 0 0 10px;">Rp {{ number_format($activeApproval['amount'], 0, ',', '.') }} · {{ $activeApproval['channel'] }} · berlaku sampai pukul {{ $activeApproval['expires_at']->format('H:i') }} WIB. Batalkan jika Anda tidak jadi mencairkan atau kode diketahui orang lain.</p>
                        @include('warga.partials.revoke-withdrawal-approval')
                    </div>
                @endif

                @if($resident->withdrawal_key_hash)
                <form action="{{ route('warga.withdrawals.authorize') }}" method="POST" aria-labelledby="withdrawal-title">
                    @csrf

                    <!-- Pilihan Jalur Pencairan -->
                    <div class="form-group" style="margin-bottom: 14px;">
                        <div id="channel-label" style="font-weight: 600; font-size: 0.88rem; margin-bottom: 8px; display: block; color: #10382d;">Metode Penyaluran Dana</div>
                        <div role="group" aria-labelledby="channel-label" style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px;">
                            <button type="button" 
                                @click="channel = 'tunai'" 
                                :aria-pressed="(channel === 'tunai').toString()"
                                :style="channel === 'tunai' ? 'background: #173f35; color: #ffffff; border-color: #173f35; font-weight: 700;' : 'background: #f8fafc; color: #475569; border-color: #cbd5e1;'"
                                style="border: 1px solid; border-radius: 10px; padding: 10px 6px; font-size: 0.82rem; cursor: pointer; text-align: center; transition: all 0.2s;">
                                💵 Tunai Posko
                            </button>
                            <button type="button" 
                                @click="channel = 'transfer_bank'" 
                                :aria-pressed="(channel === 'transfer_bank').toString()"
                                :style="channel === 'transfer_bank' ? 'background: #173f35; color: #ffffff; border-color: #173f35; font-weight: 700;' : 'background: #f8fafc; color: #475569; border-color: #cbd5e1;'"
                                style="border: 1px solid; border-radius: 10px; padding: 10px 6px; font-size: 0.82rem; cursor: pointer; text-align: center; transition: all 0.2s;">
                                🏦 Transfer Bank
                            </button>
                            <button type="button" 
                                @click="channel = 'ewallet'" 
                                :aria-pressed="(channel === 'ewallet').toString()"
                                :style="channel === 'ewallet' ? 'background: #173f35; color: #ffffff; border-color: #173f35; font-weight: 700;' : 'background: #f8fafc; color: #475569; border-color: #cbd5e1;'"
                                style="border: 1px solid; border-radius: 10px; padding: 10px 6px; font-size: 0.82rem; cursor: pointer; text-align: center; transition: all 0.2s;">
                                📱 E-Wallet
                            </button>
                        </div>
                        <input type="hidden" name="channel" :value="channel">
                    </div>

                    <!-- Input Detail Transfer Bank -->
                    <div x-show="channel === 'transfer_bank'" x-cloak style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 10px;">
                        <div class="form-group">
                            <label for="bank-provider" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Pilih Bank Tujuan</label>
                            <select id="bank-provider" name="provider" class="calc-select" style="height: 44px; width: 100%;" :disabled="channel !== 'transfer_bank'" :required="channel === 'transfer_bank'">
                                <option value="">-- Pilih Bank --</option>
                                @foreach($banks ?? \App\Services\DisbursementService::BANKS as $code => $bankName)
                                    <option value="{{ $code }}" {{ old('provider') === $code ? 'selected' : '' }}>{{ $bankName }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="bank-account-number" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Nomor Rekening Bank</label>
                            <input id="bank-account-number" type="text" name="account_number" class="calc-input" value="{{ old('account_number') }}" placeholder="Contoh: 1234567890" :disabled="channel !== 'transfer_bank'" :required="channel === 'transfer_bank'">
                        </div>
                        <div class="form-group">
                            <label for="bank-account-holder" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Nama Pemilik Rekening</label>
                            <input id="bank-account-holder" type="text" name="account_holder" class="calc-input" value="{{ old('account_holder', $resident->full_name) }}" placeholder="Nama sesuai buku tabungan" :disabled="channel !== 'transfer_bank'" :required="channel === 'transfer_bank'">
                        </div>
                    </div>

                    <!-- Input Detail E-Wallet -->
                    <div x-show="channel === 'ewallet'" x-cloak style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; margin-bottom: 14px; display: flex; flex-direction: column; gap: 10px;">
                        <div class="form-group">
                            <label for="ewallet-provider" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Pilih Dompet Digital</label>
                            <select id="ewallet-provider" name="provider" class="calc-select" style="height: 44px; width: 100%;" :disabled="channel !== 'ewallet'" :required="channel === 'ewallet'">
                                <option value="">-- Pilih E-Wallet --</option>
                                @foreach($ewallets ?? \App\Services\DisbursementService::EWALLETS as $code => $walletName)
                                    <option value="{{ $code }}" {{ old('provider') === $code ? 'selected' : '' }}>{{ $walletName }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="ewallet-account-number" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Nomor HP / Akun E-Wallet</label>
                            <input id="ewallet-account-number" type="text" name="account_number" class="calc-input" value="{{ old('account_number', $resident->phone_number) }}" placeholder="Contoh: 081234567890" :disabled="channel !== 'ewallet'" :required="channel === 'ewallet'">
                        </div>
                        <div class="form-group">
                            <label for="ewallet-account-holder" style="font-size: 0.82rem; font-weight: 600; color: #334155;">Nama Pemilik Akun E-Wallet</label>
                            <input id="ewallet-account-holder" type="text" name="account_holder" class="calc-input" value="{{ old('account_holder', $resident->full_name) }}" placeholder="Nama sesuai akun e-wallet" :disabled="channel !== 'ewallet'" :required="channel === 'ewallet'">
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="withdrawal-amount">Nominal Penarikan (Rp)</label>
                        <input id="withdrawal-amount" type="number" name="amount" class="calc-input" min="1" max="{{ $resident->balance }}" step="1" placeholder="Maks. {{ number_format($resident->balance, 0, ',', '.') }}" required>
                        @error('amount')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="margin-top: 12px;">
                        <label for="withdrawal-pin">Konfirmasi PIN 4-Digit Anda</label>
                        <input id="withdrawal-pin" type="password" name="current_pin" class="calc-input" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" placeholder="••••" autocomplete="off" required>
                        @error('current_pin')<p role="alert" style="color: #dc2626; font-size: 0.82rem; margin-top: 4px;">{{ $message }}</p>@enderror
                    </div>
                    <div class="form-group" style="margin-top: 12px;">
                        <label for="withdrawal-key">Kunci Pencairan</label>
                        <input id="withdrawal-key" name="withdrawal_key" type="password" class="calc-input" autocomplete="current-password" minlength="32" maxlength="32" aria-describedby="withdrawal-key-hint @error('withdrawal_key') withdrawal-key-error @enderror" @error('withdrawal_key') aria-invalid="true" @enderror required>
                        <small id="withdrawal-key-hint">Gunakan kunci 32 karakter yang diberikan petugas RT setelah memeriksa identitas Anda.</small>
                        @error('withdrawal_key')<p id="withdrawal-key-error" role="alert" style="color: #dc2626;">{{ $message }}</p>@enderror
                    </div>
                    <button type="submit" class="primary-button" style="margin-top: 16px; width: 100%;">Setujui Nominal &amp; Buat Kode</button>
                </form>
                @else
                        <p style="margin: 0;">Formulir pencairan muncul setelah Anda memiliki kunci pencairan. Lihat kartu Kunci Pencairan untuk caranya.</p>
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

            @if($tenant->withdrawal_min_amount !== null || $tenant->withdrawal_daily_limit !== null)
            <section class="warga-profile-card" aria-labelledby="withdrawal-rules-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-rules-title" style="margin: 0 0 6px; font-size: 1.05rem; color: #10382d;">Aturan Pencairan RT</h3>
                <ul style="margin: 0; padding-left: 18px;">
                    @if($tenant->withdrawal_min_amount !== null)
                        <li>Minimal Rp {{ number_format($tenant->withdrawal_min_amount, 0, ',', '.') }} per pencairan, kecuali untuk mencairkan seluruh sisa saldo.</li>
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
                    <button type="submit" class="primary-button" onclick="return confirm('Sedekahkan saldo ini ke kas RT? Saldo tidak bisa dikembalikan.')">Sedekahkan</button>
                </form>
            </section>
            @endif

            <section class="warga-profile-card" aria-labelledby="withdrawal-history-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h3 id="withdrawal-history-title" style="margin: 0 0 12px; font-size: 1.05rem; color: #10382d;">Riwayat Pencairan</h3>
                @forelse($withdrawals as $withdrawal)
                    @php($cancelled = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_CANCELLED)
                    @php($pending = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_PENDING)
                    <div style="display: flex; justify-content: space-between; gap: 12px; padding: 12px 0; border-top: 1px solid #e5e9e5;">
                        <div>
                            <strong style="color: #10382d;">Rp {{ number_format($withdrawal->total_amount, 0, ',', '.') }}</strong>
                            <span style="color: #5d6b63; font-size: 0.85rem;"> · {{ $withdrawal->withdrawalChannelLabel() }}</span>
                            <small style="display: block; color: #5d6b63;">Diproses {{ $withdrawal->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                            @if($cancelled)
                                <small style="display: block; color: #8f2d1c;">
                                    Dibatalkan{{ $withdrawal->payout_cancelled_at ? ' '.$withdrawal->payout_cancelled_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') : '' }}. Saldo sudah dikembalikan.
                                    Alasan: {{ $withdrawal->payout_cancellation_reason ?? 'tidak dicatat' }}
                                </small>
                            @elseif($pending)
                                <small style="display: block; color: #7a4b0c;">Saldo ditahan sampai pengurus menyerahkan dana.</small>
                            @elseif($withdrawal->payout_paid_at)
                                <small style="display: block; color: #1f6b4a;">Dana diserahkan {{ $withdrawal->payout_paid_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                            @endif
                        </div>
                        <span style="align-self: flex-start; white-space: nowrap; font-size: 0.75rem; font-weight: 700; padding: 3px 8px; border-radius: 999px; {{ $cancelled ? 'color: #8f2d1c; background: #fbe9e4;' : ($pending ? 'color: #7a4b0c; background: #fdf3dc;' : 'color: #1f6b4a; background: #e7f5ec;') }}">{{ $withdrawal->payoutStatusLabel() }}</span>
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
