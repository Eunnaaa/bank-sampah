<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentPinOnboardingTest extends TestCase
{
    public function test_staff_registration_ignores_a_supplied_pin_and_returns_an_invitation(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->postJson(route('admin.residents.store'), [
            'full_name' => 'Warga Undangan', 'phone_number' => '081377778888', 'rt' => '05', 'rw' => '08',
            'house_number' => 'Blok F No. 1', 'pin' => '1122',
        ])->assertOk()->assertJsonPath('success', true);

        $resident = Profile::where('phone_number', '081377778888')->sole();
        $this->assertNull($resident->pin_hash);
        $this->assertNotNull($resident->activation_token_hash);
    }

    public function test_pin_reset_and_reactivation_by_an_admin_revoke_the_withdrawal_key(): void
    {
        $resetResident = Profile::where('role', 'resident')->firstOrFail();
        $deactivatedResident = Profile::factory()->deactivated()->create(['tenant_id' => $resetResident->tenant_id]);
        $this->issueWithdrawalKey($resetResident);
        $this->issueWithdrawalKey($deactivatedResident);
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail());

        $this->post(route('admin.residents.reset-pin', $resetResident))->assertSessionHas('success');
        $this->post(route('admin.residents.reactivate', $deactivatedResident))->assertSessionHas('success');

        $this->assertSame([null, null], [$resetResident->fresh()->withdrawal_key_hash, $deactivatedResident->fresh()->withdrawal_key_hash]);
    }

    public function test_pin_reset_always_issues_an_invitation_instead_of_a_chosen_pin(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post(route('admin.residents.reset-pin', $resident), ['new_pin' => '5678'])
            ->assertSessionHas('success')
            ->assertSessionHas('activation_url');

        $this->assertNull($resident->fresh()->pin_hash);
        $token = Str::after(session('activation_url'), 'token=');
        $this->post('/logout');
        $this->post(route('register.post'), ['token' => $token, 'pin' => '2468', 'pin_confirmation' => '2468'])
            ->assertRedirect(route('warga.dashboard'));
    }
}
