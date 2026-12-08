<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Notifications\ResidentActivityNotification;
use App\Services\CashBookService;
use App\Services\PinLockout;
use App\Services\WithdrawalLimitService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashWithdrawalAction
{
    public function __construct(
        private PinLockout $pinLockout,
        private WithdrawalLimitService $limits,
        private CashBookService $cashBook,
    ) {}

    public const UNVERIFIED_ACCOUNT_MESSAGE = 'Rekening transfer Anda belum diverifikasi petugas. Pilih pencairan tunai atau verifikasi rekening terlebih dahulu.';

    /**
     * Ajukan pencairan tunai, atau transfer ke rekening yang sudah diverifikasi petugas.
     */
    public function request(Profile $resident, int $amount, string $pin, string $channel = 'tunai'): void
    {
        $pinError = DB::transaction(function () use ($resident, $amount, $pin, $channel): ?string {
            $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($resident->id);
            if (! $this->pinLockout->verify($resident, $pin)) {
                return $this->pinLockout->lockMessage($resident) ?? 'PIN saat ini tidak sesuai.';
            }

            if ($resident->transactions()->activePayout()->exists()) {
                throw ValidationException::withMessages(['payout' => 'Anda masih memiliki pencairan yang sedang diproses.']);
            }

            $transfer = $channel === 'transfer_bank';
            if ($transfer && ! $resident->hasVerifiedPayoutAccount()) {
                throw ValidationException::withMessages(['channel' => self::UNVERIFIED_ACCOUNT_MESSAGE]);
            }

            $this->validateAmount(Tenant::findOrFail($resident->tenant_id), $resident, $amount, $channel);
            $payout = $resident->transactions()->create([
                'type' => 'withdrawal',
                'total_amount' => $amount,
                'resident_approved_at' => now(),
                'payout_status' => Transaction::PAYOUT_REQUESTED,
                'payout_channel' => $transfer ? 'transfer_bank' : 'tunai',
                'payout_destination' => $transfer ? $resident->payoutDestinationLabel() : null,
            ]);
            $resident->forceFill(['withdrawal_approval' => null])->save();
            $transfer
                ? $this->audit($resident, $payout, 'REQUEST_TRANSFER_WITHDRAWAL', "Warga mengajukan pencairan transfer ke {$resident->maskedPayoutAccount()}.")
                : $this->audit($resident, $payout, 'REQUEST_CASH_WITHDRAWAL', 'Warga mengajukan pencairan tunai.');

            return null;
        });

        if ($pinError !== null) {
            throw ValidationException::withMessages(['current_pin' => $pinError]);
        }
    }

    public function decide(Profile $admin, string $id, ?string $rejectionReason): Transaction
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id && ! $admin->isDeactivated(), 403);

        return DB::transaction(function () use ($admin, $id, $rejectionReason): Transaction {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($admin->tenant_id);
            $payout = Transaction::forTenant($tenant->id)->where('type', 'withdrawal')->findOrFail($id);
            $resident = Profile::forTenant($tenant->id)->where('role', 'resident')->lockForUpdate()->findOrFail($payout->resident_id);
            $payout = $resident->transactions()->lockForUpdate()->findOrFail($id);

            if ($payout->payout_status !== Transaction::PAYOUT_REQUESTED) {
                throw ValidationException::withMessages(['payout' => 'Pengajuan ini sudah diproses.']);
            }

            $kind = $payout->isCashPayout() ? 'CASH' : 'TRANSFER';
            if ($rejectionReason !== null) {
                $payout->update([
                    'payout_status' => Transaction::PAYOUT_REJECTED,
                    'payout_cancellation_reason' => $rejectionReason,
                    'payout_resolved_by' => $admin->id,
                    'payout_destination' => null,
                ]);
                $this->audit($admin, $payout, "REJECT_{$kind}_WITHDRAWAL", $rejectionReason);
                $resident->notify(new ResidentActivityNotification('Pengajuan pencairan ditolak', $rejectionReason, route('warga.withdrawals.index')));

                return $payout;
            }

            if ($resident->isDeactivated() || $resident->isAwaitingApproval()) {
                throw ValidationException::withMessages(['payout' => 'Akun warga tidak aktif.']);
            }
            $this->validateAmount($tenant, $resident, $payout->total_amount, $payout->withdrawalChannel());
            if ($payout->total_amount > $this->cashBook->summary($tenant->id)['available']) {
                throw ValidationException::withMessages(['payout' => 'Kas tunai tersedia belum cukup. Pengajuan tetap menunggu persetujuan.']);
            }

            $resident->decrement('balance', $payout->total_amount);
            $payout->update([
                'officer_id' => $admin->id,
                'payout_approved_at' => now(),
                'payout_status' => Transaction::PAYOUT_PENDING,
                'balance_after' => $resident->balance,
            ]);
            if ($kind === 'CASH') {
                $this->audit($admin, $payout, 'APPROVE_CASH_WITHDRAWAL', 'Pengurus menyetujui pengajuan tunai dan menahan saldo.');
                $resident->notify(new ResidentActivityNotification('Pencairan siap diambil', 'Ambil uang tunai di Pos RT pada jam layanan.', route('warga.withdrawals.index')));
            } else {
                $this->audit($admin, $payout, 'APPROVE_TRANSFER_WITHDRAWAL', 'Pengurus menyetujui pengajuan transfer dan menahan saldo.');
                $resident->notify(new ResidentActivityNotification('Pencairan transfer disetujui',
                    "Pengurus akan mentransfer dana ke {$payout->maskedPayoutDestination()}. Bukti transfer muncul di riwayat pencairan.", route('warga.withdrawals.index')));
            }

            return $payout;
        });
    }

    private function validateAmount(Tenant $tenant, Profile $resident, int $amount, string $channel): void
    {
        if ($amount <= 0 || $amount > $resident->balance) {
            throw ValidationException::withMessages(['amount' => 'Nominal harus lebih dari Rp 0 dan tidak melebihi saldo Anda.']);
        }

        if ($message = $this->limits->violation($tenant, $resident, $amount, $channel)) {
            throw ValidationException::withMessages(['amount' => $message]);
        }
    }

    private function audit(Profile $actor, Transaction $payout, string $action, string $details): void
    {
        AuditLog::create([
            'actor_id' => $actor->id,
            'tenant_id' => $actor->tenant_id,
            'actor_name' => $actor->full_name,
            'action' => $action,
            'target_type' => 'transaction',
            'target_id' => $payout->id,
            'details' => $details.' Rp '.number_format($payout->total_amount, 0, ',', '.'),
            'ip_address' => request()->ip(),
        ]);
    }
}
