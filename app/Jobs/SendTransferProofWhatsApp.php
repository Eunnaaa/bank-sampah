<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Models\Transaction;
use App\Services\DisbursementService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Kirim bukti transfer pencairan ke WhatsApp warga lewat Fonnte.
 * Pengiriman tidak diulang otomatis karena Fonnte tidak punya kunci idempoten. Pengurus bisa mengirim ulang dari panel.
 */
class SendTransferProofWhatsApp implements ShouldQueueAfterCommit
{
    use Queueable;

    public const UNREACHABLE_MESSAGE = 'Fonnte tidak dapat dihubungi. Coba kirim ulang.';

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $transactionId) {}

    public function handle(): void
    {
        $transaction = Transaction::with('resident:id,phone_number,anonymized_at')->where('type', 'withdrawal')
            ->where('payout_status', Transaction::PAYOUT_PAID)->find($this->transactionId);
        $token = config('services.fonnte.token');
        if (! $transaction || $transaction->isCashPayout() || $transaction->payout_proof_path === null
            || $transaction->payout_whatsapp_sent_at !== null || blank($token)) {
            return;
        }

        $phone = $transaction->resident?->anonymized_at === null ? $transaction->resident?->phone_number : null;
        $disk = Storage::disk('local');
        if (blank($phone)) {
            $this->recordFailure($transaction, 'Nomor WhatsApp warga tidak tersedia.');

            return;
        }
        if (! $disk->exists($transaction->payout_proof_path)) {
            $this->recordFailure($transaction, 'Berkas bukti transfer tidak ditemukan.');

            return;
        }

        $filename = 'bukti-transfer-'.Str::lower(substr($transaction->id, 0, 8)).'.'.pathinfo($transaction->payout_proof_path, PATHINFO_EXTENSION);
        try {
            $response = Http::connectTimeout(10)->timeout(30)
                ->withHeaders(['Authorization' => $token])
                ->attach('file', $disk->get($transaction->payout_proof_path), $filename)
                ->post(config('services.fonnte.url'), [
                    'target' => Profile::normalizePhoneNumber($phone),
                    'message' => DisbursementService::generateWhatsAppMessage($transaction->receiptData()),
                    'filename' => $filename,
                    'countryCode' => '62',
                ]);
        } catch (ConnectionException) {
            $this->recordFailure($transaction, self::UNREACHABLE_MESSAGE);

            return;
        }

        $body = $response->json() ?? [];
        if ($response->successful() && (($body['status'] ?? $body['Status'] ?? false) === true)) {
            $transaction->update(['payout_whatsapp_sent_at' => now(), 'payout_whatsapp_error' => null]);

            return;
        }

        $this->recordFailure($transaction, 'Fonnte menolak pengiriman: '.($body['reason'] ?? 'HTTP '.$response->status()).'.');
    }

    public function failed(?Throwable $exception): void
    {
        $transaction = Transaction::find($this->transactionId);
        if ($transaction) {
            $this->recordFailure($transaction, self::UNREACHABLE_MESSAGE);
        }
    }

    private function recordFailure(Transaction $transaction, string $reason): void
    {
        $transaction->update(['payout_whatsapp_error' => Str::limit($reason, 250)]);
    }
}
