<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pemasukan atau pengeluaran kas RT yang dicatat manual oleh pengurus.
 */
class CashEntry extends Model
{
    use HasUuids;

    public const INCOME = 'income';

    public const EXPENSE = 'expense';

    public const INCOME_CATEGORIES = [
        'modal' => 'Modal awal / setoran pengurus',
        'donasi' => 'Donasi atau hibah',
        'lainnya_masuk' => 'Pemasukan lainnya',
    ];

    public const EXPENSE_CATEGORIES = [
        'angkut' => 'Biaya angkut',
        'karung_alat' => 'Karung dan alat',
        'honor' => 'Honor petugas',
        'lainnya_keluar' => 'Pengeluaran lainnya',
    ];

    protected $fillable = ['tenant_id', 'recorded_by', 'direction', 'category', 'amount', 'entry_date', 'notes'];

    protected $casts = [
        'amount' => 'integer',
        'entry_date' => 'date',
    ];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function categoryLabel(): string
    {
        return (self::INCOME_CATEGORIES + self::EXPENSE_CATEGORIES)[$this->category] ?? $this->category;
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'recorded_by');
    }
}
