<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Tests\TestCase;

class WithdrawalHistoryTest extends TestCase
{
    public function test_admin_reviews_pending_payouts_and_resolved_history_with_who_resolved_them(): void
    {
        $admin = $this->admin();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 100000]);

        $pending = $this->holdWithdrawal($resident, 30000, ['channel' => 'ewallet', 'channel_label' => 'DANA (081344445555) a.n Budi Santoso']);
        $paid = $this->holdWithdrawal($resident, 20000);
        $cancelled = $this->holdWithdrawal($resident, 10000);
        $this->post(route('admin.withdrawals.resolve', $paid), ['status' => 'paid'])->assertSessionHasNoErrors();
        $this->post(route('admin.withdrawals.resolve', $cancelled), ['status' => 'cancelled', 'reason' => 'Rekening tujuan salah ketik'])
            ->assertSessionHasNoErrors();

        $this->get(route('admin.withdrawals.index'))->assertOk()
            ->assertSee('DANA (081344445555) a.n Budi Santoso')
            ->assertSee('Rekening tujuan salah ketik')
            ->assertViewHas('pendingPayouts', fn ($payouts): bool => $payouts->pluck('id')->all() === [$pending->id])
            ->assertViewHas('history', fn ($history): bool => $this->ids($history) === [$cancelled->id, $paid->id]);
        $this->get(route('admin.withdrawals.index', ['status' => 'cancelled']))
            ->assertViewHas('history', fn ($history): bool => $this->ids($history) === [$cancelled->id]);
        $this->get(route('admin.withdrawals.index', ['status' => 'paid']))
            ->assertViewHas('history', fn ($history): bool => $this->ids($history) === [$paid->id]);

        $this->assertSame($admin->id, $paid->fresh()->payout_resolved_by);
        $this->assertSame($admin->id, $cancelled->fresh()->payout_resolved_by);
        $this->assertNotNull($cancelled->fresh()->payout_cancelled_at);
        $this->assertNull($paid->fresh()->payout_cancelled_at);
        $this->assertStringContainsString('Rekening tujuan salah ketik', AuditLog::where('action', 'CANCEL_WITHDRAWAL')->sole()->details);
    }

    public function test_cancelling_a_payout_without_a_reason_keeps_the_balance_held(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 5000]);
        $payout = $this->holdWithdrawal($resident, 2000);

        $this->post(route('admin.withdrawals.resolve', $payout), ['status' => 'cancelled', 'reason' => ' '])
            ->assertSessionHasErrors(['reason' => 'Tulis alasan pembatalan agar warga tahu penyebabnya.']);

        $this->assertSame(Transaction::PAYOUT_PENDING, $payout->fresh()->payout_status);
        $this->assertSame(3000, (int) $resident->fresh()->balance);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'CANCEL_WITHDRAWAL']);
    }

    public function test_officer_cannot_open_the_withdrawals_page(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->get(route('admin.withdrawals.index'))
            ->assertForbidden();
    }

    public function test_withdrawals_page_hides_payouts_from_other_tenants(): void
    {
        $otherResident = Profile::factory()->create(['full_name' => 'Warga RT Sebelah']);
        Transaction::create([
            'resident_id' => $otherResident->id, 'type' => 'withdrawal', 'total_amount' => 7000,
            'payout_status' => Transaction::PAYOUT_PENDING, 'payout_channel' => 'tunai',
        ]);

        $this->actingAs($this->admin())->get(route('admin.withdrawals.index'))->assertOk()
            ->assertDontSee('Warga RT Sebelah')
            ->assertViewHas('pendingPayouts', fn ($payouts): bool => $payouts->isEmpty());
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    /**
     * @param  array<string, string>  $channel
     */
    private function holdWithdrawal(Profile $resident, int $amount, array $channel = []): Transaction
    {
        $code = Str::upper(Str::random(12));
        $resident->withdrawal_approval = [
            'code_hash' => hash('sha256', $code), 'amount' => $amount,
            'approved_at' => now()->toIso8601String(), 'expires_at' => now()->addMinutes(10)->toIso8601String(),
        ] + $channel;
        $resident->save();
        $existing = Transaction::pluck('id');

        $this->actingAs($this->admin())->post(route('admin.residents.withdraw'), [
            'request_id' => (string) Str::uuid(), 'resident_id' => $resident->id, 'amount' => $amount,
            'authorization_code' => $code, 'admin_password' => 'admin123456',
        ])->assertRedirect(route('admin.withdrawals.index'));

        return Transaction::whereKeyNot($existing)->sole();
    }

    /**
     * @return list<string>
     */
    private function ids(LengthAwarePaginator $transactions): array
    {
        return $transactions->getCollection()->pluck('id')->all();
    }
}
