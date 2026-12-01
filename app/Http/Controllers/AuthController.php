<?php

namespace App\Http\Controllers;

use App\Actions\ActivateResidentAction;
use App\Actions\RegisterResidentAction;
use App\Models\AuditLog;
use App\Models\Profile;
use App\Services\PinLockout;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthController extends Controller
{
    public const AWAITING_APPROVAL_MESSAGE = 'Pendaftaran Anda masih menunggu persetujuan pengurus RT. Silakan masuk lagi setelah disetujui.';

    public const PHONE_TAKEN_MESSAGE = 'Nomor WhatsApp sudah terdaftar. Masuk dengan nomor ini, atau gunakan tautan undangan dari pengurus RT.';

    public const FAILED_LOGIN_MESSAGE = 'Nomor WhatsApp atau PIN/kata sandi tidak sesuai. PIN yang salah berulang kali akan mengunci akun sementara. Hubungi pengurus RT jika belum terdaftar atau lupa PIN.';

    public function __construct(private PinLockout $pinLockout) {}

    public function showLogin(Request $request): View|RedirectResponse
    {
        // Jika sudah login sebagai RT atau Petugas
        if (Auth::check()) {
            if (in_array(Auth::user()->role, ['admin', 'officer'])) {
                return redirect()->route('admin.dashboard');
            }

            if (Auth::user()->role === 'resident') {
                return redirect()->route('warga.dashboard');
            }
        }

        // Jika memiliki sesi login warga
        if ($request->session()->has('resident_id')) {
            $resident = Profile::where('id', $request->session()->get('resident_id'))
                ->where('role', 'resident')
                ->active()
                ->first();

            if ($resident) {
                return redirect()->route('warga.dashboard');
            }
        }

        return view('auth.login', [
            'activationRequired' => false,
            'phone' => old('phone', ''),
            'pin' => '',
        ]);
    }

    public function login(Request $request): View|RedirectResponse
    {
        $phoneInput = (string) $request->input('phone', $request->input('phone_number', ''));
        $cleanPhone = preg_replace('/\D/', '', $phoneInput);
        $secret = trim((string) $request->input('password', $request->input('pin', '')));

        if (strlen($cleanPhone) < 8) {
            return back()->with('error', 'Masukkan nomor WhatsApp yang valid.')->withInput($request->only('phone', 'phone_number'));
        }

        if (empty($secret)) {
            return back()->with('error', 'Masukkan kata sandi atau PIN keamanan akun Anda.')->withInput($request->only('phone', 'phone_number'));
        }

        $variations = Profile::getPhoneVariations($phoneInput);
        $user = Profile::whereIn('phone_number', $variations)->first();

        if (! $user) {
            return $this->failedLogin($request);
        }

        // Skenario 1: Akun Pengurus RT (admin) atau Petugas Lapangan (officer)
        if (in_array($user->role, ['admin', 'officer'])) {
            if ($user->isDeactivated() || ! $user->password_hash || ! Hash::check($secret, $user->password_hash)) {
                return $this->failedLogin($request);
            }

            if (app()->isProduction() && in_array($secret, Profile::DEMO_PASSWORDS, true)) {
                return back()->with('error', 'Akun demo tidak dapat digunakan di produksi. Hubungi pengurus untuk mengganti kata sandi.');
            }

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'actor_name' => $user->full_name,
                'action' => 'STAFF_LOGIN',
                'target_type' => 'auth',
                'target_id' => $user->id,
                'details' => "Pengurus/Petugas {$user->full_name} ({$user->role}) berhasil masuk ke sistem.",
                'ip_address' => $request->ip(),
            ]);

            Auth::login($user);
            $request->session()->put('session_version', $user->session_version);

            return redirect()->intended(route('admin.dashboard'))->with('success', "Selamat datang, {$user->full_name}!");
        }

        // Skenario 2: Akun Nasabah Warga (resident)
        if ($user->role === 'resident') {
            if ($user->isDeactivated()) {
                return $this->failedLogin($request);
            }

            if ($user->isAwaitingApproval()) {
                if (! $this->pinLockout->verify($user, $secret)) {
                    return $this->failedLogin($request);
                }

                return back()->with('info', self::AWAITING_APPROVAL_MESSAGE)->withInput($request->only('phone', 'phone_number'));
            }

            // Jika akun warga belum diaktivasi PIN perdana
            if (! $user->pin_hash) {
                if (! preg_match('/^\d{4}$/', $secret)) {
                    return back()->with('error', 'PIN keamanan harus terdiri dari 4 digit angka.');
                }

                return view('auth.login', [
                    'activationRequired' => true,
                    'phone' => $user->phone_number,
                    'pin' => $secret,
                    'message' => 'Akun nasabah warga ditemukan. Masukkan kode undangan sekali pakai dari pengurus RT untuk mengunci PIN perdana.',
                ]);
            }

            // Periksa PIN atau Password nasabah
            $isValidPassword = $user->password_hash && Hash::check($secret, $user->password_hash);

            if (! $isValidPassword && ! $this->pinLockout->verify($user, $secret)) {
                return $this->failedLogin($request);
            }

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'actor_name' => $user->full_name,
                'action' => 'RESIDENT_PORTAL_LOGIN',
                'target_type' => 'profile',
                'target_id' => $user->id,
                'details' => "Nasabah warga {$user->full_name} berhasil masuk dashboard mandiri.",
                'ip_address' => $request->ip(),
            ]);

            $this->loginResident($request, $user);

            return redirect()->intended(route('warga.dashboard'))->with('success', "Selamat datang kembali, {$user->full_name}!");
        }

        return back()->with('error', 'Peran akun tidak dikenali oleh sistem.')->withInput($request->only('phone', 'phone_number'));
    }

    public function showRegister(Request $request, ActivateResidentAction $activateResident): View|RedirectResponse
    {
        if (Auth::check()) {
            if (in_array(Auth::user()->role, ['admin', 'officer'])) {
                return redirect()->route('admin.dashboard');
            }

            return redirect()->route('warga.dashboard');
        }

        if ($request->session()->has('resident_id')) {
            return redirect()->route('warga.dashboard');
        }

        $token = $request->query('token');
        $token = is_string($token) ? $token : '';

        return view('auth.register', [
            'token' => $token,
            'invitedResident' => $token === '' ? null : $activateResident->invitation($token)->first(),
        ]);
    }

    public function register(Request $request, ActivateResidentAction $activateResident, RegisterResidentAction $registerResident): RedirectResponse
    {
        $pinRules = ['pin' => 'required|digits:4|confirmed'];
        $pinMessages = [
            'pin.required' => 'Buat PIN 4 digit untuk akun Anda.',
            'pin.digits' => 'PIN harus terdiri dari 4 digit angka.',
            'pin.confirmed' => 'Ulangi PIN tidak sama dengan PIN yang dibuat.',
        ];

        if ($request->filled('token')) {
            $validated = $request->validate(['token' => 'required|string|size:64'] + $pinRules, $pinMessages);
            $resident = $activateResident->execute($validated['token'], $validated['pin']);
            $this->loginResident($request, $resident);

            return redirect()->route('warga.dashboard')->with('success', 'Pendaftaran berhasil! Rekening tabungan Anda telah aktif.');
        }

        $phone = $request->input('phone_number');
        $request->merge(['phone_number' => is_string($phone) ? Profile::normalizePhoneNumber($phone) : $phone]);
        $validated = $request->validate([
            'full_name' => 'required|string|max:255',
            'phone_number' => ['required', 'string', 'regex:'.Profile::PHONE_PATTERN, 'unique:profiles,phone_number'],
            'house_number' => 'required|string|max:50',
        ] + $pinRules, [
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'full_name.max' => 'Nama lengkap maksimal 255 karakter.',
            'phone_number.required' => 'Nomor WhatsApp wajib diisi.',
            'phone_number.regex' => Profile::PHONE_PATTERN_MESSAGE,
            'phone_number.unique' => self::PHONE_TAKEN_MESSAGE,
            'house_number.required' => 'Nomor rumah atau blok wajib diisi.',
            'house_number.max' => 'Nomor rumah atau blok maksimal 50 karakter.',
        ] + $pinMessages);

        try {
            $registerResident->execute($validated);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone_number' => self::PHONE_TAKEN_MESSAGE]);
        }

        return redirect()->route('login')->with('success', 'Pendaftaran terkirim. Pengurus RT akan memeriksa data Anda. Setelah disetujui, masuk dengan nomor WhatsApp dan PIN yang baru Anda buat.');
    }

    public function activatePin(Request $request, ActivateResidentAction $action): RedirectResponse
    {
        $request->validate(['pin' => 'required|digits:4']);
        try {
            $resident = $action->execute((string) $request->input('token', ''), (string) $request->pin, (string) $request->input('phone', ''));
        } catch (ValidationException $exception) {
            return back()->with('error', $exception->getMessage());
        }
        $this->loginResident($request, $resident);

        return redirect()->route('warga.dashboard')->with('success', 'PIN keamanan berhasil diaktifkan.');
    }

    private function failedLogin(Request $request): RedirectResponse
    {
        return back()->with('error', self::FAILED_LOGIN_MESSAGE)->withInput($request->only('phone', 'phone_number'));
    }

    private function loginResident(Request $request, Profile $resident): void
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put('resident_id', $resident->id);
        if ($request->boolean('shared_device')) {
            $request->session()->put(['shared_device' => true, 'last_activity_at' => now()->getTimestamp()]);
        }
        Auth::login($resident);
        $request->session()->put('session_version', $resident->session_version);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->forget('resident_id');
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('info', 'Anda telah berhasil keluar dari sistem.');
    }
}
