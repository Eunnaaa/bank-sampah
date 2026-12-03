@extends('layouts.admin')

@section('admin_content')
<div class="schedules-page" x-data="{ showForm: false, form: {},
    openCreate(date) { this.form = { id: '', title: 'Penimbangan rutin', collection_date: date, start_time: '08:00', end_time: '', location: '', notes: '', status: 'scheduled', is_past: false }; this.showForm = true; },
    openEdit(schedule) { this.form = schedule; this.showForm = true; } }">
    <div class="page-header">
        <div>
            <h1>Jadwal Pengepulan</h1>
            <p>Klik tanda + pada tanggal untuk menambah jadwal, atau klik jadwal untuk mengubah status dan detailnya. Warga mendapat pemberitahuan setiap ada perubahan.</p>
        </div>
        <button type="button" class="primary-button" @click="openCreate('{{ $calendar['today'] }}')">+ Tambah Jadwal</button>
    </div>

    <x-collection-calendar :calendar="$calendar" route-name="admin.schedules.index" :editable="true"
        :routine-label="$tenant->collection_weekday !== null ? 'Jadwal operasional rutin' : null" />

    <dialog class="overlay modal-overlay" x-dialog="showForm" aria-labelledby="schedule-form-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="schedule-form-title" x-text="form.id ? 'Ubah Jadwal Pengepulan' : 'Tambah Jadwal Pengepulan'"></h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showForm = false">&times;</button>
            </div>
            <form method="POST" :action="form.id ? `/admin/jadwal/${form.id}` : '{{ route('admin.schedules.store') }}'">
                @csrf
                <template x-if="form.id"><input type="hidden" name="_method" value="PUT"></template>
                <div class="form-group"><label for="schedule-title">Kegiatan</label><input id="schedule-title" name="title" class="calc-input" maxlength="100" x-model="form.title" required></div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group"><label for="schedule-date">Tanggal</label><input id="schedule-date" type="date" name="collection_date" class="calc-input" x-model="form.collection_date" :readonly="form.is_past" required></div>
                    <div class="form-group"><label for="schedule-status">Status</label>
                        <select id="schedule-status" name="status" class="calc-select" x-model="form.status">
                            @foreach(\App\Models\CollectionSchedule::STATUSES as $value => $statusLabel)
                                <option value="{{ $value }}">{{ $statusLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group"><label for="schedule-start">Jam mulai</label><input id="schedule-start" type="time" name="start_time" class="calc-input" x-model="form.start_time" required></div>
                    <div class="form-group"><label for="schedule-end">Jam selesai (opsional)</label><input id="schedule-end" type="time" name="end_time" class="calc-input" x-model="form.end_time"></div>
                </div>
                <div class="form-group" style="margin-top: 10px;"><label for="schedule-location">Lokasi</label><input id="schedule-location" name="location" class="calc-input" maxlength="150" x-model="form.location" placeholder="Contoh: Pos RT 05" required></div>
                <div class="form-group" style="margin-top: 10px;"><label for="schedule-notes">Catatan untuk warga (opsional)</label><input id="schedule-notes" name="notes" class="calc-input" maxlength="255" x-model="form.notes" placeholder="Contoh: bawa sampah dalam keadaan kering"></div>
                <p x-show="form.is_past" style="margin: 10px 0 0; font-size: 12px; color: #5d6b63;">Tanggal jadwal yang sudah lewat tidak bisa diubah. Anda tetap bisa memperbarui status, misalnya menjadi Selesai.</p>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showForm = false">Batal</button>
                    <button type="submit" class="primary-button">Simpan Jadwal</button>
                </div>
            </form>
            <form x-show="form.id" method="POST" :action="`/admin/jadwal/${form.id}`" onsubmit="return confirm('Hapus jadwal ini? Gunakan status Dibatalkan jika warga perlu tahu jadwal ini batal.')" style="margin-top: 10px; text-align: right;">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn-outline-small" style="color: #8f2d1c;">Hapus jadwal</button>
            </form>
        </div>
    </dialog>
</div>
@endsection
