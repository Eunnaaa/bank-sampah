@extends('layouts.admin', ['title' => 'Manajemen Sampah — Si-BankSampah'])

@section('admin_content')
<script nonce="{{ $cspNonce ?? '' }}">
document.addEventListener('alpine:init', () => Alpine.data('categoryManager', () => ({
    showAddModal: false,
    showEditModal: false,
    updateUrlTemplate: {{ Js::from(route('admin.categories.update', '00000000-0000-0000-0000-000000000000')) }},
    editForm: { id: '', name: '', unit: 'kg', price_per_unit: '', acceptance_criteria: '', preparation_guide: '', ready_threshold: '' },

    openAdd() {
        this.showAddModal = true;
    },

    closeAdd() {
        this.showAddModal = false;
    },

    openEdit(event) {
        const cat = JSON.parse(event.currentTarget.dataset.category);
        this.editForm = {
            id: cat.id,
            name: cat.name,
            unit: cat.unit,
            price_per_unit: cat.price_per_unit,
            acceptance_criteria: cat.acceptance_criteria || '',
            preparation_guide: cat.preparation_guide || '',
            ready_threshold: cat.ready_threshold || '',
        };
        this.showEditModal = true;
    },

    closeEdit() {
        this.showEditModal = false;
    },

    get editActionUrl() {
        return this.updateUrlTemplate.replace(window.SiBank.UUID_PLACEHOLDER, this.editForm.id);
    },
})));
</script>
<div class="categories-page" x-data="categoryManager">
    <div class="page-header">
        <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: #ca8a04; background: #fef9c3; padding: 2px 8px; border-radius: 6px;">
                    MANAJEMEN SAMPAH · RT {{ auth()->user()->rt ?? '05' }} / RW {{ auth()->user()->rw ?? '08' }}
                </span>
            </div>
            <h1>Manajemen Sampah</h1>
            <p>Katalog komoditas dan harga beli per kg/liter yang berlaku saat penimbangan. Petugas dan pengurus dapat memperbarui harga. Menambah, mengubah, dan menghapus komoditas beserta panduan pemilahan dan ambang siap angkut hanya dapat dilakukan pengurus.</p>
        </div>
        @can('admin-only')
        <button type="button" class="primary-button" @click="showAddModal = true">
            <span>+ Tambah Komoditas Baru</span>
        </button>
        @endcan
    </div>

    <div class="table-card" style="background: #fff; border-radius: 12px; border: 1px solid var(--border-color); overflow-x: auto; margin-top: 20px;">
        <table class="admin-table" style="width: 100%; border-collapse: collapse; min-width: 750px;">
            <thead>
                <tr style="background: #f8faf8; border-bottom: 1px solid var(--border-color); text-align: left;">
                    <th style="padding: 14px 16px;">Nama Komoditas</th>
                    <th style="padding: 14px 16px;">Satuan</th>
                    <th style="padding: 14px 16px;">Harga Beli / Satuan</th>
                    <th style="padding: 14px 16px;">Siap Angkut</th>
                    <th style="padding: 14px 16px;">Status</th>
                    <th style="padding: 14px 16px; text-align: center;">Perbarui Harga</th>
                    @can('admin-only')
                    <th style="padding: 14px 16px; text-align: center;">Aksi</th>
                    @endcan
                </tr>
            </thead>
            <tbody>
                @forelse($categories as $cat)
                <tr style="border-bottom: 1px solid #f0f0f0;">
                    <td style="padding: 14px 16px; font-weight: 600;">
                        {{ $cat->name }}
                        <small style="display: block; margin-top: 4px; font-weight: 400; color: #5d6b63; max-width: 360px;">{{ $cat->sortingGuide() ?? 'Panduan pemilahan belum diisi.' }}</small>
                    </td>
                    <td style="padding: 14px 16px; color: #555;">/ {{ $cat->unit }}</td>
                    <td style="padding: 14px 16px; font-weight: 700; color: #1b5e20;">
                        Rp {{ number_format($cat->price_per_unit, 0, ',', '.') }}
                    </td>
                    <td style="padding: 14px 16px; color: #555;">
                        {{ $cat->ready_threshold === null ? '-' : '≥ '.rtrim(rtrim(number_format((float) $cat->ready_threshold, 2, ',', '.'), '0'), ',').' '.$cat->unit }}
                    </td>
                    <td style="padding: 14px 16px;">
                        @if($cat->is_active)
                        <span style="display: inline-flex; align-items: center; gap: 4px; color: #2e7d32; font-weight: 600; font-size: 0.85rem;">
                            <x-icon name="check" style="width: 13px; height: 13px;" /> Aktif
                        </span>
                        @else
                        <span style="display: inline-flex; align-items: center; gap: 4px; color: #c62828; font-weight: 600; font-size: 0.85rem;">
                            <x-icon name="close" style="width: 13px; height: 13px;" /> Non-Aktif
                        </span>
                        @endif
                    </td>
                    <td style="padding: 14px 16px; text-align: center;">
                        <form action="{{ route('admin.categories.update-price', $cat->id) }}" method="POST" class="price-quick-form">
                            @csrf
                            @method('PUT')
                            <label for="price-{{ $cat->id }}" class="price-quick-label">Harga beli baru {{ $cat->name }} per {{ $cat->unit }}</label>
                            <span class="price-quick-field">
                                <span aria-hidden="true">Rp</span>
                                <input id="price-{{ $cat->id }}" type="text" name="price_per_unit" value="{{ $cat->price_per_unit }}" inputmode="numeric" pattern="[0-9]+" maxlength="10" autocomplete="off" title="Isi angka tanpa titik, misalnya 4500" required>
                            </span>
                            <button type="submit" class="secondary-button">Simpan</button>
                        </form>
                    </td>
                    @can('admin-only')
                    <td style="padding: 14px 16px; text-align: center;">
                        <div style="display: inline-flex; gap: 6px; align-items: center;">
                            <button type="button" class="btn-outline-small" data-category="{{ Js::encode($cat->only(['id', 'name', 'unit', 'price_per_unit', 'acceptance_criteria', 'preparation_guide', 'ready_threshold'])) }}" @click="openEdit" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;" title="Edit Komoditas">
                                <x-icon name="edit" size="13" /> Edit
                            </button>

                            <form action="{{ route('admin.categories.toggle', $cat->id) }}" method="POST" style="display: inline;">
                                @csrf
                                @method('PUT')
                                <button type="submit" class="secondary-button" style="padding: 4px 8px; font-size: 0.8rem;">
                                    {{ $cat->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                                </button>
                            </form>

                            <form action="{{ route('admin.categories.destroy', $cat->id) }}" method="POST" style="display: inline;" data-confirm="{{ 'Apakah Anda yakin ingin menghapus komoditas '.$cat->name.'? Bila terdapat riwayat transaksi atau pengajuan setoran warga, komoditas akan otomatis dinonaktifkan.' }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="secondary-button" style="padding: 4px 8px; font-size: 0.8rem; color: #dc2626; display: inline-flex; align-items: center;" title="Hapus Komoditas">
                                    <x-icon name="trash" size="13" />
                                </button>
                            </form>
                        </div>
                    </td>
                    @endcan
                </tr>
                @empty
                <tr>
                    <td colspan="{{ auth()->user()->isAdmin() ? 7 : 6 }}" style="padding: 24px; text-align: center; color: #888;">Belum ada kategori sampah yang terdaftar.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Modal Tambah Komoditas -->
    @can('admin-only')
    <dialog class="overlay modal-overlay" x-dialog="showAddModal" aria-labelledby="add-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="add-modal-title">Tambah Komoditas Baru</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showAddModal = false">&times;</button>
            </div>
            <form action="{{ route('admin.categories.store') }}" method="POST">
                @csrf
                <div class="form-group">
                    <label for="add-modal-name">Nama Komoditas Sampah</label>
                    <input autofocus id="add-modal-name" type="text" name="name" class="calc-input" placeholder="Contoh: Kaleng Minuman Aluminium" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-unit">Satuan Ukur</label>
                    <select id="add-modal-unit" name="unit" class="calc-select" style="height: 44px; width: 100%;" required>
                        <option value="kg">Kilogram (kg)</option>
                        <option value="liter">Liter (liter)</option>
                        <option value="unit">Unit / Satuan (unit)</option>
                    </select>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-price-per-unit">Harga Beli Per Satuan (Rp)</label>
                    <input id="add-modal-price-per-unit" type="number" name="price_per_unit" min="1" class="calc-input" placeholder="Contoh: 4500" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-acceptance">Kondisi yang diterima (opsional)</label>
                    <input id="add-modal-acceptance" type="text" name="acceptance_criteria" maxlength="255" class="calc-input" placeholder="Contoh: Kering, tidak terkena minyak atau lumpur">
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-preparation">Cara menyiapkan (opsional)</label>
                    <input id="add-modal-preparation" type="text" name="preparation_guide" maxlength="255" class="calc-input" placeholder="Contoh: Lipat rata dan ikat">
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-threshold">Ambang siap angkut, dalam satuan komoditas (opsional)</label>
                    <input id="add-modal-threshold" type="number" name="ready_threshold" min="0.01" step="0.01" class="calc-input" placeholder="Contoh: 30" aria-describedby="add-modal-threshold-help">
                    <small id="add-modal-threshold-help" style="display: block; margin-top: 4px; color: #5d6b63;">Gudang menandai Siap Angkut saat stok mencapai angka ini. Kosongkan jika tidak perlu.</small>
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showAddModal = false">Batal</button>
                    <button type="submit" class="primary-button">Tambahkan ke Katalog</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Edit Komoditas -->
    <dialog class="overlay modal-overlay" x-dialog="showEditModal" aria-labelledby="edit-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="edit-modal-title">Edit Komoditas</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showEditModal = false">&times;</button>
            </div>
            <form :action="editActionUrl" method="POST">
                @csrf
                @method('PUT')
                <div class="form-group">
                    <label for="edit-modal-name">Nama Komoditas</label>
                    <input autofocus id="edit-modal-name" type="text" name="name" class="calc-input" x-model="editForm.name" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-unit">Satuan Ukur</label>
                    <select id="edit-modal-unit" name="unit" class="calc-select" style="height: 44px; width: 100%;" x-model="editForm.unit" required>
                        <option value="kg">Kilogram (kg)</option>
                        <option value="liter">Liter (liter)</option>
                        <option value="unit">Unit / Satuan (unit)</option>
                    </select>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-price-per-unit">Harga Beli Per Satuan (Rp)</label>
                    <input id="edit-modal-price-per-unit" type="number" name="price_per_unit" min="1" class="calc-input" x-model="editForm.price_per_unit" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-acceptance">Kondisi yang diterima (opsional)</label>
                    <input id="edit-modal-acceptance" type="text" name="acceptance_criteria" maxlength="255" class="calc-input" x-model="editForm.acceptance_criteria">
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-preparation">Cara menyiapkan (opsional)</label>
                    <input id="edit-modal-preparation" type="text" name="preparation_guide" maxlength="255" class="calc-input" x-model="editForm.preparation_guide">
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-threshold">Ambang siap angkut, dalam satuan komoditas (opsional)</label>
                    <input id="edit-modal-threshold" type="number" name="ready_threshold" min="0.01" step="0.01" class="calc-input" x-model="editForm.ready_threshold">
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showEditModal = false">Batal</button>
                    <button type="submit" class="primary-button">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>
    @endcan
</div>
@endsection
