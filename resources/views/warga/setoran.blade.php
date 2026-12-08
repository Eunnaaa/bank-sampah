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

    <div class="profil-split-grid" style="margin-top: 20px; align-items: start;">
        @if($pendingRequest)
            <script nonce="{{ $cspNonce ?? '' }}">
            document.addEventListener('alpine:init', () => Alpine.data('pendingDepositActions', () => ({
                showCancelModal: false,

                openCancel() {
                    this.showCancelModal = true;
                },

                closeCancel() {
                    this.showCancelModal = false;
                },
            })));
            </script>
            <section aria-labelledby="pending-request-title" x-data="pendingDepositActions" style="background: #ffffff; border: 1px solid #fde68a; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 8px;">
                    <h2 id="pending-request-title" style="margin: 0; font-size: 1.1rem; color: #10382d;">Menunggu Ditimbang</h2>
                    <span style="background: #fef3c7; color: #92400e; font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 999px;">
                        Diajukan {{ $pendingRequest->created_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}
                    </span>
                </div>
                <p style="margin: 0 0 14px; font-size: 0.88rem; color: #64748b;">Bawa sampah ini ke pos timbang. Bobot akhir dan saldo mengikuti hasil timbangan petugas.</p>

                @php($pendingSchedule = $pendingRequest->schedule)
                <div style="margin: 0 0 14px; padding: 10px 12px; border-radius: 10px; font-size: 0.88rem; {{ $pendingSchedule && $pendingSchedule->status === \App\Models\CollectionSchedule::STATUS_CANCELLED ? 'background: #fef2f2; color: #991b1b;' : 'background: #f0fdf4; color: #166534;' }}">
                    @if($pendingSchedule === null)
                        <strong>Tanpa jadwal.</strong> Bawa sampah saat jam layanan pos timbang.
                    @elseif($pendingSchedule->status === \App\Models\CollectionSchedule::STATUS_CANCELLED)
                        <strong>Jadwal dibatalkan pengurus:</strong> {{ $pendingSchedule->summaryLabel() }}. Bawa sampah pada jadwal lain, atau batalkan pengajuan lalu pilih jadwal baru.
                    @else
                        <strong>Jadwal timbang:</strong> {{ $pendingSchedule->summaryLabel() }}
                    @endif
                </div>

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

                <button type="button" class="secondary-button" @click="openCancel" style="margin-top: 16px; width: 100%; justify-content: center; color: #991b1b; border-color: #fecaca;">
                    Batalkan Pengajuan
                </button>

                <dialog class="overlay modal-overlay" x-dialog="showCancelModal" aria-labelledby="cancel-deposit-modal-title">
                    <div class="modal-card" style="max-width: 440px;">
                        <div class="modal-head">
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <span style="width: 36px; height: 36px; border-radius: 10px; background: #fef2f2; color: #991b1b; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;">
                                    <x-icon name="alert-triangle" size="18" />
                                </span>
                                <h3 id="cancel-deposit-modal-title" style="margin: 0;">Batalkan Pengajuan Setoran?</h3>
                            </div>
                            <button type="button" class="modal-close" aria-label="Tutup" @click="closeCancel">&times;</button>
                        </div>
                        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 12px; padding: 12px 14px; margin: 4px 0 14px;">
                            <div style="font-weight: 700; color: #991b1b; font-size: 0.9rem;">
                                {{ count($pendingRequest->items) }} jenis sampah menunggu ditimbang
                            </div>
                            <div style="color: #7f1d1d; font-size: 0.82rem; margin-top: 3px;">
                                Diajukan {{ $pendingRequest->created_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}
                            </div>
                        </div>
                        <p style="margin: 0; font-size: 0.88rem; color: #475569; line-height: 1.55;">
                            Pengajuan yang dibatalkan tidak akan diproses di pos timbang. Anda tetap dapat membuat pengajuan setoran baru kapan saja.
                        </p>
                        <form action="{{ route('warga.deposits.cancel', $pendingRequest->id) }}" method="POST" style="margin-top: 20px;">
                            @csrf
                            @method('DELETE')
                            <div class="modal-actions" style="display: flex; gap: 10px; justify-content: flex-end;">
                                <button type="button" class="secondary-button" @click="closeCancel" autofocus>Kembali</button>
                                <button type="submit" class="primary-button" style="background: #b91c1c; border-color: #b91c1c; box-shadow: 0 6px 14px rgba(185, 28, 28, 0.2);">
                                    Ya, Batalkan
                                </button>
                            </div>
                        </form>
                    </div>
                </dialog>
            </section>
        @elseif($categories->isEmpty())
            <section style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; padding: 22px;">
                <h2 style="margin: 0 0 6px; font-size: 1.1rem; color: #10382d;">Katalog belum tersedia</h2>
                <p style="margin: 0; color: #64748b;">Belum ada jenis sampah yang diterima. Hubungi pengurus RT.</p>
            </section>
        @else
            <script nonce="{{ $cspNonce ?? '' }}">
            document.addEventListener('alpine:init', () => Alpine.data('depositRequestForm', () => ({
                categories: {{ Js::from($categories) }},
                guides: {{ Js::from($categories->mapWithKeys(fn ($category) => [$category->id => $category->sortingGuide()])->filter()) }},
                items: {{ Js::from(is_array(old('items')) && old('items') !== [] ? array_values(old('items')) : [['category_id' => $categories->first()->id, 'weight' => '']]) }},

                addRow() {
                    const used = this.items.map(item => item.category_id);
                    const nextCategory = this.categories.find(category => ! used.includes(category.id));
                    this.items.push({
                        category_id: nextCategory ? nextCategory.id : this.categories[0].id,
                        weight: '',
                    });
                },

                removeRow(idx) {
                    this.items.splice(idx, 1);
                },

                get canRemoveRow() {
                    return this.items.length > 1;
                },

                get canAddRow() {
                    return this.items.length < Math.min(20, this.categories.length);
                },

                categoryFieldName(idx) {
                    return 'items[' + idx + '][category_id]';
                },

                weightFieldName(idx) {
                    return 'items[' + idx + '][weight]';
                },

                categoryAriaLabel(idx) {
                    return 'Jenis sampah baris ' + (idx + 1);
                },

                weightAriaLabel(idx) {
                    return 'Perkiraan bobot baris ' + (idx + 1);
                },

                removeAriaLabel(idx) {
                    return 'Hapus baris ' + (idx + 1);
                },

                categoryOptionLabel(category) {
                    return category.name + ' (Rp ' + Number(category.price_per_unit).toLocaleString('id-ID') + '/' + category.unit + ')';
                },

                guideText(item) {
                    return this.guides[item.category_id] || '';
                },

                estimate(item) {
                    const category = this.categories.find(category => category.id === item.category_id);
                    return category ? Math.round((Number(item.weight) || 0) * category.price_per_unit) : 0;
                },

                estimateText(item) {
                    return 'Perkiraan Rp ' + this.estimate(item).toLocaleString('id-ID');
                },

                get total() {
                    return this.items.reduce((sum, item) => sum + this.estimate(item), 0);
                },

                get totalFormatted() {
                    return 'Rp ' + this.total.toLocaleString('id-ID');
                },
            })));
            </script>
            <section aria-labelledby="deposit-form-title" style="background: #ffffff; border: 1px solid #dce6df; border-radius: 18px; box-shadow: 0 4px 18px rgba(16, 56, 45, 0.04); padding: 22px;" x-data="depositRequestForm">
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
                    <div class="form-group" style="margin-bottom: 16px;">
                        <label for="deposit-schedule">Jadwal &amp; Petugas Penimbangan</label>
                        @if($schedules->isNotEmpty())
                            <select id="deposit-schedule" name="collection_schedule_id" class="calc-select" style="height: 44px; width: 100%;" aria-describedby="deposit-schedule-help">
                                @foreach($schedules as $schedule)
                                    <option value="{{ $schedule->id }}" @selected(old('collection_schedule_id', $schedules->first()->id) === $schedule->id)>{{ $schedule->summaryLabel() }}</option>
                                @endforeach
                                <option value="" @selected(old('collection_schedule_id', $schedules->first()->id) === null)>Tanpa jadwal, datang di jam layanan pos</option>
                            </select>
                            <small id="deposit-schedule-help" style="display: block; margin-top: 4px; color: #64748b;">Bawa sampah ke pos sesuai jadwal yang dipilih. Petugas pada jadwal tersebut akan menimbangnya.</small>
                        @else
                            <p id="deposit-schedule-help" style="margin: 4px 0 0; font-size: 0.88rem; color: #64748b;">Belum ada jadwal penimbangan mendatang. Bawa sampah saat jam layanan pos timbang.</p>
                        @endif
                    </div>

                    <div role="group" aria-label="Rincian sampah" style="display: flex; flex-direction: column; gap: 10px;">
                        <template x-for="(item, idx) in items" :key="idx">
                            <div style="display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px;">
                                <select class="calc-select" style="height: 44px; width: 100%;" :name="categoryFieldName(idx)" x-model="item.category_id" :aria-label="categoryAriaLabel(idx)" required>
                                    <template x-for="category in categories" :key="category.id">
                                        <option :value="category.id" x-text="categoryOptionLabel(category)"></option>
                                    </template>
                                </select>
                                <input type="number" class="calc-input" style="height: 44px;" step="0.01" min="0.01" inputmode="decimal" placeholder="Perkiraan bobot" :name="weightFieldName(idx)" x-model="item.weight" :aria-label="weightAriaLabel(idx)" required>
                                <button type="button" @click="removeRow(idx)" x-show="canRemoveRow" style="background: none; border: none; cursor: pointer; color: #b91c1c; display: flex; align-items: center; min-width: 32px; min-height: 32px; justify-content: center;" :aria-label="removeAriaLabel(idx)">
                                    <x-icon name="trash" size="16" />
                                </button>
                                <small x-show="guideText(item)" style="grid-column: 1 / -1; color: #475569;" x-text="guideText(item)"></small>
                                <small style="grid-column: 1 / -1; color: #166534; font-weight: 700;" x-text="estimateText(item)"></small>
                            </div>
                        </template>
                    </div>

                    <button type="button" class="btn-outline-small" @click="addRow" x-show="canAddRow" style="margin-top: 12px;">
                        + Tambah Jenis Sampah
                    </button>

                    <div class="form-group" style="margin-top: 16px;">
                        <label for="deposit-notes">Catatan untuk Petugas (Opsional)</label>
                        <input id="deposit-notes" type="text" name="notes" class="calc-input" maxlength="255" value="{{ old('notes') }}" placeholder="Contoh: Kardus sudah dilipat dan diikat">
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 18px; padding-top: 14px; border-top: 1px dashed #cbd5e1;">
                        <span style="color: #475569;">Perkiraan total</span>
                        <strong style="font-size: 1.15rem; color: #166534;" x-text="totalFormatted"></strong>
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
                    @if($depositRequest->schedule)
                        <p style="margin: 4px 0 0; font-size: 0.82rem; color: #64748b;">Jadwal: {{ $depositRequest->schedule->summaryLabel() }}</p>
                    @endif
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
