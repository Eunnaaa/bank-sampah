<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Models\AuditLog;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function edit(): View
    {
        return view('admin.kata-sandi');
    }

    public function update(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = DB::transaction(function () use ($request): Profile {
            $user = Profile::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $user->update(['password_hash' => Hash::make($request->validated('password'))]);

            AuditLog::create([
                'actor_id' => $user->id,
                'tenant_id' => $user->tenant_id,
                'actor_name' => $user->full_name,
                'action' => 'CHANGE_OWN_PASSWORD',
                'target_type' => 'profile',
                'target_id' => $user->id,
                'details' => 'Mengganti kata sandi akun sendiri. Sesi di perangkat lain dicabut.',
                'ip_address' => $request->ip(),
            ]);

            return $user;
        });

        $request->session()->put('session_version', $user->session_version);

        return back()->with('success', 'Kata sandi berhasil diganti. Sesi di perangkat lain sudah dikeluarkan.');
    }
}
