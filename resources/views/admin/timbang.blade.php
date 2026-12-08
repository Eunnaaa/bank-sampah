@extends('layouts.admin')

@section('admin_content')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('alpine:init', () => Alpine.data('weighingForm', () => ({
    residents: {{ Js::from($residents) }},
    categories: {{ Js::from($categories) }},
    pendingRequests: {{ Js::from($pendingRequests) }},
    queueFilter: 'all',
    processingRequest: null,
    approveUrlTemplate: {{ Js::from(route('admin.deposit-requests.approve', '00000000-0000-0000-0000-000000000000')) }},
    rejectUrlTemplate: {{ Js::from(route('admin.deposit-requests.reject', '00000000-0000-0000-0000-000000000000')) }},
    selectedResidentId: '',
    requestId: {{ Js::from((string) Str::uuid()) }},
    activationUrl: '',
    notes: '',
    items: [
        { category_id: {{ Js::from($categories->first()?->id ?? '') }}, weight: '' }
    ],
    showReceiptModal: false,
    showQuickAddResident: false,
    showScanQrModal: false,
    qrScanInput: '',
    residentDefaults: {{ Js::from($residentDefaults) }},
    newResident: {{ Js::from($residentDefaults) }},
    receiptData: null,
    isSubmitting: false,
    errorMessage: '',

    scanQrCode() {
        if (!this.qrScanInput) return;
        let query = this.qrScanInput.trim();
        if (query.startsWith('BS:')) query = query.replace('BS:', '');
        if (query.startsWith('BS-WARGA:')) query = query.replace('BS-WARGA:', '');

        // Try parsing JSON if scanner sent full payload
        try {
            const parsed = JSON.parse(query);
            if (parsed.id) query = parsed.id;
            else if (parsed.phone) query = parsed.phone;
            else if (parsed.resident_id) query = parsed.resident_id;
        } catch (e) {}

        const match = this.residents.find(r => r.id === query || r.phone_number === query);
        if (match) {
            this.processingRequest = null;
            this.selectedResidentId = match.id;
            this.showScanQrModal = false;
            this.qrScanInput = '';
            this.errorMessage = '';
        } else {
            alert('Nasabah tidak ditemukan dengan kode QR tersebut.');
        }
    },

    async quickSaveResident() {
        try {
            const resp = await fetch({{ Js::from(route('admin.residents.store')) }}, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }}
                },
                body: JSON.stringify(this.newResident)
            });
            const json = await resp.json();
            if (resp.ok && json.success) {
                this.residents.push(json.data);
                this.activationUrl = json.activation_url || '';
                this.processingRequest = null;
                this.selectedResidentId = json.data.id;
                this.showQuickAddResident = false;
                this.newResident = { ...this.residentDefaults };
            } else {
                alert(Object.values(json.errors || {}).flat()[0] || json.message || 'Gagal mendaftarkan warga.');
            }
        } catch (e) {
            alert('Terjadi kesalahan: ' + e.message);
        }
    },

    requestUrl(template, id) {
        return template.replace('00000000-0000-0000-0000-000000000000', id);
    },

    startProcessing(request) {
        const knownItems = request.items.filter(item => this.categories.some(category => category.id === item.category_id));
        this.processingRequest = request;
        this.selectedResidentId = request.resident_id;
        this.items = knownItems.length
            ? knownItems.map(item => ({ category_id: item.category_id, weight: '' }))
            : [{ category_id: this.categories[0]?.id || '', weight: '' }];
        this.notes = '';
        this.errorMessage = '';
        this.$nextTick(() => document.getElementById('weighing-form-card')?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    },

    stopProcessing() {
        this.processingRequest = null;
        this.selectedResidentId = '';
        this.items = [{ category_id: this.categories[0]?.id || '', weight: '' }];
        this.notes = '';
    },

    get selectedResident() {
        return this.residents.find(r => r.id === this.selectedResidentId) || null;
    },

    formatNumber(value) {
        return Number(value).toLocaleString('id-ID');
    },

    estimateSummary(items) {
        return items.map(item => `${item.name} ${this.formatNumber(item.weight)} ${item.unit}`).join(' · ');
    },

    addRow() {
        this.items.push({ category_id: this.categories[0]?.id || '', weight: '' });
    },

    removeRow(index) {
        if (this.items.length > 1) {
            this.items.splice(index, 1);
        }
    },

    getSubtotal(item) {
        const cat = this.categories.find(c => c.id === item.category_id);
        const hundredths = BigInt(Math.round((Number(item.weight) || 0) * 100));
        return cat ? Number((hundredths * BigInt(cat.price_per_unit) + 50n) / 100n) : 0;
    },

    get grandTotal() {
        const weights = {};
        for (const item of this.items) {
            weights[item.category_id] = (weights[item.category_id] || 0) + Math.round((Number(item.weight) || 0) * 100);
        }
        return Object.entries(weights).reduce((total, [id, weight]) => {
            const price = BigInt(this.categories.find(category => category.id === id)?.price_per_unit || 0);
            return total + Number((BigInt(weight) * price + 50n) / 100n);
        }, 0);
    },

    get quantitySummary() {
        const totals = {};
        for (const item of this.items) {
            const unit = this.categories.find(category => category.id === item.category_id)?.unit;
            if (unit) totals[unit] = (totals[unit] || 0) + (Number(item.weight) || 0);
        }
        return Object.entries(totals).map(([unit, quantity]) => `${quantity.toFixed(2)} ${unit}`).join(' · ') || '-';
    },

    async submitWeighing() {
        this.errorMessage = '';
        if (!this.selectedResidentId) {
            this.errorMessage = 'Pilih warga nasabah terlebih dahulu.';
            return;
        }

        for (const input of this.$root.querySelectorAll('[data-weigh-weight]')) {
            if (!input.reportValidity()) return;
        }

        if (this.isSubmitting) return;
        this.isSubmitting = true;
        try {
            const url = this.processingRequest
                ? this.requestUrl(this.approveUrlTemplate, this.processingRequest.id)
                : {{ Js::from(route('admin.weighing.store')) }};
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': {{ Js::from(csrf_token()) }}
                },
                body: JSON.stringify({
                    request_id: this.requestId,
                    resident_id: this.selectedResidentId,
                    notes: this.notes,
                    items: this.items
                })
            });

            const data = await response.json();
            if (!response.ok || !data.success) {
                this.errorMessage = Object.values(data.errors || {}).flat()[0] || data.message || 'Terjadi kesalahan saat menyimpan transaksi.';
                return;
            }

            this.receiptData = data.data.receipt;
            this.requestId = response.headers.get('X-Next-Request-ID');

            if (this.processingRequest) {
                this.pendingRequests = this.pendingRequests.filter(request => request.id !== this.processingRequest.id);
                this.processingRequest = null;
            }

            this.showReceiptModal = true;
            // Reset form
            this.items = [{ category_id: this.categories[0]?.id || '', weight: '' }];
            this.notes = '';
        } catch (err) {
            this.errorMessage = 'Gagal menghubungi server: ' + err.message;
        } finally {
            this.isSubmitting = false;
        }
    },

    get visibleRequests() {
        if (this.queueFilter === 'all') return this.pendingRequests;
        if (this.queueFilter === 'mine') return this.pendingRequests.filter(request => request.is_my_schedule);
        if (this.queueFilter === 'none') return this.pendingRequests.filter(request => !request.schedule_id);
        return this.pendingRequests.filter(request => request.schedule_id === this.queueFilter);
    },

    get waUrl() {
        return this.receiptData?.whatsappUrl || '#';
    }
})));
</script>

