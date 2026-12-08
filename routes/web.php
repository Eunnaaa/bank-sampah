<?php

use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\Api\ResidentApiController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceController;
use App\Http\Controllers\CashBookController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CollectionScheduleController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\OfficerController;
use App\Http\Controllers\OfftakerSaleController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ResidentAuthController;
use App\Http\Controllers\ResidentController;
use App\Http\Controllers\ResidentDashboardController;
use App\Http\Controllers\WeighingController;
use App\Http\Controllers\WithdrawalController;
use Illuminate\Support\Facades\Route;

// Rute Publik (Identik dengan Web App TanStack Start)
Route::get('/', [PublicController::class, 'home'])->name('home');
Route::get('/warga', [PublicController::class, 'warga'])->name('warga');
Route::get('/cek-saldo', [BalanceController::class, 'index'])->name('balance.index');
Route::post('/cek-saldo', [BalanceController::class, 'search'])->name('balance.search')->middleware('throttle:credentials');
Route::post('/cek-saldo/ubah-pin', [BalanceController::class, 'changePin'])->name('balance.change-pin')->middleware('throttle:credentials');
Route::get('/syarat-ketentuan', [PublicController::class, 'terms'])->name('terms');

// ==============================================================================
// AUTENTIKASI UMUM TERPADU (1 Halaman Login untuk RT, Petugas, dan Warga)
// ==============================================================================
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->name('login.post')->middleware('throttle:credentials');
Route::get('/masuk', [AuthController::class, 'showLogin']);
Route::post('/masuk', [AuthController::class, 'login'])->middleware('throttle:credentials');

// Alias Rute Lama Petugas (kompatibel penuh dengan link & test eksisting)
Route::get('/petugas', [AuthController::class, 'showLogin']);
Route::post('/petugas', [AuthController::class, 'login'])->middleware('throttle:credentials');

// Pendaftaran Mandiri (HANYA untuk Nasabah Warga)
Route::get('/daftar', [AuthController::class, 'showRegister'])->name('register');
Route::post('/daftar', [AuthController::class, 'register'])->name('register.post')->middleware(['throttle:credentials', 'throttle:registrations']);
Route::get('/register', [AuthController::class, 'showRegister']);
Route::post('/register', [AuthController::class, 'register'])->middleware(['throttle:credentials', 'throttle:registrations']);

// Logout Global
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

// ==============================================================================
// AREA KHUSUS WARGA (Portal Warga)
// ==============================================================================
Route::prefix('warga')->name('warga.')->group(function () {
    // Kompatibilitas rute login warga
    Route::get('/masuk', [ResidentAuthController::class, 'showLogin'])->name('login');
    Route::post('/masuk', [ResidentAuthController::class, 'login'])->name('login.post')->middleware('throttle:credentials');
    Route::post('/keluar', [ResidentAuthController::class, 'logout'])->name('logout');

    // Area Khusus Warga Login (Resident Protected)
    Route::middleware(['resident.auth'])->group(function () {
        Route::get('/dashboard', [ResidentDashboardController::class, 'dashboard'])->name('dashboard');
        Route::get('/riwayat', [ResidentDashboardController::class, 'riwayat'])->name('riwayat');
        Route::get('/riwayat/pembukuan.xlsx', [ResidentDashboardController::class, 'exportRiwayat'])->name('riwayat.export');
        Route::get('/setoran', [ResidentDashboardController::class, 'setoran'])->name('deposits.index');
        Route::post('/setoran', [ResidentDashboardController::class, 'submitDeposit'])->name('deposits.store');
        Route::delete('/setoran/{id}', [ResidentDashboardController::class, 'cancelDeposit'])->name('deposits.cancel')->whereUuid('id');
        Route::get('/profil', [ResidentDashboardController::class, 'profil'])->name('profil');
        Route::get('/profil/unduh-data', [ResidentDashboardController::class, 'exportData'])->name('profil.export');
        Route::put('/profil', [ResidentDashboardController::class, 'updateProfile'])->name('profil.update')->middleware('throttle:credentials');
        Route::delete('/profil', [ResidentDashboardController::class, 'deactivate'])->name('profil.deactivate')->middleware('throttle:credentials');
        Route::post('/profil/ganti-pin', [ResidentDashboardController::class, 'changePin'])->name('profil.change-pin')->middleware('throttle:credentials');
        Route::get('/pencairan', [ResidentDashboardController::class, 'pencairan'])->name('withdrawals.index');
        Route::post('/pencairan', [ResidentDashboardController::class, 'requestWithdrawal'])->name('withdrawals.store')->middleware('throttle:credentials');
        Route::get('/jadwal', [ResidentDashboardController::class, 'schedules'])->name('schedules.index');
        Route::get('/pemberitahuan', [ResidentDashboardController::class, 'notifications'])->name('notifications.index');
        Route::delete('/pencairan/kode', [ResidentDashboardController::class, 'revokeWithdrawalApproval'])->name('withdrawals.revoke');
        Route::post('/pencairan/sedekah', [ResidentDashboardController::class, 'donate'])->name('donations.store')->middleware('throttle:credentials');
        Route::post('/profil/persetujuan-penarikan', [ResidentDashboardController::class, 'authorizeWithdrawal'])->name('withdrawals.authorize')->middleware('throttle:credentials');
        Route::put('/pencairan/rekening', [ResidentDashboardController::class, 'updatePayoutAccount'])->name('payout-account.update')->middleware('throttle:credentials');
        Route::get('/pencairan/{id}/bukti', [ResidentDashboardController::class, 'withdrawalProof'])->name('withdrawals.proof')->whereUuid('id');
        Route::get('/transaksi/{id}', [ResidentDashboardController::class, 'showTransaction'])->name('transactions.show')->whereUuid('id');
    });
});

