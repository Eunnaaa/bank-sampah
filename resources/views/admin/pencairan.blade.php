@extends('layouts.admin')

@section('admin_content')
<div class="withdrawals-page">
    <div class="page-header">
        <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: #8f2d1c; background: #fbe9e4; padding: 2px 8px; border-radius: 6px;">
                    PENCAIRAN SALDO · RT {{ $tenant->rt }} / RW {{ $tenant->rw }}
                </span>
            </div>
            <h1>Pencairan Saldo Warga</h1>
            <p>Setujui pengajuan warga, lalu serahkan uang tunai di Pos RT atau transfer ke rekening warga yang sudah diverifikasi petugas.</p>
        </div>
    </div>

    @if(session('withdrawal_receipt'))
        <section class="alert alert-success" aria-label="Bukti pencairan" style="background: #f0fdf4; border-left: 4px solid #16a34a; padding: 18px; border-radius: 12px; margin-bottom: 24px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 14px;">
                <div>
                    <h3 style="margin: 0 0 8px; color: #166534; font-size: 1.15rem; font-weight: 700;">Bukti Pencairan</h3>
                    <p style="margin: 4px 0;">ID transaksi: <strong>{{ session('withdrawal_receipt.id') }}</strong></p>
                    <p style="margin: 4px 0;">Nasabah: {{ session('withdrawal_receipt.residentName') }} · Rp {{ number_format(session('withdrawal_receipt.totalAmount'), 0, ',', '.') }}</p>
                    <p style="margin: 4px 0;">Metode Penyaluran: <strong>{{ session('withdrawal_receipt.channelLabel', 'Tunai di Posko RT') }}</strong></p>
                    <p style="margin: 4px 0;">Sisa saldo: Rp {{ number_format(session('withdrawal_receipt.newBalance'), 0, ',', '.') }}</p>
                    <p style="margin: 4px 0;">Persetujuan warga: {{ \Carbon\CarbonImmutable::parse(session('withdrawal_receipt.residentApprovedAt'))->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}</p>
                    <p style="margin: 4px 0;">Disalurkan: {{ session('withdrawal_receipt.date') }} · Oleh {{ session('withdrawal_receipt.officerName') }}</p>
                    <p style="margin: 6px 0 0; font-size: 0.85rem; color: #15803d;">Dana telah disalurkan. Simpan ID transaksi sebagai referensi.</p>
                </div>

                <a href="{{ route('admin.transactions.print', session('withdrawal_receipt.id')) }}" target="_blank" rel="noopener" class="secondary-button" style="align-self: center;">Cetak Bukti</a>
                @if(!empty(session('withdrawal_receipt.whatsappUrl')))
                    <div style="align-self: center;">
                        <a href="{{ session('withdrawal_receipt.whatsappUrl') }}" target="_blank" rel="noopener noreferrer" class="primary-button" style="display: inline-flex; align-items: center; gap: 8px; background: #25d366; border-color: #25d366; color: #ffffff; text-decoration: none; padding: 10px 18px; border-radius: 10px; font-weight: 700; box-shadow: 0 4px 12px rgba(37, 211, 102, 0.25);">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor">
                                <path d="M.057 24l1.687-6.163c-1.041-1.804-1.588-3.849-1.587-5.946.003-6.556 5.338-11.891 11.893-11.891 3.181.001 6.167 1.24 8.413 3.488 2.245 2.248 3.481 5.236 3.48 8.414-.003 6.557-5.338 11.892-11.893 11.892-1.99-.001-3.951-.5-5.688-1.448l-6.305 1.654zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884-.001 2.225.651 3.891 1.746 5.634l-.999 3.648 3.742-.981zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z"/>
                            </svg>
                            Kirim Bukti via WhatsApp
                        </a>
                    </div>
                @endif
            </div>
        </section>
    @endif

    <section class="table-card" aria-labelledby="cash-requests-heading" style="margin-bottom: 20px; padding: 16px;">
        <h2 id="cash-requests-heading" style="margin-top: 0;">Menunggu Persetujuan</h2>
        <p>Kas tersedia <strong>Rp {{ number_format(max(0, $availableCash), 0, ',', '.') }}</strong></p>
        @forelse($requests as $payout)
            <article class="alert" aria-labelledby="request-{{ $payout->id }}" style="margin-bottom: 12px;">
                <h3 id="request-{{ $payout->id }}">{{ $payout->resident->full_name }} · Rp {{ number_format($payout->total_amount, 0, ',', '.') }}</h3>
                <p>{{ $payout->resident->house_number }} · {{ $payout->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</p>
                <p>{{ $payout->withdrawalChannelLabel() }}@if(! $payout->isCashPayout() && $payout->payout_destination) · {{ $payout->payout_destination }}@endif</p>
                @unless($payout->isCashPayout())
                    <p style="font-size: 0.85rem; color: #5d6b63;">Rekening diverifikasi oleh {{ $payout->resident->payoutAccountVerifier?->full_name ?? 'petugas yang sudah tidak terdaftar' }}.</p>
                    @unless($payout->resident->payoutHolderMatchesName())
                        <p role="alert" style="font-size: 0.85rem; color: #8f2d1c; background: #fbe9e4; padding: 6px 10px; border-radius: 8px;">Nama pemilik rekening berbeda dengan nama warga {{ $payout->resident->full_name }}. Pastikan rekening ini benar milik warga sebelum menyetujui.</p>
                    @endunless
                @endunless
                <form method="POST" action="{{ route('admin.withdrawals.decide', $payout) }}" aria-label="Setujui pengajuan {{ $payout->resident->full_name }}">
                    @csrf
                    <button type="submit" name="decision" value="approve" class="primary-button">Setujui &amp; Tahan Saldo</button>
                </form>
                <details style="margin-top: 12px;">
                    <summary>Tolak pengajuan</summary>
                    <form method="POST" action="{{ route('admin.withdrawals.decide', $payout) }}" aria-label="Tolak pengajuan {{ $payout->resident->full_name }}" style="margin-top: 8px;">
                        @csrf
                        <label for="reject-{{ $payout->id }}">Alasan penolakan</label>
                        <select id="reject-{{ $payout->id }}" name="reason" class="calc-select" required>
                            <option value="">Pilih alasan</option>
                            @foreach(\App\Models\Transaction::PAYOUT_REASONS as $key => $label)
                                @if(! in_array($key, ['not_collected', 'transfer_failed'], true))<option value="{{ $key }}">{{ $label }}</option>@endif
                            @endforeach
                        </select>
                        <button type="submit" name="decision" value="reject" class="secondary-button">Tolak</button>
                    </form>
                </details>
            </article>
        @empty
            <p>Belum ada pengajuan yang menunggu persetujuan.</p>
        @endforelse
        {{ $requests->links() }}
    </section>

    <section class="table-card" aria-labelledby="pending-payouts-heading" style="margin-bottom: 20px; padding: 16px;">
        <h2 id="pending-payouts-heading" style="margin-top: 0;">Pencairan Menunggu Penyaluran</h2>
        <p>Untuk tunai, periksa identitas dan kode ambil warga saat uang diserahkan. Untuk transfer, kirim dana ke rekening yang tertera lalu unggah buktinya. Pembatalan mengembalikan saldo warga.</p>
        @forelse($pendingPayouts as $payout)
            <article class="alert" aria-labelledby="payout-{{ $payout->id }}" style="margin-bottom: 12px;">
                <h3 id="payout-{{ $payout->id }}" style="margin: 0 0 4px;">{{ $payout->resident->full_name }} · Rp {{ number_format($payout->total_amount, 0, ',', '.') }}</h3>
                <p style="margin: 0 0 4px;">{{ $payout->payout_destination ?? $payout->withdrawalChannelLabel() }} · ID {{ $payout->id }}</p>
                <p style="margin: 0 0 10px; color: #5d6b63; font-size: 0.85rem;">
                    {{ $payout->payoutStatusLabel() }} · Ditahan {{ ($payout->payout_approved_at ?? $payout->created_at)->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}
                    oleh {{ $payout->officer?->full_name ?? 'Pengurus RT' }} · menunggu {{ $payout->payoutWaitingTime() }}
                </p>
                <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
                    <form method="POST" action="{{ route('admin.withdrawals.resolve', $payout->id) }}" aria-label="Serahkan dana kepada {{ $payout->resident->full_name }}" @unless($payout->isCashPayout()) enctype="multipart/form-data" @endunless>
                        @csrf
                        @if(! $payout->isCashPayout())
                            <div class="form-group">
                                <label for="proof-{{ $payout->id }}">Bukti transfer (JPG, PNG, atau PDF, maks. 2 MB)</label>
                                <input id="proof-{{ $payout->id }}" name="payout_proof" type="file" accept="image/jpeg,image/png,application/pdf" required>
                            </div>
                            <div class="form-group" style="margin-top: 8px;">
                                <label for="reference-{{ $payout->id }}">No. referensi transfer (opsional)</label>
                                <input id="reference-{{ $payout->id }}" name="payout_reference" class="calc-input" maxlength="100" autocomplete="off">
                            </div>
                        @elseif($payout->payout_approved_at)
                            <label for="pickup-{{ $payout->id }}">Kode ambil dari warga</label>
                            <input id="pickup-{{ $payout->id }}" name="authorization_code" class="calc-input" type="text" minlength="12" maxlength="12" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
                        @endif
                        @php($paidLabel = ! $payout->isCashPayout() ? 'Tandai Sudah Ditransfer' : ($payout->payout_approved_at ? 'Tandai Sudah Diserahkan' : 'Konfirmasi Dana Disalurkan'))
                        <button type="submit" name="status" value="paid" class="primary-button" style="margin-top: 8px;">{{ $paidLabel }}</button>
                    </form>
                    <form method="POST" action="{{ route('admin.withdrawals.resolve', $payout->id) }}" style="display: flex; gap: 8px; flex-wrap: wrap; flex: 1 1 320px;">
                        @csrf
                        <input type="hidden" name="status" value="cancelled">
                        <label for="cancel-{{ $payout->id }}">Alasan pembatalan</label>
                        <select id="cancel-{{ $payout->id }}" name="reason" class="calc-select" required>
                            <option value="">Pilih alasan</option>
                            @foreach(\App\Models\Transaction::PAYOUT_REASONS as $key => $label)
                                @if($key !== ($payout->isCashPayout() ? 'transfer_failed' : 'not_collected'))<option value="{{ $key }}">{{ $label }}</option>@endif
                            @endforeach
                        </select>
                        <button type="submit" class="secondary-button">Batalkan dan Kembalikan Saldo</button>
                    </form>
                </div>
            </article>
        @empty
            <p style="color: #5d6b63; margin: 0;">Tidak ada pencairan yang menunggu penyaluran.</p>
        @endforelse
        @if($pendingPayouts->hasPages())
            {{ $pendingPayouts->links() }}
        @endif
    </section>

    <section class="table-card" aria-labelledby="withdrawal-limits-heading" style="margin-bottom: 20px; padding: 16px;">
        <h2 id="withdrawal-limits-heading" style="margin-top: 0;">Aturan Pencairan RT</h2>
        <p style="margin-top: 0;">Batas berlaku saat pengajuan dan persetujuan. Warga boleh mencairkan seluruh saldo walau di bawah minimum umum, tetapi minimum transfer selalu berlaku karena sisa kecil tetap bisa dicairkan tunai. Biaya transfer bank dicatat sebagai biaya di Buku Kas. Kosongkan kedua tanggal untuk menutup pencairan Tabungan Hari Raya.</p>
        <form method="POST" action="{{ route('admin.withdrawals.limits') }}" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end;">
            @csrf
            @method('PUT')
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="withdrawal-min-amount">Nominal minimum per pencairan (Rp)</label>
                <input id="withdrawal-min-amount" type="number" name="withdrawal_min_amount" min="1" step="1" class="calc-input" value="{{ old('withdrawal_min_amount', $tenant->withdrawal_min_amount) }}" placeholder="Tanpa minimum">
            </div>
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="withdrawal-transfer-min-amount">Nominal minimum lewat transfer (Rp)</label>
                <input id="withdrawal-transfer-min-amount" type="number" name="withdrawal_transfer_min_amount" min="1" step="1" class="calc-input" value="{{ old('withdrawal_transfer_min_amount', $tenant->withdrawal_transfer_min_amount) }}" placeholder="Tanpa minimum transfer">
            </div>
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="withdrawal-daily-limit">Batas total per warga per hari (Rp)</label>
                <input id="withdrawal-daily-limit" type="number" name="withdrawal_daily_limit" min="1" step="1" class="calc-input" value="{{ old('withdrawal_daily_limit', $tenant->withdrawal_daily_limit) }}" placeholder="Tanpa batas harian">
            </div>
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="eid-opens">Tabungan Hari Raya dibuka</label>
                <input id="eid-opens" type="date" name="eid_withdrawal_opens_on" class="calc-input" value="{{ old('eid_withdrawal_opens_on', $tenant->eid_withdrawal_opens_on?->toDateString()) }}">
            </div>
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="eid-closes">Tabungan Hari Raya ditutup</label>
                <input id="eid-closes" type="date" name="eid_withdrawal_closes_on" class="calc-input" value="{{ old('eid_withdrawal_closes_on', $tenant->eid_withdrawal_closes_on?->toDateString()) }}">
            </div>
            <button type="submit" class="primary-button">Simpan Aturan</button>
        </form>
    </section>

    <section class="table-card" aria-labelledby="withdrawal-history-heading" style="padding: 16px;">
        <div style="display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 12px;">
            <h2 id="withdrawal-history-heading" style="margin: 0;">Riwayat Pencairan</h2>
            <form action="{{ route('admin.withdrawals.index') }}" method="GET" style="display: flex; gap: 8px; flex-wrap: wrap;">
                <select name="status" class="calc-select" aria-label="Status pencairan" style="height: 40px; width: auto;">
                    <option value="all" @selected($status === 'all')>Semua Status</option>
                    <option value="paid" @selected($status === 'paid')>Disalurkan</option>
                    <option value="cancelled" @selected($status === 'cancelled')>Dibatalkan</option>
                    <option value="rejected" @selected($status === 'rejected')>Ditolak</option>
                </select>
                <input type="text" name="q" value="{{ $search }}" class="calc-input" placeholder="Cari nama warga..." aria-label="Cari nama warga" style="height: 40px; width: 200px;">
                <button type="submit" class="secondary-button">Filter</button>
            </form>
        </div>
        <div style="overflow-x: auto;">
            <table class="admin-table" style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr>
                        <th style="text-align: left; padding: 10px 12px;">Tanggal</th>
                        <th style="text-align: left; padding: 10px 12px;">Warga</th>
                        <th style="text-align: left; padding: 10px 12px;">Nominal</th>
                        <th style="text-align: left; padding: 10px 12px;">Status</th>
                        <th style="text-align: left; padding: 10px 12px;">Diproses</th>
                        <th style="text-align: left; padding: 10px 12px;">Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($history as $withdrawal)
                        @php($cancelled = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_CANCELLED)
                        @php($rejected = $withdrawal->payout_status === \App\Models\Transaction::PAYOUT_REJECTED)
                        <tr style="border-top: 1px solid #e5e9e5;">
                            <td style="padding: 10px 12px; white-space: nowrap;">{{ $withdrawal->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</td>
                            <td style="padding: 10px 12px;">
                                <strong>{{ $withdrawal->resident->full_name }}</strong>
                                <small style="display: block; color: #5d6b63;">{{ $withdrawal->resident->house_number }}</small>
                            </td>
                            <td style="padding: 10px 12px;">
                                <strong style="white-space: nowrap;">Rp {{ number_format($withdrawal->total_amount, 0, ',', '.') }}</strong>
                                <small style="display: block; color: #5d6b63;">{{ $withdrawal->withdrawalChannelLabel() }}</small>
                                @if(! $withdrawal->isCashPayout() && $withdrawal->maskedPayoutDestination())
                                    <small style="display: block; color: #5d6b63;">{{ $withdrawal->maskedPayoutDestination() }}</small>
                                @endif
                            </td>
                            <td style="padding: 10px 12px;">
                                <span style="font-size: 0.78rem; font-weight: 700; padding: 3px 8px; border-radius: 999px; {{ ($cancelled || $rejected) ? 'color: #8f2d1c; background: #fbe9e4;' : 'color: #1f6b4a; background: #e7f5ec;' }}">{{ $withdrawal->payoutStatusLabel() }}</span>
                            </td>
                            <td style="padding: 10px 12px; font-size: 0.85rem;">
                                @unless($rejected) Ditahan oleh {{ $withdrawal->officer?->full_name ?? 'Pengurus RT' }} @endunless
                                @if($withdrawal->resolver)
                                    <small style="display: block; color: #5d6b63;">
                                        {{ $rejected ? 'Ditolak' : ($cancelled ? 'Dibatalkan' : 'Disalurkan') }} oleh {{ $withdrawal->resolver->full_name }}
                                        @if($withdrawal->payoutWaitingTime()) · setelah {{ $withdrawal->payoutWaitingTime() }} @endif
                                    </small>
                                @endif
                            </td>
                            <td style="padding: 10px 12px; font-size: 0.85rem;">
                                {{ ($cancelled || $rejected) ? ($withdrawal->payout_cancellation_reason ?? 'Tanpa alasan tercatat') : ($withdrawal->notes ?? '-') }}
                                @if($withdrawal->payout_reference)
                                    <small style="display: block; color: #5d6b63;">No. referensi: {{ $withdrawal->payout_reference }}</small>
                                @endif
                                @if($withdrawal->payout_proof_path)
                                    <a href="{{ route('admin.withdrawals.proof', $withdrawal->id) }}" target="_blank" rel="noopener" style="display: block; font-size: 0.85rem;">Lihat bukti transfer</a>
                                    @if($withdrawal->payout_whatsapp_sent_at)
                                        <small style="display: block; color: #1f6b4a;">Terkirim ke WhatsApp {{ $withdrawal->payout_whatsapp_sent_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                                    @elseif($withdrawal->payout_whatsapp_error)
                                        <small style="display: block; color: #8f2d1c;">Gagal kirim WhatsApp: {{ $withdrawal->payout_whatsapp_error }}</small>
                                    @endif
                                    @if($whatsappEnabled)
                                        <form method="POST" action="{{ route('admin.withdrawals.whatsapp', $withdrawal->id) }}" style="margin-top: 4px;">
                                            @csrf
                                            <button type="submit" class="btn-outline-small">{{ $withdrawal->payout_whatsapp_sent_at ? 'Kirim Ulang ke WhatsApp' : 'Kirim ke WhatsApp' }}</button>
                                        </form>
                                    @endif
                                @endif
                                @if($withdrawal->payout_status === \App\Models\Transaction::PAYOUT_PAID && $withdrawal->payout_channel !== 'sedekah')
                                    @if($withdrawal->reversal_exists)
                                        <small style="display: block; color: #7a4b0c;">Sudah dikoreksi</small>
                                    @else
                                        <details style="margin-top: 6px;">
                                            <summary style="cursor: pointer; color: #8f2d1c;">Koreksi</summary>
                                            <form method="POST" action="{{ route('admin.withdrawals.reverse', $withdrawal->id) }}" style="display: flex; flex-direction: column; gap: 6px; margin-top: 6px;" data-confirm="Kembalikan Rp {{ number_format($withdrawal->total_amount, 0, ',', '.') }} ke saldo warga?">
                                                @csrf
                                                <input type="text" name="reason" class="calc-input" maxlength="255" required placeholder="Alasan koreksi" aria-label="Alasan koreksi pencairan">
                                                <input type="password" name="admin_password" class="calc-input" required placeholder="Kata sandi pengurus" aria-label="Kata sandi pengurus" autocomplete="current-password">
                                                <button type="submit" class="secondary-button">Kembalikan ke Saldo Warga</button>
                                            </form>
                                        </details>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="padding: 18px 12px; text-align: center; color: #5d6b63;">Belum ada riwayat pencairan untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($history->hasPages())
            {{ $history->links() }}
        @endif
    </section>
</div>
@endsection
