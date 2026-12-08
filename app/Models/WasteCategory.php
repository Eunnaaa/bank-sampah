<?php

namespace App\Models;

use Database\Factories\WasteCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WasteCategory extends Model
{
    #[Scope]
    protected function forTenant(Builder $query, string $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }

    /** @use HasFactory<WasteCategoryFactory> */
    use HasFactory, HasUuids;

    protected $table = 'waste_categories';

    protected $fillable = [
        'tenant_id', 'name', 'unit', 'price_per_unit', 'is_active',
        'acceptance_criteria', 'preparation_guide', 'ready_threshold',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'price_per_unit' => 'integer',
        'ready_threshold' => 'decimal:2',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function transactionItems()
    {
        return $this->hasMany(TransactionItem::class, 'category_id');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(OfftakerSaleItem::class, 'category_id');
    }

    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(StockAdjustment::class, 'category_id');
    }

    /**
     * Komoditas yang sudah pernah ditimbang, dijual, diopname, atau dirujuk pengajuan setoran warga tidak boleh dihapus atau diganti satuannya.
     * Pengajuan menyimpan komoditasnya di kolom JSON, jadi rujukannya tidak terlindungi foreign key.
     */
    public function hasHistory(): bool
    {
        return $this->transactionItems()->exists() || $this->saleItems()->exists() || $this->stockAdjustments()->exists()
            || DepositRequest::whereJsonContains('items', [['category_id' => $this->id]])->exists();
    }

    /**
     * Panduan pemilahan singkat untuk warga, atau null jika pengurus belum mengisinya.
     */
    public function sortingGuide(): ?string
    {
        $parts = array_filter([
            $this->acceptance_criteria ? "Diterima: {$this->acceptance_criteria}" : null,
            $this->preparation_guide ? "Cara menyiapkan: {$this->preparation_guide}" : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
