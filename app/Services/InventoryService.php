<?php

namespace App\Services;

use App\Models\OfftakerSaleItem;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
            ->selectRaw('category_id, sum(weight) as total_weight, sum(subtotal) as total_amount')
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
                'in_amount' => (int) ($in?->total_amount ?? 0),
                'out_weight' => $outWeight,
                'adjustment_weight' => $adjustmentWeight,
                'shrinkage_value' => (int) ($adjustment?->shrinkage_value ?? 0),
                'stock_weight' => $currentStock,
                'ready_threshold' => $cat->ready_threshold === null ? null : (float) $cat->ready_threshold,
                'is_ready_to_haul' => $cat->ready_threshold !== null && $currentStock >= (float) $cat->ready_threshold,
                'stock_value' => $currentStock > 0 ? $this->remainingCost($cat) : 0,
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
        $totalProfit = $summary->sum('total_profit');
        $totalShrinkage = $summary->sum('shrinkage_value');

        return [
            'total_stock_kg' => round($totalStockKg, 2),
            'total_stock_value' => $summary->sum('stock_value'),
            'total_offtaker_revenue' => $summary->sum('total_revenue'),
            'total_gross_profit' => $totalProfit,
            'total_shrinkage_value' => $totalShrinkage,
            'profit_after_shrinkage' => $totalProfit - $totalShrinkage,
        ];
    }

    /**
     * Allocate the oldest recorded deposits first. The caller holds the category lock.
     *
     * @param  list<int>  $weights  Hundredths of the category unit.
     * @return list<array{cost: int, unit_price: int, ranges: list<array{lot_id: string, start: int, end: int}>}>
     */
    public function saleCosts(WasteCategory $category, array $weights, CarbonImmutable $saleDate): array
    {
        $sales = $this->activeSaleItems($category);
        if ((clone $sales)->whereHas('sale', fn (Builder $query): Builder => $query->whereDate('sale_date', '>', $saleDate->toDateString()))->exists()) {
            throw ValidationException::withMessages(['sale_date' => "Tanggal penjualan {$category->name} tidak boleh mendahului penjualan yang sudah dicatat."]);
        }

        $lots = $this->lots($category);
        $consumed = $this->consumedRanges($category, $lots);
        $before = $saleDate->addDay()->startOfDay();
        $eligible = array_filter($lots, fn (array $lot): bool => $lot['recorded_at'] < $before);
        $allocations = array_fill(0, count($weights), ['cost' => 0, 'unit_price' => 0, 'ranges' => []]);
        $originalWeights = $weights;
        $line = 0;

        foreach ($this->availableRanges($eligible, $consumed) as ['lot_id' => $lotId, 'start' => $start, 'end' => $end, 'price' => $price]) {
            while ($start < $end) {
                $portion = min($end - $start, $weights[$line]);
                $next = $start + $portion;
                // Each range keeps its share of the lot's rounded cost, including after a reversal.
                $allocations[$line]['cost'] += self::priceForWeight($next, $price) - self::priceForWeight($start, $price);
                $allocations[$line]['unit_price'] += ($portion / $originalWeights[$line]) * $price;
                $allocations[$line]['ranges'][] = ['lot_id' => $lotId, 'start' => $start, 'end' => $next];
                $start = $next;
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

    /**
     * Modal sisa stok: bagian lot FIFO yang belum terjual atau terhapus opname, dinilai dengan harga beli saat ditimbang.
     * Pembulatannya sama dengan modal penjualan, jadi modal setoran = modal terjual + nilai susut + modal sisa stok.
     */
    public function remainingCost(WasteCategory $category): int
    {
        $lots = $this->lots($category);
        $cost = 0;
        foreach ($this->availableRanges($lots, $this->consumedRanges($category, $lots)) as ['start' => $start, 'end' => $end, 'price' => $price]) {
            $cost += self::priceForWeight($end, $price) - self::priceForWeight($start, $price);
        }

        return $cost;
    }

    public function assertDepositHasNotBeenSold(WasteCategory $category, Transaction $deposit): void
    {
        $lots = $this->lots($category);
        $consumed = $this->consumedRanges($category, $lots);
        foreach ($lots as $lot) {
            if ($lot['transaction_id'] === $deposit->id && isset($consumed[$lot['id']])) {
                throw ValidationException::withMessages(['reason' => "Sebagian stok {$category->name} dari setoran ini sudah terjual atau dihapus lewat stok opname. Koreksi penjualan terkait terlebih dahulu."]);
            }
        }
    }

    /**
     * Lot persediaan dalam urutan FIFO: setoran warga dulu, lalu kelebihan stok hasil opname tanpa modal.
     *
     * @return list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>
     */
    private function lots(WasteCategory $category): array
    {
        $lots = [];
        $deposits = $this->depositLots($category)->with('transaction:id,created_at')->lazy();
        foreach ($deposits as $deposit) {
            $lots[] = [
                'id' => $deposit->id,
                'transaction_id' => $deposit->transaction_id,
                'hundredths' => (int) round((float) $deposit->weight * 100),
                'price' => $deposit->price_per_unit_at_transaction,
                'recorded_at' => $deposit->transaction->created_at,
            ];
        }

        $surpluses = StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->where('weight', '>', 0)->orderBy('created_at')->orderBy('id')->lazy();
        foreach ($surpluses as $surplus) {
            $lots[] = [
                'id' => $surplus->id,
                'transaction_id' => null,
                'hundredths' => (int) round((float) $surplus->weight * 100),
                'price' => 0,
                'recorded_at' => $surplus->created_at,
            ];
        }

        return $lots;
    }

    /**
     * @param  list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>  $lots
     * @return array<string, list<array{start: int, end: int}>>
     */
    private function consumedRanges(WasteCategory $category, array $lots): array
    {
        $timezone = config('app.business_timezone');
        $sales = $this->activeSaleItems($category)->with('sale:id,sale_date,created_at')->get()
            ->map(fn (OfftakerSaleItem $item): array => [
                'id' => $item->id,
                'recorded_at' => $item->sale->created_at,
                'before' => CarbonImmutable::parse($item->sale->sale_date->toDateString(), $timezone)->addDay()->startOfDay(),
                'weight' => (int) round((float) $item->weight * 100),
                'cost' => $item->cost_subtotal,
                'ranges' => $item->inventory_allocations,
            ]);
        $shrinkages = StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)
            ->where('weight', '<', 0)->get()
            ->map(fn (StockAdjustment $adjustment): array => [
                'id' => $adjustment->id,
                'recorded_at' => $adjustment->created_at,
                'before' => null,
                'weight' => -(int) round((float) $adjustment->weight * 100),
                'cost' => $adjustment->cost_value,
                'ranges' => $adjustment->inventory_allocations,
            ]);
        $outflows = $sales->concat($shrinkages);
        $consumed = [];
        foreach ($outflows->whereNotNull('ranges') as $outflow) {
            foreach ($outflow['ranges'] as $range) {
                $consumed[$range['lot_id']][] = $range;
            }
        }

        // Legacy timestamps only have second precision. Try the recorded cost to resolve deposits in the same second.
        foreach ($outflows->whereNull('ranges')->sortBy(fn (array $outflow): array => [$outflow['recorded_at']->getTimestamp(), $outflow['id']]) as $outflow) {
            $eligible = array_filter($lots, fn (array $lot): bool => $lot['recorded_at'] <= $outflow['recorded_at']
                && ($outflow['before'] === null || $lot['recorded_at'] < $outflow['before']));
            [$ranges, $remaining, $cost] = $this->takeRanges($eligible, $consumed, $outflow['weight']);
            if ($cost !== $outflow['cost']) {
                foreach (array_reverse($eligible, true) as $index => $lot) {
                    if ($lot['transaction_id'] === null || ! $lot['recorded_at']->equalTo($outflow['recorded_at'])) {
                        continue;
                    }
                    unset($eligible[$index]);
                    [$candidate, $missing, $candidateCost] = $this->takeRanges($eligible, $consumed, $outflow['weight']);
                    if ($missing === 0 && $candidateCost === $outflow['cost']) {
                        $ranges = $candidate;
                        $remaining = 0;
                        break;
                    }
                }
            }
            foreach ($ranges as $range) {
                $consumed[$range['lot_id']][] = $range;
            }
            if ($remaining > 0) {
                // shortcut: ambiguous legacy history reserves any remaining stock, until old lot allocations can be reconciled.
                [$fallback] = $this->takeRanges($lots, $consumed, $remaining);
                foreach ($fallback as $range) {
                    $consumed[$range['lot_id']][] = $range;
                }
            }
        }

        return $consumed;
    }

    /**
     * @return array{list<array{lot_id: string, start: int, end: int}>, int, int}
     */
    private function takeRanges(array $lots, array $consumed, int $remaining): array
    {
        $ranges = [];
        $cost = 0;
        foreach ($this->availableRanges($lots, $consumed) as ['lot_id' => $lotId, 'start' => $start, 'end' => $end, 'price' => $price]) {
            $portion = min($end - $start, $remaining);
            $next = $start + $portion;
            $ranges[] = ['lot_id' => $lotId, 'start' => $start, 'end' => $next];
            $cost += self::priceForWeight($next, $price) - self::priceForWeight($start, $price);
            $remaining -= $portion;
            if ($remaining === 0) {
                break;
            }
        }

        return [$ranges, $remaining, $cost];
    }

    /**
     * @return \Generator<int, array{lot_id: string, start: int, end: int, price: int}>
     */
    private function availableRanges(array $lots, array $consumed): \Generator
    {
        foreach ($lots as $lot) {
            $start = 0;
            $ranges = $consumed[$lot['id']] ?? [];
            usort($ranges, fn (array $left, array $right): int => $left['start'] <=> $right['start']);
            foreach ($ranges as $range) {
                if ($start < $range['start']) {
                    yield ['lot_id' => $lot['id'], 'start' => $start, 'end' => $range['start'], 'price' => $lot['price']];
                }
                $start = max($start, $range['end']);
            }
            if ($start < $lot['hundredths']) {
                yield ['lot_id' => $lot['id'], 'start' => $start, 'end' => $lot['hundredths'], 'price' => $lot['price']];
            }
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
