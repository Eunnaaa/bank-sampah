<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminRecoveryCommandTest extends TestCase
{
    private const NEW_PASSWORD = 'sandi-pengurus-baru-2026';

    public function test_operator_resets_a_forgotten_admin_password_and_revokes_its_sessions(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $sessionVersion = $admin->session_version;

        $this->artisan('bank-sampah:reset-admin-password', ['phone' => '6281234567890'])
            ->expectsConfirmation("Atur ulang kata sandi {$admin->full_name}? Semua sesi pengurus ini akan dikeluarkan.", 'yes')
            ->expectsQuestion('Kata sandi baru', self::NEW_PASSWORD)
            ->expectsQuestion('Ulangi kata sandi baru', self::NEW_PASSWORD)
            ->assertSuccessful();

        $admin->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $admin->password_hash));
        $this->assertNotSame($sessionVersion, $admin->session_version);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RESET_ADMIN_PASSWORD', 'actor_id' => 'system:console', 'target_id' => $admin->id]);
        $this->post('/login', ['phone' => '081234567890', 'password' => self::NEW_PASSWORD])->assertRedirect(route('admin.dashboard'));
    }

    public function test_reset_refuses_numbers_that_do_not_belong_to_an_admin(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $hash = $officer->password_hash;

        $this->artisan('bank-sampah:reset-admin-password', ['phone' => $officer->phone_number])
            ->expectsOutput('Nomor tersebut bukan akun pengurus.')
            ->assertFailed();

        $this->assertSame($hash, $officer->fresh()->password_hash);
    }

    public function test_reset_rejects_a_weak_password(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $hash = $admin->password_hash;

        $this->artisan('bank-sampah:reset-admin-password', ['phone' => $admin->phone_number])
            ->expectsConfirmation("Atur ulang kata sandi {$admin->full_name}? Semua sesi pengurus ini akan dikeluarkan.", 'yes')
            ->expectsQuestion('Kata sandi baru', 'pendek')
            ->expectsQuestion('Ulangi kata sandi baru', 'pendek')
            ->expectsOutput('Kata sandi minimal 8 karakter.')
            ->assertFailed();

        $this->assertSame($hash, $admin->fresh()->password_hash);
    }

    public function test_operator_adds_another_admin_to_an_existing_rt(): void
    {
        $tenantId = Profile::where('role', 'admin')->value('tenant_id');

        $this->artisan('bank-sampah:add-admin')
            ->expectsQuestion('Kode bank sampah', 'bs-rt05-rw08')
            ->expectsQuestion('Nama lengkap pengurus', 'Bendahara Baru')
            ->expectsQuestion('Nomor WhatsApp pengurus', '081355550000')
            ->expectsQuestion('Nomor rumah atau blok pengurus', 'Blok D No. 4')
            ->expectsQuestion('Kata sandi pengurus', self::NEW_PASSWORD)
            ->expectsQuestion('Ulangi kata sandi pengurus', self::NEW_PASSWORD)
            ->assertSuccessful();

        $newAdmin = Profile::where('phone_number', '081355550000')->sole();
        $this->assertSame(['admin', $tenantId], [$newAdmin->role, $newAdmin->tenant_id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'CREATE_ADMIN', 'target_id' => $newAdmin->id, 'tenant_id' => $tenantId]);
    }

    public function test_add_admin_refuses_an_unknown_rt_code(): void
    {
        $this->artisan('bank-sampah:add-admin')
            ->expectsQuestion('Kode bank sampah', 'rt-tidak-ada')
            ->expectsOutput('Bank sampah dengan kode tersebut tidak ditemukan.')
            ->assertFailed();
    }
}
