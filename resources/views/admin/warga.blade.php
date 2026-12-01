@extends('layouts.admin')

@section('admin_content')
<div class="residents-page" x-data="{
    showAddModal: false,
    showWithdrawModal: false,
    showEditModal: false,
    showResetPinModal: false,
    showHistoryModal: false,
    showKeyModal: false,
    keyForm: { id: '', resident_name: '', has_key: false },
    selectedResident: null,
    withdrawAmount: '',
    withdrawSubmitting: false,
    editForm: {
        id: '',
        full_name: '',
        phone_number: '',
        rt: '',
        rw: '',
        house_number: ''
    },
    resetPinForm: {
        id: '',
        resident_name: ''
    },
    historyData: null,
    isLoadingHistory: false,

    openWithdraw(res) {
        this.selectedResident = res;
        this.withdrawAmount = '';
        this.withdrawSubmitting = false;
        this.showWithdrawModal = true;
    },

    openEdit(res) {
        this.editForm = {
            id: res.id,
            full_name: res.full_name,
            phone_number: res.phone_number,
            rt: res.rt,
            rw: res.rw,
            house_number: res.house_number,
            savings_type: res.savings_type || 'regular'
        };
        this.showEditModal = true;
    },

    openKey(res) {
        this.keyForm = res;
        this.showKeyModal = true;
    },

    openResetPin(res) {
        this.resetPinForm = {
            id: res.id,
            resident_name: res.full_name
        };
        this.showResetPinModal = true;
    },

    async openHistory(res) {
        this.selectedResident = res;
        this.historyData = null;
        this.isLoadingHistory = true;
        this.showHistoryModal = true;
        try {
            const resp = await fetch(`/admin/warga/${res.id}/riwayat`);
            const json = await resp.json();
            if (json.success) {
                this.historyData = json;
            }
        } catch (e) {
            console.error('Gagal mengambil riwayat nasabah', e);
        } finally {
            this.isLoadingHistory = false;
        }
    }
}">
    <div class="page-header">
        <div>
            <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 6px;">
                <span style="font-size: 11px; font-weight: 800; color: #2563eb; background: #dbeafe; padding: 2px 8px; border-radius: 6px;">
                    DIREKTORI NASABAH · RT {{ auth()->user()->rt ?? '05' }} / RW {{ auth()->user()->rw ?? '08' }}
                </span>
            </div>
            <h1>Data Warga &amp; Nasabah Bank Sampah</h1>
            <p>Kelola data nasabah lingkungan RT/RW, lihat riwayat mutasi, atur ulang PIN, dan proses pencairan saldo kas.</p>
        </div>
        <button type="button" class="primary-button" @click="showAddModal = true">
            <span>+ Daftarkan Nasabah Baru</span>
        </button>
    </div>

    @if(session('activation_url'))
        <div class="alert alert-success">
            <p>Bagikan undangan ini hanya kepada nasabah yang bersangkutan. Berlaku dua hari dan hanya sekali pakai.</p>
            <a href="{{ session('activation_url') }}">{{ session('activation_url') }}</a>
        </div>
    @endif

    @if(session('issued_withdrawal_key'))
        <section class="alert alert-success" role="status" aria-labelledby="issued-key-heading" style="background: #f0fdf4; border-left: 4px solid #16a34a; padding: 16px 18px; border-radius: 12px; margin-bottom: 20px;">
            <h2 id="issued-key-heading" style="margin: 0 0 6px; font-size: 1rem;">Kunci pencairan untuk {{ session('issued_withdrawal_key.resident_name') }}</h2>
            <p style="margin: 0 0 8px;">Serahkan langsung kepada warga. Kunci ini hanya ditampilkan sekali dan tidak dapat dilihat lagi.</p>
            <code style="display: inline-block; background: #ffffff; border: 2px dashed #86efac; border-radius: 10px; padding: 10px 14px; font-family: monospace; font-size: 1.1rem; font-weight: 700; letter-spacing: 0.06em; color: #14532d; user-select: all; word-break: break-all;">{{ session('issued_withdrawal_key.key') }}</code>
        </section>
    @endif

    @if($pendingRegistrations?->isNotEmpty())
        <section class="table-card" aria-labelledby="pending-registrations-heading" style="margin-bottom: 20px; padding: 16px;">
            <h2 id="pending-registrations-heading">Pendaftaran Menunggu Persetujuan</h2>
            <p>Pastikan nama, nomor WhatsApp, dan alamat sesuai warga yang bersangkutan. Pendaftaran yang ditolak akan dihapus.</p>
            @foreach($pendingRegistrations as $registration)
                <div class="alert" aria-labelledby="registration-{{ $registration->id }}">
                    <h3 id="registration-{{ $registration->id }}">{{ $registration->full_name }} · {{ $registration->phone_number }}</h3>
                    <p>{{ $registration->household_code }} · Mendaftar {{ $registration->registration_requested_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}</p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <form method="POST" action="{{ route('admin.residents.approve', $registration->id) }}">
                            @csrf
                            <button type="submit" class="primary-button">Setujui Pendaftaran</button>
                        </form>
                        <form method="POST" action="{{ route('admin.residents.reject', $registration->id) }}" onsubmit="return confirm('Tolak dan hapus pendaftaran ini?')">
                            @csrf
                            <button type="submit" class="secondary-button">Tolak</button>
                        </form>
                    </div>
                </div>
            @endforeach
        </section>
    @endif
    @if($pendingRegistrations?->hasPages())
        {{ $pendingRegistrations->links() }}
    @endif

    @if($pendingPayoutCount > 0)
        <div class="alert" role="status" style="margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
            <span>{{ $pendingPayoutCount }} pencairan menunggu penyaluran dana.</span>
            <a href="{{ route('admin.withdrawals.index') }}" class="secondary-button">Buka Pencairan</a>
        </div>
    @endif

    <!-- Filter & Pencarian -->
    <div class="table-controls" style="margin-bottom: 20px;">
        <form action="{{ route('admin.residents.index') }}" method="GET" style="display: flex; gap: 10px;">
            <input type="text" name="q" value="{{ request('q') }}" placeholder="Cari nama nasabah, no WA, atau no rumah..." class="calc-input" style="max-width: 380px;">
            <button type="submit" class="secondary-button">Cari</button>
            @if(request('q'))
                <a href="{{ route('admin.residents.index') }}" class="btn-outline-small" style="display: inline-flex; align-items: center; padding: 6px 12px;">Reset</a>
            @endif
        </form>
    </div>

    <!-- Tabel Nasabah -->
    <div class="table-card" style="background: #fff; border-radius: 12px; border: 1px solid var(--border-color); overflow-x: auto;">
        <table class="admin-table" style="width: 100%; border-collapse: collapse; min-width: 800px;">
            <thead>
                <tr style="background: #f8faf8; border-bottom: 1px solid var(--border-color); text-align: left;">
                    <th style="padding: 14px 16px;">Nama Lengkap</th>
                    <th style="padding: 14px 16px;">WhatsApp</th>
                    <th style="padding: 14px 16px;">Alamat Rumah</th>
                    <th style="padding: 14px 16px;">Status PIN</th>
                    <th style="padding: 14px 16px; text-align: right;">Saldo Tabungan</th>
                    <th style="padding: 14px 16px; text-align: center;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($residents as $res)
                <tr style="border-bottom: 1px solid #f0f0f0;">
                    <td style="padding: 14px 16px; font-weight: 600;">
                        <a href="javascript:void(0)" @click="openHistory({{ Js::from($res) }})" style="color: inherit; text-decoration: none; border-bottom: 1px dashed #2e7d32;" title="Lihat Buku Mutasi Transaksi">
                            {{ $res->full_name }} <x-icon name="file-text" size="14" />
                        </a>
                        <div style="margin-top: 4px;">
                            <span style="display: inline-block; padding: 2px 7px; border-radius: 6px; font-size: 11px; font-weight: 700; {{ $res->savings_type === 'charity' ? 'background: #fef3c7; color: #92400e;' : ($res->savings_type === 'eid' ? 'background: #f0fdf4; color: #166534;' : 'background: #f1f5f9; color: #475569;') }}">
                                {{ $res->savings_type_label }}
                            </span>
                        </div>
                        <small style="display: block; margin-top: 4px; color: #5d6b63;">
                            @if($res->withdrawal_key_hash === null)
                                Belum punya kunci pencairan
                            @elseif($res->withdrawal_key_issued_at)
                                Kunci pencairan sejak {{ $res->withdrawal_key_issued_at->timezone(config('app.business_timezone'))->translatedFormat('d M Y') }}
                            @else
                                Kunci pencairan aktif
                            @endif
                        </small>
                    </td>
                    <td style="padding: 14px 16px;">{{ $res->phone_number }}</td>
                    <td style="padding: 14px 16px;">{{ $res->house_number }} (RT {{ $res->rt }}/RW {{ $res->rw }})</td>
                    <td style="padding: 14px 16px;">
                        @if($res->pin_hash)
                        <span style="color: #2e7d32; font-size: 0.85rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">
                            <x-icon name="check" size="14" /> Aktif
                        </span>
                        @else
                        <span style="color: #f57c00; font-size: 0.85rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">
                            <x-icon name="clock" size="14" /> Belum Aktivasi
                        </span>
                        @endif
                    </td>
                    <td style="padding: 14px 16px; text-align: right; font-weight: 700; color: #1b5e20;">
                        Rp {{ number_format($res->balance, 0, ',', '.') }}
                    </td>
                    <td style="padding: 14px 16px; text-align: center;">
                        <div style="display: inline-flex; gap: 6px; align-items: center; justify-content: center;">
                            <button type="button" class="secondary-button" @click="openHistory({{ Js::from($res) }})" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;" title="Lihat Riwayat Transaksi">
                                <x-icon name="file-text" size="13" /> Riwayat
                            </button>

                            @can('admin-only')
                            <button type="button" class="secondary-button" @click="openWithdraw({{ Js::from($res) }})" :disabled="{{ $res->balance <= 0 ? 'true' : 'false' }}" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;" title="Cairkan Dana Tabungan">
                                <x-icon name="dollar-sign" size="13" /> Cairkan
                            </button>

                            <button type="button" class="btn-outline-small" @click="openEdit({{ Js::from($res) }})" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;" title="Edit Data Warga">
                                <x-icon name="edit" size="13" /> Edit
                            </button>

                            @if(! $res->pin_hash)
                                <form action="{{ route('admin.residents.invite', $res->id) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="btn-outline-small">Buat Undangan Aktivasi</button>
                                </form>
                            @endif
                            <button type="button" class="btn-outline-small" @click="openResetPin({{ Js::from($res) }})" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;" title="Atur Ulang PIN Keamanan">
                                <x-icon name="key" size="13" /> PIN
                            </button>
                            @endcan
                            @can('officer-only')
                            <button type="button" class="btn-outline-small" @click="openKey({{ Js::from(['id' => $res->id, 'resident_name' => $res->full_name, 'has_key' => $res->withdrawal_key_hash !== null]) }})" style="padding: 4px 8px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 4px;">
                                <x-icon name="key" size="13" /> {{ $res->withdrawal_key_hash ? 'Ganti Kunci' : 'Terbitkan Kunci' }}
                            </button>
                            @endcan
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" style="padding: 24px; text-align: center; color: #888;">Belum ada data warga nasabah.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div style="margin-top: 20px;">
        {{ $residents->links() }}
    </div>

    @if($deactivatedResidents?->isNotEmpty())
        <section class="table-card" aria-labelledby="deactivated-residents-heading" style="margin-top: 20px; padding: 16px;">
            <h2 id="deactivated-residents-heading">Akun Nonaktif</h2>
            <p>Riwayat transaksi akun ini tetap tersimpan. Mengaktifkan kembali akan menghapus PIN lama dan membuat undangan aktivasi baru untuk warga. Jika warga meminta datanya dihapus, anonimkan datanya: identitasnya hilang permanen, nominal transaksinya tetap tercatat.</p>
            @foreach($deactivatedResidents as $deactivated)
                <div class="alert" aria-labelledby="deactivated-{{ $deactivated->id }}">
                    <h3 id="deactivated-{{ $deactivated->id }}">{{ $deactivated->full_name }} · {{ $deactivated->phone_number }}</h3>
                    <p>{{ $deactivated->household_code }} · Dinonaktifkan {{ $deactivated->deactivated_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i') }}</p>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-end;">
                        <form method="POST" action="{{ route('admin.residents.reactivate', $deactivated->id) }}" onsubmit="return confirm({{ Js::from('Aktifkan kembali akun '.$deactivated->full_name.'? PIN lama akan dihapus dan undangan baru dibuat.') }});">
                            @csrf
                            <button type="submit" class="primary-button">Aktifkan Kembali</button>
                        </form>
                        <form method="POST" action="{{ route('admin.residents.anonymize', $deactivated->id) }}" onsubmit="return confirm({{ Js::from('Anonimkan data '.$deactivated->full_name.'? Nama, nomor WhatsApp, dan alamatnya dihapus permanen dan tidak bisa dikembalikan.') }});" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: flex-end;">
                            @csrf
                            <div class="form-group" style="margin: 0;">
                                <label for="anonymize-password-{{ $deactivated->id }}">Kata sandi pengurus</label>
                                <input id="anonymize-password-{{ $deactivated->id }}" type="password" name="admin_password" class="calc-input" autocomplete="current-password" required>
                            </div>
                            <button type="submit" class="secondary-button" style="color: #b91c1c; border-color: #fca5a5;">Anonimkan Data</button>
                        </form>
                    </div>
                </div>
            @endforeach
        </section>
    @endif
    @if($deactivatedResidents?->hasPages())
        {{ $deactivatedResidents->links() }}
    @endif

    <!-- Modal Pendaftaran Nasabah Baru -->
    <dialog class="overlay modal-overlay" x-dialog="showAddModal" aria-labelledby="add-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="add-modal-title">Daftarkan Nasabah Baru</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showAddModal = false">&times;</button>
            </div>
            <form action="{{ route('admin.residents.store') }}" method="POST">
                @csrf
                <div class="form-group">
                    <label for="add-modal-full-name">Nama Lengkap Kepala Keluarga / Warga</label>
                    <input autofocus id="add-modal-full-name" type="text" name="full_name" class="calc-input" placeholder="Contoh: Pak Budi Santoso" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-phone-number">Nomor WhatsApp Aktif</label>
                    <input id="add-modal-phone-number" type="tel" name="phone_number" class="calc-input" placeholder="08123456789" required>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group">
                        <label for="add-modal-rt">RT</label>
                        <input id="add-modal-rt" type="text" name="rt" value="{{ auth()->user()->rt }}" class="calc-input" required>
                    </div>
                    <div class="form-group">
                        <label for="add-modal-rw">RW</label>
                        <input id="add-modal-rw" type="text" name="rw" value="{{ auth()->user()->rw }}" class="calc-input" required>
                    </div>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-house-number">Nomor Rumah / Blok</label>
                    <input id="add-modal-house-number" type="text" name="house_number" class="calc-input" placeholder="Contoh: Blok B No. 12" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="add-modal-savings-type">Jenis Tabungan / Alokasi Saldo</label>
                    <select id="add-modal-savings-type" name="savings_type" class="calc-select" style="height: 44px; width: 100%;">
                        <option value="regular">Tabungan Reguler (Bebas Ditarik)</option>
                        <option value="eid">Tabungan Hari Raya (Lebaran)</option>
                        <option value="charity">Minat Sedekah Sampah (saldo warga)</option>
                    </select>
                </div>
                <p style="margin: 12px 0 0; font-size: 0.85rem; color: #475569;">Setelah disimpan, tautan undangan muncul di halaman ini. Kirimkan ke warga agar ia membuat PIN sendiri.</p>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showAddModal = false">Batal</button>
                    <button type="submit" class="primary-button">Daftarkan Sekarang</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Edit Nasabah -->
    <dialog class="overlay modal-overlay" x-dialog="showEditModal" aria-labelledby="edit-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="edit-modal-title">Edit Data Nasabah</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showEditModal = false">&times;</button>
            </div>
            <form :action="`/admin/warga/${editForm.id}`" method="POST">
                @csrf
                @method('PUT')
                <div class="form-group">
                    <label for="edit-modal-full-name">Nama Lengkap</label>
                    <input autofocus id="edit-modal-full-name" type="text" name="full_name" class="calc-input" x-model="editForm.full_name" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-phone-number">Nomor WhatsApp</label>
                    <input id="edit-modal-phone-number" type="tel" name="phone_number" class="calc-input" x-model="editForm.phone_number" required>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px;">
                    <div class="form-group">
                        <label for="edit-modal-rt">RT</label>
                        <input id="edit-modal-rt" type="text" name="rt" class="calc-input" x-model="editForm.rt" required>
                    </div>
                    <div class="form-group">
                        <label for="edit-modal-rw">RW</label>
                        <input id="edit-modal-rw" type="text" name="rw" class="calc-input" x-model="editForm.rw" required>
                    </div>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-house-number">Nomor Rumah / Blok</label>
                    <input id="edit-modal-house-number" type="text" name="house_number" class="calc-input" x-model="editForm.house_number" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="edit-modal-savings-type">Jenis Tabungan / Alokasi Saldo</label>
                    <select id="edit-modal-savings-type" name="savings_type" class="calc-select" style="height: 44px; width: 100%;" x-model="editForm.savings_type">
                        <option value="regular">Tabungan Reguler (Bebas Ditarik)</option>
                        <option value="eid">Tabungan Hari Raya (Lebaran)</option>
                        <option value="charity">Minat Sedekah Sampah (saldo warga)</option>
                    </select>
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showEditModal = false">Batal</button>
                    <button type="submit" class="primary-button">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Reset PIN -->
    <dialog class="overlay modal-overlay" x-dialog="showResetPinModal" aria-labelledby="reset-pin-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="reset-pin-modal-title">Atur Ulang PIN Nasabah</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showResetPinModal = false">&times;</button>
            </div>
            <form :action="`/admin/warga/${resetPinForm.id}/reset-pin`" method="POST">
                @csrf
                <div style="background: #fdf2f2; padding: 12px; border-radius: 8px; margin-bottom: 14px; font-size: 0.85rem; color: #991b1b;">
                    Nasabah: <strong x-text="resetPinForm.resident_name"></strong>
                </div>
                <p style="font-size: 0.85rem; color: #475569; margin-bottom: 12px;">
                    PIN lama dihapus, sesi warga di semua perangkat dikeluarkan, dan tautan undangan baru diterbitkan. Kirimkan tautan itu agar warga membuat PIN baru sendiri.
                </p>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showResetPinModal = false">Batal</button>
                    <button type="submit" class="primary-button">Konfirmasi Reset PIN</button>
                </div>
            </form>
        </div>
    </dialog>

    @can('officer-only')
    <dialog class="overlay modal-overlay" x-dialog="showKeyModal" aria-labelledby="key-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="key-modal-title" x-text="keyForm.has_key ? 'Ganti Kunci Pencairan' : 'Terbitkan Kunci Pencairan'"></h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showKeyModal = false">&times;</button>
            </div>
            <form :action="`/admin/warga/${keyForm.id}/kunci-pencairan`" method="POST">
                @csrf
                <p style="margin-top: 0;">Nasabah: <strong x-text="keyForm.resident_name"></strong></p>
                <p x-show="keyForm.has_key" style="color: #7a4b0c; background: #fdf3dc; padding: 8px 10px; border-radius: 8px;">Kunci lama dan kode persetujuan yang belum dipakai langsung tidak berlaku.</p>
                <label style="display: flex; gap: 8px; align-items: flex-start; margin-top: 10px;">
                    <input type="checkbox" name="identity_verified" value="1" required style="margin-top: 3px;">
                    <span>Saya sudah memeriksa identitas warga ini secara langsung, dan warga hadir untuk menerima kuncinya.</span>
                </label>
                <div class="form-group" style="margin-top: 12px;">
                    <label for="key-officer-password">Kata Sandi Petugas</label>
                    <input id="key-officer-password" type="password" name="officer_password" class="calc-input" autocomplete="current-password" required>
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showKeyModal = false">Batal</button>
                    <button type="submit" class="primary-button" x-text="keyForm.has_key ? 'Ganti Kunci' : 'Terbitkan Kunci'"></button>
                </div>
            </form>
        </div>
    </dialog>
    @endcan

    <!-- Modal Pencairan Saldo -->
    <dialog class="overlay modal-overlay" x-dialog="showWithdrawModal" aria-labelledby="withdraw-modal-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="withdraw-modal-title">Pencairan Saldo Tabungan Warga</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showWithdrawModal = false">&times;</button>
            </div>
            <form action="{{ route('admin.residents.withdraw') }}" method="POST" @submit="if (withdrawSubmitting) { $event.preventDefault(); } else { withdrawSubmitting = true; }">
                @csrf
                <input type="hidden" name="resident_id" :value="selectedResident?.id">
                <input type="hidden" name="request_id" value="{{ Str::uuid() }}">
                <div style="background: #f1f8e9; padding: 12px; border-radius: 8px; margin-bottom: 14px; font-size: 0.9rem;">
                    <strong>Nasabah:</strong> <span x-text="selectedResident?.full_name"></span><br>
                    <strong>Saldo Saat Ini:</strong> <span style="font-weight: 700; color: #1b5e20;" x-text="'Rp ' + Number(selectedResident?.balance || 0).toLocaleString('id-ID')"></span>
                </div>
                <div class="form-group">
                    <label for="withdraw-modal-amount">Nominal Pencairan (Rp)</label>
                    <input autofocus id="withdraw-modal-amount"
                        type="number"
                        name="amount"
                        min="1"
                        :max="selectedResident?.balance || 0"
                        class="calc-input"
                        x-model="withdrawAmount"
                        placeholder="Contoh: 50000"
                        required
                    >
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="withdrawal-authorization">Kode Persetujuan Warga</label>
                    <input id="withdrawal-authorization" type="text" name="authorization_code" class="calc-input" minlength="12" maxlength="12" autocomplete="off" aria-describedby="withdrawal-help" required>
                    <p id="withdrawal-help">Warga membuat kode di menu Pencairan sesuai metode yang dipilih (Tunai, Transfer Bank, atau E-Wallet). Berlaku 10 menit, sekali pakai. Verifikasi data penerima sebelum memproses.</p>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="withdrawal-password">Konfirmasi Kata Sandi Admin</label>
                    <input id="withdrawal-password" type="password" name="admin_password" class="calc-input" autocomplete="current-password" required>
                </div>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="withdraw-modal-notes">Catatan Penarikan</label>
                    <input id="withdraw-modal-notes" type="text" name="notes" class="calc-input" placeholder="Pencairan tabungan rutin">
                </div>
                <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                    <button type="button" class="secondary-button" @click="showWithdrawModal = false">Batal</button>
                    <button type="submit" class="primary-button" :disabled="withdrawSubmitting" style="background: #c62828; border-color: #c62828;">Tahan Saldo untuk Penyaluran</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Modal Buku Mutasi / Riwayat Nasabah -->
    <dialog class="overlay modal-overlay" x-dialog="showHistoryModal" aria-labelledby="history-modal-title">
        <div class="modal-card" style="max-width: 650px;">
            <div class="modal-head">
                <h3 id="history-modal-title">Buku Mutasi Transaksi Nasabah</h3>
                <button type="button" class="modal-close" aria-label="Tutup" @click="showHistoryModal = false">&times;</button>
            </div>
            <div style="padding: 10px 0;">
                <div style="background: #f0fdf4; border: 1px solid #bbf7d0; padding: 12px; border-radius: 8px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <strong style="color: #166534;" x-text="selectedResident?.full_name"></strong><br>
                        <small style="color: #15803d;" x-text="selectedResident?.household_code"></small>
                    </div>
                    <div style="text-align: right;">
                        <small style="color: #64748b;">Saldo Aktif:</small><br>
                        <strong style="font-size: 1.15rem; color: #166534;" x-text="'Rp ' + Number(selectedResident?.balance || 0).toLocaleString('id-ID')"></strong>
                    </div>
                </div>

                <div x-show="isLoadingHistory" style="text-align: center; padding: 24px; color: #64748b;">
                    Memuat riwayat mutasi...
                </div>

                <div x-show="!isLoadingHistory && historyData">
                    <div style="max-height: 340px; overflow-y: auto; display: flex; flex-direction: column; gap: 8px;">
                        <template x-for="tx in historyData?.transactions" :key="tx.id">
                            <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; background: #fafafa; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 0.85rem;">
                                <div>
                                    <div style="font-weight: 700;" :style="tx.type === 'deposit' && !tx.reversal_of_id ? 'color: #166534' : 'color: #991b1b'" x-text="tx.reversal_of_id ? 'Koreksi Setoran' : (tx.type === 'deposit' ? 'Setoran Sampah' : tx.channel_label)"></div>
                                    <div style="color: #64748b; font-size: 0.75rem;" x-text="new Date(tx.payout_paid_at || tx.created_at).toLocaleDateString('id-ID', {day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'}) + ' · ' + (tx.notes || '-')"></div>
                                    <template x-if="tx.items && tx.items.length > 0">
                                        <div style="color: #15803d; font-size: 0.75rem; margin-top: 3px;">
                                            <template x-for="(it, i) in tx.items" :key="i">
                                                <span x-text="`${it.category?.name || 'Komoditas'}: ${it.weight} ${it.category?.unit || 'kg'}` + (i < tx.items.length - 1 ? ' · ' : '')"></span>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                                <div style="text-align: right;">
                                    <div style="font-weight: 700; font-size: 0.95rem;" :style="tx.type === 'deposit' && !tx.reversal_of_id ? 'color: #166534' : 'color: #991b1b'" x-text="(tx.type === 'deposit' && !tx.reversal_of_id ? '+Rp ' : '-Rp ') + Math.abs(Number(tx.total_amount)).toLocaleString('id-ID')"></div>
                                    <div style="font-size: 0.75rem; color: #64748b;" x-text="tx.officer ? `Oleh: ${tx.officer.full_name}` : ''"></div>
                                    <div style="margin-top: 4px;">
                                        <a x-show="tx.whatsapp_url" :href="tx.whatsapp_url" target="_blank" rel="noopener noreferrer" style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 8px; border-radius: 6px; background: #25D366; color: white; font-size: 11px; font-weight: 700; text-decoration: none;">
                                            <x-icon name="chat" size="12" /> Kirim WA
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </template>

                        <div x-show="!historyData?.transactions || historyData?.transactions.length === 0" style="text-align: center; padding: 20px; color: #64748b;">
                            Belum ada riwayat transaksi untuk nasabah ini.
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-actions" style="margin-top: 16px; display: flex; justify-content: flex-end;">
                <button type="button" class="secondary-button" @click="showHistoryModal = false">Tutup</button>
            </div>
        </div>
    </dialog>
</div>
@endsection
