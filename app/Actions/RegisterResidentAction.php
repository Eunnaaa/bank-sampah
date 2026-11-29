<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisterResidentAction
{
    /**
     * @param  array{full_name: string, phone_number: string, house_number: string, pin: string}  $data
     */
    public function execute(array $data): Profile
    {
        return DB::transaction(function () use ($data): Profile {
            $tenant = Tenant::where('code', config('app.public_tenant_code'))->first();
            if (! $tenant) {
                throw ValidationException::withMessages(['registration' => 'Pendaftaran warga belum dibuka. Hubungi pengurus RT.']);
            }

            $resident = new Profile([
                'tenant_id' => $tenant->id,
                'full_name' => $data['full_name'],
                'phone_number' => $data['phone_number'],
                'house_number' => $data['house_number'],
                'rt' => $tenant->rt,
                'rw' => $tenant->rw,
                'role' => 'resident',
                'balance' => 0,
                'pin_hash' => Hash::make($data['pin']),
            ]);
            $resident->registration_requested_at = now();
            $resident->save();

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $tenant->id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_SELF_REGISTERED',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Pendaftaran mandiri {$resident->full_name} ({$resident->household_code}) menunggu persetujuan pengurus.",
                'ip_address' => request()->ip(),
            ]);

            return $resident;
        });
    }
}
