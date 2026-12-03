<?php

namespace Tests\Feature;

use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    public function test_shrinkage_removes_the_oldest_stock_first_and_later_sales_use_the_remaining_lots(): void
    {
        $category = $this->plastic();
        $this->deposit($category, '10');
        $category->update(['price_per_unit' => 5000]);
        $this->deposit($category, '5');

        $this->actingAs($this->admin())->post(route('admin.stock-adjustments.store'), [
            'category_id' => $category->id, 'counted_weight' => '12', 'reason' => 'Plastik basah menyusut',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $adjustment = StockAdjustment::sole();
        $this->assertSame(['-3.00', 10500], [$adjustment->weight, $adjustment->cost_value]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'STOCK_ADJUSTMENT', 'target_id' => $adjustment->id]);
        $this->get(route('admin.sales.index'))->assertOk()
            ->assertViewHas('inventorySummary', fn ($summary): bool => $summary->firstWhere('category_id', $category->id)['stock_weight'] === 12.0);

        $this->sell($category, '8');
        $this->assertSame(7 * 3500 + 5000, OfftakerSale::sole()->total_cost);
    }

    public function test_surplus_found_during_a_count_is_sold_last_at_no_cost(): void
    {
        $category = $this->plastic();
        $this->deposit($category, '2');

        $this->actingAs($this->admin())->post(route('admin.stock-adjustments.store'), [
            'category_id' => $category->id, 'counted_weight' => '3', 'reason' => 'Timbangan setoran lama kurang',
        ])->assertSessionHasNoErrors();
        $this->sell($category, '3');

        $this->assertSame(['1.00', 0], [StockAdjustment::sole()->weight, StockAdjustment::sole()->cost_value]);
        $this->assertSame(2 * 3500, OfftakerSale::sole()->total_cost);
    }

    public function test_a_count_without_difference_is_rejected_and_officers_cannot_record_counts(): void
    {
        $category = $this->plastic();
        $this->deposit($category, '4');
        $payload = ['category_id' => $category->id, 'counted_weight' => '4', 'reason' => 'Opname bulanan'];

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->post(route('admin.stock-adjustments.store'), $payload)->assertForbidden();
        $this->actingAs($this->admin())->post(route('admin.stock-adjustments.store'), $payload)
            ->assertSessionHasErrors(['counted_weight' => 'Stok fisik sama dengan stok sistem. Tidak ada selisih yang perlu dicatat.']);

        $this->assertDatabaseCount('stock_adjustments', 0);
    }

    public function test_a_deposit_consumed_by_shrinkage_cannot_be_reversed(): void
    {
        $category = $this->plastic();
        $deposit = $this->deposit($category, '2');
        $this->actingAs($this->admin())->post(route('admin.stock-adjustments.store'), [
            'category_id' => $category->id, 'counted_weight' => '0', 'reason' => 'Hilang terbawa banjir',
        ])->assertSessionHasNoErrors();

        $this->post(route('admin.deposits.reversal.store', $deposit), ['reason' => 'Salah timbang'])
            ->assertSessionHasErrors('reason');
        $this->assertFalse($deposit->reversal()->exists());
    }

    public function test_category_with_only_stock_count_history_is_disabled_instead_of_deleted(): void
    {
        $category = $this->categoryWithOnlySurplus();

        $this->delete(route('admin.categories.destroy', $category))->assertSessionHas('success');

        $this->assertFalse($category->fresh()->is_active);
    }

    public function test_unit_of_a_category_with_stock_count_history_cannot_change(): void
    {
        $category = $this->categoryWithOnlySurplus();

        $this->put(route('admin.categories.update', $category), ['name' => $category->name, 'unit' => 'liter', 'price_per_unit' => $category->price_per_unit])
            ->assertSessionHasErrors('unit');

        $this->assertSame('kg', $category->fresh()->unit);
    }

    private function categoryWithOnlySurplus(): WasteCategory
    {
        $category = WasteCategory::factory()->create(['tenant_id' => $this->admin()->tenant_id, 'unit' => 'kg']);
        $this->actingAs($this->admin())->post(route('admin.stock-adjustments.store'), [
            'category_id' => $category->id, 'counted_weight' => '5', 'reason' => 'Ditemukan stok lama',
        ])->assertSessionHas('success');

        return $category;
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    private function plastic(): WasteCategory
    {
        return WasteCategory::where('name', 'like', 'Plastik PET%')->firstOrFail();
    }

    private function deposit(WasteCategory $category, string $weight): Transaction
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $response = $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->postJson(route('admin.weighing.store'), [
            'resident_id' => $resident->id, 'request_id' => (string) Str::uuid(),
            'items' => [['category_id' => $category->id, 'weight' => $weight]],
        ])->assertOk();

        return Transaction::findOrFail($response->json('data.transaction_id'));
    }

    private function sell(WasteCategory $category, string $weight): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->post(route('admin.sales.store'), [
            'request_id' => (string) Str::uuid(), 'buyer_name' => 'Pengepul Uji', 'sale_date' => now('Asia/Jakarta')->toDateString(),
            'items' => [['category_id' => $category->id, 'weight' => $weight, 'selling_price_per_unit' => 6000]],
        ])->assertSessionHasNoErrors();
    }
}
