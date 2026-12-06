<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Notifications\ResidentActivityNotification;
use App\Services\CashBookService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResolveWithdrawalAction
{
    public function __construct(private CashBookService $cashBook) {}

    public function execute(Profile $admin, string $transactionId, string $status, ?string $reason = null, ?string $pickupCode = null): Transaction
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id && ! $admin->isDeactivated(), 403);
        if (! in_array($status, [Transaction::PAYOUT_PAID, Transaction::PAYOUT_CANCELLED], true)) {
            throw new \InvalidArgumentException('Invalid payout resolution.');
        }
        if ($status === Transaction::PAYOUT_CANCELLED && blank($reason)) {
            throw new \InvalidArgumentException('A cancelled payout needs a reason.');
        }

        return DB::transaction(function () use ($admin, $transactionId, $status, $reason, $pickupCode): Transaction {
            Tenant::query()->lockForUpdate()->findOrFail($admin->tenant_id);
            $transaction = Transaction::forTenant($admin->tenant_id)->where('type', 'withdrawal')->findOrFail($transactionId);
            $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->lockForUpdate()->findOrFail($transaction->resident_id);
            $transaction = $resident->transactions()->lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->payout_status === $status) {
                if ($status === Transaction::PAYOUT_PAID && $transaction->payout_approved_at) {
                    throw ValidationException::withMessages(['payout' => 'Uang tunai untuk pencairan ini sudah diserahkan.']);
                }

                return $transaction;
            }

            if ($transaction->payout_status !== Transaction::PAYOUT_PENDING) {
                throw ValidationException::withMessages(['payout' => 'Pencairan ini sudah selesai diproses.']);
            }

            $paid = $status === Transaction::PAYOUT_PAID;
            if ($transaction->payout_approved_at) {
                $approval = $resident->withdrawal_approval;
                $matchesPayout = ($approval['transaction_id'] ?? null) === $transaction->id;
                if ($paid) {
                    if (! $matchesPayout || $pickupCode === null
                        || ! hash_equals($approval['code_hash'], hash('sha256', strtoupper($pickupCode)))
                        || ! CarbonImmutable::parse($approval['expires_at'])->isFuture()) {
                        throw ValidationException::withMessages(['authorization_code' => 'Kode ambil tidak sesuai atau sudah kedaluwarsa.']);
                    }
                    if ($transaction->total_amount > $this->cashBook->summary($admin->tenant_id)['cash']) {
                        throw ValidationException::withMessages(['payout' => 'Kas tunai saat ini belum cukup untuk menyerahkan dana.']);
                    }
                } elseif (! array_key_exists($reason, Transaction::PAYOUT_REASONS)) {
                    throw ValidationException::withMessages(['reason' => 'Pilih alasan pembatalan.']);
                }
                if ($matchesPayout) {
                    $resident->forceFill(['withdrawal_approval' => null])->save();
                }
            }

            $reason = $reason === null ? null : (Transaction::PAYOUT_REASONS[$reason] ?? $reason);
            if (! $paid) {
                $resident->increment('balance', $transaction->total_amount);
            }

            $transaction->update([
                'payout_status' => $status,
                'payout_destination' => null,
                'payout_paid_at' => $paid ? now() : null,
                'payout_cancelled_at' => $paid ? null : now(),
                'payout_cancellation_reason' => $paid ? null : $reason,
                'payout_resolved_by' => $admin->id,
                'balance_after' => $resident->balance,
            ]);
            if ($paid) {
                $receipt = $transaction->receiptData();
                $receipt['officerName'] = $admin->full_name;
                unset($receipt['whatsappUrl']);
                $transaction->update(['receipt_snapshot' => $receipt]);
            }

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => $paid ? 'CONFIRM_WITHDRAWAL' : 'CANCEL_WITHDRAWAL',
                'target_type' => 'transaction',
                'target_id' => $transaction->id,
                'details' => ($paid ? 'Dana disalurkan' : 'Pencairan dibatalkan dan saldo dikembalikan')
                    .' · Rp '.number_format($transaction->total_amount, 0, ',', '.').' · '.$transaction->withdrawalChannelLabel()
                    .($paid ? '' : ' · Alasan: '.$reason),
                'ip_address' => request()->ip(),
            ]);

            $resident->notify(new ResidentActivityNotification(
                $paid ? 'Pencairan disalurkan' : 'Pencairan dibatalkan',
                'Rp '.number_format($transaction->total_amount, 0, ',', '.').($paid
                    ? ' sudah diserahkan melalui '.$transaction->withdrawalChannelLabel().'.'
                    : ' dikembalikan ke saldo Anda. Alasan: '.$reason),
                route('warga.withdrawals.index'),
            ));

            return $transaction;
        });
    }
}
