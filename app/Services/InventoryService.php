<?php

namespace App\Services;

use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    /**
     * Mengambil ringkasan stok gudang per komoditas untuk tenant tertentu.
     *
     * Seluruh baris FIFO untuk tenant dimuat sekali dengan join eksplisit
     * (setara baris-per-baris dengan scope forTenant lama), lalu perhitungan
     * lot per komoditas berjalan dalam memori dengan algoritma yang sama.
     */
    public function getInventorySummary(string $tenantId): Collection
    {
        $categories = WasteCategory::forTenant($tenantId)
            ->orderBy('name')
            ->get();

        // 1. Total timbangan masuk dari warga (deposit)
        $inflowAggregates = DB::table('transaction_items as ti')
            ->join('transactions as t', 'ti.transaction_id', '=', 't.id')
            ->join('profiles as p', 't.resident_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)
            ->where('t.type', 'deposit')
            ->groupBy('ti.category_id')
            ->selectRaw('ti.category_id, sum(ti.weight) as total_weight, sum(ti.subtotal) as total_amount')
            ->get()
            ->keyBy('category_id');

        // 2. Total timbangan keluar ke pengepul (offtaker sale)
        $outflowAggregates = DB::table('offtaker_sale_items as osi')
            ->join('offtaker_sales as s', 'osi.offtaker_sale_id', '=', 's.id')
            ->where('s.tenant_id', $tenantId)
            ->groupBy('osi.category_id')
            ->selectRaw('osi.category_id, coalesce(sum(osi.weight), 0) as total_weight, coalesce(sum(osi.subtotal), 0) as total_revenue, coalesce(sum(osi.profit_subtotal), 0) as total_profit')
            ->get()
            ->keyBy('category_id');

        $adjustmentAggregates = StockAdjustment::forTenant($tenantId)
            ->groupBy('category_id')
            ->selectRaw('category_id, coalesce(sum(weight), 0) as total_weight, coalesce(sum(case when weight < 0 then cost_value else 0 end), 0) as shrinkage_value')
            ->get()
            ->keyBy('category_id');

        // 3. Baris FIFO seluruh komoditas dimuat sekali, lalu dikelompokkan per komoditas.
        $depositRows = $this->groupByCategory($this->depositLotRows($tenantId));
        $surplusRows = $this->groupByCategory($this->surplusLotRows($tenantId));
        $saleRows = $this->groupByCategory($this->saleOutflowRows($tenantId));
        $shrinkageRows = $this->groupByCategory($this->shrinkageRows($tenantId));

        return $categories->map(function (WasteCategory $cat) use ($inflowAggregates, $outflowAggregates, $adjustmentAggregates, $depositRows, $surplusRows, $saleRows, $shrinkageRows) {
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
                'stock_value' => $currentStock > 0 ? $this->remainingCostFromRows(
                    $depositRows[$cat->id] ?? [],
                    $surplusRows[$cat->id] ?? [],
                    $saleRows[$cat->id] ?? [],
                    $shrinkageRows[$cat->id] ?? [],
                ) : 0,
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
        $hasLaterSale = DB::table('offtaker_sale_items as osi')
            ->join('offtaker_sales as s', 'osi.offtaker_sale_id', '=', 's.id')
            ->leftJoin('offtaker_sales as rev', 'rev.reversal_of_id', '=', 's.id')
            ->where('s.tenant_id', $category->tenant_id)
            ->where('osi.category_id', $category->id)
            ->whereNull('s.reversal_of_id')
            ->whereNull('rev.id')
            ->whereDate('s.sale_date', '>', $saleDate->toDateString())
            ->exists();
        if ($hasLaterSale) {
            throw ValidationException::withMessages(['sale_date' => "Tanggal penjualan {$category->name} tidak boleh mendahului penjualan yang sudah dicatat."]);
        }

        $lots = $this->lotsFor($category);
        $consumed = $this->consumedFor($category, $lots);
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
        $lots = $this->lotsFor($category);
        $cost = 0;
        foreach ($this->availableRanges($lots, $this->consumedFor($category, $lots)) as ['start' => $start, 'end' => $end, 'price' => $price]) {
            $cost += self::priceForWeight($end, $price) - self::priceForWeight($start, $price);
        }

        return $cost;
    }

    public function assertDepositHasNotBeenSold(WasteCategory $category, Transaction $deposit): void
    {
        $lots = $this->lotsFor($category);
        $consumed = $this->consumedFor($category, $lots);
        foreach ($lots as $lot) {
            if ($lot['transaction_id'] === $deposit->id && isset($consumed[$lot['id']])) {
                throw ValidationException::withMessages(['reason' => "Sebagian stok {$category->name} dari setoran ini sudah terjual atau dihapus lewat stok opname. Koreksi penjualan terkait terlebih dahulu."]);
            }
        }
    }

    /**
     * Modal sisa stok dari baris yang sudah dimuat massal — algoritma identik dengan remainingCost().
     *
     * @param  list<object>  $depositRows
     * @param  list<object>  $surplusRows
     * @param  list<object>  $saleRows
     * @param  list<object>  $shrinkageRows
     */
    private function remainingCostFromRows(array $depositRows, array $surplusRows, array $saleRows, array $shrinkageRows): int
    {
        if ($depositRows === [] && $surplusRows === []) {
            return 0;
        }
        $lots = $this->buildLots($depositRows, $surplusRows);
        $cost = 0;
        foreach ($this->availableRanges($lots, $this->buildConsumed($lots, $saleRows, $shrinkageRows)) as ['start' => $start, 'end' => $end, 'price' => $price]) {
            $cost += self::priceForWeight($end, $price) - self::priceForWeight($start, $price);
        }

        return $cost;
    }

    /**
     * Lot persediaan satu komoditas dalam urutan FIFO, dimuat dari database dengan join eksplisit.
     *
     * @return list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>
     */
    private function lotsFor(WasteCategory $category): array
    {
        return $this->buildLots(
            $this->depositLotRows($category->tenant_id, $category->id),
            $this->surplusLotRows($category->tenant_id, $category->id),
        );
    }

    /**
     * @param  list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>  $lots
     * @return array<string, list<array{start: int, end: int}>>
     */
    private function consumedFor(WasteCategory $category, array $lots): array
    {
        return $this->buildConsumed(
            $lots,
            $this->saleOutflowRows($category->tenant_id, $category->id),
            $this->shrinkageRows($category->tenant_id, $category->id),
        );
    }

    /**
     * Merakit lot FIFO: setoran warga dulu, lalu kelebihan stok hasil opname tanpa modal.
     *
     * @param  list<object>  $depositRows
     * @param  list<object>  $surplusRows
     * @return list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>
     */
    private function buildLots(array $depositRows, array $surplusRows): array
    {
        $lots = [];
        foreach ($depositRows as $deposit) {
            $lots[] = [
                'id' => $deposit->id,
                'transaction_id' => $deposit->transaction_id,
                'hundredths' => (int) round((float) $deposit->weight * 100),
                'price' => (int) $deposit->price_per_unit_at_transaction,
                'recorded_at' => $deposit->recorded_at_carbon,
            ];
        }

        foreach ($surplusRows as $surplus) {
            $lots[] = [
                'id' => $surplus->id,
                'transaction_id' => null,
                'hundredths' => (int) round((float) $surplus->weight * 100),
                'price' => 0,
                'recorded_at' => $surplus->recorded_at_carbon,
            ];
        }

        return $lots;
    }

    /**
     * Merekonstruksi rentang lot yang sudah terpakai — logika identik dengan consumedRanges() asli.
     *
     * @param  list<array{id: string, transaction_id: ?string, hundredths: int, price: int, recorded_at: CarbonInterface}>  $lots
     * @param  list<object>  $saleRows
     * @param  list<object>  $shrinkageRows
     * @return array<string, list<array{start: int, end: int}>>
     */
    private function buildConsumed(array $lots, array $saleRows, array $shrinkageRows): array
    {
        $timezone = config('app.business_timezone');
        $sales = collect($saleRows)->map(fn (object $row): array => [
            'id' => $row->id,
            'recorded_at' => $row->recorded_at_carbon,
            'before' => CarbonImmutable::parse($row->sale_date, $timezone)->addDay()->startOfDay(),
            'weight' => (int) round((float) $row->weight * 100),
            'cost' => (int) $row->cost_subtotal,
            'ranges' => $row->allocations,
        ]);
        $shrinkages = collect($shrinkageRows)->map(fn (object $row): array => [
            'id' => $row->id,
            'recorded_at' => $row->recorded_at_carbon,
            'before' => null,
            'weight' => -(int) round((float) $row->weight * 100),
            'cost' => (int) $row->cost_value,
            'ranges' => $row->allocations,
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
     * Baris lot setoran aktif dalam urutan FIFO persis seperti depositLots() lama:
     * inventory_sequence NULL lebih dulu, lalu berurut sequence, created_at, id.
     * Setara scope TransactionItem::forTenant + activeDeposit, ditulis sebagai join.
     *
     * @return list<object>
     */
    private function depositLotRows(string $tenantId, ?string $categoryId = null): array
    {
        return DB::table('transaction_items as ti')
            ->join('transactions as t', 'ti.transaction_id', '=', 't.id')
            ->join('profiles as p', 't.resident_id', '=', 'p.id')
            ->leftJoin('transactions as rev', 'rev.reversal_of_id', '=', 't.id')
            ->where('p.tenant_id', $tenantId)
            ->where('t.type', 'deposit')
            ->whereNull('t.reversal_of_id')
            ->whereNull('rev.id')
            ->when($categoryId, fn ($q) => $q->where('ti.category_id', $categoryId))
            ->select('ti.id', 'ti.transaction_id', 'ti.category_id', 'ti.weight', 'ti.price_per_unit_at_transaction', 't.created_at as recorded_at')
            ->orderBy('ti.category_id')
            ->orderByRaw('ti.inventory_sequence is not null')
            ->orderBy('ti.inventory_sequence')
            ->orderBy('ti.created_at')
            ->orderBy('ti.id')
            ->get()
            ->map(fn (object $row): object => $this->withRecordedAt($row))
            ->all();
    }

    /**
     * Baris surplus opname (lot tanpa modal), urutan sama dengan lots() lama.
     *
     * @return list<object>
     */
    private function surplusLotRows(string $tenantId, ?string $categoryId = null): array
    {
        return DB::table('stock_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('weight', '>', 0)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->select('id', 'category_id', 'weight', 'created_at as recorded_at')
            ->orderBy('category_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): object => $this->withRecordedAt($row))
            ->all();
    }

    /**
     * Baris penjualan aktif — setara activeSaleItems() lama, ditulis sebagai join.
     *
     * @return list<object>
     */
    private function saleOutflowRows(string $tenantId, ?string $categoryId = null): array
    {
        return DB::table('offtaker_sale_items as osi')
            ->join('offtaker_sales as s', 'osi.offtaker_sale_id', '=', 's.id')
            ->leftJoin('offtaker_sales as rev', 'rev.reversal_of_id', '=', 's.id')
            ->where('s.tenant_id', $tenantId)
            ->whereNull('s.reversal_of_id')
            ->whereNull('rev.id')
            ->when($categoryId, fn ($q) => $q->where('osi.category_id', $categoryId))
            ->select('osi.id', 'osi.category_id', 'osi.weight', 'osi.cost_subtotal', 'osi.inventory_allocations', 's.created_at as recorded_at', 's.sale_date')
            ->orderBy('osi.category_id')
            ->orderBy('osi.id')
            ->get()
            ->map(fn (object $row): object => $this->withAllocations($this->withRecordedAt($row)))
            ->all();
    }

    /**
     * Baris susut opname (weight negatif).
     *
     * @return list<object>
     */
    private function shrinkageRows(string $tenantId, ?string $categoryId = null): array
    {
        return DB::table('stock_adjustments')
            ->where('tenant_id', $tenantId)
            ->where('weight', '<', 0)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->select('id', 'category_id', 'weight', 'cost_value', 'inventory_allocations', 'created_at as recorded_at')
            ->orderBy('category_id')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): object => $this->withAllocations($this->withRecordedAt($row)))
            ->all();
    }

    /**
     * Mengurai timestamp dengan cara yang sama seperti cast Eloquent (timezone default aplikasi).
     */
    private function withRecordedAt(object $row): object
    {
        $row->recorded_at_carbon = CarbonImmutable::parse($row->recorded_at);
        unset($row->recorded_at);

        return $row;
    }

    private function withAllocations(object $row): object
    {
        $row->allocations = $row->inventory_allocations === null ? null : json_decode($row->inventory_allocations, true, 512, JSON_THROW_ON_ERROR);
        unset($row->inventory_allocations);

        return $row;
    }

    /**
     * @param  list<object>  $rows
     * @return array<string, list<object>>
     */
    private function groupByCategory(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->category_id][] = $row;
        }

        return $grouped;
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
        $deposited = (float) DB::table('transaction_items as ti')
            ->join('transactions as t', 'ti.transaction_id', '=', 't.id')
            ->join('profiles as p', 't.resident_id', '=', 'p.id')
            ->where('p.tenant_id', $category->tenant_id)
            ->where('t.type', 'deposit')
            ->where('ti.category_id', $category->id)
            ->sum('ti.weight');
        $sold = (float) DB::table('offtaker_sale_items as osi')
            ->join('offtaker_sales as s', 'osi.offtaker_sale_id', '=', 's.id')
            ->where('s.tenant_id', $category->tenant_id)
            ->where('osi.category_id', $category->id)
            ->sum('osi.weight');
        $adjusted = (float) StockAdjustment::forTenant($category->tenant_id)->where('category_id', $category->id)->sum('weight');

        return (int) round(($deposited - $sold + $adjusted) * 100);
    }

    public static function priceForWeight(int $hundredths, int $price): int
    {
        return intdiv($hundredths, 100) * $price
            + intdiv(($hundredths % 100) * $price + 50, 100);
    }
}
