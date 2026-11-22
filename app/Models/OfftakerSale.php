<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

class OfftakerSale extends Model
{
    use HasUuids;

    protected $table = 'offtaker_sales';

    protected $fillable = [
        'tenant_id',
        'officer_id',
        'buyer_name',
        'sale_date',
        'total_weight',
        'total_revenue',
        'total_cost',
        'gross_profit',
        'notes',
        'request_id',
        'request_hash',
        'reversal_of_id',
        'inventory_sequence',
    ];

    protected $hidden = ['request_hash'];

    protected $casts = [
        'sale_date' => 'date',
        'total_weight' => 'decimal:2',
        'total_revenue' => 'integer',
        'total_cost' => 'integer',
        'gross_profit' => 'integer',
        'inventory_sequence' => 'integer',
    ];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    #[Scope]
    protected function activeSale(Builder $query): Builder
    {
        return $query->whereNull('reversal_of_id')->doesntHave('reversal');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public static function replayRequest(string $tenantId, string $requestId, string $requestHash): ?self
    {
        $sale = static::query()->forTenant($tenantId)->where('request_id', $requestId)->first();
        if ($sale && ! hash_equals($sale->request_hash, $requestHash)) {
            throw ValidationException::withMessages(['request_id' => 'Identitas penjualan sudah digunakan untuk permintaan berbeda. Buka formulir baru.']);
        }

        return $sale;
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'officer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OfftakerSaleItem::class, 'offtaker_sale_id');
    }
}
