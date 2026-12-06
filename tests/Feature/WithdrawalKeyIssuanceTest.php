<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WithdrawalKeyIssuanceTest extends TestCase
{
    private const OFFICER_PASSWORD = 'petugas123456';

    public function test_officer_issues_a_key_that_the_resident_can_use_to_approve_a_withdrawal(): void
    {
        $this->freezeSecond();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 10000]);

        $this->actingAs($officer)->from(route('admin.residents.index'))
            ->post(route('admin.residents.withdrawal-key', $resident), [
                'officer_password' => self::OFFICER_PASSWORD,
                'identity_verified' => '1',
            ])
            ->assertRedirect(route('admin.residents.index'))
            ->assertSessionHas('issued_withdrawal_key.resident_name', $resident->full_name);
        $key = session('issued_withdrawal_key.key');

        $this->assertSame(32, strlen($key));
        $this->get(route('admin.residents.index'))->assertOk()->assertSee($key);
        $this->get(route('admin.residents.index'))->assertOk()->assertDontSee($key)->assertSee('Kunci pencairan sejak');

        $resident->refresh();
        $this->assertTrue(Hash::check($key, $resident->withdrawal_key_hash));
        $this->assertTrue($resident->withdrawal_key_issued_at->equalTo(now()));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'ISSUE_WITHDRAWAL_KEY', 'actor_id' => $officer->id, 'target_id' => $resident->id, 'tenant_id' => $resident->tenant_id,
        ]);
        $this->assertStringNotContainsString($key, AuditLog::where('action', 'ISSUE_WITHDRAWAL_KEY')->sole()->details);

        $this->approvedCashWithdrawal($resident, 1000);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->post(route('warga.withdrawals.authorize'), ['current_pin' => '1234', 'withdrawal_key' => $key])
            ->assertSessionHas('withdrawal_code');
    }

    public function test_admin_cannot_issue_a_withdrawal_key(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post(route('admin.residents.withdrawal-key', $resident), ['officer_password' => 'admin123456', 'identity_verified' => '1'])
            ->assertForbidden();

        $this->assertNull($resident->fresh()->withdrawal_key_hash);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ISSUE_WITHDRAWAL_KEY']);
    }

    public function test_officer_cannot_issue_a_key_for_another_tenants_resident(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $otherResident = Profile::factory()->create();

        $this->actingAs($officer)
            ->post(route('admin.residents.withdrawal-key', $otherResident), ['officer_password' => self::OFFICER_PASSWORD, 'identity_verified' => '1'])
            ->assertNotFound();

        $this->assertNull($otherResident->fresh()->withdrawal_key_hash);
    }

    public function test_issuing_a_key_requires_identity_confirmation_and_the_officers_password(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $url = route('admin.residents.withdrawal-key', $resident);
        $this->actingAs($officer);

        $this->post($url, [])->assertSessionHasErrors([
            'officer_password' => 'Masukkan kata sandi Anda untuk menerbitkan kunci.',
            'identity_verified' => 'Pastikan identitas warga sudah diperiksa secara langsung.',
        ]);
        $this->post($url, ['officer_password' => 'bukan-sandi-petugas', 'identity_verified' => '1'])
            ->assertSessionHasErrors(['officer_password' => 'Kata sandi Anda tidak sesuai.'])
            ->assertSessionMissing('_old_input.officer_password');

        $this->assertNull($resident->fresh()->withdrawal_key_hash);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ISSUE_WITHDRAWAL_KEY']);
    }

    public function test_reissuing_a_key_revokes_the_previous_key_and_its_pending_approval(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['balance' => 10000]);
        $this->issueWithdrawalKey($resident);
        $this->approveWithdrawal($resident, 1000);

        $this->actingAs($officer)
            ->post(route('admin.residents.withdrawal-key', $resident), ['officer_password' => self::OFFICER_PASSWORD, 'identity_verified' => '1'])
            ->assertSessionHas('issued_withdrawal_key');

        $this->assertNull($resident->fresh()->withdrawal_approval);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->post(route('warga.withdrawals.authorize'), ['amount' => 1000, 'current_pin' => '1234', 'withdrawal_key' => self::WITHDRAWAL_KEY])
            ->assertSessionHasErrors(['withdrawal_key' => 'Kunci pencairan tidak sesuai.']);
    }
}
