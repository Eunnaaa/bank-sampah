<?php

namespace App\Models;

use App\Services\DisbursementService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Transaction extends Model
{
    public const PAYOUT_REQUESTED = 'requested';

    public const PAYOUT_REJECTED = 'rejected';

    public const PAYOUT_PENDING = 'pending';

    public const PAYOUT_PAID = 'paid';

    public const PAYOUT_CANCELLED = 'cancelled';

    public const PAYOUT_REASONS = [
        'cash_unavailable' => 'Kas tunai belum cukup',
        'resident_request' => 'Dibatalkan atas permintaan warga',
        'not_collected' => 'Dana tidak diambil',
        'transfer_failed' => 'Transfer ke rekening warga gagal',
    ];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->whereHas('resident', fn (Builder $resident): Builder => $resident->where('tenant_id', $tenantId));
    }

    use HasUuids;

    protected $table = 'transactions';

    protected $fillable = [
        'resident_id', 'officer_id', 'type', 'total_amount', 'notes',
        'request_id', 'request_hash', 'balance_after', 'receipt_snapshot', 'reversal_of_id',
        'resident_approved_at', 'payout_status', 'payout_channel', 'payout_destination', 'payout_paid_at',
        'payout_resolved_by', 'payout_cancelled_at', 'payout_cancellation_reason', 'payout_approved_at',
        'payout_proof_path', 'payout_reference', 'payout_whatsapp_sent_at', 'payout_whatsapp_error',
    ];

    protected $hidden = ['request_hash', 'payout_destination', 'receipt_snapshot', 'payout_proof_path'];

    protected $casts = [
        'total_amount' => 'integer',
        'balance_after' => 'integer',
        'receipt_snapshot' => 'array',
        'resident_approved_at' => 'datetime',
        'payout_paid_at' => 'datetime',
        'payout_cancelled_at' => 'datetime',
        'payout_approved_at' => 'datetime',
        'payout_whatsapp_sent_at' => 'datetime',
        'payout_destination' => 'encrypted',
    ];

    #[Scope]
    protected function posted(Builder $query): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query->whereNull('payout_status')
            ->orWhere('payout_status', self::PAYOUT_PAID));
    }

    #[Scope]
    protected function pendingPayout(Builder $query): Builder
    {
        return $query->where('payout_status', self::PAYOUT_PENDING);
    }

    #[Scope]
    protected function activePayout(Builder $query): Builder
    {
        return $query->whereIn('payout_status', [self::PAYOUT_REQUESTED, self::PAYOUT_PENDING]);
    }

    #[Scope]
    protected function activeDeposit(Builder $query): Builder
    {
        return $query->where('type', 'deposit')->whereNull('reversal_of_id')->doesntHave('reversal');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function isDepositCredit(): bool
    {
        return $this->type === 'deposit' && $this->reversal_of_id === null;
    }

    /**
     * Setoran dan koreksi pencairan menambah saldo warga; pencairan dan koreksi setoran menguranginya.
     */
    public function increasesBalance(): bool
    {
        return $this->reversal_of_id === null ? $this->type === 'deposit' : $this->type === 'withdrawal';
    }

    public function reversalLabel(): string
    {
        return $this->type === 'deposit' ? 'Koreksi Setoran' : 'Koreksi Pencairan';
    }

    #[Scope]
    protected function orderByPostedAt(Builder $query, string $direction = 'desc'): Builder
    {
        return $direction === 'asc'
            ? $query->orderByRaw('coalesce(payout_paid_at, created_at) asc')->orderBy('id')
            : $query->orderByRaw('coalesce(payout_paid_at, created_at) desc')->orderByDesc('id');
    }

    protected function postedAt(): Attribute
    {
        return Attribute::get(fn () => $this->payout_paid_at ?? $this->created_at);
    }

    protected function notes(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => $this->type === 'withdrawal'
            && $this->payout_status === null
            && str_starts_with($value ?? '', 'Pencairan saldo tabungan sampah (')
                ? 'Pencairan saldo tabungan sampah'
                : $value);
    }

    public function payoutStatusLabel(): string
    {
        if ($this->reversal_of_id !== null) {
            return 'Koreksi Pencairan';
        }

        return match ($this->payout_status) {
            self::PAYOUT_REQUESTED => 'Menunggu Persetujuan',
            self::PAYOUT_PENDING => $this->payout_approved_at ? 'Siap Diambil di Pos RT' : 'Menunggu Penyaluran',
            self::PAYOUT_REJECTED => 'Ditolak',
            self::PAYOUT_CANCELLED => 'Dibatalkan',
            self::PAYOUT_PAID => $this->payout_approved_at ? 'Sudah Diserahkan' : 'Disalurkan',
            default => 'Disalurkan',
        };
    }

    /**
     * Lama pencairan menunggu sejak saldo ditahan sampai diselesaikan, atau sampai sekarang jika masih menunggu.
     * Pencairan lama yang tidak menyimpan waktu penyelesaian menghasilkan null.
     */
    public function payoutWaitingTime(): ?string
    {
        $end = match ($this->payout_status) {
            self::PAYOUT_PENDING => now(),
            self::PAYOUT_PAID => $this->payout_paid_at,
            self::PAYOUT_CANCELLED => $this->payout_cancelled_at,
            default => null,
        };

        return $end ? ($this->payout_approved_at ?? $this->created_at)->diffForHumans($end, CarbonInterface::DIFF_ABSOLUTE, parts: 2) : null;
    }

    public function withdrawalChannel(): string
    {
        return $this->payout_channel ?? $this->receipt_snapshot['channel'] ?? 'tunai';
    }

    public function withdrawalChannelLabel(): string
    {
        return DisbursementService::CHANNELS[$this->withdrawalChannel()] ?? DisbursementService::CHANNELS['tunai'];
    }

    public function isCashPayout(): bool
    {
        return $this->withdrawalChannel() === 'tunai';
    }

    /**
     * Rekening tujuan tersamar. Tujuan lengkap dihapus setelah pencairan selesai, jadi struk menyimpan versi tersamarnya.
     */
    public function maskedPayoutDestination(): ?string
    {
        $destination = $this->receipt_snapshot['destinationLabel'] ?? $this->payout_destination;

        return $destination === null ? null : DisbursementService::maskAccountNumber($destination);
    }

    #[Scope]
    protected function inPeriod(Builder $query, string $period): Builder
    {
        $now = CarbonImmutable::now(config('app.business_timezone'));
        $start = match ($period) {
            'today' => $now->startOfDay(),
            'month' => $now->startOfMonth(),
            '3months' => $now->subMonthsNoOverflow(3)->startOfDay(),
            'year' => $now->startOfYear(),
            default => null,
        };

        return $start ? $query->whereRaw('coalesce(payout_paid_at, created_at) >= ?', [$start->utc()]) : $query;
    }

    #[Scope]
    protected function onLocalDay(Builder $query, CarbonInterface $day): Builder
    {
        $start = CarbonImmutable::instance($day)->setTimezone(config('app.business_timezone'))->startOfDay();
        $column = $query->getModel()->qualifyColumn('created_at');

        return $query->where($column, '>=', $start->utc())->where($column, '<', $start->addDay()->utc());
    }

    public static function replayRequest(?string $requestId, string $requestHash, string $tenantId): ?self
    {
        if ($requestId === null) {
            return null;
        }

        $transaction = static::where('request_id', $requestId)->first();
        if ($transaction && (! hash_equals($transaction->request_hash, $requestHash) || $transaction->resident?->tenant_id !== $tenantId)) {
            throw new \InvalidArgumentException('Identitas transaksi sudah digunakan untuk permintaan berbeda. Muat ulang formulir.');
        }

        return $transaction;
    }

    /** @return array<string, mixed> */
    public function receiptData(): array
    {
        if ($this->payout_status !== null && $this->payout_status !== self::PAYOUT_PAID) {
            throw new \LogicException('Only posted transactions have receipts.');
        }

        $data = $this->receipt_snapshot ?? $this->buildReceiptData();

        if ($this->reversal_of_id !== null) {
            $data['reversalOfId'] = $this->reversal_of_id;
        }

        if ($this->type === 'withdrawal') {
            $data['channel'] = $this->withdrawalChannel();
            $data['channelLabel'] = $this->withdrawalChannelLabel();
            $data['notes'] = $this->notes;
            unset($data['whatsappUrl']);
        }

        if (! isset($data['whatsappUrl']) && ! empty($data['residentPhone'])) {
            $data['whatsappUrl'] = DisbursementService::generateWhatsAppUrl((string) $data['residentPhone'], $data);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function buildReceiptData(): array
    {
        $this->loadMissing(['resident', 'officer', 'items.category']);

        return [
            'id' => $this->id, 'type' => $this->type,
            'residentName' => $this->resident?->full_name ?? '-',
            'residentPhone' => $this->resident?->anonymized_at ? '' : ($this->resident?->phone_number ?? ''),
            'householdCode' => $this->resident?->anonymized_at ? '-' : ($this->resident?->household_code ?? '-'),
            'officerName' => $this->officer?->full_name ?? 'Petugas RT',
            'items' => $this->items->map(fn (TransactionItem $item): array => [
                'name' => $item->category?->name ?? 'Komoditas',
                'weight' => (float) $item->weight, 'unit' => $item->category?->unit ?? 'kg',
                'price' => (int) $item->price_per_unit_at_transaction, 'subtotal' => (int) $item->subtotal,
            ])->all(),
            'totalAmount' => $this->total_amount, 'newBalance' => $this->balance_after,
            'notes' => $this->notes,
            'residentApprovedAt' => $this->resident_approved_at?->toIso8601String(),
            'date' => $this->posted_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i'),
        ];
    }

    public function resident()
    {
        return $this->belongsTo(Profile::class, 'resident_id');
    }

    public function officer()
    {
        return $this->belongsTo(Profile::class, 'officer_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'payout_resolved_by');
    }

    public function items()
    {
        return $this->hasMany(TransactionItem::class, 'transaction_id');
    }
}
