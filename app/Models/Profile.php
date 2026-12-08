<?php

namespace App\Models;

use App\Services\DisbursementService;
use App\Services\PinLockout;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class Profile extends Authenticatable
{
    public const DEMO_PASSWORDS = ['admin123456', 'petugas123456'];

    public const PHONE_PATTERN = '/^0[0-9]{7,15}$/';

    public const PHONE_PATTERN_MESSAGE = 'Nomor WhatsApp harus 8 sampai 16 digit.';

    public const PASSWORD_EDGE_SPACE_PATTERN = '/\A\s|\s\z/';

    public const PASSWORD_EDGE_SPACE_MESSAGE = 'Kata sandi tidak boleh diawali atau diakhiri spasi.';

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->whereNull('deactivated_at')->whereNull('registration_requested_at');
    }

    #[Scope]
    protected function awaitingApproval(Builder $query): Builder
    {
        return $query->whereNull('deactivated_at')->whereNotNull('registration_requested_at');
    }

    #[Scope]
    protected function deactivated(Builder $query): Builder
    {
        return $query->whereNotNull('deactivated_at');
    }

    /** @use HasFactory<ProfileFactory> */
    use HasFactory, HasUuids, Notifiable;

    protected $table = 'profiles';

    protected $fillable = [
        'tenant_id', 'full_name', 'phone_number', 'rt', 'rw',
        'house_number', 'role', 'savings_type', 'balance', 'password_hash', 'pin_hash', 'activation_token_hash', 'activation_expires_at',
    ];

    protected $hidden = [
        'password_hash', 'pin_hash', 'remember_token', 'activation_token_hash', 'activation_expires_at',
        'session_version', 'withdrawal_approval', 'withdrawal_approval_expires_at', 'withdrawal_key_hash',
        'payout_account_number', 'payout_account_holder',
    ];

    protected $casts = [
        'activation_expires_at' => 'datetime',
        'withdrawal_approval' => 'encrypted:array',
        'withdrawal_approval_expires_at' => 'datetime',
        'withdrawal_key_issued_at' => 'datetime',
        'deactivated_at' => 'datetime',
        'registration_requested_at' => 'datetime',
        'anonymized_at' => 'datetime',
        'payout_account_number' => 'encrypted',
        'payout_account_holder' => 'encrypted',
        'payout_account_submitted_at' => 'datetime',
        'payout_account_verified_at' => 'datetime',
    ];

    /**
     * Kolom rekening transfer warga. Diisi warga, lalu diverifikasi petugas secara langsung.
     */
    public const CLEARED_PAYOUT_ACCOUNT = [
        'payout_bank' => null, 'payout_account_number' => null, 'payout_account_holder' => null,
        'payout_account_submitted_at' => null, 'payout_account_verified_at' => null, 'payout_account_verified_by' => null,
    ];

    protected static function booted(): void
    {
        static::saving(function (Profile $profile): void {
            if ($profile->exists && $profile->isDirty(['password_hash', 'pin_hash'])) {
                $profile->session_version = (string) Str::uuid();
                $profile->withdrawal_approval = null;
            }

            if ($profile->exists && $profile->isDirty('withdrawal_key_hash')) {
                $profile->withdrawal_approval = null;
            }

            if ($profile->isDirty('withdrawal_approval')) {
                $profile->withdrawal_approval_expires_at = $profile->withdrawal_approval['expires_at'] ?? null;
            }

            if ($profile->exists && $profile->isDirty('pin_hash')) {
                app(PinLockout::class)->clear($profile);
            }
        });
    }

    public function issueActivationToken(): string
    {
        $token = Str::random(64);
        $this->update([
            'activation_token_hash' => hash('sha256', $token),
            'activation_expires_at' => now()->addDays(2),
        ]);

        return $token;
    }

    public function getSavingsTypeLabelAttribute(): string
    {
        return match ($this->savings_type) {
            'eid' => 'Tabungan Hari Raya',
            'charity' => 'Minat Sedekah Sampah (saldo warga)',
            default => 'Tabungan Reguler',
        };
    }

    public function getAuthPassword()
    {
        return $this->password_hash;
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'resident_id');
    }

    public function officerTransactions()
    {
        return $this->hasMany(Transaction::class, 'officer_id');
    }

    public function officerSales(): HasMany
    {
        return $this->hasMany(OfftakerSale::class, 'officer_id');
    }

    public function getHouseholdCodeAttribute(): string
    {
        return "Blok/No. {$this->house_number} (RT {$this->rt}/RW {$this->rw})";
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isOfficer(): bool
    {
        return in_array($this->role, ['admin', 'officer']);
    }

    public function isDeactivated(): bool
    {
        return $this->deactivated_at !== null;
    }

    public function hasVerifiedPayoutAccount(): bool
    {
        return $this->payout_account_verified_at !== null && $this->payout_account_number !== null;
    }

    public function isPayoutAccountAwaitingVerification(): bool
    {
        return $this->payout_account_submitted_at !== null && $this->payout_account_verified_at === null;
    }

    /**
     * Rekening tersamar untuk tampilan, misalnya "BCA ••••7890 a.n Budi Santoso".
     */
    public function maskedPayoutAccount(): ?string
    {
        return $this->payout_account_number === null ? null
            : "{$this->payout_bank} ".DisbursementService::maskAccountNumber($this->payout_account_number)." a.n {$this->payout_account_holder}";
    }

    /**
     * Tujuan transfer lengkap yang disalin ke pengajuan pencairan agar pengurus dapat mentransfer dana.
     */
    public function payoutDestinationLabel(): string
    {
        return DisbursementService::formatChannelLabel('transfer_bank', $this->payout_bank, $this->payout_account_number, $this->payout_account_holder);
    }

    public function payoutAccountVerifier(): BelongsTo
    {
        return $this->belongsTo(self::class, 'payout_account_verified_by');
    }

    /**
     * Nama pemilik rekening dianggap sesuai jika huruf-hurufnya sama dengan nama warga, atau salah satunya memuat yang lain.
     */
    public function payoutHolderMatchesName(): bool
    {
        $normalize = fn (?string $name): string => preg_replace('/[^a-z]/', '', mb_strtolower((string) $name));
        [$holder, $name] = [$normalize($this->payout_account_holder), $normalize($this->full_name)];

        return $holder !== '' && $name !== '' && (str_contains($holder, $name) || str_contains($name, $holder));
    }

    public function isAwaitingApproval(): bool
    {
        return $this->registration_requested_at !== null;
    }

    public function getTotalWasteWeightKgAttribute(): float
    {
        return (float) TransactionItem::inKilograms()->join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->where('transactions.resident_id', $this->id)
            ->where('transactions.type', 'deposit')
            ->sum('transaction_items.weight');
    }

    public function getTotalCo2SavedKgAttribute(): float
    {
        return round($this->total_waste_weight_kg * 2.9, 1);
    }

    public function getDepositCountAttribute(): int
    {
        return $this->transactions()->activeDeposit()->count();
    }

    public function getWithdrawalCountAttribute(): int
    {
        return $this->transactions()->posted()->where('type', 'withdrawal')->whereNull('reversal_of_id')->count();
    }

    /**
     * @return array<int, array{name: string, unit: string, weight: float, subtotal: int}>
     */
    public function getCategoryBreakdownAttribute(): array
    {
        return TransactionItem::join('transactions', 'transactions.id', '=', 'transaction_items.transaction_id')
            ->leftJoin('waste_categories', 'waste_categories.id', '=', 'transaction_items.category_id')
            ->where('transactions.resident_id', $this->id)
            ->where('transactions.type', 'deposit')
            ->groupBy('waste_categories.name', 'waste_categories.unit')
            ->havingRaw('SUM(transaction_items.weight) > 0')
            ->selectRaw('COALESCE(waste_categories.name, ?) as name, COALESCE(waste_categories.unit, ?) as unit, SUM(transaction_items.weight) as weight, SUM(transaction_items.subtotal) as subtotal', ['Komoditas Lainnya', 'kg'])
            ->get()
            ->map(fn ($r): array => [
                'name' => (string) $r->name,
                'unit' => (string) $r->unit,
                'weight' => (float) $r->weight,
                'subtotal' => (int) $r->subtotal,
            ])
            ->all();
    }

    public static function normalizePhoneNumber(?string $phone): string
    {
        if (! $phone) {
            return '';
        }

        $clean = preg_replace('/\D/', '', $phone);
        if (str_starts_with($clean, '62')) {
            return '0'.substr($clean, 2);
        }
        if (! str_starts_with($clean, '0') && strlen($clean) >= 8) {
            return '0'.$clean;
        }

        return $clean;
    }

    /**
     * @return array<int, string>
     */
    public static function getPhoneVariations(?string $phone): array
    {
        if (! $phone) {
            return [];
        }

        $clean = preg_replace('/\D/', '', $phone);
        if ($clean === '') {
            return [];
        }

        $variations = [$clean];
        if (str_starts_with($clean, '62')) {
            $variations[] = '0'.substr($clean, 2);
            $variations[] = substr($clean, 2);
        } elseif (str_starts_with($clean, '0')) {
            $variations[] = substr($clean, 1);
            $variations[] = '62'.substr($clean, 1);
        } else {
            $variations[] = '0'.$clean;
            $variations[] = '62'.$clean;
        }

        return array_values(array_unique(array_filter($variations)));
    }
}
