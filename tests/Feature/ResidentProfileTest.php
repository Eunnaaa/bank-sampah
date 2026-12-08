<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceController;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentProfileTest extends TestCase
{
    public function test_guest_is_redirected_to_login_when_updating_profile(): void
    {
        $response = $this->put('/warga/profil', ['full_name' => 'Tamu']);

        $response->assertRedirect(route('warga.login'));
    }

    public function test_resident_updates_name_and_house_number_without_pin(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Rahma',
            'phone_number' => '081555444333',
            'house_number' => 'Blok E No. 3',
        ]);

        $response->assertRedirect('/warga/profil');
        $response->assertSessionHas('success', 'Data diri Anda berhasil diperbarui.');
        $this->assertDatabaseHas('profiles', [
            'id' => $resident->id,
            'full_name' => 'Ibu Siti Rahma',
            'phone_number' => '081555444333',
            'house_number' => 'Blok E No. 3',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'RESIDENT_UPDATE_PROFILE',
            'target_id' => $resident->id,
            'details' => 'Nasabah memperbarui data diri. Nama: Ibu Siti Aminah → Ibu Siti Rahma; Nomor rumah: Blok D No. 12 → Blok E No. 3',
        ]);
    }

    public function test_submitting_unchanged_profile_reports_no_changes_and_writes_no_audit_log(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'house_number' => 'Blok D No. 12',
        ]);

        $response->assertSessionHas('info', 'Tidak ada perubahan pada data diri Anda.');
        $this->assertDatabaseMissing('audit_logs', ['action' => 'RESIDENT_UPDATE_PROFILE']);
    }

    public function test_resident_changes_phone_with_pin_and_logs_in_with_new_number(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '+62 812-7777-6666',
            'house_number' => 'Blok D No. 12',
            'current_pin' => '4321',
        ]);

        $response->assertSessionHas('success', 'Data diri Anda berhasil diperbarui.');
        $this->assertDatabaseHas('profiles', ['id' => $resident->id, 'phone_number' => '081277776666']);

        $login = $this->post('/login', ['phone' => '081277776666', 'password' => '4321']);

        $login->assertRedirect(route('warga.dashboard'));
        $login->assertSessionHas('resident_id', $resident->id);
    }

    public function test_phone_change_without_pin_is_rejected(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081277776666',
            'house_number' => 'Blok D No. 12',
        ]);

        $response->assertSessionHasErrorsIn('profile', ['current_pin' => 'Masukkan PIN Anda untuk mengganti nomor WhatsApp.']);
        $this->assertDatabaseHas('profiles', ['id' => $resident->id, 'phone_number' => '081555444333']);
    }

    public function test_phone_change_with_wrong_pin_is_rejected(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Rahma',
            'phone_number' => '081277776666',
            'house_number' => 'Blok D No. 12',
            'current_pin' => '0000',
        ]);

        $response->assertSessionHasErrorsIn('profile', ['current_pin' => 'PIN yang Anda masukkan salah.']);
        $this->assertDatabaseHas('profiles', ['id' => $resident->id, 'full_name' => 'Ibu Siti Aminah', 'phone_number' => '081555444333']);
    }

    public function test_phone_change_rejects_number_registered_to_another_profile(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081234567890',
            'house_number' => 'Blok D No. 12',
            'current_pin' => '4321',
        ]);

        $response->assertSessionHasErrorsIn('profile', ['phone_number' => 'Nomor WhatsApp sudah terdaftar di akun lain.']);
        $this->assertDatabaseHas('profiles', ['id' => $resident->id, 'phone_number' => '081555444333']);
    }

    public function test_empty_profile_payload_reports_each_required_field(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->put('/warga/profil', []);

        $response->assertSessionHasErrorsIn('profile', [
            'full_name' => 'Nama lengkap wajib diisi.',
            'phone_number' => 'Nomor WhatsApp wajib diisi.',
            'house_number' => 'Nomor rumah atau blok wajib diisi.',
            'current_pin' => 'Masukkan PIN Anda untuk mengganti nomor WhatsApp.',
        ]);
    }

    public function test_resident_with_zero_balance_deactivates_account_and_is_logged_out(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->delete('/warga/profil', [
            'current_pin' => '4321',
            'confirm_deactivation' => '1',
        ]);

        $response->assertRedirect(route('warga.login'));
        $response->assertSessionHas('info', 'Akun nasabah Anda telah dinonaktifkan. Riwayat transaksi tetap disimpan oleh pengurus RT.');
        $response->assertSessionMissing('resident_id');
        $this->assertGuest();
        $this->assertNotNull($resident->refresh()->deactivated_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_DEACTIVATED', 'target_id' => $resident->id]);
        $this->get('/warga/dashboard')->assertRedirect(route('warga.login'));
    }

    public function test_deactivation_is_rejected_while_balance_remains(): void
    {
        $resident = $this->createResident(['balance' => 50000]);

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->delete('/warga/profil', [
            'current_pin' => '4321',
            'confirm_deactivation' => '1',
        ]);

        $response->assertSessionHasErrorsIn('deactivation', ['account' => 'Saldo Anda masih Rp 50.000. Cairkan seluruh saldo sebelum menonaktifkan akun.']);
        $response->assertSessionHas('resident_id', $resident->id);
        $this->assertNull($resident->refresh()->deactivated_at);
    }

    public function test_deactivation_is_rejected_while_payout_is_pending(): void
    {
        $resident = $this->createResident();
        Transaction::create([
            'resident_id' => $resident->id,
            'type' => 'withdrawal',
            'total_amount' => 10000,
            'payout_status' => Transaction::PAYOUT_PENDING,
            'payout_channel' => 'tunai',
        ]);

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->delete('/warga/profil', [
            'current_pin' => '4321',
            'confirm_deactivation' => '1',
        ]);

        $response->assertSessionHasErrorsIn('deactivation', ['account' => 'Masih ada pencairan yang menunggu penyaluran dana. Tunggu sampai pengurus RT menyelesaikannya.']);
        $this->assertNull($resident->refresh()->deactivated_at);
    }

    public function test_deactivation_with_wrong_pin_is_rejected(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->delete('/warga/profil', [
            'current_pin' => '0000',
            'confirm_deactivation' => '1',
        ]);

        $response->assertSessionHasErrorsIn('deactivation', ['current_pin' => 'PIN yang Anda masukkan salah.']);
        $this->assertNull($resident->refresh()->deactivated_at);
    }

    public function test_deactivation_requires_pin_and_confirmation(): void
    {
        $resident = $this->createResident();

        $response = $this->withSession(['resident_id' => $resident->id])->from('/warga/profil')->delete('/warga/profil', []);

        $response->assertSessionHasErrorsIn('deactivation', [
            'current_pin' => 'Masukkan PIN Anda untuk menonaktifkan akun.',
            'confirm_deactivation' => 'Centang pernyataan persetujuan untuk melanjutkan.',
        ]);
        $this->assertNull($resident->refresh()->deactivated_at);
    }

    public function test_deactivated_resident_cannot_log_in(): void
    {
        $this->createDeactivatedResident();

        $response = $this->post('/login', ['phone' => '081555444333', 'password' => '4321']);

        $response->assertSessionHas('error', AuthController::FAILED_LOGIN_MESSAGE);
        $response->assertSessionMissing('resident_id');
        $this->assertGuest();
    }

    public function test_existing_session_of_deactivated_resident_is_redirected_to_login(): void
    {
        $resident = $this->createDeactivatedResident();

        $response = $this->withSession(['resident_id' => $resident->id])->get('/warga/dashboard');

        $response->assertRedirect(route('warga.login'));
        $response->assertSessionMissing('resident_id');
    }

    public function test_deactivated_resident_cannot_check_balance(): void
    {
        $this->createDeactivatedResident();

        $response = $this->post('/cek-saldo', ['phone' => '081555444333', 'pin' => '4321']);

        $response->assertSessionHas('error', BalanceController::FAILED_SEARCH_MESSAGE);
    }

    public function test_deactivated_resident_is_hidden_from_the_active_list_and_offered_for_reactivation(): void
    {
        $resident = $this->createDeactivatedResident();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->get('/admin/warga')
            ->assertOk()
            ->assertViewHas('residents', fn ($residents): bool => $residents->pluck('full_name')->all() === ['Keluarga Budi Santoso'])
            ->assertViewHas('deactivatedResidents', fn ($deactivated): bool => $deactivated->pluck('id')->all() === [$resident->id])
            ->assertSee('Aktifkan Kembali');
    }

    public function test_officer_does_not_see_deactivated_accounts(): void
    {
        $this->createDeactivatedResident();

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get('/admin/warga')
            ->assertOk()
            ->assertViewHas('deactivatedResidents', null)
            ->assertDontSee('Ibu Siti Aminah');
    }

    public function test_admin_reactivates_resident_who_then_sets_a_new_pin_through_the_invitation(): void
    {
        $resident = $this->createDeactivatedResident();
        $admin = Profile::where('role', 'admin')->firstOrFail();

        $this->actingAs($admin)->from('/admin/warga')->post("/admin/warga/{$resident->id}/aktifkan")
            ->assertRedirect('/admin/warga')
            ->assertSessionHas('success', 'Akun Ibu Siti Aminah aktif kembali. Bagikan undangan agar warga membuat PIN baru, lalu minta petugas menerbitkan kunci pencairan baru.');
        $invitation = session('activation_url');

        $resident->refresh();
        $this->assertNull($resident->deactivated_at);
        $this->assertNull($resident->pin_hash);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REACTIVATE_RESIDENT', 'actor_id' => $admin->id, 'target_id' => $resident->id]);

        $this->post('/logout');
        $this->post('/daftar', ['token' => Str::after($invitation, 'token='), 'pin' => '2468', 'pin_confirmation' => '2468'])
            ->assertRedirect(route('warga.dashboard'));
        $this->assertTrue(Hash::check('2468', $resident->refresh()->pin_hash));
    }

    public function test_officer_cannot_reactivate_a_deactivated_resident(): void
    {
        $resident = $this->createDeactivatedResident();

        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->post("/admin/warga/{$resident->id}/aktifkan")
            ->assertForbidden();

        $this->assertNotNull($resident->refresh()->deactivated_at);
    }

    public function test_reactivating_an_active_resident_returns_404_and_keeps_the_pin(): void
    {
        $resident = $this->createResident();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post("/admin/warga/{$resident->id}/aktifkan")
            ->assertNotFound();

        $this->assertTrue(Hash::check('4321', $resident->refresh()->pin_hash));
    }

    public function test_deposit_for_deactivated_resident_is_rejected_with_422(): void
    {
        $resident = $this->createDeactivatedResident();
        $category = WasteCategory::where('is_active', true)->firstOrFail();

        $response = $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->postJson('/admin/timbang', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'items' => [['category_id' => $category->id, 'weight' => 2]],
        ]);

        $response->assertUnprocessable();
        $this->assertDatabaseMissing('transactions', ['resident_id' => $resident->id]);
    }

    public function test_admin_cannot_issue_invitation_for_deactivated_resident(): void
    {
        $resident = $this->createDeactivatedResident(['pin_hash' => null]);

        $response = $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->post("/admin/warga/{$resident->id}/undangan");

        $response->assertNotFound();
        $this->assertNull($resident->refresh()->activation_token_hash);
    }

    public function test_staff_can_delete_a_resident_without_history_when_they_moved_out(): void
    {
        $resident = $this->createResident(['balance' => 0]);
        $officer = Profile::where('role', 'officer')->firstOrFail();

        $response = $this->actingAs($officer)->from('/admin/warga')->delete(route('admin.residents.destroy', $resident->id), [
            'reason_category' => 'moved_out',
            'reason_note' => 'Pindah ke luar kota',
        ]);

        $response->assertRedirect('/admin/warga')
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('profiles', ['id' => $resident->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'DELETE_RESIDENT',
            'actor_id' => $officer->id,
            'target_id' => $resident->id,
        ]);
    }

    public function test_staff_deactivates_a_resident_with_transaction_history_when_removed(): void
    {
        $resident = $this->createResident(['balance' => 0]);
        $category = WasteCategory::where('tenant_id', $resident->tenant_id)->firstOrFail();
        $resident->transactions()->create([
            'type' => 'deposit',
            'total_amount' => 5000,
        ]);
        $pendingRequest = DepositRequest::create([
            'tenant_id' => $resident->tenant_id,
            'resident_id' => $resident->id,
            'items' => [['category_id' => $category->id, 'weight' => 1]],
            'status' => DepositRequest::STATUS_PENDING,
        ]);
        $officer = Profile::where('role', 'officer')->firstOrFail();

        $response = $this->actingAs($officer)->from('/admin/warga')->delete(route('admin.residents.destroy', $resident->id), [
            'reason_category' => 'moved_out',
        ]);

        $response->assertRedirect('/admin/warga')
            ->assertSessionHas('success');
        $resident->refresh();
        $this->assertNotNull($resident->deactivated_at);
        $this->assertNull($resident->pin_hash);
        $this->assertSame(DepositRequest::STATUS_CANCELLED, $pendingRequest->fresh()->status);
        $this->assertDatabaseHas('transactions', ['resident_id' => $resident->id, 'total_amount' => 5000]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'DEACTIVATE_RESIDENT',
            'actor_id' => $officer->id,
            'target_id' => $resident->id,
        ]);
    }

    public function test_staff_cannot_remove_a_resident_who_still_has_a_balance(): void
    {
        $resident = $this->createResident(['balance' => 15000]);
        $officer = Profile::where('role', 'officer')->firstOrFail();

        $response = $this->actingAs($officer)->from('/admin/warga')->delete(route('admin.residents.destroy', $resident->id), [
            'reason_category' => 'moved_out',
        ]);

        $response->assertRedirect('/admin/warga')
            ->assertSessionHas('error');
        $this->assertNull($resident->refresh()->deactivated_at);
    }

    public function test_staff_from_another_tenant_cannot_remove_a_resident(): void
    {
        $resident = $this->createResident(['balance' => 0]);
        $otherTenant = Tenant::factory()->create();
        $otherOfficer = Profile::factory()->create([
            'tenant_id' => $otherTenant->id,
            'role' => 'officer',
            'password_hash' => Hash::make('petugas123456'),
        ]);

        $this->actingAs($otherOfficer)->delete(route('admin.residents.destroy', $resident->id), [
            'reason_category' => 'moved_out',
        ])->assertNotFound();

        $this->assertDatabaseHas('profiles', ['id' => $resident->id, 'deactivated_at' => null]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createResident(array $attributes = []): Profile
    {
        return Profile::create($attributes + [
            'tenant_id' => Tenant::firstOrFail()->id,
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Blok D No. 12',
            'role' => 'resident',
            'balance' => 0,
            'pin_hash' => Hash::make('4321'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createDeactivatedResident(array $attributes = []): Profile
    {
        $resident = $this->createResident($attributes);
        $resident->forceFill(['deactivated_at' => now()])->save();

        return $resident;
    }
}
