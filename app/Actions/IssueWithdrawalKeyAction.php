<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class IssueWithdrawalKeyAction
{
    /**
     * Terbitkan kunci pencairan baru. Kunci lama dan persetujuan yang belum dipakai otomatis batal.
     *
     * @param  Profile|null  $officer  Petugas penerbit, atau null untuk operator terminal.
     * @return array{resident: Profile, key: string}
     */
    public function execute(string $residentId, ?Profile $officer = null): array
    {
        abort_if($officer && ! ($officer->role === 'officer' && $officer->tenant_id), 403);

        $key = Str::random(32);

        $resident = DB::transaction(function () use ($residentId, $officer, $key): Profile {
            $resident = Profile::where('role', 'resident')->active()->whereNotNull('tenant_id')
                ->when($officer, fn (Builder $query): Builder => $query->forTenant($officer->tenant_id))
                ->lockForUpdate()->findOrFail($residentId);
            $resident->forceFill(['withdrawal_key_hash' => Hash::make($key), 'withdrawal_key_issued_at' => now()])->save();

            AuditLog::create([
                'actor_id' => $officer?->id ?? 'system:console',
                'actor_name' => $officer?->full_name ?? 'Operator terminal',
                'tenant_id' => $resident->tenant_id,
                'action' => 'ISSUE_WITHDRAWAL_KEY',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => 'Kunci pencairan diterbitkan setelah verifikasi identitas.',
                'ip_address' => $officer ? request()->ip() : null,
            ]);

            return $resident;
        });

        return ['resident' => $resident, 'key' => $key];
    }
}
