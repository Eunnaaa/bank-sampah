<?php

namespace Tests\Feature;

use App\Actions\RecordDepositAction;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\WasteCategory;
use Tests\TestCase;

class WasteBankEnhancementsTest extends TestCase
{
    protected function getAdmin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    protected function getResident(): Profile
    {
        return Profile::where('role', 'resident')->firstOrFail();
    }

    public function test_admin_can_register_resident_with_specific_savings_type(): void
    {
        $admin = $this->getAdmin();

        $payload = [
            'full_name' => 'Keluarga Ahmad Dahlan',
            'phone_number' => '087811223344',
            'rt' => '05',
            'rw' => '08',
            'house_number' => 'Blok D No. 15',
            'savings_type' => 'charity',
            'pin' => '5678',
        ];

        $response = $this->actingAs($admin)->post('/admin/warga', $payload);
        $response->assertSessionHasNoErrors();

        $resident = Profile::where('phone_number', '087811223344')->first();
        $this->assertNotNull($resident);
        $this->assertEquals('charity', $resident->savings_type);
        $this->assertEquals('Minat Sedekah Sampah (saldo warga)', $resident->savings_type_label);
    }

    public function test_admin_can_update_resident_savings_type(): void
    {
        $admin = $this->getAdmin();
        $resident = $this->getResident();

        $payload = [
            'full_name' => $resident->full_name,
            'phone_number' => $resident->phone_number,
            'rt' => $resident->rt,
            'rw' => $resident->rw,
            'house_number' => $resident->house_number,
            'savings_type' => 'eid',
        ];

        $response = $this->actingAs($admin)->put("/admin/warga/{$resident->id}", $payload);
        $response->assertSessionHasNoErrors();

        $resident->refresh();
        $this->assertEquals('eid', $resident->savings_type);
        $this->assertEquals('Tabungan Hari Raya', $resident->savings_type_label);
    }

    public function test_admin_can_update_operational_schedule_and_audit_log_recorded(): void
    {
        $admin = $this->getAdmin();
        $tenant = Tenant::findOrFail($admin->tenant_id);

        $payload = [
            'collection_schedule' => 'Setiap Minggu ke-1 & ke-3',
            'next_collection_date' => now()->addDays(5)->format('Y-m-d'),
            'collection_note' => 'Posko RT buka jam 08:00 - 11:00 WIB',
        ];

        $response = $this->actingAs($admin)->post('/admin/jadwal-operasional', $payload);
        $response->assertRedirect();
        $response->assertSessionHas('success');

        $tenant->refresh();
        $this->assertEquals('Setiap Minggu ke-1 & ke-3', $tenant->collection_schedule);
        $this->assertEquals('Posko RT buka jam 08:00 - 11:00 WIB', $tenant->collection_note);

        $this->assertTrue(
            AuditLog::where('action', 'UPDATE_SCHEDULE')
                ->where('target_id', $tenant->id)
                ->exists()
        );
    }

    public function test_public_home_and_resident_dashboard_display_schedule(): void
    {
        $admin = $this->getAdmin();
        $tenant = Tenant::findOrFail($admin->tenant_id);
        CollectionSchedule::query()->delete();
        $tenant->update([
            'collection_schedule' => 'Minggu Pertama Setiap Bulan',
            'next_collection_date' => now()->addDays(3)->format('Y-m-d'),
            'collection_note' => 'Bawa sampah anorganik dalam kondisi bersih',
        ]);

        // Beranda publik
        $this->get('/')
            ->assertOk()
            ->assertSee('Jadwal Penimbangan Sampah Berikutnya')
            ->assertSee('Minggu Pertama Setiap Bulan')
            ->assertSee('Pos Timbang Buka');

        // Portal Warga
        $resident = $this->getResident();
        $this->withSession(['resident_id' => $resident->id])
            ->get('/warga/dashboard')
            ->assertOk()
            ->assertSee('Jadwal Penimbangan Sampah Berikutnya di Pos RT')
            ->assertSee('Minggu Pertama Setiap Bulan');
    }

