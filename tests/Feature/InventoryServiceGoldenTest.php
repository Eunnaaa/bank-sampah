<?php

namespace Tests\Feature;

use App\Models\WasteCategory;
use App\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Golden-master regression test untuk InventoryService.
 *
 * Fixture deterministik mencakup: banyak lot dengan harga berbeda, penjualan
 * dengan alokasi eksplisit, penjualan legacy tanpa alokasi, susut opname dengan
 * dan tanpa alokasi, surplus opname, setoran yang dikoreksi, dan penjualan yang
 * dikoreksi. Output implementasi direfaktorkan HARUS identik byte-per-byte
 * dengan golden yang ditangkap dari implementasi asli.
 *
 * Golden diregenerasi dengan: GOLDEN_WRITE=1 vendor/bin/phpunit --filter InventoryServiceGoldenTest
 * (hanya boleh dilakukan terhadap implementasi yang sudah terbukti benar).
 */
class InventoryServiceGoldenTest extends TestCase
{
    private string $tenantId;

    private string $residentId;

    private string $officerId;

    private string $catA;

    private string $catB;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFixture();
    }

    public function test_inventory_outputs_match_golden(): void
    {
        $service = app(InventoryService::class);
        $categoryA = WasteCategory::findOrFail($this->catA);
        $categoryB = WasteCategory::findOrFail($this->catB);

        $summary = $service->getInventorySummary($this->tenantId)
            ->filter(fn (array $row): bool => in_array($row['category_id'], [$this->catA, $this->catB], true))
            ->map(fn (array $row): array => collect($row)->except(['ready_threshold'])->all())
            ->values()->all();

        $saleCostsA = $service->saleCosts($categoryA, [250, 175], CarbonImmutable::parse('2026-02-20'));
        $saleCostsB = $service->saleCosts($categoryB, [500], CarbonImmutable::parse('2026-02-20'));

        $actual = [
            'summary' => $summary,
            'metrics' => $service->getInventoryMetrics($service->getInventorySummary($this->tenantId)
                ->filter(fn (array $row): bool => in_array($row['category_id'], [$this->catA, $this->catB], true))->values()),
            'remaining_a' => $service->remainingCost($categoryA),
            'remaining_b' => $service->remainingCost($categoryB),
            'stock_a' => $service->stockHundredths($categoryA),
            'stock_b' => $service->stockHundredths($categoryB),
            'sale_costs_a' => $saleCostsA,
            'sale_costs_b' => $saleCostsB,
        ];

        $normalized = json_decode(json_encode($actual, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $goldenPath = base_path('tests/fixtures/inventory-golden.json');

        if (env('GOLDEN_WRITE')) {
            file_put_contents($goldenPath, json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $this->markTestSkipped('Golden ditulis ulang.');
        }

        $this->assertFileExists($goldenPath);
        $golden = json_decode(file_get_contents($goldenPath), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($golden, $normalized);
    }

    public function test_invariant_modal_setoran_equals_terjual_plus_susut_plus_sisa(): void
    {
        $service = app(InventoryService::class);

        foreach ($service->getInventorySummary($this->tenantId) as $row) {
            if ($row['category_id'] !== $this->catA) {
                continue;
            }
            // Kategori A: modal lot aktif harus utuh terdistribusi ke penjualan, susut, dan sisa stok.
            $depositCost = (int) DB::table('transaction_items as ti')
                ->join('transactions as t', 'ti.transaction_id', '=', 't.id')
                ->where('ti.category_id', $this->catA)
                ->where('t.type', 'deposit')
                ->whereNull('t.reversal_of_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('transactions as rev')->whereColumn('rev.reversal_of_id', 't.id'))
                ->sum('ti.subtotal');
            // Nilai modal yang terserap penjualan aktif + susut + sisa harus sama dengan modal lot aktif.
            $soldCost = (int) DB::table('offtaker_sale_items as osi')
                ->join('offtaker_sales as s', 'osi.offtaker_sale_id', '=', 's.id')
                ->where('osi.category_id', $this->catA)
                ->whereNull('s.reversal_of_id')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('offtaker_sales as rev')->whereColumn('rev.reversal_of_id', 's.id'))
                ->sum('osi.cost_subtotal');
            $shrinkage = $row['shrinkage_value'];
            $this->assertSame($depositCost, $soldCost + $shrinkage + $row['stock_value'],
                "Invarian pembukuan kategori {$row['name']} rusak: setoran {$depositCost} != terjual {$soldCost} + susut {$shrinkage} + sisa {$row['stock_value']}");
        }
    }

    private function buildFixture(): void
    {
        $now = '2026-02-15 10:00:00';
        $tenant = DB::table('tenants')->first();
        $this->tenantId = $tenant->id;

        $this->officerId = $this->fixedUuid();
        $this->residentId = $this->fixedUuid();
        DB::table('profiles')->insert([
            ['id' => $this->officerId, 'tenant_id' => $this->tenantId, 'full_name' => 'Petugas Golden', 'phone_number' => '085100000001', 'rt' => '01', 'rw' => '01', 'house_number' => 'Pos', 'role' => 'officer', 'balance' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['id' => $this->residentId, 'tenant_id' => $this->tenantId, 'full_name' => 'Warga Golden', 'phone_number' => '085100000002', 'rt' => '01', 'rw' => '01', 'house_number' => 'A1', 'role' => 'resident', 'balance' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $this->catA = $this->fixedUuid();
        $this->catB = $this->fixedUuid();
        DB::table('waste_categories')->insert([
            ['id' => $this->catA, 'tenant_id' => $this->tenantId, 'name' => 'Golden Plastik', 'unit' => 'kg', 'price_per_unit' => 1500, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => $this->catB, 'tenant_id' => $this->tenantId, 'name' => 'Golden Kertas', 'unit' => 'kg', 'price_per_unit' => 1000, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Setoran kategori A: lot 1 (10 kg @1500, sequence 1), lot 2 (5 kg @1600, sequence 2), lot 3 (8 kg @1500, sequence 3, AKAN DIKOREKSI).
        $d1 = $this->insertDeposit($this->catA, 10.00, 1500, '2026-02-01 08:00:00', 1);
        $d2 = $this->insertDeposit($this->catA, 5.00, 1600, '2026-02-02 08:00:00', 2);
        $d3 = $this->insertDeposit($this->catA, 8.00, 1500, '2026-02-03 08:00:00', 3);
        // Legacy lot tanpa inventory_sequence: diurutkan sebelum lot bersequence sesuai orderByRaw.
        $d0 = $this->insertDeposit($this->catA, 4.00, 1400, '2026-01-30 08:00:00', null);
        // Setoran kategori B: satu lot 20 kg @1000.
        $this->insertDeposit($this->catB, 20.00, 1000, '2026-02-01 09:00:00', 1);

        // Koreksi setoran d3: transaksi reversal bernilai negatif.
        $this->insertReversalDeposit($d3, $this->catA, 8.00, 1500, '2026-02-04 08:00:00');

        // Penjualan legacy kategori A tanpa alokasi (2,5 kg, modal FIFO 3750).
        $this->insertSale($this->catA, 2.50, 3500, null, '2026-02-05', '2026-02-05 10:00:00');
        // Penjualan dengan alokasi eksplisit kategori A (3 kg: 1,5 kg lot legacy d0 + 1,5 kg lot d1).
        $lotD0 = $this->itemIdOf($d0, $this->catA);
        $lotD1 = $this->itemIdOf($d1, $this->catA);
        $allocations = [
            ['lot_id' => $lotD0, 'start' => 0, 'end' => 150],
            ['lot_id' => $lotD1, 'start' => 0, 'end' => 150],
        ];
        $cost = (int) (round(1.5 * 1400) + round(1.5 * 1500));
        $this->insertSale($this->catA, 3.00, $cost, $allocations, '2026-02-06', '2026-02-06 10:00:00');
        // Penjualan kategori B dengan alokasi (4 kg @1000) — lalu DIKOREKSI sehingga tidak terhitung.
        $saleB = $this->insertSale($this->catB, 4.00, 4000, null, '2026-02-07', '2026-02-07 10:00:00');
        $this->insertReversalSale($saleB, $this->catB, 4.00, '2026-02-08 10:00:00');
        // Penjualan kategori B aktif 5 kg @1000 tanpa alokasi (legacy).
        $this->insertSale($this->catB, 5.00, 5000, null, '2026-02-09', '2026-02-09 10:00:00');

        // Opname kategori A: susut 1 kg dengan alokasi eksplisit dari lot d1.
        $shrinkCost = (int) round(1.0 * 1500);
        DB::table('stock_adjustments')->insert([
            'id' => $this->fixedUuid(), 'tenant_id' => $this->tenantId, 'category_id' => $this->catA,
            'officer_id' => $this->officerId, 'system_weight' => 10.00, 'counted_weight' => 9.00, 'weight' => -1.00, 'cost_value' => $shrinkCost, 'reason' => 'susut uji',
            'inventory_allocations' => json_encode([['lot_id' => $lotD1, 'start' => 150, 'end' => 250]]), 'created_at' => '2026-02-10 10:00:00', 'updated_at' => '2026-02-10 10:00:00',
        ]);
        // Opname kategori A: surplus +2 kg tanpa modal (lot harga 0).
        DB::table('stock_adjustments')->insert([
            'id' => $this->fixedUuid(), 'tenant_id' => $this->tenantId, 'category_id' => $this->catA,
            'officer_id' => $this->officerId, 'system_weight' => 5.00, 'counted_weight' => 7.00, 'weight' => 2.00, 'cost_value' => 0, 'reason' => 'surplus uji',
            'inventory_allocations' => null,
            'created_at' => '2026-02-11 10:00:00', 'updated_at' => '2026-02-11 10:00:00',
        ]);
        // Opname kategori B: susut legacy 1 kg tanpa alokasi.
        DB::table('stock_adjustments')->insert([
            'id' => $this->fixedUuid(), 'tenant_id' => $this->tenantId, 'category_id' => $this->catB,
            'officer_id' => $this->officerId, 'system_weight' => 20.00, 'counted_weight' => 19.00, 'weight' => -1.00, 'cost_value' => 1000, 'reason' => 'susut legacy',
            'inventory_allocations' => null,
            'created_at' => '2026-02-12 10:00:00', 'updated_at' => '2026-02-12 10:00:00',
        ]);
    }

    private function insertDeposit(string $categoryId, float $weight, int $price, string $createdAt, ?int $sequence): string
    {
        $txId = $this->fixedUuid();
        $subtotal = intdiv((int) round($weight * 100), 100) * $price + intdiv(((int) round($weight * 100) % 100) * $price + 50, 100);
        DB::table('transactions')->insert([
            'id' => $txId, 'resident_id' => $this->residentId, 'officer_id' => $this->officerId,
            'type' => 'deposit', 'total_amount' => $subtotal, 'balance_after' => 0,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('transaction_items')->insert([
            'id' => $this->fixedUuid(), 'transaction_id' => $txId, 'category_id' => $categoryId,
            'weight' => $weight, 'price_per_unit_at_transaction' => $price, 'subtotal' => $subtotal,
            'inventory_sequence' => $sequence, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $txId;
    }

    private function insertReversalDeposit(string $originalId, string $categoryId, float $weight, int $price, string $createdAt): void
    {
        $txId = $this->fixedUuid();
        $subtotal = intdiv((int) round($weight * 100), 100) * $price + intdiv(((int) round($weight * 100) % 100) * $price + 50, 100);
        DB::table('transactions')->insert([
            'id' => $txId, 'resident_id' => $this->residentId, 'officer_id' => $this->officerId,
            'type' => 'deposit', 'total_amount' => -$subtotal, 'balance_after' => 0,
            'reversal_of_id' => $originalId, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('transaction_items')->insert([
            'id' => $this->fixedUuid(), 'transaction_id' => $txId, 'category_id' => $categoryId,
            'weight' => -$weight, 'price_per_unit_at_transaction' => $price, 'subtotal' => -$subtotal,
            'inventory_sequence' => null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function insertSale(string $categoryId, float $weight, int $cost, ?array $allocations, string $saleDate, string $createdAt): string
    {
        $saleId = $this->fixedUuid();
        $revenue = (int) round($weight * 3000);
        DB::table('offtaker_sales')->insert([
            'id' => $saleId, 'tenant_id' => $this->tenantId, 'officer_id' => $this->officerId,
            'buyer_name' => 'Pengepul Uji', 'sale_date' => $saleDate, 'total_weight' => $weight,
            'total_revenue' => $revenue, 'total_cost' => $cost, 'gross_profit' => $revenue - $cost,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('offtaker_sale_items')->insert([
            'id' => $this->fixedUuid(), 'offtaker_sale_id' => $saleId, 'category_id' => $categoryId,
            'weight' => $weight, 'selling_price_per_unit' => 3000, 'buying_price_per_unit' => 1500,
            'subtotal' => $revenue, 'cost_subtotal' => $cost, 'profit_subtotal' => $revenue - $cost,
            'inventory_allocations' => $allocations === null ? null : json_encode($allocations),
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $saleId;
    }

    private function insertReversalSale(string $originalSaleId, string $categoryId, float $weight, string $createdAt): void
    {
        $saleId = $this->fixedUuid();
        $revenue = -(int) round($weight * 3000);
        DB::table('offtaker_sales')->insert([
            'id' => $saleId, 'tenant_id' => $this->tenantId, 'officer_id' => $this->officerId,
            'buyer_name' => 'Pengepul Uji', 'sale_date' => '2026-02-08', 'total_weight' => -$weight,
            'total_revenue' => $revenue, 'total_cost' => -4000, 'gross_profit' => $revenue + 4000,
            'reversal_of_id' => $originalSaleId, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('offtaker_sale_items')->insert([
            'id' => $this->fixedUuid(), 'offtaker_sale_id' => $saleId, 'category_id' => $categoryId,
            'weight' => -$weight, 'selling_price_per_unit' => 3000, 'buying_price_per_unit' => 1500,
            'subtotal' => $revenue, 'cost_subtotal' => -4000, 'profit_subtotal' => $revenue + 4000,
            'inventory_allocations' => null, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    private function fixedUuid(): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', ++$this->seq);
    }

    private function itemIdOf(string $transactionId, string $categoryId): string
    {
        return DB::table('transaction_items')->where('transaction_id', $transactionId)->where('category_id', $categoryId)->value('id');
    }
}
