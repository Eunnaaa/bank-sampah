@extends('layouts.warga', ['title' => 'Pencairan Saldo · Si-BankSampah'])

@section('warga_content')
<div class="warga-profil-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">PENCAIRAN TABUNGAN</span>
            <h1>Pencairan Saldo</h1>
            <p>Ajukan pencairan dan ambil uang tunai di Pos RT setelah disetujui pengurus.</p>
        </div>
    </div>

    <div class="withdrawal-split-grid">
        <div style="display: flex; flex-direction: column; gap: 20px;">
            <section class="warga-profile-card" aria-labelledby="withdrawal-title" style="background: #fff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h2 id="withdrawal-title">{{ $activePayout?->payoutStatusLabel() ?? 'Ajukan Pencairan Tunai' }}</h2>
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
                    @if($activePayout->payout_approved_at)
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
                    <form method="POST" action="{{ route('warga.withdrawals.store') }}" aria-labelledby="withdrawal-title">
                        @csrf
                        <div class="form-group">
                            <label for="withdrawal-amount">Nominal (Rp)</label>
                            <input id="withdrawal-amount" name="amount" type="number" class="calc-input" min="1" max="{{ $resident->balance }}" step="1" value="{{ old('amount') }}" required>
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
                    @php($rejected = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_REJECTED)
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
                            @elseif($rejected)
                                <small style="display: block; color: #8f2d1c;">{{ $withdrawal->payout_cancellation_reason }}</small>
                            @elseif($pending)
                                <small style="display: block; color: #7a4b0c;">Saldo ditahan sampai pengurus menyerahkan dana.</small>
                            @elseif($withdrawal->payout_paid_at)
                                <small style="display: block; color: #1f6b4a;">Dana diserahkan {{ $withdrawal->payout_paid_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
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
