<?php

namespace Tests\Feature;

use App\Actions\RecordDepositAction;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\WasteCategory;
use App\Services\PublicSiteCache;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicSiteCacheTest extends TestCase
{
    public function test_home_page_is_served_from_cache_on_repeat_visits(): void
    {
        $first = $this->countQueries(fn () => $this->get('/')->assertOk());
        $second = $this->countQueries(fn () => $this->get('/')->assertOk());

        $this->assertGreaterThan($second, $first, 'Kunjungan kedua harus lebih sedikit kueri karena data dilayani cache.');
    }

    public function test_recording_deposit_invalidates_public_home_cache(): void
    {
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->firstOrFail();
        $admin = Profile::where('role', 'admin')->where('tenant_id', $tenant->id)->firstOrFail();
        $category = WasteCategory::forTenant($tenant->id)->where('is_active', true)->firstOrFail();
        $resident = Profile::create([
            'id' => Str::uuid(),
            'tenant_id' => $tenant->id,
            'full_name' => 'Warga Uji Cache',
            'phone_number' => '089'.rand(100000000, 999999999),
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Blok Z No. 1',
            'role' => 'resident',
            'balance' => 0,
            'pin_hash' => Hash::make('1234'),
        ]);

        $htmlBefore = $this->get('/')->assertOk()->getContent();

        app(RecordDepositAction::class)->execute($resident->id, $admin->id, [
            ['category_id' => $category->id, 'weight' => 5],
        ], null, (string) Str::uuid());

        $htmlAfter = $this->get('/')->assertOk()->getContent();

        $this->assertNotSame($htmlBefore, $htmlAfter, 'Beranda publik harus berubah setelah setoran baru tanpa perlu membersihkan cache manual.');
    }

    public function test_category_mutation_invalidates_terms_cache(): void
    {
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->firstOrFail();
        $admin = Profile::where('role', 'admin')->where('tenant_id', $tenant->id)->firstOrFail();

        $this->get('/syarat-ketentuan')->assertOk()->assertDontSee('Komoditas Uji Cache');

        $this->actingAs($admin)->post('/admin/kategori', [
            'name' => 'Komoditas Uji Cache',
            'unit' => 'kg',
            'price_per_unit' => 2500,
            'acceptance_criteria' => 'Bersih dan kering',
        ])->assertSessionDoesntHaveErrors();

        $this->get('/syarat-ketentuan')->assertOk()->assertSee('Komoditas Uji Cache');
    }

    public function test_invalidation_is_scoped_per_tenant(): void
    {
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->firstOrFail();
        $other = Tenant::factory()->create();
        $cache = app(PublicSiteCache::class);

        $cache->remember($tenant->id, 'probe', fn (): int => 1);
        $cache->remember($other->id, 'probe', fn (): int => 1);

        $cache->invalidate($tenant->id);

        $this->assertSame(2, $cache->remember($tenant->id, 'probe', fn (): int => 2), 'Tenant yang diinvalidasi harus komputasi ulang.');
        $this->assertSame(1, $cache->remember($other->id, 'probe', fn (): int => 2), 'Tenant lain tidak boleh ikut terinvalidasi.');
    }

    public function test_cached_payloads_survive_database_driver_serialization(): void
    {
        // Driver cache produksi adalah database, yang menyimpan nilai dengan serialize().
        // Driver array pada pengujian tidak pernah menserialisasi, sehingga objek model
        // yang tercache hanya gagal di produksi (objek __PHP_Incomplete_Class). Kontrak:
        // semua payload cache publik harus array/skalar polos yang selamat round-trip.
        $tenant = Tenant::where('code', config('app.public_tenant_code'))->firstOrFail();
        $month = Carbon::now(config('app.business_timezone'))->format('Y-m');

        $this->get('/')->assertOk();
        $this->get('/syarat-ketentuan')->assertOk();

        // Kunjungan kedua menyusun ulang model dari array cache (hydrate) —
        // jalur inilah yang harus tetap merender dengan benar.
        $this->get('/')->assertOk();
        $this->get('/syarat-ketentuan')->assertOk();

        foreach (["pub:{$tenant->id}:v0:home:{$month}", "pub:{$tenant->id}:v0:terms"] as $key) {
            $cached = Cache::get($key);
            $this->assertNotNull($cached, "Key {$key} harus terisi setelah kunjungan pertama.");
            $this->assertContainsNoObjects($cached, $key);
            $this->assertEquals($cached, unserialize(serialize($cached)), "Payload {$key} harus selamat round-trip serialize.");
        }
    }

    private function assertContainsNoObjects(mixed $value, string $path): void
    {
        $this->assertFalse(is_object($value), "{$path} mengandung objek ".(is_object($value) ? get_class($value) : '').' — payload cache harus array polos.');
        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                $this->assertContainsNoObjects($child, "{$path}.{$childKey}");
            }
        }
    }

    private function countQueries(callable $act): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $act();

        return $count;
    }
}
