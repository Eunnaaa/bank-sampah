<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StaffPasswordTest extends TestCase
{
    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/admin/akun/kata-sandi')->assertRedirect(route('login'));
        $this->put('/admin/akun/kata-sandi', $this->validPayload('admin123456'))->assertRedirect(route('login'));
    }

    public function test_resident_cannot_change_a_staff_password(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->put('/admin/akun/kata-sandi', $this->validPayload('1234'))
            ->assertRedirect(route('warga.dashboard'));

        $this->assertNull($resident->fresh()->password_hash);
    }

    #[TestWith(['081234567890', 'admin123456'], 'admin')]
    #[TestWith(['081298765432', 'petugas123456'], 'officer')]
    public function test_staff_changes_their_own_password_and_stays_signed_in(string $phone, string $currentPassword): void
    {
        $this->post('/login', ['phone' => $phone, 'password' => $currentPassword])->assertRedirect(route('admin.dashboard'));
        $staff = Profile::where('phone_number', $phone)->firstOrFail();

        $this->get('/admin/akun/kata-sandi')->assertOk()->assertSee('Kata sandi saat ini');
        $this->from('/admin/akun/kata-sandi')->put('/admin/akun/kata-sandi', $this->validPayload($currentPassword))
            ->assertRedirect('/admin/akun/kata-sandi')
            ->assertSessionHas('success', 'Kata sandi berhasil diganti. Sesi di perangkat lain sudah dikeluarkan.');

        $this->assertTrue(Hash::check('sandi-baru-2026', $staff->fresh()->password_hash));
        $this->assertDatabaseHas('audit_logs', ['action' => 'CHANGE_OWN_PASSWORD', 'actor_id' => $staff->id, 'target_id' => $staff->id]);
        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($staff);
    }

    public function test_old_password_no_longer_signs_in_after_the_change(): void
    {
        $this->post('/login', ['phone' => '081234567890', 'password' => 'admin123456']);
        $this->put('/admin/akun/kata-sandi', $this->validPayload('admin123456'))->assertSessionHas('success');
        $this->post('/logout');

        $this->post('/login', ['phone' => '081234567890', 'password' => 'admin123456'])->assertSessionHas('error');
        $this->assertGuest();
        $this->post('/login', ['phone' => '081234567890', 'password' => 'sandi-baru-2026'])->assertRedirect(route('admin.dashboard'));
    }

    /**
     * @param  array<string, string>  $payload
     */
    #[TestWith([['current_password' => 'salah-sekali'], 'current_password', 'Kata sandi saat ini tidak sesuai.'], 'wrong current password')]
    #[TestWith([['password' => 'pendek1', 'password_confirmation' => 'pendek1'], 'password', 'Kata sandi baru minimal 8 karakter.'], 'too short')]
    #[TestWith([['password_confirmation' => 'tidak-sama-2026'], 'password', 'Konfirmasi kata sandi baru tidak cocok.'], 'confirmation differs')]
    #[TestWith([['password' => 'admin123456', 'password_confirmation' => 'admin123456'], 'password', 'Kata sandi baru harus berbeda dari kata sandi saat ini.'], 'same as current')]
    #[TestWith([['password' => 'petugas123456', 'password_confirmation' => 'petugas123456'], 'password', 'Kata sandi contoh bawaan tidak boleh dipakai.'], 'demo password')]
    #[TestWith([['password' => 'sandi-baru-2026 ', 'password_confirmation' => 'sandi-baru-2026 '], 'password', 'Kata sandi tidak boleh diawali atau diakhiri spasi.'], 'edge space')]
    public function test_invalid_input_is_refused_with_a_message_and_keeps_the_old_password(array $payload, string $field, string $message): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();

        $this->actingAs($admin)->put('/admin/akun/kata-sandi', $payload + $this->validPayload('admin123456'))
            ->assertSessionHasErrors([$field => $message]);

        $this->assertTrue(Hash::check('admin123456', $admin->fresh()->password_hash));
        $this->assertSame(0, AuditLog::where('action', 'CHANGE_OWN_PASSWORD')->count());
    }

    public function test_sixth_attempt_within_a_minute_is_throttled(): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail());
        foreach (range(1, 5) as $attempt) {
            $this->put('/admin/akun/kata-sandi', ['current_password' => 'salah-sekali'] + $this->validPayload('admin123456'))
                ->assertSessionHasErrors('current_password');
        }

        $this->put('/admin/akun/kata-sandi', $this->validPayload('admin123456'))->assertTooManyRequests();
    }

    public function test_officer_password_set_by_the_admin_needs_eight_characters(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();

        $this->actingAs($admin)->post('/admin/petugas', ['full_name' => 'Petugas Baru', 'phone_number' => '081366665555', 'house_number' => 'Pos 1', 'password' => 'tujuh77'])
            ->assertSessionHasErrors('password');
        $this->post("/admin/petugas/{$officer->id}/reset-password", ['new_password' => 'tujuh77'])
            ->assertSessionHasErrors('new_password');

        $this->assertDatabaseMissing('profiles', ['phone_number' => '081366665555']);
        $this->assertTrue(Hash::check('petugas123456', $officer->fresh()->password_hash));
    }

    #[TestWith(['sandi-petugas-2026 ', 'Kata sandi tidak boleh diawali atau diakhiri spasi.'], 'edge space')]
    #[TestWith(['petugas123456', 'Kata sandi contoh bawaan tidak boleh dipakai.'], 'demo password')]
    public function test_admin_cannot_create_an_officer_with_a_password_that_fails_at_sign_in(string $password, string $message): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post('/admin/petugas', ['full_name' => 'Petugas Baru', 'phone_number' => '081366665555', 'house_number' => 'Pos 1', 'password' => $password])
            ->assertSessionHasErrors(['password' => $message]);

        $this->assertDatabaseMissing('profiles', ['phone_number' => '081366665555']);
    }

    public function test_officer_password_reset_refuses_the_demo_password(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/petugas/{$officer->id}/reset-password", ['new_password' => 'admin123456'])
            ->assertSessionHasErrors(['new_password' => 'Kata sandi contoh bawaan tidak boleh dipakai.']);

        $this->assertTrue(Hash::check('petugas123456', $officer->fresh()->password_hash));
    }

    /**
     * @return array{current_password: string, password: string, password_confirmation: string}
     */
    private function validPayload(string $currentPassword): array
    {
        return ['current_password' => $currentPassword, 'password' => 'sandi-baru-2026', 'password_confirmation' => 'sandi-baru-2026'];
    }
}
