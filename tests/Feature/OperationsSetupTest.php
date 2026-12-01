<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class OperationsSetupTest extends TestCase
{
    public function test_admin_reactivates_a_deactivated_officer_who_can_then_sign_in_again(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $officer->forceFill(['deactivated_at' => now()])->save();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post(route('admin.officers.reactivate', $officer))->assertSessionHas('success');
        $this->post('/logout');

        $this->assertNull($officer->fresh()->deactivated_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REACTIVATE_OFFICER', 'target_id' => $officer->id]);
        $this->post('/login', ['phone' => $officer->phone_number, 'password' => 'petugas123456'])->assertRedirect(route('admin.dashboard'));
    }

    public function test_weekly_schedule_rolls_the_next_collection_date_forward(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Asia/Jakarta'));
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post(route('admin.schedule.update'), [
            'collection_schedule' => 'Setiap Sabtu pagi', 'next_collection_date' => '2026-11-01', 'collection_weekday' => 6,
        ])->assertSessionHasNoErrors();

        $this->assertSame('2026-12-05', Tenant::where('code', 'bs-rt05-rw08')->firstOrFail()->next_collection_date->toDateString());
        $this->travelTo(CarbonImmutable::parse('2026-12-05 08:00', 'Asia/Jakarta'));
        $this->assertSame('2026-12-05', Tenant::where('code', 'bs-rt05-rw08')->firstOrFail()->next_collection_date->toDateString());
    }

    public function test_operator_adds_a_new_rt_with_its_first_admin(): void
    {
        $this->artisan('bank-sampah:add-tenant')
            ->expectsQuestion('Kode bank sampah baru', 'bs-rt07-rw08')
            ->expectsQuestion('Nama bank sampah', 'Bank Sampah RT 07 / RW 08')
            ->expectsQuestion('Nomor RT', '07')
            ->expectsQuestion('Nomor RW', '08')
            ->expectsQuestion('Nama lengkap pengurus', 'Ketua RT Tujuh')
            ->expectsQuestion('Nomor WhatsApp pengurus', '081377700007')
            ->expectsQuestion('Nomor rumah atau blok pengurus', 'Blok G No. 7')
            ->expectsQuestion('Kata sandi pengurus', 'sandi-rt-tujuh-2026')
            ->expectsQuestion('Ulangi kata sandi pengurus', 'sandi-rt-tujuh-2026')
            ->assertSuccessful();

        $tenant = Tenant::where('code', 'bs-rt07-rw08')->sole();
        $this->assertSame('admin', $tenant->profiles()->sole()->role);
        $this->artisan('bank-sampah:add-tenant')->expectsQuestion('Kode bank sampah baru', 'bs-rt07-rw08')
            ->expectsOutput('Kode bank sampah sudah dipakai.')->assertFailed();
    }
}
