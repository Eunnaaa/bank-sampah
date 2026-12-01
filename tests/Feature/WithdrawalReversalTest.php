<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Transaction;
use App\Services\CashBookService;
use Tests\TestCase;

class WithdrawalReversalTest extends TestCase
{
    public function test_admin_reverses_a_payout_confirmed_by_mistake_once_and_the_balance_returns(): void
    {
        [$admin, $resident, $paid] = $this->paidWithdrawal();
        $cashBefore = app(CashBookService::class)->summary($admin->tenant_id)['cash'];
        $payload = ['reason' => 'Salah klik, dana belum diserahkan', 'admin_password' => 'admin123456'];

        $this->actingAs($admin)->post(route('admin.withdrawals.reverse', $paid), $payload)->assertSessionHas('success');
        $this->post(route('admin.withdrawals.reverse', $paid), $payload)->assertSessionHas('success');

        $reversal = Transaction::where('reversal_of_id', $paid->id)->sole();
        $this->assertSame([-7000, 20000], [$reversal->total_amount, (int) $resident->fresh()->balance]);
        $this->assertSame($cashBefore + 7000, app(CashBookService::class)->summary($admin->tenant_id)['cash']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REVERSE_WITHDRAWAL', 'target_id' => $reversal->id]);
        $this->assertStringContainsString('KOREKSI_PENCAIRAN', $this->get(route('admin.reports.export-ledger', ['period' => 'all']))->streamedContent());
    }

    public function test_reversal_requires_the_admin_password_and_is_refused_for_officers_and_pending_payouts(): void
    {
        [$admin, $resident, $paid] = $this->paidWithdrawal();
        $pending = Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 1000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);

        $this->actingAs($admin)->post(route('admin.withdrawals.reverse', $paid), ['reason' => 'Salah', 'admin_password' => 'keliru'])
            ->assertSessionHasErrors(['admin_password' => 'Kata sandi pengurus tidak sesuai.']);
        $this->post(route('admin.withdrawals.reverse', $pending), ['reason' => 'Salah', 'admin_password' => 'admin123456'])->assertNotFound();
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->post(route('admin.withdrawals.reverse', $paid), ['reason' => 'Salah', 'admin_password' => 'petugas123456'])->assertForbidden();

        $this->assertSame(13000, (int) $resident->fresh()->balance);
        $this->assertFalse(Transaction::where('reversal_of_id', $paid->id)->exists());
    }

    /**
     * @return array{0: Profile, 1: Profile, 2: Transaction}
     */
    private function paidWithdrawal(): array
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 13000]);
        $paid = Transaction::create(['resident_id' => $resident->id, 'officer_id' => $admin->id, 'type' => 'withdrawal', 'total_amount' => 7000,
            'payout_status' => 'paid', 'payout_channel' => 'tunai', 'payout_paid_at' => now(), 'balance_after' => 13000]);

        return [$admin, $resident, $paid];
    }
}
