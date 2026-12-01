@extends('layouts.admin')

@section('admin_content')
<div class="cash-book-page">
    <div class="page-header">
        <div>
            <h1>Buku Kas RT</h1>
            <p>Posisi uang kas bank sampah. Penjualan ke pengepul dan pencairan yang disalurkan tercatat otomatis. Pemasukan lain dan biaya operasional dicatat di sini.</p>
        </div>
    </div>

    <section class="metric-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 20px;" aria-label="Ringkasan kas">
        <div class="table-card" style="padding: 16px;"><small style="color: #5d6b63;">Kas fisik saat ini</small><strong style="display: block; font-size: 1.4rem; color: #173f35;">Rp {{ number_format($summary['cash'], 0, ',', '.') }}</strong></div>
        <div class="table-card" style="padding: 16px;"><small style="color: #5d6b63;">Titipan warga (saldo + ditahan)</small><strong style="display: block; font-size: 1.4rem; color: #7a4b0c;">Rp {{ number_format($summary['liabilities'], 0, ',', '.') }}</strong></div>
        <div class="table-card" style="padding: 16px;"><small style="color: #5d6b63;">Dana bebas RT</small><strong style="display: block; font-size: 1.4rem; color: {{ $summary['free'] < 0 ? '#8f2d1c' : '#1f6b4a' }};">Rp {{ number_format($summary['free'], 0, ',', '.') }}</strong></div>
        <div class="table-card" style="padding: 16px;"><small style="color: #5d6b63;">Sedekah warga terkumpul</small><strong style="display: block; font-size: 1.4rem; color: #173f35;">Rp {{ number_format($summary['donations'], 0, ',', '.') }}</strong></div>
    </section>
    @if($summary['free'] < 0)
        <div class="alert" role="alert" style="background: #fbe9e4; color: #8f2d1c; padding: 12px 16px; border-radius: 10px; margin-bottom: 20px;">Kas fisik lebih kecil dari uang titipan warga. Jika semua warga mencairkan saldo sekarang, kas tidak cukup.</div>
    @endif
    <p style="color: #5d6b63; font-size: 0.85rem; margin: -8px 0 20px;">
        Penjualan Rp {{ number_format($summary['sales'], 0, ',', '.') }} + pemasukan lain Rp {{ number_format($summary['income'], 0, ',', '.') }}
        − pencairan disalurkan Rp {{ number_format($summary['paid_out'], 0, ',', '.') }} − biaya Rp {{ number_format($summary['expenses'], 0, ',', '.') }}.
    </p>

    <section class="table-card" aria-labelledby="cash-entry-heading" style="padding: 18px; margin-bottom: 20px;" x-data="{ direction: {{ Js::from(old('direction', 'expense')) }} }">
        <h2 id="cash-entry-heading" style="margin: 0 0 12px; font-size: 1.05rem;">Catat Pemasukan atau Pengeluaran</h2>
        <form method="POST" action="{{ route('admin.cash.store') }}" style="display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end;">
            @csrf
            <div class="form-group" style="flex: 0 1 160px;">
                <label for="cash-direction">Jenis</label>
                <select id="cash-direction" name="direction" class="calc-select" x-model="direction" style="height: 44px; width: 100%;">
                    <option value="expense">Pengeluaran</option>
                    <option value="income">Pemasukan</option>
                </select>
            </div>
            <div class="form-group" style="flex: 1 1 200px;">
                <label for="cash-category">Kategori</label>
                <select id="cash-category" name="category" class="calc-select" required style="height: 44px; width: 100%;">
                    <template x-if="direction === 'expense'"><optgroup label="Pengeluaran">@foreach(\App\Models\CashEntry::EXPENSE_CATEGORIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</optgroup></template>
                    <template x-if="direction === 'income'"><optgroup label="Pemasukan">@foreach(\App\Models\CashEntry::INCOME_CATEGORIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</optgroup></template>
                </select>
            </div>
            <div class="form-group" style="flex: 0 1 160px;">
                <label for="cash-amount">Nominal (Rp)</label>
                <input id="cash-amount" type="number" name="amount" min="1" step="1" class="calc-input" value="{{ old('amount') }}" required>
            </div>
            <div class="form-group" style="flex: 0 1 170px;">
                <label for="cash-date">Tanggal</label>
                <input id="cash-date" type="date" name="entry_date" class="calc-input" value="{{ old('entry_date', now(config('app.business_timezone'))->toDateString()) }}" required>
            </div>
            <div class="form-group" style="flex: 2 1 220px;">
                <label for="cash-notes">Keterangan</label>
                <input id="cash-notes" type="text" name="notes" maxlength="255" class="calc-input" value="{{ old('notes') }}" placeholder="Contoh: sewa pikap ke pengepul">
            </div>
            <button type="submit" class="primary-button" style="height: 44px;">Simpan Catatan</button>
        </form>
        <p style="margin: 10px 0 0; color: #5d6b63; font-size: 0.82rem;">Catatan tidak bisa diubah. Untuk membetulkan kesalahan, catat entri kebalikannya dengan keterangan koreksi.</p>
    </section>

    <section class="table-card" aria-labelledby="cash-history-heading" style="padding: 16px;">
        <h2 id="cash-history-heading" style="margin: 0 0 12px; font-size: 1.05rem;">Riwayat Catatan Kas</h2>
        <div style="overflow-x: auto;">
            <table class="admin-table" style="width: 100%; border-collapse: collapse;">
                <thead><tr>
                    <th style="padding: 8px 10px; text-align: left;">Tanggal</th>
                    <th style="padding: 8px 10px; text-align: left;">Kategori</th>
                    <th style="padding: 8px 10px; text-align: right;">Nominal</th>
                    <th style="padding: 8px 10px; text-align: left;">Keterangan</th>
                    <th style="padding: 8px 10px; text-align: left;">Dicatat oleh</th>
                </tr></thead>
                <tbody>
                    @forelse($entries as $entry)
                        <tr style="border-top: 1px solid #e5e9e5;">
                            <td style="padding: 8px 10px; white-space: nowrap;">{{ $entry->entry_date->translatedFormat('d M Y') }}</td>
                            <td style="padding: 8px 10px;">{{ $entry->categoryLabel() }}</td>
                            <td style="padding: 8px 10px; text-align: right; white-space: nowrap; color: {{ $entry->direction === 'income' ? '#1f6b4a' : '#8f2d1c' }};">{{ $entry->direction === 'income' ? '+' : '−' }}Rp {{ number_format($entry->amount, 0, ',', '.') }}</td>
                            <td style="padding: 8px 10px;">{{ $entry->notes ?? '-' }}</td>
                            <td style="padding: 8px 10px;">{{ $entry->recorder?->full_name ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" style="padding: 18px 10px; text-align: center; color: #5d6b63;">Belum ada catatan kas manual.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($entries->hasPages()) {{ $entries->links() }} @endif
    </section>
</div>
@endsection
