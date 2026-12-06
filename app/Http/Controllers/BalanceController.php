<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Rules\StrongPin;
use App\Services\PinLockout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class BalanceController extends Controller
{
    public const FAILED_SEARCH_MESSAGE = 'Nomor WhatsApp atau PIN tidak sesuai. PIN yang salah berulang kali akan mengunci akun sementara. Hubungi pengurus RT jika belum terdaftar atau lupa PIN.';

    public function index()
    {
        return view('cek-saldo', ['result' => null]);
    }

    public function search(Request $request, PinLockout $pinLockout)
    {
        $request->validate(['phone' => ['nullable', 'string'], 'pin' => ['nullable', 'string']]);
        $phoneInput = (string) $request->input('phone', '');
        $cleanPhone = preg_replace('/\D/', '', $phoneInput);
        $pin = trim((string) $request->input('pin', ''));

        if (strlen($cleanPhone) < 8) {
            return back()->with('error', 'Masukkan nomor WhatsApp yang terdaftar.')->withInput($request->only('phone'));
        }

        if (! preg_match('/^\d{4}$/', $pin)) {
            return back()->with('error', 'PIN keamanan harus berupa 4 digit angka.')->withInput($request->only('phone'));
        }

        $variations = Profile::getPhoneVariations($phoneInput);

        $resident = Profile::whereIn('phone_number', $variations)
            ->where('role', 'resident')
            ->active()
            ->first();

        if (! $resident) {
            return back()->with('error', self::FAILED_SEARCH_MESSAGE)->withInput($request->only('phone'));
        }

        if (! $pinLockout->verify($resident, $pin)) {
            return back()->with('error', self::FAILED_SEARCH_MESSAGE)->withInput($request->only('phone'));
        }

        // Ambil riwayat mutasi transaksi
        $transactions = $resident->transactions()->posted()
            ->with(['items.category', 'officer'])
            ->orderByPostedAt()
            ->take(15)
            ->get();

        return view('cek-saldo', [
            'result' => $resident,
            'transactions' => $transactions,
        ]);
    }

    public function changePin(Request $request, PinLockout $pinLockout): RedirectResponse
    {
        return DB::transaction(function () use ($request, $pinLockout): RedirectResponse {
            $request->validate([
                'resident_id' => 'required|uuid',
                'current_pin' => 'required|digits:4',
                'new_pin' => ['required', 'digits:4', 'different:current_pin', 'confirmed', new StrongPin],
            ]);

            $resident = Profile::where('id', $request->resident_id)->where('role', 'resident')->active()->lockForUpdate()->firstOrFail();

            if (! $pinLockout->verify($resident, $request->current_pin)) {
                return back()->with('error', $pinLockout->lockMessage($resident) ?? 'PIN lama Anda tidak sesuai.');
            }

            $resident->update(['pin_hash' => Hash::make($request->new_pin)]);

            AuditLog::create([
                'actor_id' => $resident->id, 'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name, 'action' => 'RESIDENT_CHANGE_PIN',
                'target_type' => 'profile', 'target_id' => $resident->id,
                'details' => 'Nasabah mengganti PIN melalui halaman cek saldo. Seluruh sesi lama dicabut.',
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', 'PIN keamanan 4 digit berhasil diperbarui.');
        });
    }
}