<div class="weighing-page" x-data="weighingForm">
    <div class="alert alert-success" x-show="activationUrl" style="display: none;">
        <p>Bagikan undangan berikut hanya kepada nasabah yang bersangkutan. Berlaku dua hari.</p>
        <a :href="activationUrl" x-text="activationUrl"></a>
    </div>
    <div class="page-header">
        <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: #15803d; background: #dcfce7; padding: 2px 8px; border-radius: 6px;">
                    OPERASIONAL TIMBANGAN · RT {{ auth()->user()->rt ?? '05' }} / RW {{ auth()->user()->rw ?? '08' }}
                </span>
            </div>
            <h1>Persetujuan &amp; Pencatatan Timbangan</h1>
            <p>Proses pengajuan setoran dari warga dengan bobot hasil timbangan, atau catat langsung setoran warga yang datang tanpa pengajuan.</p>
        </div>
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
            <button type="button" class="btn-outline-small" @click="showScanQrModal = true" style="padding: 0 14px; height: 38px;">
                <x-icon name="camera" size="15" /> <span>Scan QR Kartu Warga</span>
            </button>
            <button type="button" class="primary-button" @click="showQuickAddResident = true" style="height: 38px; font-size: 13px;">
                <span>+ Daftarkan Nasabah Baru</span>
            </button>
        </div>
    </div>

    <!-- Alert Error JS -->
    <template x-if="errorMessage">
        <div class="alert alert-danger" role="alert" style="margin-bottom: 20px;">
            <span><x-icon name="alert-triangle" size="16" /></span> <span x-text="errorMessage"></span>
        </div>
    </template>

    <!-- Antrean Pengajuan Setoran Warga -->
    <section class="table-card" aria-labelledby="deposit-queue-heading" style="margin-bottom: 20px; padding: 16px; background: #fff; border-radius: 14px; border: 1px solid var(--border-color);">
        <div style="display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
            <h2 id="deposit-queue-heading" style="margin: 0; font-size: 1.05rem; color: #1e3a2d;">Antrean Pengajuan Setoran</h2>
            <span style="background: #fef3c7; color: #92400e; font-size: 0.75rem; font-weight: 700; padding: 4px 10px; border-radius: 999px;" x-text="pendingRequests.length + ' menunggu'">{{ $pendingRequests->count() }} menunggu</span>
        </div>
        <p style="margin: 6px 0 12px; color: #64748b; font-size: 0.88rem;">Pilih pengajuan, timbang sampah warga, lalu setujui dengan bobot hasil timbangan. Saldo baru masuk setelah disetujui.</p>
        <div x-show="pendingRequests.length > 0" class="form-group" style="margin: 0 0 12px; max-width: 520px;">
            <label for="deposit-queue-filter">Tampilkan pengajuan</label>
            <select id="deposit-queue-filter" class="calc-select" x-model="queueFilter">
                <option value="all">Semua pengajuan</option>
                <option value="mine">Jadwal saya</option>
                <option value="none">Tanpa jadwal</option>
                @foreach($scheduleFilters as $scheduleFilter)
                    <option value="{{ $scheduleFilter['id'] }}">{{ $scheduleFilter['label'] }}</option>
                @endforeach
            </select>
        </div>
        <p x-show="pendingRequests.length === 0" style="margin: 0; color: #64748b; font-size: 0.88rem;">Belum ada pengajuan dari warga.</p>
        <p x-show="pendingRequests.length > 0 && visibleRequests.length === 0" style="display: none; margin: 0; color: #64748b; font-size: 0.88rem;">Tidak ada pengajuan untuk pilihan ini.</p>
        <div style="display: flex; flex-direction: column; gap: 10px;">
            <template x-for="request in visibleRequests" :key="request.id">
                <div :style="processingRequest && processingRequest.id === request.id ? 'border-color: #16a34a; background: #f0fdf4;' : ''" style="padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 12px;">
                    <div style="display: flex; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                        <h3 style="margin: 0; font-size: 0.95rem; color: #10382d;" x-text="request.resident_name + ' · ' + request.house_number"></h3>
                        <small style="color: #64748b;" x-text="'Diajukan ' + request.submitted_at"></small>
                    </div>
                    <p style="margin: 6px 0 0; font-size: 0.85rem; color: #166534;">
                        <span x-text="request.schedule_label"></span>
                        <strong x-show="request.is_my_schedule" style="margin-left: 6px; font-size: 0.72rem; background: #dcfce7; padding: 2px 8px; border-radius: 999px;">Jadwal Anda</strong>
                    </p>
                    <p style="margin: 6px 0 0; font-size: 0.88rem; color: #334155;" x-text="'Perkiraan warga: ' + estimateSummary(request.items)"></p>
                    <p x-show="request.notes" style="margin: 4px 0 0; font-size: 0.85rem; color: #475569;" x-text="'Catatan: ' + request.notes"></p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 10px;">
                        <button type="button" class="primary-button" @click="startProcessing(request)" :disabled="processingRequest && processingRequest.id === request.id" style="height: 38px; font-size: 13px;">
                            <x-icon name="scale" size="15" /> <span>Timbang &amp; Setujui</span>
                        </button>
                        <form method="POST" :action="requestUrl(rejectUrlTemplate, request.id)" style="display: flex; gap: 6px; flex: 1; min-width: 240px;">
                            @csrf
                            <input type="text" name="reason" class="calc-input" style="height: 38px;" maxlength="255" placeholder="Alasan penolakan" required :aria-label="'Alasan menolak pengajuan ' + request.resident_name">
                            <button type="submit" class="secondary-button" style="height: 38px; font-size: 13px;">Tolak</button>
                        </form>
                    </div>
                </div>
            </template>
        </div>
    </section>

    <div class="weighing-grid">
        <!-- Panel Form Input -->
        <div id="weighing-form-card" class="weighing-form-card" style="background: #fff; padding: 24px; border-radius: 14px; border: 1px solid var(--border-color);">
            <div x-show="processingRequest" role="status" style="display: none; margin-bottom: 18px; padding: 12px 14px; background: #f0fdf4; border: 1px solid #86efac; border-radius: 10px; color: #166534;">
                <div style="display: flex; justify-content: space-between; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <strong x-text="processingRequest && ('Memproses pengajuan ' + processingRequest.resident_name)"></strong>
                    <button type="button" class="btn-outline-small" @click="stopProcessing()">Batal Proses</button>
                </div>
                <p style="margin: 6px 0 0; font-size: 0.85rem;">Isi bobot aktual dari timbangan sebelum menyetujui.</p>
            </div>
            <!-- Pilih Nasabah -->
            <div class="form-group">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                    <label for="select-resident" style="margin: 0;"><strong>1. Pilih Nasabah Warga</strong></label>
                    <div style="display: flex; gap: 6px;">
                        <button type="button" class="btn-outline-small" @click="showScanQrModal = true" style="padding: 2px 8px; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 4px;">
                            <x-icon name="camera" size="13" /> Scan QR
                        </button>
                        <button type="button" class="btn-outline-small" @click="showQuickAddResident = true" style="padding: 2px 8px; font-size: 0.78rem;">
                            + Daftarkan Warga Baru
                        </button>
                    </div>
                </div>
                <select id="select-resident" class="calc-select" style="height: 44px; width: 100%;" x-model="selectedResidentId" :disabled="processingRequest">
                    <option value="">-- Cari atau pilih warga nasabah --</option>
                    <template x-for="res in residents" :key="res.id">
                        <option :value="res.id" x-text="res.full_name + ' (' + res.house_number + ' · RT ' + res.rt + '/RW ' + res.rw + ')'"></option>
                    </template>
                </select>
            </div>

            <!-- Tabel Baris Timbangan -->
            <div style="margin-top: 24px;">
                <div id="weigh-items-label"><strong>2. Rincian Komoditas &amp; Bobot Timbangan</strong></div>
                <div role="group" aria-labelledby="weigh-items-label" style="margin-top: 10px; display: flex; flex-direction: column; gap: 12px;">
                    <template x-for="(it, idx) in items" :key="idx">
                        <div style="display: flex; gap: 12px; align-items: center; background: #fafafa; padding: 12px; border-radius: 8px; border: 1px solid #ebebeb;">
                            <div style="flex: 2;">
                                <select class="calc-select" style="height: 44px; width: 100%;" x-model="it.category_id" :aria-label="'Komoditas baris ' + (idx + 1)">
                                    <template x-for="cat in categories" :key="cat.id">
                                        <option :value="cat.id" x-text="cat.name + ' (Rp ' + formatNumber(cat.price_per_unit) + '/' + cat.unit + ')'"></option>
                                    </template>
                                </select>
                            </div>
                            <div style="flex: 1;">
                                <input type="number" step="0.01" min="0.01" max="99999999.99" required data-weigh-weight placeholder="Bobot aktual" class="calc-input" style="height: 44px;" x-model="it.weight" :aria-label="'Bobot aktual baris ' + (idx + 1)">
                            </div>
                            <div style="flex: 1; text-align: right; font-weight: 700; color: #1b5e20;">
                                <small>Perkiraan</small><br>
                                <span x-text="'Rp ' + getSubtotal(it).toLocaleString('id-ID')"></span>
                            </div>
                            <button type="button" @click="removeRow(idx)" style="background: none; border: none; cursor: pointer; color: #c62828; display: flex; align-items: center;" title="Hapus baris" :aria-label="'Hapus baris ' + (idx + 1)">
                                <x-icon name="trash" size="16" />
                            </button>
                        </div>
                    </template>
                </div>

                <button type="button" class="btn-outline-small" @click="addRow()" style="margin-top: 12px;">
                    + Tambah Baris Sampah
                </button>
            </div>

            <div class="form-group" style="margin-top: 20px;">
                <label for="weigh-notes">Catatan Tambahan (Opsional)</label>
                <input id="weigh-notes" type="text" class="calc-input" placeholder="Contoh: Kondisi kardus sangat kering & rapi" x-model="notes">
            </div>
        </div>

        <!-- Panel Ringkasan Total & Eksekusi -->
        <div class="weighing-summary-panel" style="background: #fff; padding: 24px; border-radius: 14px; border: 1px solid var(--border-color); display: flex; flex-direction: column; justify-content: space-between;">
            <div>
                <h3 style="margin: 0 0 16px; font-size: 16px; color: #1e3a2d;">Ringkasan Transaksi</h3>
                <p>Bobot komoditas yang sama dijumlahkan sebelum pembulatan rupiah.</p>
                <div style="display: flex; flex-direction: column; gap: 12px; font-size: 0.95rem;">
                    <div style="display: flex; justify-content: space-between;">
                        <span>Nasabah:</span>
                        <strong x-text="selectedResident ? selectedResident.full_name : '-'"></strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Alamat:</span>
                        <span x-text="selectedResident ? 'RT ' + selectedResident.rt + '/RW ' + selectedResident.rw + ' (' + selectedResident.house_number + ')' : '-'"></span>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span>Jumlah per satuan:</span>
                        <strong x-text="quantitySummary"></strong>
                    </div>
                    <div style="display: flex; justify-content: space-between; border-top: 1px dashed #ccc; padding-top: 12px; font-size: 1.15rem; color: #1b5e20;">
                        <strong>Total Rupiah:</strong>
                        <strong x-text="'Rp ' + grandTotal.toLocaleString('id-ID')"></strong>
                    </div>
                </div>
            </div>

            <button type="button" class="save-deposit-button" @click="submitWeighing()" :disabled="isSubmitting">
                <span x-show="!isSubmitting && !processingRequest"><x-icon name="save" size="16" /> Catat Setoran &amp; Terbitkan Struk</span>
                <span x-show="!isSubmitting && processingRequest" style="display: none;"><x-icon name="check" size="16" /> Setujui &amp; Catat Setoran</span>
                <span x-show="isSubmitting" style="display: none;">Menyimpan...</span>
            </button>
        </div>
    </div>

    <!-- Modal Struk WhatsApp & Print -->
    <dialog class="overlay modal-overlay" x-dialog="showReceiptModal" aria-labelledby="receipt-modal-title">
        <div class="modal-card" style="max-width: 500px;">
            <div class="modal-head">
                <h3 id="receipt-modal-title">Struk Setoran Berhasil</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showReceiptModal = false">&times;</button>
            </div>
            <div style="text-align: center; padding: 4px 0 16px;">
                <span style="color: #15803d; display: inline-flex;"><x-icon name="check-circle" size="40" /></span>
                <h4 style="margin: 8px 0 4px; font-size: 1.05rem; color: #173f35;">Setoran berhasil dicatat</h4>
                <p style="margin: 0; color: #475569; font-size: 0.88rem;">Saldo nasabah sudah bertambah sesuai hasil timbangan.</p>
            </div>

            <div style="background: #f8faf8; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; font-size: 0.9rem; line-height: 1.5;">
                <div style="display: flex; justify-content: space-between; gap: 12px; margin-bottom: 6px;">
                    <span style="color: #64748b;">Nasabah</span>
                    <strong style="color: #173f35; text-align: right;" x-text="receiptData && receiptData.residentName"></strong>
                </div>
                <div style="display: flex; justify-content: space-between; gap: 12px; margin-bottom: 6px;">
                    <span style="color: #64748b;">Waktu</span>
                    <span style="color: #334155; text-align: right;" x-text="receiptData && receiptData.date"></span>
                </div>
                <div style="display: flex; justify-content: space-between; gap: 12px;">
                    <span style="color: #64748b;">Petugas</span>
                    <span style="color: #334155; text-align: right;" x-text="receiptData && receiptData.officerName"></span>
                </div>

                <div x-show="receiptData && receiptData.items.length" style="border-top: 1px dashed #cbd5e1; margin-top: 12px; padding-top: 10px; display: flex; flex-direction: column; gap: 4px;">
                    <template x-for="(item, index) in receiptData ? receiptData.items : []" :key="index">
                        <div style="display: flex; justify-content: space-between; gap: 12px;">
                            <span style="color: #475569;" x-text="item.name + ' · ' + formatNumber(item.weight) + ' ' + item.unit"></span>
                            <span style="color: #0f172a; white-space: nowrap;" x-text="'Rp ' + formatNumber(item.subtotal)"></span>
                        </div>
                    </template>
                </div>

                <div style="border-top: 1.5px solid #cbd5e1; margin-top: 12px; padding-top: 10px; display: flex; justify-content: space-between; gap: 12px; color: #166534; font-size: 1rem;">
                    <strong>Total Setoran</strong>
                    <strong x-text="receiptData && ('Rp ' + formatNumber(receiptData.totalAmount))"></strong>
                </div>
                <div style="display: flex; justify-content: space-between; gap: 12px; margin-top: 4px; color: #166534;">
                    <span>Saldo Tabungan Baru</span>
                    <strong x-text="receiptData && (receiptData.newBalance == null ? 'Tidak tersedia' : 'Rp ' + formatNumber(receiptData.newBalance))"></strong>
                </div>
            </div>

            <div class="modal-actions" style="display: flex; flex-wrap: wrap; gap: 10px; margin-top: 18px;">
                <button type="button" class="secondary-button" @click="showReceiptModal = false" style="flex: 1 1 120px; height: 44px;">Tutup</button>
                <a :href="receiptData ? '/admin/transaksi/' + receiptData.id + '/cetak' : '#'" target="_blank" rel="noopener" class="secondary-button" style="flex: 1 1 120px; height: 44px;">Cetak Struk</a>
                <a :href="waUrl" target="_blank" rel="noopener noreferrer" class="primary-button" style="flex: 2 1 200px; height: 44px; background: #15803d; border-color: #15803d; box-shadow: none;">
                    <x-icon name="message-square" size="16" />
                    <span>Kirim Struk WhatsApp</span>
                </a>
            </div>
        </div>
    </dialog>

    <!-- Modal Pendaftaran Cepat Warga Baru -->
    <dialog class="overlay modal-overlay" x-dialog="showQuickAddResident" aria-labelledby="quick-add-resident-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="quick-add-resident-title">Daftar Cepat Nasabah Baru</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showQuickAddResident = false">&times;</button>
            </div>
            <form @submit.prevent="quickSaveResident()">
                <div class="form-group">
                    <label for="quick-add-resident-full-name">Nama Lengkap Warga</label>
                    <input autofocus id="quick-add-resident-full-name" type="text" class="calc-input" x-model="newResident.full_name" placeholder="Contoh: Ibu Rina" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="quick-add-resident-phone-number">Nomor WhatsApp Aktif</label>
                    <input id="quick-add-resident-phone-number" type="tel" class="calc-input" x-model="newResident.phone_number" placeholder="Contoh: 081234567890" required>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group">
                        <label for="quick-add-resident-rt">RT</label>
                        <input id="quick-add-resident-rt" type="text" class="calc-input" x-model="newResident.rt" required>
                    </div>
                    <div class="form-group">
                        <label for="quick-add-resident-rw">RW</label>
                        <input id="quick-add-resident-rw" type="text" class="calc-input" x-model="newResident.rw" required>
                    </div>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="quick-add-resident-house-number">Nomor Rumah / Blok</label>
                    <input id="quick-add-resident-house-number" type="text" class="calc-input" x-model="newResident.house_number" placeholder="Contoh: Blok C No. 08" required>
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showQuickAddResident = false">Batal</button>
                    <button type="submit" class="primary-button">Simpan &amp; Pilih Langsung</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Pindai / Input Kode QR Nasabah -->
    <dialog class="overlay modal-overlay" x-dialog="showScanQrModal" aria-labelledby="scan-qr-modal-title">
        <div class="modal-card" style="max-width: 440px;">
            <div class="modal-head">
                <h3 id="scan-qr-modal-title">Pindai QR Kartu Nasabah</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showScanQrModal = false">&times;</button>
            </div>
            <div style="padding: 16px 0;">
                <p style="font-size: 13px; color: #475569; margin: 0 0 14px;">
                    Scan kartu QR nasabah dengan barcode/QR scanner atau masukkan nomor WhatsApp / kode nasabah:
                </p>
                <form @submit.prevent="scanQrCode()">
                    <div class="form-group">
                        <label for="scan-qr-modal-code">Kode QR / No. WhatsApp</label>
                        <input id="scan-qr-modal-code"
                            type="text"
                            class="calc-input"
                            x-model="qrScanInput"
                            placeholder="Contoh: BS:081999888777"
                            autofocus
                            required
                        >
                    </div>
                    <div class="modal-actions" style="margin-top: 18px; display: flex; gap: 8px;">
                        <button type="button" class="secondary-button" @click="showScanQrModal = false" style="flex: 1;">Batal</button>
                        <button type="submit" class="primary-button" style="flex: 2; justify-content: center;">
                            <x-icon name="check" size="14" />
                            <span>Pilih Nasabah</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </dialog>
</div>
@endsection
