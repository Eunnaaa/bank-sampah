<?php

namespace App\Http\Middleware;

use App\Models\Profile;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResidentAuthMiddleware
{
    public const SHARED_DEVICE_IDLE_SECONDS = 180;

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $residentId = $request->session()->get('resident_id');

        if (auth()->check() && (auth()->user()->role !== 'resident' || auth()->id() !== $residentId)) {
            $request->session()->forget('resident_id');
            $residentId = null;
        }

        if (! $residentId) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Unauthenticated resident session.'], 401);
            }

            return redirect()->route('warga.login')->with('error', 'Silakan masuk terlebih dahulu untuk mengakses dashboard warga.');
        }

        // Pakai ulang instance fresh yang dimuat EnsureCredentialsAreCurrent pada
        // request ini. Guard tidak dipakai karena instance-nya dimemo dan bisa kedaluwarsa.
        $candidate = $request->attributes->get('credential_profile');
        $resident = $candidate instanceof Profile && $candidate->id === $residentId
            ? $candidate
            : Profile::where('id', $residentId)->where('role', 'resident')->active()->first();

        if (! $resident || $resident->role !== 'resident' || $resident->isDeactivated() || $resident->isAwaitingApproval() || ! $resident->tenant_id) {
            auth()->logout();
            $request->session()->forget('resident_id');

            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => 'Akun nasabah tidak valid.'], 401);
            }

            return redirect()->route('warga.login')->with('error', 'Sesi nasabah telah kedaluwarsa. Silakan masuk kembali.');
        }

        if ($request->session()->get('shared_device')) {
            if (now()->getTimestamp() - (int) $request->session()->get('last_activity_at') > self::SHARED_DEVICE_IDLE_SECONDS) {
                auth()->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('warga.login')->with('info', 'Sesi di perangkat pos berakhir otomatis setelah 3 menit tidak aktif.');
            }
            $request->session()->put('last_activity_at', now()->getTimestamp());
        }

        $request->attributes->set('resident', $resident);

        if (! $request->routeIs('api.warga.*')) {
            view()->share('currentResident', $resident);
            view()->share('unreadNotificationCount', $resident->unreadNotifications()->count());
        }

        return $next($request);
    }
}
