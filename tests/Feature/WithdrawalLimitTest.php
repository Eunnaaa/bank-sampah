<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class WithdrawalLimitTest extends TestCase
{
    public function test_admin_sets_and_clears_the_rt_withdrawal_limits(): void
    {
        $tenant = $this->tenant();
        $this->actingAs($this->admin());

        $this->put(route('admin.withdrawals.limits'), ['withdrawal_min_amount' => 10000, 'withdrawal_daily_limit' => 50000])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([10000, 50000], [$tenant->fresh()->withdrawal_min_amount, $tenant->fresh()->withdrawal_daily_limit]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'UPDATE_WITHDRAWAL_LIMITS', 'target_id' => $tenant->id]);

        $this->put(route('admin.withdrawals.limits'), ['withdrawal_min_amount' => '', 'withdrawal_daily_limit' => ''])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$tenant->fresh()->withdrawal_min_amount, $tenant->fresh()->withdrawal_daily_limit]);
    }

    public function test_daily_limit_cannot_be_lower_than_the_minimum(): void
    {
        $this->actingAs($this->admin())
            ->put(route('admin.withdrawals.limits'), ['withdrawal_min_amount' => 20000, 'withdrawal_daily_limit' => 10000])
            ->assertSessionHasErrors(['withdrawal_daily_limit' => 'Batas harian tidak boleh lebih kecil dari nominal minimum.']);

        $this->assertNull($this->tenant()->fresh()->withdrawal_daily_limit);
    }

    public function test_officer_cannot_change_withdrawal_limits(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->put(route('admin.withdrawals.limits'), ['withdrawal_min_amount' => 1])
            ->assertForbidden();

        $this->assertNull($this->tenant()->fresh()->withdrawal_min_amount);
    }

    public function test_resident_sees_and_must_meet_the_configured_minimum_amount(): void
    {
        $this->tenant()->update(['withdrawal_min_amount' => 50000]);
        $resident = $this->signedInResident(111000);

        $this->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('Minimal Rp 50.000, kecuali mencairkan seluruh sisa saldo.');

        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(49999))
            ->assertSessionHasErrors(['amount' => 'Nominal pencairan minimal Rp 50.000, kecuali untuk mencairkan seluruh sisa saldo.']);
        $this->assertFalse($resident->transactions()->exists());

        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(50000))->assertSessionHasNoErrors();
        $this->assertSame(50000, $resident->transactions()->sole()->total_amount);
    }

    public function test_resident_may_withdraw_a_whole_balance_below_the_minimum(): void
    {
        $this->tenant()->update(['withdrawal_min_amount' => 10000]);
        $this->signedInResident(8000);

        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(8000))
            ->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_daily_limit_counts_todays_held_and_paid_withdrawals_but_not_cancelled_ones(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 20:00:00', 'Asia/Jakarta'));
        $this->tenant()->update(['withdrawal_daily_limit' => 20000]);
        $resident = $this->signedInResident(100000);
        $this->withdrawal($resident, 8000, Transaction::PAYOUT_PENDING, '2026-11-15 00:30:00');
        $this->withdrawal($resident, 7000, Transaction::PAYOUT_PAID, '2026-11-15 09:00:00');
        $this->withdrawal($resident, 9000, Transaction::PAYOUT_CANCELLED, '2026-11-15 10:00:00');
        $this->withdrawal($resident, 15000, Transaction::PAYOUT_PAID, '2026-11-14 23:30:00');

        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(6000))
            ->assertSessionHasErrors('payout');

        $this->get(route('warga.withdrawals.index'))->assertOk()->assertSee('Sisa batas hari ini: Rp 5.000');
    }

    public function test_reversing_a_previous_days_withdrawal_does_not_raise_todays_limit(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-16 10:00:00', 'Asia/Jakarta'));
        $this->tenant()->update(['withdrawal_daily_limit' => 20000]);
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $this->withdrawal($resident, 15000, Transaction::PAYOUT_PAID, '2026-11-15 09:00:00');
        $this->actingAs($this->admin())->post(route('admin.withdrawals.reverse', Transaction::where('resident_id', $resident->id)->sole()), [
            'reason' => 'Dana belum diserahkan', 'admin_password' => 'admin123456',
        ])->assertSessionHas('success');
        $this->signedInResident(100000);

        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(20001))
            ->assertSessionHasErrors(['amount' => 'Pencairan dibatasi Rp 20.000 per warga per hari. Sisa batas hari ini Rp 20.000.']);
    }

    public function test_admin_approval_rechecks_the_limit_set_after_the_request(): void
    {
        $resident = $this->signedInResident(30000);
        $this->post(route('warga.withdrawals.store'), $this->withdrawalPayload(12000))->assertSessionHasNoErrors();
        $payout = $resident->transactions()->sole();
        $this->tenant()->update(['withdrawal_daily_limit' => 10000]);

        $this->actingAs($this->admin())->post(route('admin.withdrawals.decide', $payout), ['decision' => 'approve'])
            ->assertSessionHasErrors(['amount' => 'Pencairan dibatasi Rp 10.000 per warga per hari. Sisa batas hari ini Rp 10.000.']);

        $this->assertSame(30000, (int) $resident->fresh()->balance);
        $this->assertSame(Transaction::PAYOUT_REQUESTED, $payout->fresh()->payout_status);
    }

    private function tenant(): Tenant
    {
        return Tenant::where('code', 'bs-rt05-rw08')->firstOrFail();
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    private function signedInResident(int $balance): Profile
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => $balance]);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        return $resident;
    }

    /**
     * @return array<string, int|string>
     */
    private function withdrawalPayload(int $amount): array
    {
        return ['amount' => $amount, 'current_pin' => '1234'];
    }

    private function withdrawal(Profile $resident, int $amount, string $status, string $jakartaTime): void
    {
        $createdAt = CarbonImmutable::parse($jakartaTime, 'Asia/Jakarta')->utc();
        $transaction = Transaction::create([
            'resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => $amount,
            'payout_status' => $status, 'payout_channel' => 'tunai',
        ]);
        $transaction->forceFill(['created_at' => $createdAt])->save();
    }
}
