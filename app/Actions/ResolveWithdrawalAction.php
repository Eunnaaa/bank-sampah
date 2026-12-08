<?php

namespace App\Actions;

use App\Jobs\SendTransferProofWhatsApp;
use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Notifications\ResidentActivityNotification;
use App\Services\CashBookService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ResolveWithdrawalAction
{
    public function __construct(private CashBookService $cashBook) {}

    public const PROOF_REQUIRED_MESSAGE = 'Unggah bukti transfer sebelum menandai dana sudah ditransfer.';

    /**
     * Selesaikan pencairan yang saldonya sudah ditahan. Pencairan tunai butuh kode ambil warga, pencairan transfer butuh bukti transfer.
     */
    public function execute(Profile $admin, string $transactionId, string $status, ?string $reason = null, ?string $pickupCode = null, ?UploadedFile $proof = null, ?string $reference = null): Transaction
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id && ! $admin->isDeactivated(), 403);
        if (! in_array($status, [Transaction::PAYOUT_PAID, Transaction::PAYOUT_CANCELLED], true)) {
            throw new \InvalidArgumentException('Invalid payout resolution.');
        }
        if ($status === Transaction::PAYOUT_CANCELLED && blank($reason)) {
            throw new \InvalidArgumentException('A cancelled payout needs a reason.');
        }

        $proofPath = $status === Transaction::PAYOUT_PAID ? $proof?->store("bukti-transfer/{$admin->tenant_id}", 'local') : null;

        try {
            $transaction = $this->resolve($admin, $transactionId, $status, $reason, $pickupCode, $proofPath, $reference);
        } catch (\Throwable $exception) {
            if ($proofPath !== null) {
                Storage::disk('local')->delete($proofPath);
            }

            throw $exception;
        }

        if ($proofPath !== null && $transaction->payout_proof_path !== $proofPath) {
            Storage::disk('local')->delete($proofPath);
        }

        return $transaction;
    }

    private function resolve(Profile $admin, string $transactionId, string $status, ?string $reason, ?string $pickupCode, ?string $proofPath, ?string $reference): Transaction
    {
        return DB::transaction(function () use ($admin, $transactionId, $status, $reason, $pickupCode, $proofPath, $reference): Transaction {
            Tenant::query()->lockForUpdate()->findOrFail($admin->tenant_id);
            $transaction = Transaction::forTenant($admin->tenant_id)->where('type', 'withdrawal')->findOrFail($transactionId);
            $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->lockForUpdate()->findOrFail($transaction->resident_id);
            $transaction = $resident->transactions()->lockForUpdate()->findOrFail($transaction->id);

            if ($transaction->payout_status === $status) {
                if ($status === Transaction::PAYOUT_PAID && $transaction->payout_approved_at) {
                    throw ValidationException::withMessages(['payout' => $transaction->isCashPayout()
                        ? 'Uang tunai untuk pencairan ini sudah diserahkan.' : 'Dana pencairan ini sudah ditransfer.']);
                }

                return $transaction;
            }

            if ($transaction->payout_status !== Transaction::PAYOUT_PENDING) {
                throw ValidationException::withMessages(['payout' => 'Pencairan ini sudah selesai diproses.']);
            }

            $paid = $status === Transaction::PAYOUT_PAID;
            $cash = $transaction->isCashPayout();
            if ($paid && ! $cash && $proofPath === null) {
                throw ValidationException::withMessages(['payout_proof' => self::PROOF_REQUIRED_MESSAGE]);
            }

            if ($transaction->payout_approved_at) {
                $approval = $resident->withdrawal_approval;
                $matchesPayout = ($approval['transaction_id'] ?? null) === $transaction->id;
                if ($paid) {
                    if ($cash && (! $matchesPayout || $pickupCode === null
                        || ! hash_equals($approval['code_hash'], hash('sha256', strtoupper($pickupCode)))
                        || ! CarbonImmutable::parse($approval['expires_at'])->isFuture())) {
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

            $maskedDestination = $transaction->maskedPayoutDestination();
            $transaction->update([
                'payout_status' => $status,
                'payout_destination' => null,
                'payout_proof_path' => $paid ? $proofPath : null,
                'payout_reference' => $paid && filled($reference) ? $reference : null,
                'payout_paid_at' => $paid ? now() : null,
                'payout_cancelled_at' => $paid ? null : now(),
                'payout_cancellation_reason' => $paid ? null : $reason,
                'payout_resolved_by' => $admin->id,
                'balance_after' => $resident->balance,
            ]);
            if ($paid) {
                $receipt = $transaction->receiptData();
                $receipt['officerName'] = $admin->full_name;
                if ($maskedDestination !== null) {
                    $receipt['destinationLabel'] = $maskedDestination;
                    $receipt['payoutReference'] = $transaction->payout_reference;
                }
                unset($receipt['whatsappUrl']);
                $transaction->update(['receipt_snapshot' => $receipt]);
                if ($proofPath !== null && ! $cash && filled(config('services.fonnte.token'))) {
                    SendTransferProofWhatsApp::dispatch($transaction->id);
                }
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
                    ? ' sudah '.($transaction->isCashPayout() ? 'diserahkan' : 'ditransfer').' melalui '.$transaction->withdrawalChannelLabel().'.'
                    : ' dikembalikan ke saldo Anda. Alasan: '.$reason),
                route('warga.withdrawals.index'),
            ));

            return $transaction;
        });
    }
}
