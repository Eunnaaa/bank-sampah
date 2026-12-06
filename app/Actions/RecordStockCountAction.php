<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\StockAdjustment;
use App\Models\WasteCategory;
use App\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecordStockCountAction
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * Catat hasil hitung fisik gudang. Susut dibebankan dengan modal FIFO, kelebihan stok masuk tanpa modal.
     */
    public function execute(Profile $admin, string $categoryId, int $countedHundredths, string $reason): StockAdjustment
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id, 403);

        return DB::transaction(function () use ($admin, $categoryId, $countedHundredths, $reason): StockAdjustment {
            $category = WasteCategory::forTenant($admin->tenant_id)->lockForUpdate()->findOrFail($categoryId);
            $systemHundredths = $this->inventory->stockHundredths($category);
            $difference = $countedHundredths - $systemHundredths;

            if ($difference === 0) {
                throw ValidationException::withMessages(['counted_weight' => 'Stok fisik sama dengan stok sistem. Tidak ada selisih yang perlu dicatat.']);
            }

            $allocation = $difference < 0
                ? $this->inventory->saleCosts($category, [-$difference], CarbonImmutable::now(config('app.business_timezone')))[0]
                : null;
            $cost = $allocation['cost'] ?? 0;

            $adjustment = StockAdjustment::create([
                'tenant_id' => $admin->tenant_id,
                'category_id' => $category->id,
                'officer_id' => $admin->id,
                'system_weight' => $systemHundredths / 100,
                'counted_weight' => $countedHundredths / 100,
                'weight' => $difference / 100,
                'cost_value' => $cost,
                'inventory_allocations' => $allocation['ranges'] ?? null,
                'reason' => $reason,
            ]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => 'STOCK_ADJUSTMENT',
                'target_type' => 'stock_adjustment',
                'target_id' => $adjustment->id,
                'details' => sprintf('Opname %s: sistem %s, fisik %s %s (selisih %s). Nilai susut Rp %s. Alasan: %s',
                    $category->name, number_format($systemHundredths / 100, 2, ',', '.'), number_format($countedHundredths / 100, 2, ',', '.'),
                    $category->unit, number_format($difference / 100, 2, ',', '.'), number_format($cost, 0, ',', '.'), $reason),
                'ip_address' => request()->ip(),
            ]);

            return $adjustment;
        });
    }
}
