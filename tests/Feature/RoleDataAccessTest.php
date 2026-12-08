<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RoleDataAccessTest extends TestCase
{
    public function test_residents_do_not_see_the_neighbour_directory_but_staff_do(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $neighbour = Profile::factory()->create(['tenant_id' => $resident->tenant_id, 'full_name' => 'Tetangga Rahasia']);

        $this->actingAs($resident)->withSession(['resident_id' => $resident->id])->get(route('warga'))->assertOk()
            ->assertDontSee($neighbour->full_name)
            ->assertSee('Direktori nasabah hanya dapat dibuka oleh petugas dan pengurus RT.');
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route('warga'))->assertOk()
            ->assertSee($neighbour->full_name);
    }

    public function test_only_admins_can_open_the_audit_log_and_see_ip_addresses(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        AuditLog::create([
            'actor_id' => $officer->id, 'tenant_id' => $officer->tenant_id, 'actor_name' => $officer->full_name,
            'action' => 'STAFF_LOGIN', 'target_type' => 'auth', 'target_id' => $officer->id, 'ip_address' => '203.0.113.7',
        ]);
        AuditLog::create([
            'actor_id' => 'system:console', 'tenant_id' => $officer->tenant_id, 'actor_name' => 'Operator terminal',
            'action' => 'ISSUE_WITHDRAWAL_KEY', 'target_type' => 'profile', 'target_id' => $officer->id,
        ]);

        $this->actingAs($officer)->get(route('admin.audit-log.index'))->assertForbidden();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.audit-log.index'))->assertDontSee('203.0.113.7');
        $this->actingAs(Profile::where('role', 'admin')->firstOrFail())->get(route('admin.audit-log.index'))->assertOk()
            ->assertSee('203.0.113.7')->assertDontSee('127.0.0.1');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.audit-log.index'));
    }

    #[TestWith(['admin.reports.export-csv'])]
    #[TestWith(['admin.reports.export-ledger'])]
    #[TestWith(['admin.reports.export-pdf'])]
    #[TestWith(['admin.reports.export-ledger-pdf'])]
    public function test_officers_can_download_report_exports(string $route): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route($route))->assertOk();
    }

    public function test_officers_see_every_report_download_link(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route('admin.reports.index'))->assertOk()
            ->assertSee('Rekapitulasi Volume Per Komoditas')
            ->assertSee(route('admin.reports.export-excel'))
            ->assertSee(route('admin.reports.export-csv'))
            ->assertSee(route('admin.reports.export-ledger'))
            ->assertSee(route('admin.reports.export-pdf'))
            ->assertSee(route('admin.reports.export-ledger-pdf'));
    }

    public function test_officer_report_exports_only_include_their_tenant(): void
    {
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $otherResident = Profile::factory()->create(['full_name' => 'Nasabah Rahasia RT Lain']);
        $otherCategory = WasteCategory::factory()->create([
            'tenant_id' => $otherResident->tenant_id,
            'name' => 'Kategori Rahasia RT Lain',
        ]);
        Transaction::create([
            'resident_id' => $otherResident->id,
            'type' => 'deposit',
            'total_amount' => 1000,
        ]);

        $this->actingAs($officer);

        $commodityCsv = $this->get(route('admin.reports.export-csv'))->assertOk()->streamedContent();
        $ledgerCsv = $this->get(route('admin.reports.export-ledger'))->assertOk()->streamedContent();

        $this->assertStringNotContainsString($otherCategory->name, $commodityCsv);
        $this->assertStringNotContainsString($otherResident->full_name, $ledgerCsv);
    }

    public function test_admin_dashboard_lists_sensitive_officer_actions_from_the_last_week(): void
    {
        $admin = Profile::where('role', 'admin')->firstOrFail();
        $officer = Profile::where('role', 'officer')->firstOrFail();
        $log = fn (string $action, string $details, Profile $actor): AuditLog => AuditLog::create([
            'actor_id' => $actor->id, 'tenant_id' => $admin->tenant_id, 'actor_name' => $actor->full_name,
            'action' => $action, 'target_type' => 'profile', 'target_id' => $actor->id, 'details' => $details,
        ]);
        $log('UPDATE_PRICE', 'Penyesuaian harga Kardus: Rp 2000 -> Rp 1', $officer);
        $log('UPDATE_PRICE', 'Perubahan harga oleh pengurus sendiri', $admin);
        $log('DELETE_RESIDENT', 'Penghapusan warga bulan lalu', $officer)->forceFill(['created_at' => now()->subDays(10)])->save();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('Tindakan Sensitif Petugas (7 Hari Terakhir)')
            ->assertSee('Penyesuaian harga Kardus: Rp 2000 -&gt; Rp 1', false)
            ->assertViewHas('sensitiveOfficerActivity', fn ($logs): bool => $logs->pluck('details')->all() === ['Penyesuaian harga Kardus: Rp 2000 -> Rp 1']);
        $this->actingAs($officer)->get(route('admin.dashboard'))->assertOk()->assertDontSee('Tindakan Sensitif Petugas');
    }

    public function test_residents_cannot_export_accounting_workbooks(): void
    {
        $this->actingAs(Profile::where('role', 'resident')->firstOrFail())
            ->get(route('admin.reports.export-excel'))
            ->assertRedirect(route('warga.dashboard'));
    }
}
