<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceController;
use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SecurityRegressionTest extends TestCase
{
    #[TestWith(['/cek-saldo', '1'])]
    #[TestWith(['/cek-saldo', '!!!'])]
    public function test_activation_rejects_partial_or_empty_normalized_addresses(string $path, string $houseNumber): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['pin_hash' => null]);

        $this->post($path, [
            'phone' => $resident->phone_number,
            'pin' => '9876',
            'house_number' => $houseNumber,
        ]);

        $this->assertNull($resident->fresh()->pin_hash);
        $this->assertGuest();
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[TestWith(['/login', AuthController::FAILED_LOGIN_MESSAGE])]
    #[TestWith(['/cek-saldo', BalanceController::FAILED_SEARCH_MESSAGE])]
    public function test_account_without_a_pin_looks_the_same_as_an_unregistered_number(string $path, string $refusal): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['pin_hash' => null]);
        $resident->issueActivationToken();

        $this->post($path, ['phone' => $resident->phone_number, 'pin' => '4567'])->assertSessionHas('error', $refusal);
        $this->post($path, ['phone' => '081200000099', 'pin' => '4567'])->assertSessionHas('error', $refusal);

        $this->assertNull($resident->fresh()->pin_hash);
        $this->assertGuest();
    }

    #[TestWith(['POST', '/login', ['phone' => ['081999888777'], 'pin' => '1234']])]
    #[TestWith(['POST', '/login', ['phone' => '081999888777', 'password' => ['1234']]])]
    #[TestWith(['POST', '/cek-saldo', ['phone' => ['081999888777'], 'pin' => '1234']])]
    #[TestWith(['POST', '/cek-saldo', ['phone' => '081999888777', 'pin' => ['1234']]])]
    #[TestWith(['POST', '/cek-saldo/ubah-pin', ['resident_id' => ['x'], 'current_pin' => '1234', 'new_pin' => '5678']])]
    #[TestWith(['GET', '/warga', ['q' => ['x']]])]
    public function test_public_endpoints_reject_array_input_without_a_server_error(string $method, string $uri, array $input): void
    {
        $this->call($method, $uri, $input)->assertRedirect()->assertSessionHasErrors();

        $this->assertGuest();
    }

    #[TestWith(['admin.residents.index', ['q' => ['x']]])]
    #[TestWith(['admin.audit-log.index', ['q' => ['x']]])]
    #[TestWith(['admin.audit-log.index', ['action' => ['x']]])]
    public function test_staff_searches_reject_array_input_without_a_server_error(string $route, array $query): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->get(route($route, $query))->assertRedirect()->assertSessionHasErrors();
    }

    public function test_resident_history_api_ignores_an_array_type_filter(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->getJson(route('api.warga.transactions', ['type' => ['deposit']]))->assertOk();
    }

    public function test_login_limit_is_shared_across_aliases_and_phone_formats(): void
    {
        foreach (['/login', '/masuk', '/petugas', '/warga/masuk', '/login'] as $path) {
            $this->post($path, ['phone' => '081999888777', 'pin' => '9999'])
                ->assertSessionHas('error');
        }

        $this->post('/masuk', ['phone' => '+62 81999888777', 'pin' => '1234'])
            ->assertStatus(429)->assertHeader('Retry-After');
        $this->assertGuest();
    }

    #[TestWith(['/cek-saldo'])]
    public function test_pin_endpoints_limit_attempts(string $path): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $originalHash = $resident->pin_hash;
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post($path, ['phone' => $resident->phone_number, 'pin' => '9999']);
        }

        $response->assertStatus(429);
        $this->assertSame($originalHash, $resident->fresh()->pin_hash);
    }

    public function test_pin_change_limit_cannot_be_bypassed_with_a_different_phone(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $originalHash = $resident->pin_hash;
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $response = $this->post('/cek-saldo/ubah-pin', [
                'phone' => '0810000000'.$attempt, 'resident_id' => $resident->id,
                'current_pin' => '9999', 'new_pin' => '2468', 'new_pin_confirmation' => '2468',
            ]);
        }

        $response->assertStatus(429);
        $this->assertSame($originalHash, $resident->fresh()->pin_hash);
    }

    public function test_first_activation_requires_a_one_time_invitation(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['pin_hash' => null]);

        $token = $resident->issueActivationToken();
        $this->post(route('register.post'), ['token' => $token, 'pin' => '2468', 'pin_confirmation' => '2468'])
            ->assertRedirect(route('warga.dashboard'));

        $this->assertTrue(Hash::check('2468', $resident->fresh()->pin_hash));
        $this->assertAuthenticatedAs($resident);
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $resident->tenant_id, 'action' => 'RESIDENT_PIN_ACTIVATED',
        ]);
    }

    public function test_resident_catalog_only_returns_categories_from_their_tenant(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        [$otherResident, $otherCategory] = $this->otherTenantRecords();

        $this->withSession(['resident_id' => $resident->id])
            ->getJson('/api/warga/katalog')->assertOk()->assertJsonMissing(['id' => $otherCategory->id]);
    }

    public function test_staff_cannot_read_or_modify_another_tenants_data(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        [$resident, $category] = $this->otherTenantRecords();
        $transaction = Transaction::create([
            'resident_id' => $resident->id, 'type' => 'deposit', 'total_amount' => 1000,
        ]);
        $this->actingAs($admin);

        $this->getJson("/admin/warga/{$resident->id}/riwayat")->assertNotFound();
        $this->post("/admin/warga/{$resident->id}/reset-pin", ['new_pin' => '2222'])->assertNotFound();
        $this->put("/admin/warga/{$resident->id}", [])->assertNotFound();
        $this->getJson("/admin/transaksi/{$transaction->id}")->assertNotFound();
        $this->put("/admin/kategori/{$category->id}/harga", ['price_per_unit' => 99])->assertNotFound();
        $this->delete("/admin/kategori/{$category->id}")->assertNotFound();
        $this->get('/admin/warga')->assertOk()->assertDontSee($resident->full_name);
        $this->get('/admin/kategori')->assertOk()->assertDontSee($category->name);
        $this->get('/admin')->assertOk()->assertDontSee($resident->full_name)->assertDontSee($category->name);
        $this->get('/admin/laporan')->assertOk()->assertDontSee($resident->full_name)->assertDontSee($category->name);
        $csv = $this->get('/admin/laporan/export-csv');
        $csv->assertOk();
        $this->assertStringNotContainsString($category->name, $csv->streamedContent());
        $ledger = $this->get('/admin/laporan/export-ledger');
        $ledger->assertOk();
        $this->assertStringNotContainsString($resident->full_name, $ledger->streamedContent());
        $this->assertSame(10000, (int) $resident->fresh()->balance);
        $this->assertSame(1000, $category->fresh()->price_per_unit);
    }

    public function test_admin_cannot_reactivate_another_tenants_resident(): void
    {
        [$resident] = $this->otherTenantRecords();
        $resident->forceFill(['deactivated_at' => now()])->save();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/aktifkan")
            ->assertNotFound();

        $this->assertNotNull($resident->fresh()->deactivated_at);
    }

    public function test_admin_cannot_anonymize_another_tenants_resident(): void
    {
        [$resident] = $this->otherTenantRecords();
        $resident->forceFill(['balance' => 0, 'deactivated_at' => now()])->save();

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->post("/admin/warga/{$resident->id}/anonimkan", ['admin_password' => 'admin123456'])
            ->assertNotFound();

        $this->assertSame('Nasabah Rahasia RT Lain', $resident->fresh()->full_name);
    }

    public function test_cross_tenant_deposit_and_withdrawal_leave_money_unchanged(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        [$resident, $category] = $this->otherTenantRecords();
        $ownResident = Profile::where('role', 'resident')->where('tenant_id', $admin->tenant_id)->firstOrFail();
        $this->actingAs($admin);

        foreach ([$resident, $ownResident] as $target) {
            $this->postJson('/admin/timbang', [
                'request_id' => (string) Str::uuid(),
                'resident_id' => $target->id,
                'items' => [['category_id' => $category->id, 'weight' => 1]],
            ])->assertUnprocessable();
        }
        $this->post('/admin/warga/tarik', ['request_id' => (string) Str::uuid(), 'resident_id' => $resident->id, 'amount' => 1000, 'authorization_code' => 'APPROVAL1234', 'admin_password' => 'admin123456'])
            ->assertSessionHas('error');

        $this->assertSame(10000, (int) $resident->fresh()->balance);
        $this->assertSame(0, (int) $ownResident->fresh()->balance);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('transaction_items', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_audit_logs_keep_their_tenant_after_the_officer_is_deleted(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $log = AuditLog::create([
            'tenant_id' => $admin->tenant_id, 'actor_id' => $officer->id,
            'actor_name' => $officer->full_name, 'action' => 'STAFF_LOGIN',
            'target_type' => 'auth', 'target_id' => $officer->id, 'details' => 'Riwayat petugas lama',
        ]);
        $officer->delete();

        $this->actingAs($admin)->get('/admin/audit-log')->assertOk()->assertSee($log->details);
    }

    public function test_audit_migration_backfills_known_actors_and_keeps_unknown_actors_unassigned(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $migration = require database_path('migrations/2026_11_05_105858_add_tenant_id_to_audit_logs_table.php');
        $migration->down();
        $log = AuditLog::create([
            'actor_id' => $admin->id, 'action' => 'STAFF_LOGIN',
            'target_type' => 'auth', 'target_id' => $admin->id,
        ]);
        $unknown = AuditLog::create([
            'actor_id' => 'deleted-actor', 'action' => 'STAFF_LOGIN',
            'target_type' => 'auth', 'target_id' => 'deleted-actor',
        ]);

        $migration->up();

        $this->assertSame($admin->tenant_id, $log->fresh()->tenant_id);
        $this->assertNull($unknown->fresh()->tenant_id);
    }

    #[TestWith(['1234'])]
    #[TestWith(['0000'])]
    #[TestWith(['1111'])]
    #[TestWith(['4567'])]
    #[TestWith(['8765'])]
    #[TestWith(['2580'])]
    public function test_pin_activation_rejects_an_easily_guessed_pin(string $pin): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['pin_hash' => null]);
        $token = $resident->issueActivationToken();

        $this->post(route('register.post'), ['token' => $token, 'pin' => $pin, 'pin_confirmation' => $pin])
            ->assertSessionHasErrors('pin');

        $this->assertNull($resident->fresh()->pin_hash);
        $this->assertGuest();
    }

    public function test_self_registration_rejects_an_easily_guessed_pin(): void
    {
        $this->post(route('register.post'), [
            'full_name' => 'Warga PIN Lemah', 'phone_number' => '081200001111',
            'house_number' => 'Blok Q No. 1', 'pin' => '1234', 'pin_confirmation' => '1234',
        ])->assertSessionHasErrors('pin');

        $this->assertDatabaseMissing('profiles', ['phone_number' => '081200001111']);
    }

    public function test_public_pin_change_rejects_an_easily_guessed_new_pin(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $originalHash = $resident->pin_hash;

        $this->post('/cek-saldo/ubah-pin', [
            'resident_id' => $resident->id, 'current_pin' => '1234',
            'new_pin' => '0000', 'new_pin_confirmation' => '0000',
        ])->assertSessionHasErrors('new_pin');

        $this->assertSame($originalHash, $resident->fresh()->pin_hash);
    }

    public function test_public_pin_change_requires_a_matching_confirmation(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $originalHash = $resident->pin_hash;

        $this->post('/cek-saldo/ubah-pin', [
            'resident_id' => $resident->id, 'current_pin' => '1234', 'new_pin' => '2468',
        ])->assertSessionHasErrors('new_pin');
        $this->post('/cek-saldo/ubah-pin', [
            'resident_id' => $resident->id, 'current_pin' => '1234',
            'new_pin' => '2468', 'new_pin_confirmation' => '1357',
        ])->assertSessionHasErrors('new_pin');

        $this->assertSame($originalHash, $resident->fresh()->pin_hash);
    }

    public function test_dashboard_pin_change_rejects_an_easily_guessed_new_pin(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $originalHash = $resident->pin_hash;

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->post('/warga/profil/ganti-pin', [
                'current_pin' => '1234', 'new_pin' => '6789', 'new_pin_confirmation' => '6789',
            ])->assertSessionHasErrors('new_pin');

        $this->assertSame($originalHash, $resident->fresh()->pin_hash);
    }

    public function test_replay_request_refuses_a_transaction_owned_by_another_tenant(): void
    {
        [$otherResident] = $this->otherTenantRecords();
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $requestId = (string) Str::uuid();
        $requestHash = hash('sha256', 'muatan transaksi');
        $transaction = $otherResident->transactions()->create([
            'type' => 'deposit', 'total_amount' => 1000, 'balance_after' => 11000,
            'request_id' => $requestId, 'request_hash' => $requestHash,
        ]);

        try {
            Transaction::replayRequest($requestId, $requestHash, $admin->tenant_id);
            $this->fail('Replay lintas tenant seharusnya ditolak.');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $this->assertSame($transaction->id, Transaction::replayRequest($requestId, $requestHash, $otherResident->tenant_id)?->id);
    }

    /** @return array{Profile, WasteCategory} */
    private function otherTenantRecords(): array
    {
        $tenant = Tenant::create(['code' => 'other-rt', 'name' => 'RT Lain', 'rt' => '06', 'rw' => '08']);
        $resident = Profile::create([
            'tenant_id' => $tenant->id, 'full_name' => 'Nasabah Rahasia RT Lain',
            'phone_number' => '081777000111', 'rt' => '06', 'rw' => '08',
            'house_number' => 'Z99', 'role' => 'resident', 'balance' => 10000,
            'pin_hash' => Hash::make('1234'),
        ]);
        $category = WasteCategory::create([
            'tenant_id' => $tenant->id, 'name' => 'Kategori Rahasia RT Lain',
            'unit' => 'kg', 'price_per_unit' => 1000, 'is_active' => true,
        ]);

        return [$resident, $category];
    }

    #[TestWith(['GET', '/admin/penjualan/bukan-uuid'])]
    #[TestWith(['GET', '/admin/transaksi/bukan-uuid'])]
    #[TestWith(['GET', '/admin/warga/bukan-uuid/riwayat'])]
    #[TestWith(['PUT', '/admin/warga/bukan-uuid'])]
    #[TestWith(['PUT', '/admin/kategori/bukan-uuid/toggle'])]
    #[TestWith(['POST', '/admin/petugas/bukan-uuid/reset-password'])]
    public function test_staff_route_with_a_malformed_id_returns_404(string $method, string $uri): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->call($method, $uri)
            ->assertNotFound();
    }

    public function test_resident_receipt_with_a_malformed_id_returns_404(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])
            ->getJson('/warga/transaksi/bukan-uuid')
            ->assertNotFound();
    }

    #[TestWith(['%'])]
    #[TestWith(['_'])]
    public function test_resident_search_treats_like_wildcards_as_plain_text(string $wildcard): void
    {
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())
            ->get(route('admin.residents.index', ['q' => $wildcard]))
            ->assertOk()
            ->assertViewHas('residents', fn ($residents): bool => $residents->total() === 0);
    }
}
