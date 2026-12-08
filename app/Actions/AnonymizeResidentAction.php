<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AnonymizeResidentAction
{
    public const SCRUBBED_DETAILS = 'Rincian dihapus karena data warga dianonimkan.';

    /**
     * Hapus identitas warga nonaktif secara permanen; nominal dan riwayat transaksi tetap utuh untuk pembukuan.
     */
    public function execute(Profile $admin, string $residentId, string $adminPassword): Profile
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id, 403);

        return DB::transaction(function () use ($admin, $residentId, $adminPassword): Profile {
            $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->deactivated()
                ->whereNull('anonymized_at')->lockForUpdate()->findOrFail($residentId);

            if (! Hash::check($adminPassword, (string) $admin->password_hash)) {
                throw ValidationException::withMessages(['admin_password' => 'Kata sandi pengurus tidak sesuai. Data warga tidak diubah.']);
            }

            if ((int) $resident->balance !== 0 || $resident->transactions()->pendingPayout()->exists()) {
                throw ValidationException::withMessages(['anonymize' => 'Akun ini masih memiliki saldo atau pencairan yang belum selesai.']);
            }

            $alias = 'Warga Terhapus #'.strtoupper(substr($resident->id, 0, 8));
            $depositRequests = DepositRequest::where('resident_id', $resident->id);

            $proofPaths = $resident->transactions()->whereNotNull('payout_proof_path')->pluck('payout_proof_path')->all();
            $resident->transactions()->update(['notes' => null, 'payout_destination' => null, 'payout_proof_path' => null]);
            DB::afterCommit(fn () => Storage::disk('local')->delete($proofPaths));
            $resident->transactions()->whereNotNull('receipt_snapshot')->lazyById()
                ->each(function (Transaction $transaction) use ($alias): void {
                    $receipt = $transaction->receipt_snapshot;
                    unset($receipt['whatsappUrl'], $receipt['destinationLabel']);
                    $transaction->update(['receipt_snapshot' => ['residentName' => $alias, 'residentPhone' => '', 'householdCode' => '-', 'notes' => null] + $receipt]);
                });

            (clone $depositRequests)->update(['notes' => null, 'rejection_reason' => null]);

            AuditLog::forTenant($resident->tenant_id)->where('actor_id', $resident->id)
                ->update(['actor_name' => $alias, 'ip_address' => null, 'details' => self::SCRUBBED_DETAILS]);
            $requestIds = $depositRequests->selectRaw('cast(id as varchar)');
            $transactionIds = $resident->transactions()->selectRaw('cast(id as varchar)');
            AuditLog::forTenant($resident->tenant_id)
                ->where(fn (Builder $logs): Builder => $logs
                    ->where(fn (Builder $profileLogs): Builder => $profileLogs->where('target_type', 'profile')->where('target_id', $resident->id))
                    ->orWhere(fn (Builder $requestLogs): Builder => $requestLogs->where('target_type', 'deposit_request')->whereIn('target_id', $requestIds))
                    ->orWhere(fn (Builder $transactionLogs): Builder => $transactionLogs->where('target_type', 'transaction')->whereIn('target_id', $transactionIds->getQuery())))
                ->update(['details' => self::SCRUBBED_DETAILS]);

            $resident->forceFill(Profile::CLEARED_PAYOUT_ACCOUNT + [
                'full_name' => $alias,
                'phone_number' => 'anonim-'.$resident->id,
                'house_number' => '-',
                'pin_hash' => null,
                'password_hash' => null,
                'remember_token' => null,
                'activation_token_hash' => null,
                'activation_expires_at' => null,
                'withdrawal_approval' => null,
                'withdrawal_key_hash' => null,
                'anonymized_at' => now(),
            ])->save();

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => 'ANONYMIZE_RESIDENT',
                'target_type' => 'profile',
                'target_id' => $resident->id,
                'details' => "Data pribadi nasabah dianonimkan atas permintaan. Riwayat transaksi tetap disimpan sebagai {$alias}.",
                'ip_address' => request()->ip(),
            ]);

            return $resident;
        });
    }
}
