<?php

namespace Tests\Feature;

use App\Actions\RecordDepositAction;
use App\Models\AuditLog;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuditRegressionTest extends TestCase
{
    public function test_resident_stays_signed_in_after_changing_their_own_pin(): void
    {
        $this->post('/login', ['phone' => '081999888777', 'pin' => '1234'])->assertRedirect(route('warga.dashboard'));

        $this->from('/warga/profil')->post('/warga/profil/ganti-pin', ['current_pin' => '1234', 'new_pin' => '2468', 'new_pin_confirmation' => '2468'])
            ->assertRedirect('/warga/profil')
            ->assertSessionHas('success', 'PIN keamanan Anda berhasil diperbarui!');

        $this->get('/warga/profil')->assertOk();
        $this->assertAuthenticated();
    }

    public function test_names_with_an_apostrophe_reach_inline_scripts_as_json(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        Profile::where('role', 'officer')->firstOrFail()->update(['full_name' => "Pak Ma'ruf"]);
        WasteCategory::forTenant($admin->tenant_id)->firstOrFail()->update(['name' => "Kertas Ma'had"]);

        $this->actingAs($admin)->get('/admin/petugas')
            ->assertOk()
            ->assertSee('&quot;name&quot;:&quot;Pak Ma\\u0027ruf&quot;', false)
            ->assertSee('data-confirm="Apakah Anda yakin ingin menghapus akun petugas Pak Ma&#039;ruf?"', false)
            ->assertDontSee("Pak Ma&#039;ruf' }", false)
            ->assertDontSee("petugas Pak Ma&#039;ruf?'", false);
        $this->get('/admin/kategori')
            ->assertOk()
            ->assertSee('data-confirm="Apakah Anda yakin ingin menghapus komoditas Kertas Ma&#039;had?', false)
            ->assertDontSee("Kertas Ma'had?", false);
    }

    public function test_category_price_above_the_column_limit_is_refused_with_a_validation_error(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $category = WasteCategory::forTenant($admin->tenant_id)->firstOrFail();
        $originalPrice = $category->price_per_unit;

        $this->actingAs($admin)->post('/admin/kategori', ['name' => 'Uji Batas', 'unit' => 'kg', 'price_per_unit' => 3000000000])
            ->assertSessionHasErrors('price_per_unit');
        $this->put("/admin/kategori/{$category->id}/harga", ['price_per_unit' => 3000000000])
            ->assertSessionHasErrors('price_per_unit');
        $this->put("/admin/kategori/{$category->id}", ['name' => $category->name, 'unit' => $category->unit, 'price_per_unit' => 3000000000])
            ->assertSessionHasErrors('price_per_unit');

        $this->assertDatabaseMissing('waste_categories', ['name' => 'Uji Batas']);
        $this->assertSame($originalPrice, $category->fresh()->price_per_unit);
    }

    #[TestWith(['123'], 'too short to sign in')]
    #[TestWith(['08888888888888888888888888888888888888888888888888888888888888'], 'longer than the column')]
    public function test_resident_phone_number_must_be_eight_to_sixteen_digits(string $phone): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $payload = ['full_name' => 'Uji Nomor', 'phone_number' => $phone, 'rt' => '05', 'rw' => '08', 'house_number' => 'A1'];

        $this->actingAs($admin)->post('/admin/warga', $payload)
            ->assertSessionHasErrors(['phone_number' => 'Nomor WhatsApp harus 8 sampai 16 digit.']);
        $this->put("/admin/warga/{$resident->id}", $payload)
            ->assertSessionHasErrors(['phone_number' => 'Nomor WhatsApp harus 8 sampai 16 digit.']);

        $this->assertDatabaseMissing('profiles', ['full_name' => 'Uji Nomor']);
        $this->assertSame('081999888777', $resident->fresh()->phone_number);
    }

    public function test_officer_with_an_invalid_phone_or_overlong_rt_is_refused(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $payload = ['full_name' => 'Uji Petugas', 'phone_number' => '081366664444', 'house_number' => 'Pos 1', 'password' => 'rahasia123'];

        $this->actingAs($admin)->post('/admin/petugas', ['rt' => str_repeat('9', 20)] + $payload)->assertSessionHasErrors('rt');
        $this->post('/admin/petugas', ['phone_number' => '123'] + $payload)
            ->assertSessionHasErrors(['phone_number' => 'Nomor WhatsApp harus 8 sampai 16 digit.']);

        $this->assertDatabaseMissing('profiles', ['full_name' => 'Uji Petugas']);
    }

    public function test_officer_who_recorded_a_sale_cannot_be_deleted(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->firstOrFail();
        $category = WasteCategory::forTenant($admin->tenant_id)->where('unit', 'kg')->firstOrFail();
        app(RecordDepositAction::class)->execute($resident->id, $admin->id, [['category_id' => $category->id, 'weight' => 5]]);
        $officer = Profile::create(['tenant_id' => $admin->tenant_id, 'full_name' => 'Petugas Jual', 'phone_number' => '081366663333',
            'rt' => '05', 'rw' => '08', 'house_number' => 'Pos', 'role' => 'officer', 'balance' => 0, 'password_hash' => Hash::make('rahasia123')]);
        $this->actingAs($officer)->post(route('admin.sales.store'), ['request_id' => (string) Str::uuid(), 'buyer_name' => 'Pengepul Uji',
            'sale_date' => now(config('app.business_timezone'))->toDateString(), 'items' => [['category_id' => $category->id, 'weight' => 2, 'selling_price_per_unit' => 8000]]]);
        $sale = OfftakerSale::sole();

        $this->actingAs($admin)->delete("/admin/petugas/{$officer->id}")
            ->assertSessionHas('error', 'Petugas Petugas Jual memiliki riwayat penimbangan atau penjualan dan tidak dapat dihapus demi integritas data.');

        $this->assertModelExists($officer);
        $this->assertSame($officer->id, $sale->fresh()->officer_id);
    }

    public function test_forwarded_ip_is_recorded_only_when_the_proxy_is_trusted(): void
    {
        $login = fn () => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->post('/login', ['phone' => '081234567890', 'password' => 'admin123456'], ['X-Forwarded-For' => '203.0.113.9']);

        $login();
        $this->assertSame('10.0.0.5', AuditLog::where('action', 'STAFF_LOGIN')->latest('created_at')->value('ip_address'));
        $this->post('/logout');
        AuditLog::where('action', 'STAFF_LOGIN')->delete();
        config(['trustedproxy.proxies' => '*']);

        $login();
        $this->assertSame('203.0.113.9', AuditLog::where('action', 'STAFF_LOGIN')->latest('created_at')->value('ip_address'));
    }

    public function test_pages_send_headers_that_block_framing_and_content_sniffing(): void
    {
        $response = $this->get('/login')->assertOk();
        preg_match('/<script[^>]*nonce="([^"]+)"/', $response->getContent(), $match);
        $nonce = $match[1] ?? '';
        $this->assertNotSame('', $nonce);
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*nonce="'.preg_quote($nonce, '/').'")[^>]*>/', $response->getContent());

        $response
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy', "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'; form-action 'self'")
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_alpine_and_fonts_are_served_locally_from_a_pinned_version(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('js/alpine-csp-3.17.5.min.js?v=', false)
            ->assertSee('integrity="sha384-', false)
            ->assertSee('css/fonts.css?v=', false)
            ->assertDontSee('cdn.jsdelivr.net', false)
            ->assertDontSee('fonts.googleapis.com', false);
        $this->assertFileExists(public_path('js/alpine-csp-3.17.5.min.js'));
    }

    #[TestWith(['admin.weighing.index'])]
    #[TestWith(['admin.schedules.index'])]
    #[TestWith(['admin.residents.index'])]
    #[TestWith(['admin.sales.create'])]
    public function test_staff_page_loads_the_csp_compatible_alpine_build(string $routeName): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $asset = 'js/alpine-csp-3.17.5.min.js';

        $response = $this->actingAs($officer)->get(route($routeName));

        $response->assertOk()
            ->assertSee($asset.'?v=', false)
            ->assertSee('integrity="sha384-', false)
            ->assertDontSee('js/alpine-3.17.5.min.js', false);
        $this->assertStringNotContainsString("'unsafe-eval'", $response->headers->get('Content-Security-Policy'));
        // SRI harus melekat pada tag script aset berversi, bukan aset polos.
        $this->assertMatchesRegularExpression('/'.preg_quote($asset, '/').'\?v=[0-9a-f]+" integrity="sha384-/', $response->getContent());
    }

    public function test_resident_deposit_request_page_loads_the_csp_compatible_alpine_build(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $response = $this->withSession(['resident_id' => $resident->id])->get(route('warga.deposits.index'));

        $response->assertOk()
            ->assertSee('js/alpine-csp-3.17.5.min.js?v=', false)
            ->assertSee('integrity="sha384-', false)
            ->assertDontSee('js/alpine-3.17.5.min.js', false);
        $this->assertStringNotContainsString("'unsafe-eval'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_home_page_loads_the_csp_compatible_alpine_build(): void
    {
        $response = $this->get(route('home'));

        $response->assertOk()
            ->assertSee('js/alpine-csp-3.17.5.min.js?v=', false)
            ->assertSee('integrity="sha384-', false)
            ->assertDontSee('js/alpine-3.17.5.min.js', false);
        $this->assertStringNotContainsString("'unsafe-eval'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_unknown_address_shows_the_indonesian_not_found_page(): void
    {
        $this->get('/alamat-yang-tidak-ada')->assertNotFound()->assertSee('Halaman tidak ditemukan');
    }

    public function test_officer_opening_an_admin_only_page_sees_the_indonesian_forbidden_page(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())
            ->get('/admin/petugas')
            ->assertForbidden()
            ->assertSee('Akses ditolak');
    }

    public function test_throttled_login_shows_the_indonesian_too_many_attempts_page(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->post('/login', ['phone' => '081200000000', 'pin' => '9999']);
        }

        $this->post('/login', ['phone' => '081200000000', 'pin' => '9999'])
            ->assertTooManyRequests()
            ->assertSee('Terlalu banyak percobaan');
    }

    #[TestWith(['errors.419', 'Sesi berakhir'])]
    #[TestWith(['errors.500', 'Terjadi kesalahan di server'])]
    #[TestWith(['errors.503', 'Sedang dalam pemeliharaan'])]
    public function test_error_page_explains_the_problem_in_indonesian(string $view, string $title): void
    {
        $this->view($view)->assertSee($title)->assertSee('Si-BankSampah');
    }
}
