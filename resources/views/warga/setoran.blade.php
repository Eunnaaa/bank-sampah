@extends('layouts.warga', ['title' => 'Ajukan Setoran — Si-BankSampah'])

@section('warga_content')
<div class="warga-setoran-wrap">
    <div class="warga-page-header">
        <div>
            <span class="section-label">SETORAN SAMPAH</span>
            <h1>Ajukan Setoran Sampah</h1>
            <p>Tulis jenis dan perkiraan bobot sampah yang akan Anda bawa. Petugas menimbang ulang di pos timbang, lalu saldo masuk setelah pengajuan disetujui.</p>
        </div>
    </div>

    <div class="profil-split-grid" style="display: grid; grid-template-columns: minmax(0, 1.15fr) minmax(0, 0.85fr); gap: 24px; margin-top: 20px; align-items: start;">
        @if($pendingRequest)
            <section aria-labelledby="pending-request-title" style="background: #ffffff; border: 1px solid #fde68a; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 8px;">
                    <h2 id="pending-request-title" style="margin: 0; font-size: 1.1rem; color: #10382d;">Menunggu Ditimbang</h2>
                    <span style="background: #fef3c7; color: #92400e; font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 999px;">
                        Diajukan {{ $pendingRequest->created_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}
                    </span>
                </div>
                <p style="margin: 0 0 14px; font-size: 0.88rem; color: #64748b;">Bawa sampah ini ke pos timbang. Bobot akhir dan saldo mengikuti hasil timbangan petugas.</p>

                <ul style="list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px;">
                    @foreach($pendingRequest->items as $item)
                        @php($category = $categoriesById->get($item['category_id']))
                        <li style="display: flex; justify-content: space-between; gap: 12px; padding: 10px 12px; background: #f8fafc; border-radius: 10px; font-size: 0.9rem;">
                            <span>{{ $category?->name ?? 'Komoditas tidak tersedia' }} · {{ rtrim(rtrim(number_format($item['weight'], 2, ',', '.'), '0'), ',') }} {{ $category?->unit }}</span>
                            <strong style="color: #166534;">± Rp {{ number_format((int) round($item['weight'] * ($category?->price_per_unit ?? 0)), 0, ',', '.') }}</strong>
                        </li>
                    @endforeach
                </ul>

                @if($pendingRequest->notes)
                    <p style="margin: 12px 0 0; font-size: 0.88rem; color: #475569;">Catatan: {{ $pendingRequest->notes }}</p>
                @endif

                <form action="{{ route('warga.deposits.cancel', $pendingRequest->id) }}" method="POST" onsubmit="return confirm('Batalkan pengajuan setoran ini?')" style="margin-top: 16px;">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="secondary-button" style="width: 100%; justify-content: center;">Batalkan Pengajuan</button>
                </form>
            </section>
        @elseif($categories->isEmpty())
            <section style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h2 style="margin: 0 0 6px; font-size: 1.1rem; color: #10382d;">Katalog belum tersedia</h2>
                <p style="margin: 0; color: #64748b;">Belum ada jenis sampah yang diterima. Hubungi pengurus RT.</p>
            </section>
        @else
            <section aria-labelledby="deposit-form-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;" x-data="{
                categories: {{ Js::from($categories) }},
                items: {{ Js::from(is_array(old('items')) && old('items') !== [] ? array_values(old('items')) : [['category_id' => $categories->first()->id, 'weight' => '']]) }},
                addRow() {
                    const used = this.items.map(item => item.category_id);
                    this.items.push({ category_id: this.categories.find(category => ! used.includes(category.id))?.id || this.categories[0].id, weight: '' });
                },
                estimate(item) {
                    const category = this.categories.find(category => category.id === item.category_id);
                    return category ? Math.round((Number(item.weight) || 0) * category.price_per_unit) : 0;
                },
                get total() {
                    return this.items.reduce((sum, item) => sum + this.estimate(item), 0);
                }
            }">
                <h2 id="deposit-form-title" style="margin: 0 0 4px; font-size: 1.1rem; color: #10382d;">Rincian Sampah</h2>
                <p style="margin: 0 0 16px; font-size: 0.88rem; color: #64748b;">Satu baris untuk setiap jenis sampah. Perkiraan nilai memakai harga katalog hari ini.</p>

                @if($errors->any())
                    <div class="alert alert-danger" role="alert" style="margin-bottom: 14px; padding: 10px 14px; font-size: 13px;">
                        <ul style="margin: 0; padding-left: 18px;">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form action="{{ route('warga.deposits.store') }}" method="POST">
                    @csrf
                    <div role="group" aria-label="Rincian sampah" style="display: flex; flex-direction: column; gap: 10px;">
                        <template x-for="(item, idx) in items" :key="idx">
                            <div style="display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px;">
                                <select class="calc-select" style="height: 44px; width: 100%;" :name="`items[${idx}][category_id]`" x-model="item.category_id" :aria-label="`Jenis sampah baris ${idx + 1}`" required>
                                    <template x-for="category in categories" :key="category.id">
                                        <option :value="category.id" x-text="`${category.name} (Rp ${Number(category.price_per_unit).toLocaleString('id-ID')}/${category.unit})`"></option>
                                    </template>
                                </select>
                                <input type="number" class="calc-input" style="height: 44px;" step="0.01" min="0.01" inputmode="decimal" placeholder="Perkiraan bobot" :name="`items[${idx}][weight]`" x-model="item.weight" :aria-label="`Perkiraan bobot baris ${idx + 1}`" required>
                                <button type="button" @click="items.splice(idx, 1)" x-show="items.length > 1" style="background: none; border: none; cursor: pointer; color: #b91c1c; display: flex; align-items: center; min-width: 32px; min-height: 32px; justify-content: center;" :aria-label="`Hapus baris ${idx + 1}`">
                                    <x-icon name="trash" size="16" />
                                </button>
                                <small style="grid-column: 1 / -1; color: #166534; font-weight: 700;" x-text="'Perkiraan Rp ' + estimate(item).toLocaleString('id-ID')"></small>
                            </div>
                        </template>
                    </div>

                    <button type="button" class="btn-outline-small" @click="addRow()" x-show="items.length < Math.min(20, categories.length)" style="margin-top: 12px;">
                        + Tambah Jenis Sampah
                    </button>

                    <div class="form-group" style="margin-top: 16px;">
                        <label for="deposit-notes">Catatan untuk Petugas (Opsional)</label>
                        <input id="deposit-notes" type="text" name="notes" class="calc-input" maxlength="255" value="{{ old('notes') }}" placeholder="Contoh: Kardus sudah dilipat dan diikat">
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 18px; padding-top: 14px; border-top: 1px dashed #cbd5e1;">
                        <span style="color: #475569;">Perkiraan total</span>
                        <strong style="font-size: 1.15rem; color: #166534;" x-text="'Rp ' + total.toLocaleString('id-ID')"></strong>
                    </div>

                    <button type="submit" class="primary-button" style="margin-top: 16px; width: 100%; justify-content: center;">
                        <x-icon name="package" size="16" />
                        <span>Kirim Pengajuan Setoran</span>
                    </button>
                </form>
            </section>
        @endif

        <section aria-labelledby="deposit-history-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
            <h2 id="deposit-history-title" style="margin: 0 0 14px; font-size: 1.1rem; color: #10382d;">Riwayat Pengajuan</h2>
            @forelse($depositRequests as $depositRequest)
                <div style="padding: 12px 0; border-top: 1px solid #f1f5f9;">
                    <div style="display: flex; justify-content: space-between; gap: 10px; align-items: center;">
                        <small style="color: #64748b;">{{ $depositRequest->created_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y, H:i') }}</small>
                        <span style="font-size: 0.75rem; font-weight: 700; padding: 3px 9px; border-radius: 999px; {{ match ($depositRequest->status) {
                            \App\Models\DepositRequest::STATUS_APPROVED => 'background: #dcfce7; color: #166534;',
                            \App\Models\DepositRequest::STATUS_REJECTED => 'background: #fee2e2; color: #991b1b;',
                            \App\Models\DepositRequest::STATUS_CANCELLED => 'background: #f1f5f9; color: #475569;',
                            default => 'background: #fef3c7; color: #92400e;',
                        } }}">{{ $depositRequest->statusLabel() }}</span>
                    </div>
                    <p style="margin: 6px 0 0; font-size: 0.88rem; color: #334155;">
                        {{ collect($depositRequest->items)->map(fn (array $item): string => ($categoriesById->get($item['category_id'])?->name ?? 'Komoditas').' '.rtrim(rtrim(number_format($item['weight'], 2, ',', '.'), '0'), ',').' '.($categoriesById->get($item['category_id'])?->unit ?? ''))->implode(' · ') }}
                    </p>
                    @if($depositRequest->transaction)
                        <p style="margin: 4px 0 0; font-size: 0.85rem; color: #166534; font-weight: 700;">Masuk saldo Rp {{ number_format($depositRequest->transaction->total_amount, 0, ',', '.') }} (hasil timbangan)</p>
                    @elseif($depositRequest->rejection_reason)
                        <p style="margin: 4px 0 0; font-size: 0.85rem; color: #991b1b;">Alasan: {{ $depositRequest->rejection_reason }}</p>
                    @endif
                </div>
            @empty
                <p style="margin: 0; color: #64748b;">Belum ada pengajuan setoran.</p>
            @endforelse
        </section>
    </div>
</div>
@endsection
