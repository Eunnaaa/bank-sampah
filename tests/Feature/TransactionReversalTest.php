<?php

namespace Tests\Feature;

use App\Actions\RecordDepositAction;
use App\Models\AuditLog;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\WasteCategory;
use App\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransactionReversalTest extends TestCase
{
    public function test_reversing_a_deposit_records_one_linked_entry_and_preserves_the_original_receipt(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 23:59:00', 'Asia/Jakarta')->utc());
        $original = $this->deposit($resident, $admin, $category, 2);
        $originalReceipt = $original->receiptData();
        $category->update(['price_per_unit' => 7500]);
        $this->travel(2)->minutes();

        $showUrl = route('admin.deposits.reversal.show', $original);
        $storeUrl = route('admin.deposits.reversal.store', $original);
        $this->actingAs($admin)->get('/admin/laporan?period=all')
            ->assertOk()->assertSee($showUrl);
        $this->get($showUrl)->assertOk()->assertSee('Alasan koreksi');
        $this->from($showUrl)->post($storeUrl)->assertSessionHasErrors('reason');
        $this->assertDatabaseCount('transactions', 1);

        $this->post($storeUrl, ['reason' => 'Berat salah tercatat'])->assertRedirect($showUrl);
        $this->post($storeUrl, ['reason' => 'Ulang kirim'])->assertRedirect($showUrl);
        $reversal = $original->reversal()->sole();

        $this->assertSame(0, (int) $resident->fresh()->balance);
        $this->assertSame(-8000, $reversal->total_amount);
        $this->assertSame('Berat salah tercatat', $reversal->notes);
        $this->assertSame($originalReceipt, $original->fresh()->receiptData());
        $this->assertSame('-2.00', $reversal->items()->sole()->weight);
        $this->assertSame(4000, $reversal->items()->sole()->price_per_unit_at_transaction);
        $this->assertSame(0.0, $this->stock($category));
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REVERSE_DEPOSIT', 'target_id' => $reversal->id, 'actor_id' => $admin->id]);
        $this->get($showUrl)->assertOk()->assertSee('Koreksi Tercatat')->assertSee($reversal->id);

        $csv = $this->get('/admin/laporan/export-ledger?period=today&type=deposit')->assertOk()->streamedContent();
        $this->assertStringContainsString('KOREKSI_SETORAN', $csv);
        $this->assertStringContainsString(',-8000,', $csv);
        $this->assertStringContainsString($original->id, $csv);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get('/warga/riwayat')
            ->assertOk()->assertSee('Koreksi Setoran')->assertSee('-Rp 8.000');
        $this->getJson(route('warga.transactions.show', $reversal))->assertOk()
            ->assertJsonPath('data.reversalOfId', $original->id)->assertJsonPath('data.totalAmount', -8000);
    }

    public function test_deposit_correction_rejects_consumed_fifo_lots_even_when_newer_stock_is_available(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $consumed = $this->deposit($resident, $admin, $category, 4);
        $unused = $this->deposit($resident, $admin, $category, 5);
        $this->sell($admin, $category, 2);

        $this->post(route('admin.deposits.reversal.store', $consumed), ['reason' => 'Timbangan salah'])
            ->assertSessionHasErrors('reason');
        $this->assertNull($consumed->reversal()->first());
        $this->assertSame(36000, (int) $resident->fresh()->balance);
        $this->assertSame(7.0, $this->stock($category));

        $this->post(route('admin.deposits.reversal.store', $unused), ['reason' => 'Setoran dicatat dua kali'])
            ->assertSessionHasNoErrors();
        $this->assertSame(16000, (int) $resident->fresh()->balance);
        $this->assertSame(2.0, $this->stock($category));
    }

    public function test_deposit_correction_cannot_overdraw_the_resident_balance(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $original = $this->deposit($resident, $admin, $category, 2);
        $resident->update(['balance' => 7999]);

        $this->actingAs($admin)->post(route('admin.deposits.reversal.store', $original), ['reason' => 'Timbangan salah'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(7999, (int) $resident->fresh()->balance);
        $this->assertSame(2.0, $this->stock($category));
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_deposit_correction_rolls_back_if_the_audit_record_cannot_be_saved(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $original = $this->deposit($resident, $admin, $category, 2);
        Event::listen('eloquent.creating: '.AuditLog::class, function (AuditLog $log): void {
            if ($log->action === 'REVERSE_DEPOSIT') {
                throw new \RuntimeException('Simulated audit persistence failure.');
            }
        });

        $this->actingAs($admin)->postJson(route('admin.deposits.reversal.store', $original), ['reason' => 'Timbangan salah'])
            ->assertServerError();
        $this->assertSame(8000, (int) $resident->fresh()->balance);
        $this->assertSame(2.0, $this->stock($category));
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('transaction_items', 1);
    }

    public function test_sale_correction_restores_stock_and_original_costs_in_reverse_recording_order(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $this->freezeSecond();
        $this->deposit($resident, $admin, $category, 3);
        $category->update(['price_per_unit' => 6000]);
        $this->deposit($resident, $admin, $category, 3);
        $first = $this->sell($admin, $category, 2);
        $second = $this->sell($admin, $category, 3);

        $this->post(route('admin.sales.reverse', $first), ['reason' => 'Pencatatan ganda'])
            ->assertSessionHasErrors('reason');
        $this->assertSame(1.0, $this->stock($category));
        $this->assertNull($first->reversal()->first());

        $this->get(route('admin.sales.show', $second))->assertOk()->assertSee('Balik Penjualan');
        $url = route('admin.sales.reverse', $second);
        $this->from(route('admin.sales.show', $second))->post($url)->assertSessionHasErrors('reason');
        $this->post($url, ['reason' => 'Penjualan kedua batal'])->assertSessionHasNoErrors();
        $reversal = $second->reversal()->sole();
        $this->post($url, ['reason' => 'Ulang kirim'])->assertRedirect(route('admin.sales.show', $reversal));
        $this->get(route('admin.sales.show', $reversal))->assertOk()->assertSee('BUKTI KOREKSI PENJUALAN')->assertSee('Penjualan kedua batal');
        $this->get(route('admin.sales.show', $second))->assertOk()->assertSee('Lihat nota koreksi');

        $this->assertSame(16000, $second->fresh()->total_cost);
        $this->assertSame(-16000, $reversal->total_cost);
        $this->assertSame(-24000, $reversal->total_revenue);
        $this->assertSame(-8000, $reversal->gross_profit);
        $this->assertSame(4.0, $this->stock($category));
        $this->assertDatabaseCount('offtaker_sales', 3);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REVERSE_OFFTAKER_SALE', 'target_id' => $reversal->id]);
        $this->get(route('admin.sales.index'))->assertOk()
            ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['total_offtaker_revenue'] === 16000);
        $this->assertSame(16000, $this->sell($admin, $category, 3)->total_cost);
    }

    public function test_corrections_require_a_same_rt_admin(): void
    {
        [$admin, $resident, $category] = $this->fixture();
        $original = $this->deposit($resident, $admin, $category, 2);
        $sale = $this->sell($admin, $category, 1);
        $depositUrl = route('admin.deposits.reversal.store', $original);
        $saleUrl = route('admin.sales.reverse', $sale);

        $officer = Profile::where('role', 'officer')->firstOrFail();
        $this->actingAs($officer)->post($depositUrl, ['reason' => 'Salah'])->assertForbidden();
        $this->post($saleUrl, ['reason' => 'Salah'])->assertForbidden();

        $tenant = Tenant::create(['code' => 'rt-koreksi', 'name' => 'RT Lain', 'rt' => '10', 'rw' => '08']);
        $otherAdmin = $admin->replicate()->fill(['tenant_id' => $tenant->id, 'phone_number' => '081800000140']);
        $otherAdmin->save();
        $this->actingAs($otherAdmin)->get(route('admin.deposits.reversal.show', $original))->assertNotFound();
        $this->post($depositUrl, ['reason' => 'Salah'])->assertNotFound();
        $this->post($saleUrl, ['reason' => 'Salah'])->assertNotFound();

        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('offtaker_sales', 1);
    }

    /** @return array{Profile, Profile, WasteCategory} */
    private function fixture(): array
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->firstOrFail();
        $category = WasteCategory::forTenant($admin->tenant_id)->where('unit', 'kg')->firstOrFail();
        $category->update(['price_per_unit' => 4000]);

        return [$admin, $resident, $category];
    }

    private function deposit(Profile $resident, Profile $admin, WasteCategory $category, int $weight): Transaction
    {
        $result = app(RecordDepositAction::class)->execute($resident->id, $admin->id, [
            ['category_id' => $category->id, 'weight' => $weight],
        ]);

        return Transaction::findOrFail($result['transaction_id']);
    }

    private function sell(Profile $admin, WasteCategory $category, int $weight): OfftakerSale
    {
        $requestId = (string) Str::uuid();
        $this->actingAs($admin)->post(route('admin.sales.store'), [
            'request_id' => $requestId,
            'buyer_name' => 'Pengepul Uji',
            'sale_date' => now(config('app.business_timezone'))->toDateString(),
            'items' => [['category_id' => $category->id, 'weight' => $weight, 'selling_price_per_unit' => 8000]],
        ])->assertSessionHasNoErrors();

        return OfftakerSale::where('request_id', $requestId)->firstOrFail();
    }

    private function stock(WasteCategory $category): float
    {
        return app(InventoryService::class)->getInventorySummary($category->tenant_id)
            ->firstWhere('category_id', $category->id)['stock_weight'];
    }
}