// API Endpoints Nasabah Warga
Route::prefix('api/warga')->name('api.warga.')->middleware('resident.auth')->group(function () {
    Route::get('/ringkasan', [ResidentApiController::class, 'summary'])->name('summary');
    Route::get('/riwayat', [ResidentApiController::class, 'transactions'])->name('transactions');
    Route::get('/katalog', [ResidentApiController::class, 'categories'])->name('categories');
    Route::get('/qrcode', [ResidentApiController::class, 'qrcode'])->name('qrcode');
});

// ==============================================================================
// AREA KHUSUS PENGURUS (Admin RT & Petugas Lapangan)
// ==============================================================================
Route::middleware(['auth', 'staff.auth'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
    Route::get('/timbang', [WeighingController::class, 'index'])->name('weighing.index');
    Route::post('/timbang', [WeighingController::class, 'store'])->name('weighing.store');
    Route::post('/timbang/pengajuan/{id}/setujui', [WeighingController::class, 'approveRequest'])->name('deposit-requests.approve')->whereUuid('id');
    Route::post('/timbang/pengajuan/{id}/tolak', [WeighingController::class, 'rejectRequest'])->name('deposit-requests.reject')->whereUuid('id');

    Route::get('/warga', [ResidentController::class, 'index'])->name('residents.index');
    Route::post('/warga', [ResidentController::class, 'store'])->name('residents.store');
    Route::delete('/warga/{id}', [ResidentController::class, 'destroy'])->name('residents.destroy')->whereUuid('id');
    Route::post('/warga/{id}/setujui', [ResidentController::class, 'approveRegistration'])->name('residents.approve')->whereUuid('id');
    Route::post('/warga/{id}/tolak', [ResidentController::class, 'rejectRegistration'])->name('residents.reject')->whereUuid('id');
    Route::get('/warga/{id}/riwayat', [ResidentController::class, 'history'])->name('residents.history')->whereUuid('id');
    Route::get('/transaksi/{id}', [WeighingController::class, 'show'])->name('transactions.show')->whereUuid('id');
    Route::get('/jadwal', [CollectionScheduleController::class, 'index'])->name('schedules.index');
    Route::post('/jadwal', [CollectionScheduleController::class, 'store'])->name('schedules.store');
    Route::put('/jadwal/{id}', [CollectionScheduleController::class, 'update'])->name('schedules.update')->whereUuid('id');
    Route::delete('/jadwal/{id}', [CollectionScheduleController::class, 'destroy'])->name('schedules.destroy')->whereUuid('id');
    Route::get('/transaksi/{id}/cetak', [WeighingController::class, 'printReceipt'])->name('transactions.print')->whereUuid('id');
    Route::post('/warga/{id}/kunci-pencairan', [ResidentController::class, 'issueWithdrawalKey'])->name('residents.withdrawal-key')
        ->whereUuid('id')->middleware(['can:officer-only', 'throttle:credentials']);
    Route::post('/warga/{id}/rekening/verifikasi', [ResidentController::class, 'verifyPayoutAccount'])->name('residents.payout-account.verify')
        ->whereUuid('id')->middleware(['can:officer-only', 'throttle:credentials']);
    Route::post('/warga/{id}/rekening/tolak', [ResidentController::class, 'rejectPayoutAccount'])->name('residents.payout-account.reject')
        ->whereUuid('id')->middleware('can:officer-only');

    // Penjualan ke Pengepul & Gudang Logistik
    Route::get('/penjualan', [OfftakerSaleController::class, 'index'])->name('sales.index');
    Route::get('/penjualan/buat', [OfftakerSaleController::class, 'create'])->name('sales.create');
    Route::post('/penjualan', [OfftakerSaleController::class, 'store'])->name('sales.store');
    Route::get('/penjualan/{id}', [OfftakerSaleController::class, 'show'])->name('sales.show')->whereUuid('id');

    // Manajemen Sampah: petugas dan pengurus dapat melihat katalog dan memperbarui harga beli
    Route::get('/kategori', [CategoryController::class, 'index'])->name('categories.index');
    Route::put('/kategori/{id}/harga', [CategoryController::class, 'updatePrice'])->name('categories.update-price')->whereUuid('id');

    // Rute Khusus Administrator (Pengurus RT)
    Route::middleware(['can:admin-only'])->group(function () {
        // Manajemen Petugas (HANYA Pengurus RT yang bisa membuat akun petugas)
        Route::get('/petugas', [OfficerController::class, 'index'])->name('officers.index');
        Route::post('/petugas', [OfficerController::class, 'store'])->name('officers.store');
        Route::post('/petugas/{id}/reset-password', [OfficerController::class, 'resetPassword'])->name('officers.reset-password')->whereUuid('id');
        Route::post('/petugas/{id}/nonaktifkan', [OfficerController::class, 'deactivate'])->name('officers.deactivate')->whereUuid('id');
        Route::post('/petugas/{id}/aktifkan', [OfficerController::class, 'reactivate'])->name('officers.reactivate')->whereUuid('id');
        Route::delete('/petugas/{id}', [OfficerController::class, 'destroy'])->name('officers.destroy')->whereUuid('id');

        Route::put('/warga/{id}', [ResidentController::class, 'update'])->name('residents.update')->whereUuid('id');
        Route::post('/warga/{id}/undangan', [ResidentController::class, 'invite'])->name('residents.invite')->whereUuid('id');
        Route::post('/warga/{id}/reset-pin', [ResidentController::class, 'resetPin'])->name('residents.reset-pin')->whereUuid('id');
        Route::post('/warga/{id}/aktifkan', [ResidentController::class, 'reactivate'])->name('residents.reactivate')->whereUuid('id');
        Route::post('/warga/{id}/anonimkan', [ResidentController::class, 'anonymize'])->name('residents.anonymize')->whereUuid('id')->middleware('throttle:credentials');
        Route::post('/warga/tarik', [ResidentController::class, 'withdraw'])->name('residents.withdraw')->middleware('throttle:withdrawals');
        Route::get('/pencairan', [WithdrawalController::class, 'index'])->name('withdrawals.index');
        Route::post('/pencairan/{id}/keputusan', [WithdrawalController::class, 'decide'])->name('withdrawals.decide')->whereUuid('id');
        Route::get('/pencairan/{id}/bukti', [WithdrawalController::class, 'proof'])->name('withdrawals.proof')->whereUuid('id');
        Route::post('/pencairan/{id}/kirim-wa', [WithdrawalController::class, 'resendProofToWhatsApp'])->name('withdrawals.whatsapp')->whereUuid('id')->middleware('throttle:withdrawals');
        Route::put('/pencairan/aturan', [WithdrawalController::class, 'updateLimits'])->name('withdrawals.limits');
        Route::post('/pencairan/{id}/koreksi', [WithdrawalController::class, 'reverse'])->name('withdrawals.reverse')->whereUuid('id')->middleware('throttle:withdrawals');
        Route::get('/kas', [CashBookController::class, 'index'])->name('cash.index');
        Route::post('/kas', [CashBookController::class, 'store'])->name('cash.store');
        Route::post('/pencairan/{id}/status', [ResidentController::class, 'resolveWithdrawal'])->name('withdrawals.resolve')->whereUuid('id')->middleware('throttle:withdrawals');
        Route::get('/setoran/{id}/koreksi', [WeighingController::class, 'showReversal'])->name('deposits.reversal.show')->whereUuid('id');
        Route::post('/setoran/{id}/koreksi', [WeighingController::class, 'reverse'])->name('deposits.reversal.store')->whereUuid('id');
        Route::post('/penjualan/{id}/koreksi', [OfftakerSaleController::class, 'reverse'])->name('sales.reverse')->whereUuid('id');
        Route::post('/gudang/opname', [OfftakerSaleController::class, 'recordStockCount'])->name('stock-adjustments.store');
        Route::post('/jadwal-operasional', [AdminDashboardController::class, 'updateSchedule'])->name('schedule.update');
        Route::get('/audit-log', [ReportController::class, 'auditLog'])->name('audit-log.index');
        Route::post('/kategori', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('/kategori/{id}', [CategoryController::class, 'update'])->name('categories.update')->whereUuid('id');
        Route::delete('/kategori/{id}', [CategoryController::class, 'destroy'])->name('categories.destroy')->whereUuid('id');
        Route::put('/kategori/{id}/toggle', [CategoryController::class, 'toggleStatus'])->name('categories.toggle')->whereUuid('id');
    });

    Route::get('/laporan', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/laporan/pembukuan.xlsx', [ReportController::class, 'exportWorkbook'])->name('reports.export-excel');
    Route::get('/laporan/export-csv', [ReportController::class, 'exportCsv'])->name('reports.export-csv');
    Route::get('/laporan/export-ledger', [ReportController::class, 'exportLedger'])->name('reports.export-ledger');
    Route::get('/laporan/export-pdf', [ReportController::class, 'exportPdf'])->name('reports.export-pdf');
    Route::get('/laporan/export-ledger-pdf', [ReportController::class, 'exportLedgerPdf'])->name('reports.export-ledger-pdf');
    Route::get('/bantuan', [HelpController::class, 'index'])->name('help.index');
    Route::get('/akun/kata-sandi', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/akun/kata-sandi', [PasswordController::class, 'update'])->name('password.update')->middleware('throttle:credentials');
});
