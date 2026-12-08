<?php

namespace Tests\Feature;

use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\WasteCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CategoryControllerTest extends TestCase
{
    public function test_officer_opens_waste_management_with_price_form_but_without_catalog_actions(): void
    {
        $this->actingAs($this->officer());

        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.categories.index'))->assertSee('Manajemen Sampah');
        $this->get(route('admin.categories.index'))->assertOk()
            ->assertSee('Manajemen Sampah')
            ->assertSee('Perbarui Harga')
            ->assertDontSee('+ Tambah Komoditas Baru')
            ->assertDontSee('action="'.route('admin.categories.store').'"', false);
    }

    public function test_officer_updates_a_buying_price_and_the_change_is_audited(): void
    {
        $officer = $this->officer();
        $category = WasteCategory::factory()->create(['tenant_id' => $officer->tenant_id, 'name' => 'Kardus Uji', 'price_per_unit' => 2000]);

        $this->actingAs($officer)->put(route('admin.categories.update-price', $category), ['price_per_unit' => 2500])
            ->assertSessionHas('success', 'Harga Kardus Uji berhasil diperbarui.');

        $this->assertSame(2500, $category->fresh()->price_per_unit);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'UPDATE_PRICE', 'actor_id' => $officer->id, 'target_id' => $category->id,
            'details' => 'Penyesuaian harga Kardus Uji: Rp 2000 -> Rp 2500',
        ]);
    }

    #[DataProvider('adminOnlyCatalogActions')]
    public function test_officer_cannot_change_the_catalog_itself(string $method, string $route): void
    {
        $officer = $this->officer();
        $category = WasteCategory::factory()->create(['tenant_id' => $officer->tenant_id, 'name' => 'Kardus Uji', 'unit' => 'kg', 'price_per_unit' => 2000]);

        $this->actingAs($officer)->call($method, route($route, $route === 'admin.categories.store' ? [] : $category), [
            'name' => 'Diubah Petugas', 'unit' => 'kg', 'price_per_unit' => 9000,
        ])->assertForbidden();

        $this->assertDatabaseMissing('waste_categories', ['name' => 'Diubah Petugas']);
        $this->assertTrue($category->fresh()->is_active);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function adminOnlyCatalogActions(): array
    {
        return [
            'add commodity' => ['POST', 'admin.categories.store'],
            'edit commodity' => ['PUT', 'admin.categories.update'],
            'toggle status' => ['PUT', 'admin.categories.toggle'],
            'delete commodity' => ['DELETE', 'admin.categories.destroy'],
        ];
    }

    public function test_officer_cannot_update_the_price_of_another_rts_commodity(): void
    {
        $category = WasteCategory::factory()->create(['price_per_unit' => 2000]);

        $this->actingAs($this->officer())->put(route('admin.categories.update-price', $category), ['price_per_unit' => 1])->assertNotFound();

        $this->assertSame(2000, $category->fresh()->price_per_unit);
    }

    public function test_admin_sees_the_waste_management_menu_with_catalog_actions(): void
    {
        $this->actingAs($this->admin())->get(route('admin.categories.index'))->assertOk()
            ->assertSee('Manajemen Sampah')
            ->assertSee('+ Tambah Komoditas Baru')
            ->assertSee('action="'.route('admin.categories.store').'"', false);
    }

    public function test_admin_adds_a_commodity_with_sorting_guide_and_ready_threshold(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.categories.store'), [
            'name' => 'Kaleng Aluminium', 'unit' => 'kg', 'price_per_unit' => 9000,
            'acceptance_criteria' => 'Kosong dan kering', 'preparation_guide' => 'Pipihkan kaleng', 'ready_threshold' => '30',
        ])->assertSessionHasNoErrors();

        $category = WasteCategory::forTenant($admin->tenant_id)->where('name', 'Kaleng Aluminium')->sole();
        $this->assertSame('Kosong dan kering', $category->acceptance_criteria);
        $this->assertSame('Pipihkan kaleng', $category->preparation_guide);
        $this->assertSame('30.00', $category->ready_threshold);
        $this->get(route('admin.categories.index'))->assertOk()
            ->assertSee('Diterima: Kosong dan kering · Cara menyiapkan: Pipihkan kaleng')
            ->assertSee('≥ 30 kg');
    }

    public function test_admin_changes_the_ready_threshold_and_the_change_is_audited(): void
    {
        $admin = $this->admin();
        $category = WasteCategory::factory()->create(['tenant_id' => $admin->tenant_id, 'name' => 'Jelantah Uji', 'unit' => 'liter', 'price_per_unit' => 6000]);

        $this->actingAs($admin)->put(route('admin.categories.update', $category), [
            'name' => 'Jelantah Uji', 'unit' => 'liter', 'price_per_unit' => 6000, 'ready_threshold' => '20.5',
        ])->assertSessionHasNoErrors();

        $this->assertSame('20.50', $category->fresh()->ready_threshold);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'UPDATE_CATEGORY', 'target_id' => $category->id,
            'details' => 'Pembaruan komoditas Jelantah Uji -> Jelantah Uji; satuan liter -> liter; harga Rp 6000 -> Rp 6000; ambang siap angkut tanpa ambang -> 20.5 liter',
        ]);
    }

    public function test_ready_threshold_must_be_positive(): void
    {
        $this->actingAs($this->admin())->post(route('admin.categories.store'), [
            'name' => 'Kaleng Aluminium', 'unit' => 'kg', 'price_per_unit' => 9000, 'ready_threshold' => '0',
        ])->assertSessionHasErrors(['ready_threshold' => 'Ambang siap angkut minimal 0.01.']);

        $this->assertDatabaseMissing('waste_categories', ['name' => 'Kaleng Aluminium']);
    }

    public function test_commodity_named_only_in_a_deposit_request_is_archived_instead_of_deleted(): void
    {
        $admin = $this->admin();
        $category = $this->categoryInADepositRequest($admin);

        $this->actingAs($admin)->delete(route('admin.categories.destroy', $category))
            ->assertSessionHas('success', 'Komoditas Kardus Pengajuan memiliki riwayat transaksi atau pengajuan setoran sehingga dinonaktifkan.');

        $this->assertFalse($category->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'DISABLE_CATEGORY', 'target_id' => $category->id]);
    }

    public function test_unit_of_a_commodity_named_in_a_deposit_request_cannot_change(): void
    {
        $admin = $this->admin();
        $category = $this->categoryInADepositRequest($admin);

        $this->actingAs($admin)->put(route('admin.categories.update', $category), [
            'name' => $category->name, 'unit' => 'liter', 'price_per_unit' => $category->price_per_unit,
        ])->assertSessionHasErrors(['unit' => 'Satuan komoditas yang sudah digunakan tidak dapat diubah. Buat komoditas baru untuk satuan berbeda.']);

        $this->assertSame('kg', $category->fresh()->unit);
    }

    private function admin(): Profile
    {
        return Profile::where('role', 'admin')->firstOrFail();
    }

    private function officer(): Profile
    {
        return Profile::where('role', 'officer')->firstOrFail();
    }

    private function categoryInADepositRequest(Profile $admin): WasteCategory
    {
        $category = WasteCategory::factory()->create(['tenant_id' => $admin->tenant_id, 'name' => 'Kardus Pengajuan']);
        $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')->firstOrFail();
        DepositRequest::create([
            'tenant_id' => $admin->tenant_id, 'resident_id' => $resident->id,
            'items' => [['category_id' => $category->id, 'weight' => 2]], 'status' => DepositRequest::STATUS_PENDING,
        ]);

        return $category;
    }
}
