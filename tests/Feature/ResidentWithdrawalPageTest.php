<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Transaction;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentWithdrawalPageTest extends TestCase
{
    public function test_resident_sees_the_active_code_and_every_withdrawal_status_with_its_cancellation_reason(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);
        $this->issueWithdrawalKey($resident);
        $resident->forceFill(['withdrawal_key_issued_at' => '2026-11-20 03:00:00'])->save();
        $this->withdrawal($resident, 7000, Transaction::PAYOUT_PENDING);
        $this->withdrawal($resident, 8000, Transaction::PAYOUT_PAID, ['payout_paid_at' => now()]);
        $this->withdrawal($resident, 9000, Transaction::PAYOUT_CANCELLED, ['payout_cancelled_at' => now(), 'payout_cancellation_reason' => 'Nomor rekening tidak aktif']);
        $this->travel(1)->seconds();
        $this->approvedCashWithdrawal($resident, 12000);
        $neighbour = Profile::factory()->create(['tenant_id' => $resident->tenant_id]);
        $this->withdrawal($neighbour, 6543, Transaction::PAYOUT_PAID, ['payout_paid_at' => now()]);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);
        $this->from(route('warga.withdrawals.index'))->post(route('warga.withdrawals.authorize'), [
            'current_pin' => '1234', 'withdrawal_key' => self::WITHDRAWAL_KEY,
        ])->assertRedirect(route('warga.withdrawals.index'));
        $code = Crypt::decryptString(session('withdrawal_code'));

        $this->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee($code)
            ->assertSee('Kunci pencairan aktif sejak 20 November 2026')
            ->assertSee('Batalkan Kode')
            ->assertSee('Rp 12.000')
            ->assertSee('Dibatalkan')->assertSee('Nomor rekening tidak aktif')
            ->assertSee('Disalurkan')
            ->assertSee('Menunggu Penyaluran')
            ->assertDontSee('Rp 6.543');
        $this->get(route('warga.withdrawals.index'))->assertOk()->assertDontSee($code)->assertSee('Anda masih punya kode ambil aktif.');
    }

    public function test_resident_revokes_the_active_code_so_the_admin_can_no_longer_use_it(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 10000]);
        $code = $this->approveWithdrawal($resident, 4000);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->delete(route('warga.withdrawals.revoke'))
            ->assertSessionHas('success', 'Kode persetujuan dibatalkan. Pengurus tidak dapat lagi memakainya.');

        $this->assertNull($resident->fresh()->withdrawal_approval);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_REVOKE_WITHDRAWAL_APPROVAL', 'actor_id' => $resident->id]);

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post(route('admin.residents.withdraw'), [
            'request_id' => (string) Str::uuid(), 'resident_id' => $resident->id, 'amount' => 4000,
            'authorization_code' => $code, 'admin_password' => 'admin123456',
        ])->assertSessionHas('error');
        $this->assertSame(10000, (int) $resident->fresh()->balance);
    }

    public function test_resident_without_a_key_is_told_to_visit_an_officer(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->withSession(['resident_id' => $resident->id])->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('Temui petugas RT dengan membawa kartu identitas untuk mendapatkan kunci pencairan.')
            ->assertDontSee('Buat Kode Ambil');
    }

    public function test_cancellation_reason_is_escaped_on_the_resident_page(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $this->withdrawal($resident, 5000, Transaction::PAYOUT_CANCELLED, [
            'payout_cancelled_at' => now(), 'payout_cancellation_reason' => '<script>alert("pencairan")</script>',
        ]);

        $this->withSession(['resident_id' => $resident->id])->get(route('warga.withdrawals.index'))->assertOk()
            ->assertSee('&lt;script&gt;alert', false)
            ->assertDontSee('<script>alert("pencairan")</script>', false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function test_dashboard_shows_pending_payout_amount_even_though_pending_is_not_posted(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 50000]);
        $this->withdrawal($resident, 7000, Transaction::PAYOUT_PENDING);
        $this->withdrawal($resident, 8000, Transaction::PAYOUT_PAID, ['payout_paid_at' => now()]);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->get(route('warga.dashboard'))
            ->assertOk()
            ->assertViewHas('pendingWithdrawalAmount', 7000);
    }

    private function withdrawal(Profile $resident, int $amount, string $status, array $attributes = []): Transaction
    {
        return Transaction::create([
            'resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => $amount,
            'payout_status' => $status, 'payout_channel' => 'tunai',
        ] + $attributes);
    }
}
