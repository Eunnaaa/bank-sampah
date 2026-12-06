<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\WasteCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReverseOfftakerSaleAction
{
    public function execute(Profile $admin, string $id, string $reason): OfftakerSale
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id, 403);

        return DB::transaction(function () use ($admin, $id, $reason): OfftakerSale {
            $original = OfftakerSale::forTenant($admin->tenant_id)->whereNull('reversal_of_id')->with('items')->findOrFail($id);
            $categoryIds = $original->items->pluck('category_id')->unique();
            if ($categoryIds->isEmpty()) {
                throw ValidationException::withMessages(['reason' => 'Penjualan ini tidak memiliki rincian yang dapat dikoreksi.']);
            }

            $categories = WasteCategory::forTenant($admin->tenant_id)->whereIn('id', $categoryIds)
                ->orderBy('id')->lockForUpdate()->get(['id']);
            abort_unless($categories->count() === $categoryIds->count(), 404);

            if ($reversal = $original->reversal()->first()) {
                return $reversal;
            }

            $laterSales = OfftakerSale::forTenant($admin->tenant_id)->activeSale()->whereKeyNot($original->id)
                ->whereHas('items', fn (Builder $items): Builder => $items->whereIn('category_id', $categoryIds));

            if ($original->inventory_sequence === null) {
                // Legacy sales in the same recorded second have no reliable allocation order.
                $laterSales->where(fn (Builder $sales): Builder => $sales->whereNotNull('inventory_sequence')
                    ->orWhere('created_at', '>=', $original->created_at));
            } else {
                $laterSales->where('inventory_sequence', '>', $original->inventory_sequence);
            }

            if ($laterSales->exists()) {
                throw ValidationException::withMessages(['reason' => 'Ada penjualan lain yang dicatat lebih baru atau urutannya belum pasti. Koreksi penjualan terakhir untuk komoditas terkait terlebih dahulu.']);
            }

            Tenant::query()->lockForUpdate()->findOrFail($admin->tenant_id);
            $reversal = OfftakerSale::create([
                'tenant_id' => $admin->tenant_id,
                'officer_id' => $admin->id,
                'buyer_name' => $original->buyer_name,
                'sale_date' => now(config('app.business_timezone'))->toDateString(),
                'total_weight' => -(float) $original->total_weight,
                'total_revenue' => -$original->total_revenue,
                'total_cost' => -$original->total_cost,
                'gross_profit' => -$original->gross_profit,
                'reversal_of_id' => $original->id,
                'notes' => $reason,
            ]);

            foreach ($original->items as $item) {
                $reversal->items()->create([
                    'category_id' => $item->category_id,
                    'weight' => -(float) $item->weight,
                    'selling_price_per_unit' => $item->selling_price_per_unit,
                    'buying_price_per_unit' => $item->buying_price_per_unit,
                    'subtotal' => -$item->subtotal,
                    'cost_subtotal' => -$item->cost_subtotal,
                    'profit_subtotal' => -$item->profit_subtotal,
                ]);
            }

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => 'REVERSE_OFFTAKER_SALE',
                'target_type' => 'offtaker_sale',
                'target_id' => $reversal->id,
                'details' => "Koreksi penjualan {$original->id}. Alasan: {$reason}",
                'ip_address' => request()->ip(),
            ]);

            return $reversal;
        });
    }
}
