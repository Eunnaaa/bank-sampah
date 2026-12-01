<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PinLockoutTest extends TestCase
{
    private const RESIDENT_PHONE = '081999888777';

    private const RESIDENT_PIN = '1234';

    private const LOGIN_REFUSAL = 'Nomor WhatsApp atau PIN/kata sandi tidak sesuai. PIN yang salah berulang kali akan mengunci akun sementara. Hubungi pengurus RT jika belum terdaftar atau lupa PIN.';

    private const BALANCE_REFUSAL = 'Nomor WhatsApp atau PIN tidak sesuai. PIN yang salah berulang kali akan mengunci akun sementara. Hubungi pengurus RT jika belum terdaftar atau lupa PIN.';

    public function test_fifth_wrong_pin_refuses_the_correct_pin_until_fifteen_minutes_pass(): void
    {
        $this->enterWrongPins(5);
        $this->waitOutTheRouteThrottle();

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertSessionHas('error', self::LOGIN_REFUSAL);
        $this->assertGuest();

        $this->travel(15)->minutes();

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertRedirect(route('warga.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_correct_pin_forgets_earlier_wrong_attempts(): void
    {
        $this->enterWrongPins(4);
        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertRedirect(route('warga.dashboard'));
        $this->post('/logout');
        $this->waitOutTheRouteThrottle();
        $this->enterWrongPins(4);

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertRedirect(route('warga.dashboard'));
        $this->assertAuthenticated();
    }

    public function test_twenty_wrong_pins_in_a_day_lock_the_account_for_the_rest_of_the_day(): void
    {
        foreach (range(1, 4) as $round) {
            $this->enterWrongPins(5);
            $this->travel(16)->minutes();
        }

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertSessionHas('error', self::LOGIN_REFUSAL);
        $this->assertGuest();

        $this->travel(24)->hours();

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertRedirect(route('warga.dashboard'));
    }

    #[TestWith(['62081999888777'])]
    #[TestWith(['0081999888777'])]
    public function test_alternate_phone_format_shares_the_attempt_limit_of_the_same_account(string $phone): void
    {
        $this->enterWrongPins(5);

        $this->post('/login', ['phone' => $phone, 'pin' => '9999'])->assertTooManyRequests();
    }

    public function test_wrong_pins_on_the_balance_page_also_lock_the_login(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->post('/cek-saldo', ['phone' => self::RESIDENT_PHONE, 'pin' => '9999'])
                ->assertSessionHas('error', self::BALANCE_REFUSAL);
        }
        $this->waitOutTheRouteThrottle();

        $this->post('/cek-saldo', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertSessionHas('error', self::BALANCE_REFUSAL);
        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => self::RESIDENT_PIN])
            ->assertSessionHas('error', self::LOGIN_REFUSAL);
        $this->assertGuest();
    }

    public function test_locked_pin_cannot_approve_a_withdrawal_and_names_the_wait(): void
    {
        $this->freezeTime();
        $resident = Profile::where('phone_number', self::RESIDENT_PHONE)->firstOrFail();
        $resident->update(['balance' => 50000]);
        $this->issueWithdrawalKey($resident);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id]);
        foreach (range(1, 4) as $attempt) {
            $this->post('/warga/profil/persetujuan-penarikan', ['amount' => 1000, 'current_pin' => '9999', 'withdrawal_key' => self::WITHDRAWAL_KEY])
                ->assertSessionHasErrors(['current_pin' => 'PIN saat ini tidak sesuai.']);
        }
        $this->post('/warga/profil/persetujuan-penarikan', ['amount' => 1000, 'current_pin' => '9999', 'withdrawal_key' => self::WITHDRAWAL_KEY])
            ->assertSessionHasErrors(['current_pin' => 'PIN dikunci sementara karena beberapa kali salah. Coba lagi dalam 15 menit atau hubungi pengurus RT.']);
        $this->waitOutTheRouteThrottle();

        $this->post('/warga/profil/persetujuan-penarikan', ['amount' => 1000, 'current_pin' => self::RESIDENT_PIN, 'withdrawal_key' => self::WITHDRAWAL_KEY])
            ->assertSessionHasErrors(['current_pin' => 'PIN dikunci sementara karena beberapa kali salah. Coba lagi dalam 14 menit atau hubungi pengurus RT.'])
            ->assertSessionMissing('withdrawal_code');

        $this->assertNull($resident->fresh()->withdrawal_approval);
    }

    public function test_pin_reset_by_the_admin_unlocks_the_account(): void
    {
        $resident = Profile::where('phone_number', self::RESIDENT_PHONE)->firstOrFail();
        $this->enterWrongPins(5);
        $this->waitOutTheRouteThrottle();
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/reset-pin")
            ->assertSessionHas('success');
        $token = Str::after(session('activation_url'), 'token=');
        $this->post('/logout');
        $this->post(route('register.post'), ['token' => $token, 'pin' => '4321', 'pin_confirmation' => '4321']);
        $this->post('/logout');

        $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => '4321'])
            ->assertRedirect(route('warga.dashboard'));
    }

    #[TestWith(['081200000000', '1234'], 'unregistered number')]
    #[TestWith(['081999888777', '9999'], 'resident with a wrong PIN')]
    #[TestWith(['081234567890', 'salah-sekali'], 'staff with a wrong password')]
    public function test_login_refusal_does_not_reveal_whether_the_number_is_registered(string $phone, string $secret): void
    {
        $this->post('/login', ['phone' => $phone, 'password' => $secret])
            ->assertSessionHas('error', self::LOGIN_REFUSAL);

        $this->assertGuest();
    }

    #[TestWith(['081200000000'], 'unregistered number')]
    #[TestWith(['081999888777'], 'resident with a wrong PIN')]
    public function test_balance_check_refusal_does_not_reveal_whether_the_number_is_registered(string $phone): void
    {
        $this->post('/cek-saldo', ['phone' => $phone, 'pin' => '9999'])
            ->assertSessionHas('error', self::BALANCE_REFUSAL);
    }

    public function test_activation_prompt_does_not_show_the_resident_name_to_a_guest(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        Profile::create(['tenant_id' => $admin->tenant_id, 'full_name' => 'Ibu Rahasia Sekali', 'phone_number' => '081377776666',
            'rt' => '05', 'rw' => '08', 'house_number' => 'Blok Z No. 9', 'role' => 'resident', 'balance' => 0]);

        $this->post('/login', ['phone' => '081377776666', 'pin' => '0000'])
            ->assertOk()
            ->assertSee('Kode Undangan dari Pengurus')
            ->assertDontSee('Ibu Rahasia Sekali');
    }

    private function enterWrongPins(int $times): void
    {
        foreach (range(1, $times) as $attempt) {
            $this->post('/login', ['phone' => self::RESIDENT_PHONE, 'pin' => '9999'])
                ->assertSessionHas('error', self::LOGIN_REFUSAL);
        }
    }

    private function waitOutTheRouteThrottle(): void
    {
        $this->travel(61)->seconds();
    }
}
