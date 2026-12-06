<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Profile;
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
    public function test_officers_cannot_download_report_exports(string $route): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route($route))->assertForbidden();
    }

    public function test_officers_see_only_the_excel_download_link(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail())->get(route('admin.reports.index'))->assertOk()
            ->assertSee('Rekapitulasi Volume Per Komoditas')
            ->assertSee(route('admin.reports.export-excel'))
            ->assertDontSee(route('admin.reports.export-csv'))
            ->assertDontSee(route('admin.reports.export-ledger'));
    }

    public function test_residents_cannot_export_accounting_workbooks(): void
    {
        $this->actingAs(Profile::where('role', 'resident')->firstOrFail())
            ->get(route('admin.reports.export-excel'))
            ->assertRedirect(route('warga.dashboard'));
    }
}