    public function test_public_home_uses_the_configured_rt_for_identity_schedule_catalog_and_totals(): void
    {
        $publicTenant = Tenant::create([
            'code' => 'audit-rt07', 'name' => 'Bank Sampah RT 07', 'rt' => '07', 'rw' => '08',
            'collection_schedule' => 'Setiap Sabtu RT 07',
        ]);
        config(['app.public_tenant_code' => $publicTenant->code]);
        $category = $publicTenant->wasteCategories()->create(['name' => 'Kardus RT 07', 'unit' => 'kg', 'price_per_unit' => 900]);
        $resident = $this->getResident()->replicate()->fill(['tenant_id' => $publicTenant->id, 'phone_number' => '081800000070']);
        $resident->save();
        $transaction = $resident->transactions()->create(['type' => 'deposit', 'total_amount' => 1800]);
        $transaction->items()->create([
            'category_id' => $category->id, 'weight' => 2, 'price_per_unit_at_transaction' => 900, 'subtotal' => 1800,
        ]);
        $otherResident = $this->getResident();
        $otherCategory = WasteCategory::forTenant($otherResident->tenant_id)->where('unit', 'kg')->firstOrFail();
        app(RecordDepositAction::class)->execute($otherResident->id, $this->getAdmin()->id, [['category_id' => $otherCategory->id, 'weight' => 10]]);

        $this->get('/')->assertOk()
            ->assertSee('Bank Sampah RT 07')->assertSee('Setiap Sabtu RT 07')->assertSee('Kardus RT 07')
            ->assertDontSee($otherCategory->name)
            ->assertViewHas('report', fn (array $report): bool => (int) $report['totalAmount'] === 1800 && $report['totalWeightKg'] === 2.0);

        $publicTenant->update(['status' => 'inactive']);
        $this->get('/')->assertOk()->assertDontSee('Setiap Sabtu RT 07')->assertDontSee('Kardus RT 07')
            ->assertViewHas('report', fn (array $report): bool => (int) $report['totalAmount'] === 0 && $report['totalWeightKg'] === 0.0);
    }

    public function test_mixed_units_do_not_inflate_dashboard_weight_or_co2(): void
    {
        $admin = $this->getAdmin();
        $resident = $this->getResident();
        $kg = WasteCategory::forTenant($admin->tenant_id)->where('unit', 'kg')->firstOrFail();
        $liters = WasteCategory::forTenant($admin->tenant_id)->where('unit', 'liter')->firstOrFail();
        $pieces = WasteCategory::create(['tenant_id' => $admin->tenant_id, 'name' => 'Komoditas hitung', 'unit' => 'unit', 'price_per_unit' => 500]);
        app(RecordDepositAction::class)->execute($resident->id, $admin->id, [
            ['category_id' => $kg->id, 'weight' => 10],
            ['category_id' => $liters->id, 'weight' => 2],
            ['category_id' => $pieces->id, 'weight' => 3],
        ]);

        $this->get('/')->assertOk()->assertViewHas('report', fn (array $report): bool => $report['totalWeightKg'] === 10.0
            && $report['totalLiters'] === 2.0 && $report['totalUnits'] === 3.0);
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertViewHas('totalWasteKg', 10.0)->assertViewHas('co2ReductionKg', 29.0)
            ->assertViewHas('chartDays', fn ($days): bool => $days->sum('weight') === 10.0);
        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get('/warga/dashboard')->assertOk()
            ->assertViewHas('chartDays', fn ($days): bool => $days->sum('weight') === 10.0);
        $this->getJson('/api/warga/ringkasan')->assertOk()->assertJsonPath('data.total_weight_kg', 10)
            ->assertJsonPath('data.total_co2_kg', 29);
    }

    public function test_schedule_note_limit_matches_the_database_column(): void
    {
        $admin = $this->getAdmin();
        $maxLengthNote = str_repeat('é', 255);

        $this->actingAs($admin)->post('/admin/jadwal-operasional', ['collection_note' => $maxLengthNote])
            ->assertSessionHas('success');
        $this->from('/admin')->post('/admin/jadwal-operasional', ['collection_note' => $maxLengthNote.'a'])
            ->assertRedirect('/admin')->assertSessionHasErrors(['collection_note' => 'Catatan posko maksimal 255 karakter.']);
        $this->assertSame($maxLengthNote, $admin->tenant()->firstOrFail()->collection_note);
        $this->assertSame(1, AuditLog::where('action', 'UPDATE_SCHEDULE')->count());
    }
}
