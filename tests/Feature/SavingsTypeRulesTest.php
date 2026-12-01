<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\TestCase;

class SavingsTypeRulesTest extends TestCase
{
    public function test_eid_savings_can_only_be_withdrawn_inside_the_window_set_by_the_admin(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Jakarta'));
        $resident = $this->resident('eid', 50000);
        $this->issueWithdrawalKey($resident);
        $payload = ['amount' => 10000, 'current_pin' => '1234', 'withdrawal_key' => self::WITHDRAWAL_KEY];
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post(route('warga.withdrawals.authorize'), $payload)
            ->assertSessionHasErrors(['amount' => 'Tabungan Hari Raya belum dibuka untuk dicairkan. Pengurus RT akan mengumumkan periodenya.']);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->put(route('admin.withdrawals.limits'), [
            'eid_withdrawal_opens_on' => '2026-12-05', 'eid_withdrawal_closes_on' => '2026-12-20',
        ])->assertSessionHasNoErrors();
        $this->actingAs($resident)->post(route('warga.withdrawals.authorize'), $payload)
            ->assertSessionHasErrors(['amount' => 'Tabungan Hari Raya hanya dapat dicairkan pada 05 Des 2026 s.d. 20 Des 2026.']);

        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:00', 'Asia/Jakarta'));
        $this->post(route('warga.withdrawals.authorize'), $payload)->assertSessionHasNoErrors()->assertSessionHas('withdrawal_code');
    }

    public function test_admin_hold_rejects_an_eid_withdrawal_after_the_window_closes(): void
    {
        $resident = $this->resident('eid', 50000);
        Tenant::whereKey($resident->tenant_id)->update(['eid_withdrawal_opens_on' => now()->subDays(10)->toDateString(), 'eid_withdrawal_closes_on' => now()->subDay()->toDateString()]);
        $code = $this->approveWithdrawal($resident, 10000);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post(route('admin.residents.withdraw'), [
            'request_id' => (string) Str::uuid(), 'resident_id' => $resident->id, 'amount' => 10000, 'authorization_code' => $code, 'admin_password' => 'admin123456',
        ])->assertSessionHas('error');

        $this->assertSame(50000, (int) $resident->fresh()->balance);
    }

    public function test_charity_resident_donates_balance_to_the_rt_with_their_pin(): void
    {
        $resident = $this->resident('charity', 12000);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->post(route('warga.donations.store'), ['amount' => 5000, 'current_pin' => '1234'])
            ->assertSessionHas('success');

        $donation = Transaction::where('resident_id', $resident->id)->sole();
        $this->assertSame([7000, 'sedekah', 'paid', 5000], [(int) $resident->fresh()->balance, $donation->payout_channel, $donation->payout_status, $donation->total_amount]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_DONATE_BALANCE', 'actor_id' => $resident->id]);
        $this->get(route('warga.riwayat'))->assertOk()->assertSee('Sedekah ke Kas RT');
    }

    public function test_donation_needs_the_correct_pin_and_a_charity_savings_type(): void
    {
        $charity = $this->resident('charity', 12000);
        $this->actingAs($charity)->withSession(['resident_id' => $charity->id])
            ->post(route('warga.donations.store'), ['amount' => 5000, 'current_pin' => '9999'])
            ->assertSessionHasErrors('current_pin', errorBag: 'donation');

        $regular = $this->resident('regular', 12000, '081377001122');
        $this->actingAs($regular)->withSession(['resident_id' => $regular->id])
            ->post(route('warga.donations.store'), ['amount' => 5000, 'current_pin' => '1234'])
            ->assertForbidden();

        $this->assertDatabaseCount('transactions', 0);
    }

    private function resident(string $savingsType, int $balance, ?string $phone = null): Profile
    {
        $resident = $phone
            ? Profile::factory()->create(['tenant_id' => Profile::where('role', 'admin')->value('tenant_id'), 'phone_number' => $phone])
            : Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['savings_type' => $savingsType, 'balance' => $balance]);

        return $resident;
    }
}
