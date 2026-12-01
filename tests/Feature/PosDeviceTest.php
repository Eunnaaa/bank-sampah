<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Transaction;
use Tests\TestCase;

class PosDeviceTest extends TestCase
{
    public function test_staff_print_a_posted_receipt_but_not_another_tenants_or_a_pending_payout(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $deposit = Transaction::create(['resident_id' => $resident->id, 'type' => 'deposit', 'total_amount' => 23450, 'balance_after' => 23450]);
        $pending = Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 1000, 'payout_status' => 'pending', 'payout_channel' => 'tunai']);
        $other = Transaction::create(['resident_id' => Profile::factory()->create()->id, 'type' => 'deposit', 'total_amount' => 500]);
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail());

        $this->get(route('admin.transactions.print', $deposit))->assertOk()->assertSee($resident->full_name)->assertSee('Rp 23.450')->assertSee('window.print()', false);
        $this->get(route('admin.transactions.print', $pending))->assertNotFound();
        $this->get(route('admin.transactions.print', $other))->assertNotFound();
    }

    public function test_resident_signed_in_on_a_shared_pos_device_is_signed_out_after_three_idle_minutes(): void
    {
        $this->post('/login', ['phone' => '081999888777', 'pin' => '1234', 'shared_device' => '1'])->assertRedirect(route('warga.dashboard'));
        $this->get(route('warga.dashboard'))->assertOk()->assertSee('data-shared-device', false);

        $this->travel(4)->minutes();
        $this->get(route('warga.dashboard'))->assertRedirect(route('warga.login'));
        $this->assertGuest();
    }

    public function test_personal_device_sessions_are_not_cut_after_three_minutes(): void
    {
        $this->post('/login', ['phone' => '081999888777', 'pin' => '1234'])->assertRedirect(route('warga.dashboard'));

        $this->travel(4)->minutes();
        $this->get(route('warga.dashboard'))->assertOk()->assertDontSee('data-shared-device', false);
    }
}
