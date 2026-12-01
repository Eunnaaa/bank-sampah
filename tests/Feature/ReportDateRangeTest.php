<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ReportDateRangeTest extends TestCase
{
    public function test_admin_reports_only_transactions_inside_the_jakarta_date_range(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Jakarta'));
        $outsideBefore = $this->deposit(1000, '2026-10-31 23:30');
        $insideFirst = $this->deposit(2000, '2026-11-01 00:10');
        $insideLast = $this->deposit(4000, '2026-11-30 23:50');
        $outsideAfter = $this->deposit(8000, '2026-12-01 00:05');
        $range = ['period' => 'range', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $admin = Profile::where('role', 'admin')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.reports.index', $range))->assertOk()
            ->assertViewHas('totalDeposit', 6000)
            ->assertSee('01 Nov 2026 s.d. 30 Nov 2026');
        $csv = $this->get(route('admin.reports.export-ledger', $range))->assertOk()->streamedContent();

        $this->assertStringContainsString($insideFirst->id, $csv);
        $this->assertStringContainsString($insideLast->id, $csv);
        $this->assertStringNotContainsString($outsideBefore->id, $csv);
        $this->assertStringNotContainsString($outsideAfter->id, $csv);
        $this->get(route('admin.reports.index', ['period' => 'year']))->assertOk()->assertViewHas('totalDeposit', 15000);
    }

    public function test_range_needs_valid_dates_in_order(): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->get(route('admin.reports.index', ['period' => 'range', 'from' => '2026-11-30', 'to' => '2026-11-01']))
            ->assertSessionHasErrors(['to' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);
        $this->get(route('admin.reports.index', ['period' => 'range']))->assertSessionHasErrors(['from', 'to']);
    }

    private function deposit(int $amount, string $jakartaTime): Transaction
    {
        $transaction = Transaction::create([
            'resident_id' => Profile::where('role', 'resident')->value('id'), 'type' => 'deposit', 'total_amount' => $amount,
        ]);
        $transaction->forceFill(['created_at' => CarbonImmutable::parse($jakartaTime, 'Asia/Jakarta')->utc()])->save();

        return $transaction;
    }
}
