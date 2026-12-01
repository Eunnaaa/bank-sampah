<?php

namespace App\Services;

use App\Models\OfftakerSaleItem;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Mengambil ringkasan stok gudang per komoditas untuk tenant tertentu.
     */
    public function getInventorySummary(string $tenantId): Collection
    {
        $categories = WasteCategory::forTenant($tenantId)
            ->orderBy('name')
            ->get();

        // 1. Total timbangan masuk dari warga (deposit)
        $inflowAggregates = TransactionItem::forTenant($tenantId)
            ->whereHas('transaction', fn ($q) => $q->where('type', 'deposit'))
            ->groupBy('category_id')
            ->selectRaw('category_id, coalesce(sum(weight), 0) as total_weight')
            ->get()
            ->keyBy('category_id');

        // 2. Total timbangan keluar ke pengepul (offtaker sale)
        $outflowAggregates = OfftakerSaleItem::forTenant($tenantId)
            ->groupBy('category_id')
            ->selectRaw('category_id, coalesce(sum(weight), 0) as total_weight, coalesce(sum(subtotal), 0) as total_revenue, coalesce(sum(profit_subtotal), 0) as total_profit')
            ->get()
            ->keyBy('category_id');

        $adjustmentAggregates = StockAdjustment::forTenant($tenantId)
            ->groupBy('category_id')
            ->selectRaw('category_id, coalesce(sum(weight), 0) as total_weight, coalesce(sum(case when weight < 0 then cost_value else 0 end), 0) as shrinkage_value')
            ->get()
            ->keyBy('category_id');

        return $categories->map(function (WasteCategory $cat) use ($inflowAggregates, $outflowAggregates, $adjustmentAggregates) {
            $in = $inflowAggregates->get($cat->id);
            $out = $outflowAggregates->get($cat->id);
            $adjustment = $adjustmentAggregates->get($cat->id);

            $inWeight = round((float) ($in?->total_weight ?? 0), 2);
            $outWeight = round((float) ($out?->total_weight ?? 0), 2);
            $adjustmentWeight = round((float) ($adjustment?->total_weight ?? 0), 2);
            $currentStock = round($inWeight - $outWeight + $adjustmentWeight, 2);

            return [
                'category_id' => $cat->id,
                'name' => $cat->name,
                'unit' => $cat->unit,
                'is_active' => $cat->is_active,
                'buying_price' => $cat->price_per_unit,
                'in_weight' => $inWeight,
                'out_weight' => $outWeight,
                'adjustment_weight' => $adjustmentWeight,
                'shrinkage_value' => (int) ($adjustment?->shrinkage_value ?? 0),
                'stock_weight' => $currentStock,
                'estimated_stock_value' => (int) round(max(0, $currentStock) * $cat->price_per_unit),
                'total_revenue' => (int) ($out?->total_revenue ?? 0),
                'total_profit' => (int) ($out?->total_profit ?? 0),
            ];
        });
    }

    /**
     * Mengambil metrik global inventaris dan laba operasional pengepul.
     */
    public function getInventoryMetrics(Collection $summary): array
    {
        $totalStockKg = $summary->where('unit', 'kg')->sum(fn (array $item) => max(0, $item['stock_weight']));
        $totalStockValue = $summary->sum('estimated_stock_value');
        $totalRevenue = $summary->sum('total_revenue');
        $totalProfit = $summary->sum('total_profit');

        return [
            'total_stock_kg' => round($totalStockKg, 2),
            'total_stock_value' => $totalStockValue,
            'total_offtaker_revenue' => $totalRevenue,
            'total_gross_profit' => $totalProfit,
        ];
    }

    /**
     * Allocate the oldest recorded deposits first. The caller holds the category lock.
     *
     * @param  list<int>  $weights  Hundredths of the category unit.
     * @return list<array{cost: int, unit_price: int}>
     */
    public function saleCosts(WasteCategory $category, array $weights, CarbonImmutable $saleDate): array
    {
        $sales = $this->activeSaleItems($category);
        if ((clone $sales)->whereHas('sale', fn (Builder $query): Builder => $query->whereDate('sale_date', '>', $saleDate->toDateString()))->exists()) {
            throw ValidationException::withMessages(['sale_date' => "Tanggal penjualan {$category->name} tidak boleh mendahului penjualan yang sudah dicatat."]);
        }

        $skip = (int) round((float) $sales->sum('weight') * 100) + $this->shrinkageHundredths($category);
        $allocations = array_fill(0, count($weights), ['cost' => 0, 'unit_price' => 0]);
        $originalWeights = $weights;
        $line = 0;

        foreach ($this->lots($category, $saleDate->addDay()->startOfDay()) as ['hundredths' => $lot, 'price' => $price]) {
            $used = min($skip, $lot);
            $skip -= $used;

            while ($used < $lot) {
                $portion = min($lot - $used, $weights[$line]);
                // Round at each lot boundary so splitting a lot preserves its total cost.
                $allocations[$line]['cost'] += self::priceForWeight($used + $portion, $price) - self::priceForWeight($used, $price);
                $allocations[$line]['unit_price'] += ($portion / $originalWeights[$line]) * $price;
                $used += $portion;
                $weights[$line] -= $portion;

                if ($weights[$line] === 0) {
                    $allocations[$line]['unit_price'] = (int) round($allocations[$line]['unit_price']);

                    if (++$line === count($weights)) {
                        return $allocations;
                    }
                }
            }
        }

        throw ValidationException::withMessages(['items' => "Stok {$category->name} tidak mencukupi."]);
    }

    public function assertDepositHasNotBeenSold(WasteCategory $category, Transaction $deposit): void
    {
        $sold = (int) round((float) $this->activeSaleItems($category)->sum('weight') * 100) + $this->shrinkageHundredths($category);
        if ($sold === 0) {
            return;
        }

        foreach ($this->depositLots($category)->lazy() as $lot) {
            if ($lot->transaction_id === $deposit->id) {
                break;
            }

            $sold -= (int) round((float) $lot->weight * 100);
            if ($sold <= 0) {
                return;
            }
        }

        throw ValidationException::withMessages(['reason' => "Sebagian stok {$category->name} dari setoran ini sudah terjual atau dihapus lewat stok opname. Koreksi penjualan terkait terlebih dahulu."]);
    }

    /**
     * Lot persediaan dalam urutan FIFO: setoran warga dulu, lalu kelebihan stok hasil opname tanpa modal.
     *
     * @return \Generator<int, array{hundredths: int, price: int}>
     */
    private function lots(WasteCategory $category, CarbonImmutable $before): \Generator
    {
        $deposits = $this->depositLots($category)
            ->whereHas('transaction', fn (Builder $query): Builder => $query->where('created_at', '<', $before->utc()))
            ->lazy();
        foreach ($deposits as $deposit) {
            yield ['hundredths' => (int) round((float) $deposit->weight * 100), 'price' => $deposit->price_per_unit_at_transaction];
        }

        $surpluses = StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->where('weight', '>', 0)->where('created_at', '<', $before->utc())->orderBy('created_at')->orderBy('id')->lazy();
        foreach ($surpluses as $surplus) {
            yield ['hundredths' => (int) round((float) $surplus->weight * 100), 'price' => 0];
        }
    }

    /**
     * Stok sistem satu komoditas dalam perseratus satuan: setoran dikurangi penjualan, ditambah hasil opname.
     */
    public function stockHundredths(WasteCategory $category): int
    {
        $deposited = (float) TransactionItem::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->whereHas('transaction', fn (Builder $query): Builder => $query->where('type', 'deposit'))->sum('weight');
        $sold = (float) OfftakerSaleItem::forTenant($category->tenant_id)->where('category_id', $category->id)->sum('weight');
        $adjusted = (float) StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)->sum('weight');

        return (int) round(($deposited - $sold + $adjusted) * 100);
    }

    /**
     * Total susut hasil opname. Susut mengambil lot paling lama lebih dulu, sama seperti penjualan.
     */
    public function shrinkageHundredths(WasteCategory $category): int
    {
        return (int) round(-(float) StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->where('weight', '<', 0)->sum('weight') * 100);
    }

    private function activeSaleItems(WasteCategory $category): Builder
    {
        return OfftakerSaleItem::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->whereHas('sale', fn (Builder $sale): Builder => $sale->activeSale());
    }

    private function depositLots(WasteCategory $category): Builder
    {
        return TransactionItem::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->whereHas('transaction', fn (Builder $transaction): Builder => $transaction->activeDeposit())
            ->orderByRaw('inventory_sequence is not null')->orderBy('inventory_sequence')->orderBy('created_at')->orderBy('id');
    }

    public static function priceForWeight(int $hundredths, int $price): int
    {
        return intdiv($hundredths, 100) * $price
            + intdiv(($hundredths % 100) * $price + 50, 100);
    }
}
