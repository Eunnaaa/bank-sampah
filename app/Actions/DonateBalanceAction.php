<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Transaction;
use App\Services\PinLockout;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DonateBalanceAction
{
    public function __construct(private PinLockout $pinLockout) {}

    /**
     * Pindahkan saldo warga bertabungan sedekah ke dana bebas RT. Uang fisik tetap di kas.
     */
    public function execute(Profile $resident, int $amount, string $pin): Transaction
    {
        abort_unless($resident->savings_type === 'charity', 403);

        $pinError = null;
        $donation = DB::transaction(function () use ($resident, $amount, $pin, &$pinError): ?Transaction {
            $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($resident->id);
            if (! $this->pinLockout->verify($resident, $pin)) {
                $pinError = $this->pinLockout->lockMessage($resident) ?? 'PIN yang Anda masukkan salah.';

                return null;
            }
            if ($amount > $resident->balance) {
                throw ValidationException::withMessages(['amount' => 'Saldo tidak mencukupi.'])->errorBag('donation');
            }

            $resident->decrement('balance', $amount);
            $donation = $resident->transactions()->create([
                'type' => 'withdrawal', 'total_amount' => $amount, 'balance_after' => $resident->balance,
                'notes' => 'Sedekah sampah ke kas RT', 'resident_approved_at' => now(),
                'payout_status' => Transaction::PAYOUT_PAID, 'payout_channel' => 'sedekah', 'payout_paid_at' => now(),
            ]);
            $donation->setRelation('resident', $resident)->setRelation('items', collect());
            $donation->update(['receipt_snapshot' => $donation->receiptData()]);

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_DONATE_BALANCE',
                'target_type' => 'transaction',
                'target_id' => $donation->id,
                'details' => 'Nasabah menyedekahkan saldo Rp '.number_format($amount, 0, ',', '.').' ke kas RT.',
                'ip_address' => request()->ip(),
            ]);

            return $donation;
        });

        if ($donation === null) {
            throw ValidationException::withMessages(['current_pin' => $pinError])->errorBag('donation');
        }

        return $donation;
    }
}
