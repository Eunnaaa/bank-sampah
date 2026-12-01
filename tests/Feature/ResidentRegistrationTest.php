<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResidentRegistrationTest extends TestCase
{
    public function test_register_page_shows_sign_up_fields_without_invitation_code(): void
    {
        $response = $this->get('/daftar');

        $response->assertOk();
        $response->assertSee('name="full_name"', false);
        $response->assertSee('name="phone_number"', false);
        $response->assertSee('name="house_number"', false);
        $response->assertDontSee('Kode undangan sekali pakai');
    }

    public function test_invitation_link_shows_invited_resident_name_instead_of_code(): void
    {
        $resident = $this->createResident(['full_name' => 'Ibu Siti Aminah', 'pin_hash' => null]);
        $token = $resident->issueActivationToken();

        $response = $this->get('/daftar?token='.$token);

        $response->assertOk();
        $response->assertSee('value="Ibu Siti Aminah"', false);
        $response->assertSee('name="token" value="'.$token.'"', false);
        $response->assertDontSee('name="full_name"', false);
    }

    public function test_invalid_invitation_link_falls_back_to_sign_up_form(): void
    {
        $response = $this->get('/daftar?token='.str_repeat('a', 64));

        $response->assertOk();
        $response->assertSee('Tautan undangan tidak valid, sudah dipakai, atau kedaluwarsa.');
        $response->assertSee('name="full_name"', false);
    }

    public function test_sign_up_creates_resident_awaiting_approval_without_logging_in(): void
    {
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->firstOrFail();

        $response = $this->post('/daftar', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '+62 815-5544-4333',
            'house_number' => 'Blok D No. 12',
            'pin' => '2468',
            'pin_confirmation' => '2468',
            'role' => 'admin',
            'balance' => 999999,
            'tenant_id' => Tenant::create(['code' => 'rt99', 'name' => 'RT 99', 'rt' => '99', 'rw' => '99'])->id,
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHas('success', 'Pendaftaran terkirim. Pengurus RT akan memeriksa data Anda. Setelah disetujui, masuk dengan nomor WhatsApp dan PIN yang baru Anda buat.');
        $this->assertGuest();
        $resident = Profile::where('phone_number', '081555444333')->firstOrFail();
        $this->assertSame('Ibu Siti Aminah', $resident->full_name);
        $this->assertSame('resident', $resident->role);
        $this->assertSame(0, (int) $resident->balance);
        $this->assertSame($tenant->id, $resident->tenant_id);
        $this->assertSame([$tenant->rt, $tenant->rw], [$resident->rt, $resident->rw]);
        $this->assertTrue(Hash::check('2468', $resident->pin_hash));
        $this->assertTrue($resident->isAwaitingApproval());
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_SELF_REGISTERED', 'target_id' => $resident->id]);
    }

    public function test_sign_up_rejects_phone_number_that_is_already_registered(): void
    {
        $response = $this->from('/daftar')->post('/daftar', [
            'full_name' => 'Orang Lain',
            'phone_number' => '081999888777',
            'house_number' => 'Blok Z No. 1',
            'pin' => '2468',
            'pin_confirmation' => '2468',
        ]);

        $response->assertSessionHasErrors(['phone_number' => AuthController::PHONE_TAKEN_MESSAGE]);
        $this->assertDatabaseMissing('profiles', ['full_name' => 'Orang Lain']);
    }

    public function test_empty_sign_up_reports_each_required_field(): void
    {
        $response = $this->from('/daftar')->post('/daftar', []);

        $response->assertSessionHasErrors([
            'full_name' => 'Nama lengkap wajib diisi.',
            'phone_number' => 'Nomor WhatsApp wajib diisi.',
            'house_number' => 'Nomor rumah atau blok wajib diisi.',
            'pin' => 'Buat PIN 4 digit untuk akun Anda.',
        ]);
    }

    public function test_sign_up_rejects_mismatched_pin_confirmation(): void
    {
        $response = $this->from('/daftar')->post('/daftar', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'house_number' => 'Blok D No. 12',
            'pin' => '2468',
            'pin_confirmation' => '8642',
        ]);

        $response->assertSessionHasErrors(['pin' => 'Ulangi PIN tidak sama dengan PIN yang dibuat.']);
        $this->assertDatabaseMissing('profiles', ['phone_number' => '081555444333']);
    }

    public function test_resident_awaiting_approval_with_correct_pin_is_told_to_wait(): void
    {
        $this->createPendingResident();

        $response = $this->from('/login')->post('/login', ['phone' => '081555444333', 'password' => '2468']);

        $response->assertRedirect('/login');
        $response->assertSessionHas('info', AuthController::AWAITING_APPROVAL_MESSAGE);
        $response->assertSessionMissing('resident_id');
        $this->assertGuest();
    }

    public function test_resident_awaiting_approval_with_wrong_pin_gets_generic_failure(): void
    {
        $this->createPendingResident();

        $response = $this->from('/login')->post('/login', ['phone' => '081555444333', 'password' => '0000']);

        $response->assertSessionHas('error', AuthController::FAILED_LOGIN_MESSAGE);
        $response->assertSessionMissing('info');
        $this->assertGuest();
    }

    public function test_deposit_for_resident_awaiting_approval_is_rejected_with_422(): void
    {
        $resident = $this->createPendingResident();

        $response = $this->actingAs($this->admin())->postJson('/admin/timbang', [
            'request_id' => (string) Str::uuid(),
            'resident_id' => $resident->id,
            'items' => [['category_id' => WasteCategory::where('is_active', true)->firstOrFail()->id, 'weight' => 2]],
        ]);

        $response->assertUnprocessable();
        $this->assertDatabaseMissing('transactions', ['resident_id' => $resident->id]);
    }

    public function test_admin_sees_pending_registration_with_approval_actions(): void
    {
        $resident = $this->createPendingResident();

        $response = $this->actingAs($this->admin())->get('/admin/warga');

        $response->assertOk();
        $response->assertSee('Pendaftaran Menunggu Persetujuan');
        $response->assertSee(route('admin.residents.approve', $resident->id));
        $response->assertSee(route('admin.residents.reject', $resident->id));
    }

    public function test_admin_approval_lets_resident_log_in(): void
    {
        $resident = $this->createPendingResident();

        $response = $this->actingAs($this->admin())->from('/admin/warga')->post(route('admin.residents.approve', $resident->id));

        $response->assertRedirect('/admin/warga');
        $response->assertSessionHas('success', 'Pendaftaran Ibu Siti Aminah disetujui. Warga sudah bisa masuk dengan nomor WhatsApp dan PIN-nya.');
        $this->assertFalse($resident->refresh()->isAwaitingApproval());
        $this->assertDatabaseHas('audit_logs', ['action' => 'APPROVE_RESIDENT_REGISTRATION', 'target_id' => $resident->id]);

        $login = $this->post('/login', ['phone' => '081555444333', 'password' => '2468']);

        $login->assertRedirect(route('warga.dashboard'));
        $login->assertSessionHas('resident_id', $resident->id);
    }

    public function test_admin_rejection_deletes_registration_and_frees_phone_number(): void
    {
        $this->post('/daftar', [
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'house_number' => 'Blok D No. 12',
            'pin' => '2468',
            'pin_confirmation' => '2468',
        ])->assertRedirect(route('login'));
        $resident = Profile::where('phone_number', '081555444333')->sole();

        $response = $this->actingAs($this->admin())->from('/admin/warga')->post(route('admin.residents.reject', $resident->id));

        $response->assertSessionHas('success', 'Pendaftaran ditolak dan profil pendaftar dihapus.');
        $this->assertModelMissing($resident);
        $this->assertDatabaseHas('audit_logs', ['action' => 'REJECT_RESIDENT_REGISTRATION', 'target_id' => $resident->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESIDENT_SELF_REGISTERED', 'actor_id' => $resident->id, 'actor_name' => 'Pendaftar', 'ip_address' => null]);
        $this->assertDatabaseMissing('profiles', ['phone_number' => '081555444333']);
        $logs = AuditLog::where('target_id', $resident->id)->get()->toJson();
        $this->assertStringNotContainsString('Ibu Siti Aminah', $logs);
        $this->assertStringNotContainsString('081555444333', $logs);
    }

    public function test_officer_dashboard_announces_pending_registrations(): void
    {
        $this->createPendingResident();

        $response = $this->actingAs($this->officer())->get('/admin');

        $response->assertOk();
        $response->assertSee('1 pendaftaran warga menunggu persetujuan Anda.');
    }

    public function test_officer_can_approve_registration(): void
    {
        $resident = $this->createPendingResident();

        $response = $this->actingAs($this->officer())->from('/admin/warga')->post(route('admin.residents.approve', $resident->id));

        $response->assertRedirect('/admin/warga');
        $this->assertFalse($resident->refresh()->isAwaitingApproval());
        $this->assertDatabaseHas('audit_logs', ['action' => 'APPROVE_RESIDENT_REGISTRATION', 'actor_id' => $this->officer()->id]);
    }

    public function test_resident_cannot_approve_registration(): void
    {
        $resident = $this->createPendingResident();
        $otherResident = Profile::where('phone_number', '081999888777')->firstOrFail();

        $response = $this->actingAs($otherResident)->post(route('admin.residents.approve', $resident->id));

        $response->assertRedirect(route('warga.dashboard'));
        $this->assertTrue($resident->refresh()->isAwaitingApproval());
    }

    public function test_admin_cannot_approve_registration_of_another_tenant(): void
    {
        $otherTenant = Tenant::create(['code' => 'rt99', 'name' => 'RT 99', 'rt' => '99', 'rw' => '99']);
        $resident = $this->createPendingResident(['tenant_id' => $otherTenant->id]);

        $response = $this->actingAs($this->admin())->post(route('admin.residents.approve', $resident->id));

        $response->assertNotFound();
        $this->assertTrue($resident->refresh()->isAwaitingApproval());
    }

    public function test_rejecting_an_already_approved_resident_returns_404(): void
    {
        $resident = $this->createResident();

        $response = $this->actingAs($this->admin())->post(route('admin.residents.reject', $resident->id));

        $response->assertNotFound();
        $this->assertModelExists($resident);
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    private function officer(): Profile
    {
        return Profile::where('role', 'officer')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createResident(array $attributes = []): Profile
    {
        return Profile::create($attributes + [
            'tenant_id' => Tenant::where('code', config('app.public_tenant_code'))->firstOrFail()->id,
            'full_name' => 'Ibu Siti Aminah',
            'phone_number' => '081555444333',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Blok D No. 12',
            'role' => 'resident',
            'balance' => 0,
            'pin_hash' => Hash::make('2468'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createPendingResident(array $attributes = []): Profile
    {
        $resident = $this->createResident($attributes);
        $resident->forceFill(['registration_requested_at' => now()])->save();

        return $resident;
    }

    public function test_self_registration_is_limited_to_ten_per_hour_from_one_device(): void
    {
        foreach (range(1, 10) as $number) {
            $this->post(route('register.post'), [
                'full_name' => "Pendaftar {$number}", 'phone_number' => '0813000000'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
                'house_number' => "Blok Z No. {$number}", 'pin' => '1357', 'pin_confirmation' => '1357',
            ])->assertRedirect(route('login'));
        }

        $this->post(route('register.post'), [
            'full_name' => 'Pendaftar Kesebelas', 'phone_number' => '081300000011',
            'house_number' => 'Blok Z No. 11', 'pin' => '1357', 'pin_confirmation' => '1357',
        ])->assertTooManyRequests();

        $this->assertDatabaseMissing('profiles', ['phone_number' => '081300000011']);
    }
}
