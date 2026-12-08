<?php

namespace Tests\Feature;

use App\Models\CashEntry;
use App\Models\Profile;
use App\Models\Transaction;
use App\Services\CashBookService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashWithdrawalFlowTest extends TestCase
{
    public function test_resident_requests_cash_and_admin_approves_and_hands_it_over_once(): void
    {
        [$resident, $admin] = $this->accounts(9000);
        $this->issueWithdrawalKey($resident);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);

        $this->post(route('warga.withdrawals.store'), ['amount' => 5000, 'current_pin' => '1234'])->assertSessionHasNoErrors();
        $payout = Transaction::sole();
        $this->assertSame(Transaction::PAYOUT_REQUESTED, $payout->payout_status);
        $this->assertSame('tunai', $payout->payout_channel);
        $this->assertSame(12000, (int) $resident->fresh()->balance);
        $this->get(route('warga.withdrawals.index'))->assertOk()->assertSee('Menunggu Persetujuan')->assertDontSee('Buat Kode Ambil');
        $this->post(route('warga.withdrawals.authorize'), $this->pickupCredentials())->assertSessionHasErrors('payout');

        $this->actingAs($admin)->post(route('admin.withdrawals.decide', $payout), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame(Transaction::PAYOUT_PENDING, $payout->fresh()->payout_status);
        $this->assertSame(7000, (int) $resident->fresh()->balance);
        $this->assertSame([9000, 4000], $this->cash($admin));
        $this->getJson(route('admin.transactions.show', $payout))->assertNotFound();
        $this->post(route('admin.withdrawals.resolve', $payout), ['status' => 'paid'])->assertSessionHasErrors('authorization_code');

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id, 'session_version' => null]);
        $this->get(route('warga.withdrawals.index'))->assertOk()->assertSee('Siap Diambil di Pos RT');
        $this->post(route('warga.withdrawals.authorize'), $this->pickupCredentials())->assertSessionHas('withdrawal_code');
        $code = Crypt::decryptString(session('withdrawal_code'));
        $this->assertSame($payout->id, $resident->fresh()->withdrawal_approval['transaction_id']);

        $this->actingAs($admin)->withSession(['session_version' => null]);
        $this->post(route('admin.residents.withdraw'), [
            'resident_id' => $resident->id, 'amount' => 5000, 'authorization_code' => $code,
            'admin_password' => 'admin123456', 'request_id' => (string) Str::uuid(),
        ])->assertSessionHas('error');
        $this->post(route('admin.withdrawals.resolve', $payout), ['status' => 'paid', 'authorization_code' => strtolower($code)])
            ->assertSessionHas('withdrawal_receipt.id', $payout->id);
        $this->post(route('admin.withdrawals.resolve', $payout), ['status' => 'paid', 'authorization_code' => $code])->assertSessionHasErrors('payout');

        $this->assertSame(Transaction::PAYOUT_PAID, $payout->fresh()->payout_status);
        $this->assertSame(7000, (int) $resident->fresh()->balance);
        $this->assertSame([4000, 4000], $this->cash($admin));
        $this->assertNull($resident->fresh()->withdrawal_approval);
        $this->assertDatabaseCount('transactions', 1);
    }

    public function test_approval_checks_reserved_cash_and_cancellation_releases_the_reservation(): void
    {
        [$resident, $admin] = $this->accounts(5000);
        $other = Profile::factory()->create(['tenant_id' => $admin->tenant_id, 'balance' => 6000]);
        foreach ([$resident, $other] as $applicant) {
            $this->actingAs($applicant)->withSession(['resident_id' => $applicant->id, 'session_version' => null])
                ->post(route('warga.withdrawals.store'), ['amount' => 4000, 'current_pin' => '1234'])->assertSessionHasNoErrors();
        }

        $first = $resident->transactions()->sole();
        $second = $other->transactions()->sole();
        $this->actingAs($admin)->withSession(['session_version' => null]);
        $this->post(route('admin.withdrawals.decide', $first), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->post(route('admin.withdrawals.decide', $second), ['decision' => 'approve'])->assertSessionHasErrors('payout');
        $this->assertSame(Transaction::PAYOUT_REQUESTED, $second->fresh()->payout_status);
        $this->assertSame(6000, (int) $other->fresh()->balance);

        $this->post(route('admin.withdrawals.resolve', $first), ['status' => 'cancelled', 'reason' => 'catatan bebas'])
            ->assertSessionHasErrors('reason');
        $this->post(route('admin.withdrawals.resolve', $first), ['status' => 'cancelled', 'reason' => 'resident_request'])->assertSessionHasNoErrors();
        $this->post(route('admin.withdrawals.resolve', $first), ['status' => 'cancelled', 'reason' => 'resident_request'])->assertSessionHasNoErrors();
        $this->assertSame(12000, (int) $resident->fresh()->balance);
        $this->assertSame(Transaction::PAYOUT_REASONS['resident_request'], $first->fresh()->payout_cancellation_reason);
        $this->post(route('admin.withdrawals.decide', $second), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame([5000, 1000], $this->cash($admin));
    }

    public function test_new_requests_allow_only_supported_channels_one_active_request_and_admin_decisions(): void
    {
        [$resident, $admin] = $this->accounts(0);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);
        $payload = ['amount' => 4000, 'current_pin' => '1234'];
        $this->post(route('warga.withdrawals.store'), $payload + ['channel' => 'ewallet', 'account_number' => '1234'])
            ->assertSessionHasErrors(['channel', 'account_number']);
        $this->post(route('warga.withdrawals.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('warga.withdrawals.store'), $payload)->assertSessionHasErrors('payout');
        $payout = Transaction::sole();

        $officer = Profile::where('role', 'officer')->firstOrFail();
        $otherAdmin = Profile::factory()->admin()->create();
        $decision = route('admin.withdrawals.decide', $payout);
        $this->actingAs($officer)->withSession(['session_version' => null])->post($decision, ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($otherAdmin)->withSession(['session_version' => null])->post($decision, ['decision' => 'approve'])->assertNotFound();
        $this->actingAs($admin)->withSession(['session_version' => null])->post($decision, ['decision' => 'reject', 'reason' => 'cash_unavailable'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Transaction::PAYOUT_REJECTED, $payout->fresh()->payout_status);
        $this->assertSame(12000, (int) $resident->fresh()->balance);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id, 'session_version' => null])
            ->get(route('warga.withdrawals.index'))->assertOk()->assertSee('Kas tunai belum cukup');
    }

    public function test_expired_pickup_code_leaves_the_cash_and_hold_unchanged(): void
    {
        [$resident, $admin] = $this->accounts(8000);
        $this->issueWithdrawalKey($resident);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->post(route('warga.withdrawals.store'), ['amount' => 3000, 'current_pin' => '1234'])->assertSessionHasNoErrors();
        $payout = Transaction::sole();
        $this->actingAs($admin)->post(route('admin.withdrawals.decide', $payout), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id, 'session_version' => null])
            ->post(route('warga.withdrawals.authorize'), $this->pickupCredentials())->assertSessionHas('withdrawal_code');
        $code = Crypt::decryptString(session('withdrawal_code'));

        $this->travel(11)->minutes();
        $this->actingAs($admin)->withSession(['session_version' => null])
            ->post(route('admin.withdrawals.resolve', $payout), ['status' => 'paid', 'authorization_code' => $code])
            ->assertSessionHasErrors('authorization_code');

        $this->assertSame(Transaction::PAYOUT_PENDING, $payout->fresh()->payout_status);
        $this->assertSame([8000, 5000], $this->cash($admin));
    }

    /** @return array{Profile, Profile} */
    private function accounts(int $cash): array
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 12000]);
        $admin = Profile::where('role', 'admin')->firstOrFail();
        if ($cash > 0) {
            CashEntry::create([
                'tenant_id' => $admin->tenant_id, 'recorded_by' => $admin->id,
                'direction' => CashEntry::INCOME, 'category' => 'modal', 'amount' => $cash,
                'entry_date' => today(config('app.business_timezone')),
            ]);
        }

        return [$resident, $admin];
    }

    /** @return array{current_pin: string, withdrawal_key: string} */
    private function pickupCredentials(): array
    {
        return ['current_pin' => '1234', 'withdrawal_key' => self::WITHDRAWAL_KEY];
    }

    /** @return array{int, int} */
    private function cash(Profile $admin): array
    {
        $summary = app(CashBookService::class)->summary($admin->tenant_id);

        return [$summary['cash'], $summary['available']];
    }
}
