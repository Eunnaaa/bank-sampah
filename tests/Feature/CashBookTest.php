<?php

namespace Tests\Feature;

use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\Transaction;
use Tests\TestCase;

class CashBookTest extends TestCase
{
    public function test_cash_balance_combines_sales_manual_entries_and_paid_withdrawals_and_separates_resident_money(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 30000]);
        OfftakerSale::create(['tenant_id' => $admin->tenant_id, 'buyer_name' => 'Pengepul', 'sale_date' => now()->toDateString(),
            'total_weight' => 10, 'total_revenue' => 100000, 'total_cost' => 60000, 'gross_profit' => 40000]);
        Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 20000, 'payout_status' => 'paid', 'payout_channel' => 'tunai', 'payout_paid_at' => now()]);
        Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 5000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);
        Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 3000, 'payout_status' => 'paid', 'payout_channel' => 'sedekah', 'payout_paid_at' => now()]);
        $this->actingAs($admin);

        $this->post(route('admin.cash.store'), ['direction' => 'income', 'category' => 'modal', 'amount' => 50000, 'entry_date' => now('Asia/Jakarta')->toDateString()])->assertSessionHasNoErrors();
        $this->post(route('admin.cash.store'), ['direction' => 'expense', 'category' => 'angkut', 'amount' => 15000, 'entry_date' => now('Asia/Jakarta')->toDateString(), 'notes' => 'Sewa pikap'])->assertSessionHasNoErrors();

        $this->get(route('admin.cash.index'))->assertOk()
            ->assertSee('Sewa pikap')
            ->assertViewHas('summary', fn (array $summary): bool => [$summary['cash'], $summary['liabilities'], $summary['free'], $summary['donations']]
                === [100000 + 50000 - 20000 - 15000, 30000 + 5000, 115000 - 35000, 3000]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RECORD_CASH_ENTRY', 'tenant_id' => $admin->tenant_id]);
    }

    public function test_cash_entry_category_must_match_its_direction_and_officers_cannot_use_the_cash_book(): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post(route('admin.cash.store'), ['direction' => 'income', 'category' => 'angkut', 'amount' => 1000, 'entry_date' => now()->toDateString()])
            ->assertSessionHasErrors(['category' => 'Pilih kategori yang sesuai dengan jenis catatan.']);
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route('admin.cash.index'))->assertForbidden();

        $this->assertDatabaseCount('cash_entries', 0);
    }
}
