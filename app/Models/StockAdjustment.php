<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hasil stok opname. Berat negatif berarti susut atau hilang, positif berarti kelebihan stok fisik.
 */
class StockAdjustment extends Model
{
    use HasUuids;

    protected $fillable = [
        'tenant_id', 'category_id', 'officer_id', 'system_weight', 'counted_weight', 'weight', 'cost_value', 'reason', 'inventory_allocations',
    ];

    protected $hidden = ['inventory_allocations'];

    protected $casts = [
        'system_weight' => 'decimal:2',
        'counted_weight' => 'decimal:2',
        'weight' => 'decimal:2',
        'cost_value' => 'integer',
        'inventory_allocations' => 'array',
    ];

    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'category_id');
    }

    public function officer(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'officer_id');
    }
}
