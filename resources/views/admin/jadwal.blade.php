@extends('layouts.admin')

@section('admin_content')
<div class="schedules-page" x-data="{ showForm: false, form: { id: '', title: '', collection_date: '', start_time: '', end_time: '', location: '', notes: '' },
    openCreate() { this.form = { id: '', title: 'Penimbangan rutin', collection_date: '', start_time: '08:00', end_time: '', location: '', notes: '' }; this.showForm = true; },
    openEdit(schedule) { this.form = schedule; this.showForm = true; } }">
    <div class="page-header">
        <div>
            <h1>Jadwal Pengepulan</h1>
            <p>Atur jadwal penimbangan dan pengepulan sampah. Jadwal mendatang tampil di portal warga.</p>
        </div>
        <button type="button" class="primary-button" @click="openCreate()">+ Tambah Jadwal</button>
    </div>

    <section class="table-card" aria-labelledby="upcoming-schedules-heading" style="padding: 16px; margin-bottom: 20px;">
        <h2 id="upcoming-schedules-heading" style="margin: 0 0 12px; font-size: 1.05rem;">Jadwal Mendatang</h2>
        <div style="overflow-x: auto;">
            <table class="admin-table" style="width: 100%; border-collapse: collapse;">
                <thead><tr>
                    <th style="padding: 8px 10px; text-align: left;">Tanggal</th>
                    <th style="padding: 8px 10px; text-align: left;">Kegiatan</th>
                    <th style="padding: 8px 10px; text-align: left;">Jam</th>
                    <th style="padding: 8px 10px; text-align: left;">Lokasi</th>
                    <th style="padding: 8px 10px; text-align: left;">Catatan</th>
                    <th style="padding: 8px 10px; text-align: right;">Aksi</th>
                </tr></thead>
                <tbody>
                    @forelse($upcoming as $schedule)
                        <tr style="border-top: 1px solid #e5e9e5;">
                            <td style="padding: 8px 10px; white-space: nowrap;">{{ $schedule->collection_date->translatedFormat('l, d M Y') }}</td>
                            <td style="padding: 8px 10px;">{{ $schedule->title }}</td>
                            <td style="padding: 8px 10px; white-space: nowrap;">{{ $schedule->timeRange() }}</td>
                            <td style="padding: 8px 10px;">{{ $schedule->location }}</td>
                            <td style="padding: 8px 10px; max-width: 220px;">{{ $schedule->notes ?? '-' }}</td>
                            <td style="padding: 8px 10px; text-align: right; white-space: nowrap;">
                                <button type="button" class="btn-outline-small" @click="openEdit({{ Js::from(['id' => $schedule->id, 'title' => $schedule->title, 'collection_date' => $schedule->collection_date->toDateString(), 'start_time' => substr($schedule->start_time, 0, 5), 'end_time' => $schedule->end_time ? substr($schedule->end_time, 0, 5) : '', 'location' => $schedule->location, 'notes' => $schedule->notes ?? '']) }})">Ubah</button>
                                <form method="POST" action="{{ route('admin.schedules.destroy', $schedule->id) }}" style="display: inline;" onsubmit="return confirm('Hapus jadwal ini?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn-outline-small" style="color: #8f2d1c;">Hapus</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" style="padding: 18px 10px; text-align: center; color: #5d6b63;">Belum ada jadwal mendatang. Tambahkan agar warga tahu kapan pos timbang buka.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if($past->isNotEmpty())
    <section class="table-card" aria-labelledby="past-schedules-heading" style="padding: 16px;">
        <h2 id="past-schedules-heading" style="margin: 0 0 12px; font-size: 1.05rem;">Jadwal Sebelumnya</h2>
        @foreach($past as $schedule)
            <p style="margin: 0; padding: 6px 0; border-top: 1px solid #e5e9e5; color: #5d6b63;">{{ $schedule->collection_date->translatedFormat('d M Y') }} · {{ $schedule->title }} · {{ $schedule->timeRange() }} · {{ $schedule->location }}</p>
        @endforeach
    </section>
    @endif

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
                <div class="form-group" style="margin-top: 10px;"><label for="schedule-date">Tanggal</label><input id="schedule-date" type="date" name="collection_date" class="calc-input" x-model="form.collection_date" required></div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group"><label for="schedule-start">Jam mulai</label><input id="schedule-start" type="time" name="start_time" class="calc-input" x-model="form.start_time" required></div>
                    <div class="form-group"><label for="schedule-end">Jam selesai (opsional)</label><input id="schedule-end" type="time" name="end_time" class="calc-input" x-model="form.end_time"></div>
                </div>
                <div class="form-group" style="margin-top: 10px;"><label for="schedule-location">Lokasi</label><input id="schedule-location" name="location" class="calc-input" maxlength="150" x-model="form.location" placeholder="Contoh: Pos RT 05" required></div>
                <div class="form-group" style="margin-top: 10px;"><label for="schedule-notes">Catatan untuk warga (opsional)</label><input id="schedule-notes" name="notes" class="calc-input" maxlength="255" x-model="form.notes" placeholder="Contoh: bawa sampah dalam keadaan kering"></div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showForm = false">Batal</button>
                    <button type="submit" class="primary-button">Simpan Jadwal</button>
                </div>
            </form>
        </div>
    </dialog>
</div>
@endsection
