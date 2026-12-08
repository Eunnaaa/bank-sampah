<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Notifications\ResidentActivityNotification;
use App\Services\PinLockout;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rekening transfer warga. Warga mengisi rekening dengan PIN, lalu petugas memverifikasinya secara langsung
 * agar orang yang hanya mengetahui PIN tidak dapat mengalihkan pencairan ke rekening lain.
 */
class PayoutAccountAction
{
    public const SELF_REGISTERED_MESSAGE = 'Petugas yang mendaftarkan warga ini tidak boleh memverifikasi rekeningnya. Minta petugas lain untuk memverifikasi.';

    public function __construct(private PinLockout $pinLockout) {}

    /**
     * @param  array{payout_bank: string, payout_account_number: string, payout_account_holder: string}  $account
     */
    public function submit(Profile $resident, array $account, string $pin): Profile
    {
        $pinError = null;
        $resident = DB::transaction(function () use ($resident, $account, $pin, &$pinError): Profile {
            $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($resident->id);
            if (! $this->pinLockout->verify($resident, $pin)) {
                $pinError = $this->pinLockout->lockMessage($resident) ?? 'PIN saat ini tidak sesuai.';

                return $resident;
            }

            $resident->forceFill(Profile::CLEARED_PAYOUT_ACCOUNT)->forceFill($account + ['payout_account_submitted_at' => now()])->save();
            $this->audit($resident, $resident, 'RESIDENT_SUBMIT_PAYOUT_ACCOUNT', "Warga mengajukan rekening transfer {$resident->maskedPayoutAccount()} untuk diverifikasi petugas.");

            return $resident;
        });

        if ($pinError !== null) {
            throw ValidationException::withMessages(['current_pin' => $pinError])->errorBag('payoutAccount');
        }

        return $resident;
    }

    public function verify(Profile $officer, string $residentId): Profile
    {
        abort_unless($officer->role === 'officer' && $officer->tenant_id && ! $officer->isDeactivated(), 403);

        return DB::transaction(function () use ($officer, $residentId): Profile {
            $resident = $this->awaitingVerification($officer, $residentId);
            if ($resident->registered_by === $officer->id) {
                throw ValidationException::withMessages(['identity_verified' => self::SELF_REGISTERED_MESSAGE]);
            }
            $resident->forceFill(['payout_account_verified_at' => now(), 'payout_account_verified_by' => $officer->id])->save();

            $this->audit($officer, $resident, 'VERIFY_PAYOUT_ACCOUNT', "Petugas memverifikasi rekening transfer {$resident->maskedPayoutAccount()} setelah memeriksa identitas warga.");
            $resident->notify(new ResidentActivityNotification('Rekening transfer terverifikasi',
                "Pencairan transfer kini dapat dikirim ke {$resident->maskedPayoutAccount()}.", route('warga.withdrawals.index')));

            return $resident;
        });
    }

    public function reject(Profile $officer, string $residentId): Profile
    {
        abort_unless($officer->role === 'officer' && $officer->tenant_id && ! $officer->isDeactivated(), 403);

        return DB::transaction(function () use ($officer, $residentId): Profile {
            $resident = $this->awaitingVerification($officer, $residentId);
            $masked = $resident->maskedPayoutAccount();
            $resident->forceFill(Profile::CLEARED_PAYOUT_ACCOUNT)->save();

            $this->audit($officer, $resident, 'REJECT_PAYOUT_ACCOUNT', "Petugas menolak rekening transfer {$masked} karena tidak sesuai dengan identitas warga.");
            $resident->notify(new ResidentActivityNotification('Rekening transfer belum terverifikasi',
                'Petugas tidak dapat memverifikasi rekening Anda. Periksa nama pemilik dan nomor rekening, lalu ajukan kembali.', route('warga.withdrawals.index')));

            return $resident;
        });
    }

    private function awaitingVerification(Profile $officer, string $residentId): Profile
    {
        return Profile::forTenant($officer->tenant_id)->where('role', 'resident')->active()
            ->whereNotNull('payout_account_submitted_at')->whereNull('payout_account_verified_at')
            ->lockForUpdate()->findOrFail($residentId);
    }

    private function audit(Profile $actor, Profile $resident, string $action, string $details): void
    {
        AuditLog::create([
            'actor_id' => $actor->id,
            'tenant_id' => $resident->tenant_id,
            'actor_name' => $actor->full_name,
            'action' => $action,
            'target_type' => 'profile',
            'target_id' => $resident->id,
            'details' => $details,
            'ip_address' => request()->ip(),
        ]);
    }
}
