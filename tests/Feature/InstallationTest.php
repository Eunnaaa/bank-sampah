<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class InstallationTest extends TestCase
{
    public function test_key_setup_generates_a_key_once_and_keeps_it_on_retry(): void
    {
        $environmentPath = sys_get_temp_dir().'/bank-sampah-key-test-'.Str::uuid();
        File::ensureDirectoryExists($environmentPath, 0700);
        File::put($environmentPath.'/.env', "APP_KEY=\n");
        $this->app->useEnvironmentPath($environmentPath);
        config(['app.key' => '']);

        try {
            $this->artisan('key:ensure')->assertSuccessful();
            $key = config('app.key');
            $this->assertStringStartsWith('base64:', $key);
            $this->assertSame('APP_KEY='.$key, trim(File::get($environmentPath.'/.env')));

            $this->artisan('key:ensure')->assertSuccessful();
            $this->assertSame($key, config('app.key'));
            $this->assertSame('APP_KEY='.$key, trim(File::get($environmentPath.'/.env')));
        } finally {
            File::deleteDirectory($environmentPath);
        }
    }

    public function test_first_admin_can_sign_in_and_repeat_initialization_keeps_the_same_account(): void
    {
        config(['app.public_tenant_code' => 'rt-siap']);
        $password = 'Kata-sandi-lokal-789';

        $this->artisan('bank-sampah:init')
            ->expectsQuestion('Nama bank sampah', 'Bank Sampah RT 17')
            ->expectsQuestion('Nomor RT', '17')
            ->expectsQuestion('Nomor RW', '04')
            ->expectsQuestion('Nama lengkap pengurus', 'Pengurus RT 17')
            ->expectsQuestion('Nomor WhatsApp pengurus', '+62 812 3456 7870')
            ->expectsQuestion('Nomor rumah atau blok pengurus', 'A12')
            ->expectsQuestion('Kata sandi pengurus', $password)
            ->expectsQuestion('Ulangi kata sandi pengurus', $password)
            ->assertSuccessful();

        $tenant = Tenant::where('code', 'rt-siap')->sole();
        $admin = $tenant->profiles()->sole();
        $this->assertSame('admin', $admin->role);
        $this->assertSame('081234567870', $admin->phone_number);
        $this->assertTrue(Hash::check($password, $admin->password_hash));
        $this->artisan('bank-sampah:init')->expectsOutput('Bank sampah sudah memiliki pengurus.')->assertSuccessful();
        $this->assertSame($admin->id, $tenant->profiles()->sole()->id);

        $this->get('/')->assertOk()->assertSee('Bank Sampah RT 17');
        $this->post('/login', ['phone' => $admin->phone_number, 'password' => $password])->assertRedirect('/admin');
        $this->get('/admin/timbang')->assertOk()->assertViewHas('residentDefaults', [
            'full_name' => '', 'phone_number' => '', 'rt' => '17', 'rw' => '04', 'house_number' => '',
        ]);
    }

    public function test_non_interactive_initialization_creates_no_tenant_or_admin(): void
    {
        config(['app.public_tenant_code' => 'rt-baru']);
        $previousAdmins = Profile::where('role', 'admin')->count();

        $this->artisan('bank-sampah:init', ['--no-interaction' => true])->assertFailed();

        $this->assertDatabaseMissing('tenants', ['code' => 'rt-baru']);
        $this->assertSame($previousAdmins, Profile::where('role', 'admin')->count());
    }

    public function test_initialization_accepts_an_eight_character_password_like_the_staff_forms(): void
    {
        config(['app.public_tenant_code' => 'rt-delapan']);

        $this->initializeWithPassword('sandi-78')->assertSuccessful();

        $admin = Tenant::where('code', 'rt-delapan')->sole()->profiles()->sole();
        $this->assertTrue(Hash::check('sandi-78', $admin->password_hash));
    }

    public function test_initialization_refuses_a_seven_character_password(): void
    {
        config(['app.public_tenant_code' => 'rt-delapan']);

        $this->initializeWithPassword('sandi-7')
            ->expectsOutput('Kata sandi minimal 8 karakter.')
            ->assertFailed();

        $this->assertDatabaseMissing('tenants', ['code' => 'rt-delapan']);
    }

    public function test_operator_issues_a_withdrawal_key_without_storing_the_plain_key(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $question = "Sudah memverifikasi identitas {$resident->full_name} secara langsung, terpisah dari pengurus yang memproses pencairan?";

        $this->artisan('bank-sampah:issue-withdrawal-key', ['resident' => $resident->id])
            ->expectsConfirmation($question, 'no')->assertFailed();
        $this->assertNull($resident->fresh()->withdrawal_key_hash);

        Str::createRandomStringsUsing(fn (): string => self::WITHDRAWAL_KEY);
        try {
            $this->artisan('bank-sampah:issue-withdrawal-key', ['resident' => $resident->id])
                ->expectsConfirmation($question, 'yes')->expectsOutput(self::WITHDRAWAL_KEY)->assertSuccessful()->run();
        } finally {
            Str::createRandomStringsNormally();
        }

        $this->assertTrue(Hash::check(self::WITHDRAWAL_KEY, $resident->fresh()->withdrawal_key_hash));
        $this->assertDatabaseHas('audit_logs', ['action' => 'ISSUE_WITHDRAWAL_KEY', 'target_id' => $resident->id]);
    }

    public function test_upgrade_revokes_legacy_approval_without_deleting_an_existing_payout(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $payout = $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => 1000, 'payout_status' => Transaction::PAYOUT_PENDING,
        ]);
        $migration = require database_path('migrations/2026_11_29_125137_secure_withdrawal_approvals.php');
        $migration->down();
        DB::table('profiles')->where('id', $resident->id)->update(['withdrawal_approval' => '{"amount":2000}']);

        $migration->up();

        $this->assertNull($resident->fresh()->withdrawal_approval);
        $this->assertSame(Transaction::PAYOUT_PENDING, $payout->fresh()->payout_status);
    }

    private function initializeWithPassword(string $password): PendingCommand
    {
        return $this->artisan('bank-sampah:init')
            ->expectsQuestion('Nama bank sampah', 'Bank Sampah RT 18')
            ->expectsQuestion('Nomor RT', '18')
            ->expectsQuestion('Nomor RW', '04')
            ->expectsQuestion('Nama lengkap pengurus', 'Pengurus RT 18')
            ->expectsQuestion('Nomor WhatsApp pengurus', '081234567871')
            ->expectsQuestion('Nomor rumah atau blok pengurus', 'B3')
            ->expectsQuestion('Kata sandi pengurus', $password)
            ->expectsQuestion('Ulangi kata sandi pengurus', $password);
    }
}
