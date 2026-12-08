<?php

namespace Tests\Benchmark;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Dataset volume realistis untuk benchmark performa: satu RT dengan ±150 nasabah,
 * ±4.200 setoran selama 6 bulan, penjualan pengepul berkala, opname, koreksi,
 * log audit, dan notifikasi. Dimasukkan dengan bulk insert agar cepat.
 *
 * Nilai rupiah/gram di sini tidak perlu konsisten secara akuntansi; yang penting
 * bentuk dan volumenya menyerupai produksi agar biaya kueri terukur realistis.
 */
class BenchmarkDataset
{
    public const SCALE_DEPOSITS = 4200;

    public const SCALE_RESIDENTS = 150;

    /** @return array{tenant_id: string, admin_id: string, resident_id: string, category_ids: list<string>} */
    public static function seed(): array
    {
        $now = now();
        $tenantId = (string) Str::uuid();

        DB::table('tenants')->insert([
            'id' => $tenantId,
            'code' => config('app.public_tenant_code'),
            'name' => 'Bank Sampah Benchmark',
            'rt' => '05',
            'rw' => '08',
            'city' => 'Jakarta',
            'status' => 'active',
            'collection_weekday' => 6,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $adminId = (string) Str::uuid();
        $officerId = (string) Str::uuid();
        $passwordHash = Hash::make('password123');

        // 12 komoditas: 8 kg, 2 liter, 2 unit.
        $categoryDefs = [
            ['Plastik PET', 'kg', 3500], ['Kardus & Kertas', 'kg', 2200], ['Besi & Logam', 'kg', 4500],
            ['Aluminium', 'kg', 12000], ['Kaca & Botol Beling', 'kg', 1500], ['Tetra Pak', 'kg', 2800],
            ['Plastik HDPE', 'kg', 4000], ['Kertas HVS', 'kg', 2500],
            ['Minyak Jelantah', 'liter', 6000], ['Oli Bekas', 'liter', 3000],
            ['Elektronik Kecil', 'unit', 15000], ['Baterai Bekas', 'unit', 5000],
        ];
        $categoryIds = [];
        $categoryRows = [];
        foreach ($categoryDefs as [$name, $unit, $price]) {
            $id = (string) Str::uuid();
            $categoryIds[] = $id;
            $categoryRows[] = [
                'id' => $id,
                'tenant_id' => $tenantId,
                'name' => $name,
                'unit' => $unit,
                'price_per_unit' => $price,
                'is_active' => true,
                'ready_threshold' => 50,
                'acceptance_criteria' => 'Bersih dan kering',
                'preparation_guide' => 'Bilas dan keringkan',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('waste_categories')->insert($categoryRows);
        $categoryUnits = [];
        $categoryPrices = [];
        foreach ($categoryRows as $row) {
            $categoryUnits[$row['id']] = $row['unit'];
            $categoryPrices[$row['id']] = $row['price_per_unit'];
        }

        // 152 profil: 1 admin, 1 petugas, 150 nasabah.
        // Staf dan nasabah disisipkan dalam batch terpisah karena set kolomnya berbeda.
        DB::table('profiles')->insert([[
            'id' => $adminId,
            'tenant_id' => $tenantId,
            'full_name' => 'Admin Benchmark',
            'phone_number' => '081100000001',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Pos RT',
            'role' => 'admin',
            'balance' => 0,
            'password_hash' => $passwordHash,
            'created_at' => $now,
            'updated_at' => $now,
        ], [
            'id' => $officerId,
            'tenant_id' => $tenantId,
            'full_name' => 'Petugas Benchmark',
            'phone_number' => '081100000002',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Pos RT',
            'role' => 'officer',
            'balance' => 0,
            'password_hash' => $passwordHash,
            'created_at' => $now,
            'updated_at' => $now,
        ]]);

        $profiles = [];
        $residentIds = [];
        for ($i = 0; $i < self::SCALE_RESIDENTS; $i++) {
            $id = (string) Str::uuid();
            $residentIds[] = $id;
            $profiles[] = [
                'id' => $id,
                'tenant_id' => $tenantId,
                'full_name' => 'Nasabah Benchmark '.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'phone_number' => '0812'.str_pad((string) (10000000 + $i), 8, '0', STR_PAD_LEFT),
                'rt' => '05',
                'rw' => '08',
                'house_number' => 'Blok '.chr(65 + ($i % 8)).' No. '.($i % 20 + 1),
                'role' => 'resident',
                'balance' => random_int(5000, 400000),
                'pin_hash' => $passwordHash,
                'created_at' => $now->copy()->subDays(200),
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($profiles, 200) as $chunk) {
            DB::table('profiles')->insert($chunk);
        }

        // Setoran: 4.200 transaksi dalam 180 hari terakhir, 1-3 item per transaksi.
        // 6% setoran dikoreksi (reversal) agar bentuk data realistis.
        $transactions = [];
        $items = [];
        $lotPool = []; // category_id => list of [lot_id, hundredths, price, created_at]
        $sequences = array_fill_keys($categoryIds, 0);
        $reversedDepositIds = [];
        $depositIds = [];

        for ($i = 0; $i < self::SCALE_DEPOSITS; $i++) {
            $txId = (string) Str::uuid();
            $residentId = $residentIds[$i % self::SCALE_RESIDENTS];
            $createdAt = $now->copy()->subDays(random_int(0, 179))->subHours(random_int(0, 12))->subMinutes(random_int(0, 59));
            $isReversed = $i % 17 === 0; // ±6%
            $itemCount = random_int(1, 3);
            $pickedCategories = array_rand(array_flip($categoryIds), $itemCount);
            $total = 0;
            $rows = [];

            foreach ((array) $pickedCategories as $categoryId) {
                $hundredths = random_int(50, 2500); // 0,5 - 25 satuan
                $price = $categoryPrices[$categoryId];
                $subtotal = intdiv($hundredths, 100) * $price + intdiv(($hundredths % 100) * $price + 50, 100);
                $total += $subtotal;
                $sequences[$categoryId]++;
                $itemId = (string) Str::uuid();
                $rows[] = [
                    'id' => $itemId,
                    'transaction_id' => $txId,
                    'category_id' => $categoryId,
                    'weight' => $hundredths / 100,
                    'price_per_unit_at_transaction' => $price,
                    'subtotal' => $subtotal,
                    'inventory_sequence' => $sequences[$categoryId],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
                if (! $isReversed) {
                    $lotPool[$categoryId][] = [$itemId, $hundredths, $price, clone $createdAt];
                }
            }

            $depositIds[] = $txId;
            if ($isReversed) {
                $reversedDepositIds[] = $txId;
            }

            $transactions[] = [
                'id' => $txId,
                'resident_id' => $residentId,
                'officer_id' => $officerId,
                'type' => 'deposit',
                'total_amount' => $total,
                'balance_after' => random_int(10000, 500000),
                'notes' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
            $items = array_merge($items, $rows);

            if (count($transactions) >= 250) {
                // Item selalu diflush bersama induknya agar foreign key tidak mendahului transaksi.
                DB::table('transactions')->insert($transactions);
                $transactions = [];
                DB::table('transaction_items')->insert($items);
                $items = [];
            }
        }
        if ($transactions !== []) {
            DB::table('transactions')->insert($transactions);
        }
        if ($items !== []) {
            DB::table('transaction_items')->insert($items);
        }

        // Koreksi setoran: transaksi reversal negatif untuk setoran yang ditandai.
        $reversalTx = [];
        $reversalItems = [];
        foreach ($reversedDepositIds as $originalId) {
            $originalItems = DB::table('transaction_items')->where('transaction_id', $originalId)->get();
            $original = DB::table('transactions')->where('id', $originalId)->first();
            $reversalId = (string) Str::uuid();
            $reversalAt = Carbon::parse($original->created_at)->addDays(random_int(1, 10));
            $reversalTx[] = [
                'id' => $reversalId,
                'resident_id' => $original->resident_id,
                'officer_id' => $adminId,
                'type' => 'deposit',
                'total_amount' => -$original->total_amount,
                'balance_after' => 0,
                'reversal_of_id' => $originalId,
                'notes' => 'Koreksi benchmark',
                'created_at' => $reversalAt,
                'updated_at' => $reversalAt,
            ];
            foreach ($originalItems as $item) {
                $reversalItems[] = [
                    'id' => (string) Str::uuid(),
                    'transaction_id' => $reversalId,
                    'category_id' => $item->category_id,
                    'weight' => -$item->weight,
                    'price_per_unit_at_transaction' => $item->price_per_unit_at_transaction,
                    'subtotal' => -$item->subtotal,
                    'inventory_sequence' => null,
                    'created_at' => $reversalAt,
                    'updated_at' => $reversalAt,
                ];
            }
        }
        foreach (array_chunk($reversalTx, 250) as $chunk) {
            DB::table('transactions')->insert($chunk);
        }
        foreach (array_chunk($reversalItems, 500) as $chunk) {
            DB::table('transaction_items')->insert($chunk);
        }

        // Pencairan: 700 transaksi — 60% transfer_bank paid, 25% tunai legacy (payout_status null),
        // 10% pending, 5% requested.
        $withdrawals = [];
        for ($i = 0; $i < 700; $i++) {
            $residentId = $residentIds[($i * 7) % self::SCALE_RESIDENTS];
            $createdAt = $now->copy()->subDays(random_int(0, 179))->subHours(random_int(1, 10));
            $amount = random_int(20000, 300000);
            $bucket = $i % 20;
            // Semua kunci payout diisi eksplisit agar set kolom seragam dalam satu batch insert.
            $row = [
                'id' => (string) Str::uuid(),
                'resident_id' => $residentId,
                'officer_id' => $adminId,
                'type' => 'withdrawal',
                'total_amount' => $amount,
                'balance_after' => random_int(0, 200000),
                'notes' => 'Pencairan saldo tabungan sampah',
                'payout_status' => null,
                'payout_channel' => null,
                'payout_paid_at' => null,
                'payout_approved_at' => null,
                'payout_resolved_by' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
            if ($bucket < 12) {
                $row['payout_status'] = 'paid';
                $row['payout_channel'] = 'transfer_bank';
                $row['payout_paid_at'] = $createdAt->copy()->addDays(1);
                $row['payout_approved_at'] = $createdAt->copy()->addHours(3);
                $row['payout_resolved_by'] = $adminId;
            } elseif ($bucket < 17) {
                // Tunai lama: tidak ada payout status sama sekali.
            } elseif ($bucket < 19) {
                $row['payout_status'] = 'pending';
                $row['payout_channel'] = 'tunai';
                $row['payout_approved_at'] = $createdAt->copy()->addHours(2);
            } else {
                $row['payout_status'] = 'requested';
                $row['payout_channel'] = 'transfer_bank';
            }
            $withdrawals[] = $row;
            if (count($withdrawals) >= 250) {
                DB::table('transactions')->insert($withdrawals);
                $withdrawals = [];
            }
        }
        if ($withdrawals !== []) {
            DB::table('transactions')->insert($withdrawals);
        }

        // Penjualan pengepul: 45 penjualan, masing-masing 2-4 komoditas, dengan alokasi FIFO
        // yang bentuknya menyerupai produksi (lot terurut, rentang perseratus satuan).
        $saleRows = [];
        $saleItemRows = [];
        $consumedUpTo = []; // lot item id => hundredths consumed
        $saleSequence = 0;
        for ($sale = 0; $sale < 45; $sale++) {
            $saleId = (string) Str::uuid();
            $saleDate = $now->copy()->subDays(170 - $sale * 3)->toDateString();
            $saleCreatedAt = $now->copy()->subDays(170 - $sale * 3)->addHours(9);
            $saleSequence++;
            $itemCount = random_int(2, 4);
            $picked = array_rand(array_flip($categoryIds), $itemCount);
            $totalRevenue = 0;
            $totalCost = 0;
            $totalWeight = 0.0;

            foreach ((array) $picked as $categoryId) {
                // Jual ±55% stok rata-rata komoditas: 400-1200 perseratus per item.
                $remaining = random_int(2000, 30000);
                $allocations = [];
                $cost = 0;
                $unitPriceAcc = 0.0;
                foreach ($lotPool[$categoryId] ?? [] as $index => [$lotId, $size, $price, $lotAt]) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $start = $consumedUpTo[$lotId] ?? 0;
                    if ($start >= $size) {
                        continue;
                    }
                    $portion = min($size - $start, $remaining);
                    $end = $start + $portion;
                    $allocations[] = ['lot_id' => $lotId, 'start' => $start, 'end' => $end];
                    $cost += intdiv($end, 100) * $price + intdiv(($end % 100) * $price + 50, 100)
                        - (intdiv($start, 100) * $price + intdiv(($start % 100) * $price + 50, 100));
                    $unitPriceAcc += ($portion / max(1, $remaining + $portion)) * $price;
                    $consumedUpTo[$lotId] = $end;
                    $remaining -= $portion;
                }

                if ($allocations === []) {
                    continue;
                }

                $sold = array_sum(array_map(fn (array $range): int => $range['end'] - $range['start'], $allocations));
                $sellingPrice = (int) ($categoryPrices[$categoryId] * 1.4);
                $subtotal = intdiv($sold, 100) * $sellingPrice + intdiv(($sold % 100) * $sellingPrice + 50, 100);
                $totalRevenue += $subtotal;
                $totalCost += $cost;
                $totalWeight += $sold / 100;

                $saleItemRows[] = [
                    'id' => (string) Str::uuid(),
                    'offtaker_sale_id' => $saleId,
                    'category_id' => $categoryId,
                    'weight' => $sold / 100,
                    'selling_price_per_unit' => $sellingPrice,
                    'buying_price_per_unit' => $categoryPrices[$categoryId],
                    'subtotal' => $subtotal,
                    'cost_subtotal' => $cost,
                    'profit_subtotal' => $subtotal - $cost,
                    'inventory_allocations' => json_encode($allocations),
                    'created_at' => $saleCreatedAt,
                    'updated_at' => $saleCreatedAt,
                ];
            }

            if ($totalWeight <= 0) {
                continue;
            }

            $saleRows[] = [
                'id' => $saleId,
                'tenant_id' => $tenantId,
                'officer_id' => $officerId,
                'buyer_name' => 'Pengepul Benchmark '.($sale % 3 + 1),
                'sale_date' => $saleDate,
                'total_weight' => $totalWeight,
                'total_revenue' => $totalRevenue,
                'total_cost' => $totalCost,
                'gross_profit' => $totalRevenue - $totalCost,
                'inventory_sequence' => $saleSequence,
                'created_at' => $saleCreatedAt,
                'updated_at' => $saleCreatedAt,
            ];
        }
        foreach (array_chunk($saleRows, 100) as $chunk) {
            DB::table('offtaker_sales')->insert($chunk);
        }
        foreach (array_chunk($saleItemRows, 200) as $chunk) {
            DB::table('offtaker_sale_items')->insert($chunk);
        }

        // Opname: 12 penyesuaian (susut negatif dan kelebihan positif).
        $adjustments = [];
        for ($i = 0; $i < 12; $i++) {
            $categoryId = $categoryIds[$i];
            $negative = $i % 3 !== 0;
            $adjustments[] = [
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'category_id' => $categoryId,
                'officer_id' => $adminId,
                'system_weight' => 100,
                'counted_weight' => $negative ? 95 : 105,
                'weight' => $negative ? -5 : 5,
                'cost_value' => $negative ? 15000 : 0,
                'reason' => 'Opname benchmark',
                'inventory_allocations' => null,
                'created_at' => $now->copy()->subDays(random_int(5, 60)),
                'updated_at' => $now,
            ];
        }
        DB::table('stock_adjustments')->insert($adjustments);

        // Log audit 3.000 baris selama 6 bulan.
        $auditRows = [];
        $actions = ['RECORD_DEPOSIT', 'CONFIRM_WITHDRAWAL', 'UPDATE_PRICE', 'RECORD_OFFTAKER_SALE', 'RESIDENT_CHANGE_PIN', 'STOCK_ADJUSTMENT'];
        for ($i = 0; $i < 3000; $i++) {
            $auditRows[] = [
                'id' => (string) Str::uuid(),
                'actor_id' => $i % 2 === 0 ? $adminId : $officerId,
                'tenant_id' => $tenantId,
                'actor_name' => 'Aktor Benchmark',
                'action' => $actions[$i % count($actions)],
                'target_type' => 'transaction',
                'target_id' => (string) Str::uuid(),
                'details' => 'Aktivitas benchmark ke-'.$i,
                'ip_address' => '127.0.0.1',
                'created_at' => $now->copy()->subDays(random_int(0, 179))->subMinutes(random_int(0, 700)),
            ];
            if (count($auditRows) >= 500) {
                DB::table('audit_logs')->insert($auditRows);
                $auditRows = [];
            }
        }
        if ($auditRows !== []) {
            DB::table('audit_logs')->insert($auditRows);
        }

        // Pengajuan setoran: 80 pending + riwayat, untuk halaman timbang.
        $requestRows = [];
        for ($i = 0; $i < 80; $i++) {
            $requestRows[] = [
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'resident_id' => $residentIds[$i % self::SCALE_RESIDENTS],
                'items' => json_encode([['category_id' => $categoryIds[0], 'weight' => 2.5]]),
                'notes' => null,
                'status' => $i < 12 ? 'pending' : 'approved',
                'created_at' => $now->copy()->subDays(random_int(0, 30)),
                'updated_at' => $now,
            ];
        }
        DB::table('deposit_requests')->insert($requestRows);

        // Notifikasi untuk nasabah pertama (halaman pemberitahuan).
        $notificationRows = [];
        for ($i = 0; $i < 120; $i++) {
            $notificationRows[] = [
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\ResidentActivityNotification',
                'notifiable_type' => 'App\\Models\\Profile',
                'notifiable_id' => $residentIds[0],
                'data' => json_encode(['title' => 'Setoran dicatat', 'body' => 'Benchmark', 'url' => '/warga/riwayat']),
                'read_at' => $i % 3 === 0 ? null : $now,
                'created_at' => $now->copy()->subDays(random_int(0, 90)),
                'updated_at' => $now,
            ];
        }
        DB::table('notifications')->insert($notificationRows);

        return [
            'tenant_id' => $tenantId,
            'admin_id' => $adminId,
            'officer_id' => $officerId,
            'resident_id' => $residentIds[0],
            'category_ids' => $categoryIds,
        ];
    }

    /** Ringkasan volume dataset untuk dilampirkan pada laporan benchmark. */
    public static function volumeSummary(): array
    {
        return [
            'profiles' => DB::table('profiles')->count(),
            'transactions' => DB::table('transactions')->count(),
            'transaction_items' => DB::table('transaction_items')->count(),
            'offtaker_sales' => DB::table('offtaker_sales')->count(),
            'offtaker_sale_items' => DB::table('offtaker_sale_items')->count(),
            'stock_adjustments' => DB::table('stock_adjustments')->count(),
            'audit_logs' => DB::table('audit_logs')->count(),
            'deposit_requests' => DB::table('deposit_requests')->count(),
        ];
    }
}
