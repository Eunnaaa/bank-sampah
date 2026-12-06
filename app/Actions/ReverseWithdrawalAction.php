<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Notifications\ResidentActivityNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ReverseWithdrawalAction
{
    /**
     * Batalkan pencairan yang terlanjur dikonfirmasi dengan transaksi pembalik. Pencairan asal tetap tersimpan.
     */
    public function execute(Profile $admin, string $id, string $reason, string $adminPassword): Transaction
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id, 403);

        return DB::transaction(function () use ($admin, $id, $reason, $adminPassword): Transaction {
            Tenant::query()->lockForUpdate()->findOrFail($admin->tenant_id);
            $original = Transaction::forTenant($admin->tenant_id)->where('type', 'withdrawal')->whereNull('reversal_of_id')
                ->where('payout_status', Transaction::PAYOUT_PAID)->where('payout_channel', '!=', 'sedekah')->findOrFail($id);
            $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->lockForUpdate()->findOrFail($original->resident_id);

            if ($reversal = $original->reversal()->first()) {
                return $reversal;
            }

            if (! Hash::check($adminPassword, (string) $admin->password_hash)) {
                throw ValidationException::withMessages(['admin_password' => 'Kata sandi pengurus tidak sesuai.']);
            }

            $resident->increment('balance', $original->total_amount);
            $reversal = $resident->transactions()->create([
                'officer_id' => $admin->id,
                'type' => 'withdrawal',
                'total_amount' => -$original->total_amount,
                'balance_after' => $resident->balance,
                'reversal_of_id' => $original->id,
                'payout_channel' => $original->payout_channel,
                'notes' => $reason,
            ]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => 'REVERSE_WITHDRAWAL',
                'target_type' => 'transaction',
                'target_id' => $reversal->id,
                'details' => "Koreksi pencairan {$original->id} Rp ".number_format($original->total_amount, 0, ',', '.').". Alasan: {$reason}",
                'ip_address' => request()->ip(),
            ]);

            $resident->notify(new ResidentActivityNotification('Pencairan dikoreksi',
                'Rp '.number_format($original->total_amount, 0, ',', '.')." dikembalikan ke saldo Anda. Alasan: {$reason}", route('warga.withdrawals.index')));

            return $reversal;
        });
    }
}
