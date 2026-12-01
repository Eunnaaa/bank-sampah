<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    private Profile $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Profile::where('role', 'admin')->firstOrFail();
    }

    public function test_guest_is_redirected_from_export_routes(): void
    {
        $this->get('/admin/laporan/export-csv')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-ledger')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-pdf')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-ledger-pdf')->assertRedirect(route('login'));
    }

    public function test_admin_can_download_commodity_csv_export(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/laporan/export-csv?period=month');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename="rekap_komoditas_', (string) $response->headers->get('Content-Disposition'));

        $content = $response->streamedContent();
        $this->assertStringContainsString('Nama Komoditas', $content);
        $this->assertStringContainsString('Total Bobot/Volume', $content);
        $this->assertStringContainsString('Total Nilai (Rp)', $content);
    }

    public function test_admin_can_download_ledger_csv_export(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/laporan/export-ledger?period=all');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename="buku_besar_transaksi_', (string) $response->headers->get('Content-Disposition'));

        $content = $response->streamedContent();
        $this->assertStringContainsString('ID Transaksi', $content);
        $this->assertStringContainsString('Nominal (Rp)', $content);
    }

    public function test_admin_can_download_commodity_pdf_export(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/laporan/export-pdf?period=month');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="rekap_komoditas_', (string) $response->headers->get('Content-Disposition'));

        $content = $response->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $content);
        $this->assertStringEndsWith('%%EOF', trim($content));
    }

    public function test_admin_can_download_ledger_pdf_export(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/laporan/export-ledger-pdf?period=month');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment; filename="buku_besar_transaksi_', (string) $response->headers->get('Content-Disposition'));

        $content = $response->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $content);
        $this->assertStringEndsWith('%%EOF', trim($content));
    }

    public function test_reports_page_displays_csv_and_pdf_download_buttons(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/laporan');

        $response->assertOk();
        $response->assertSee(route('admin.reports.export-csv', ['period' => 'month', 'type' => null]));
        $response->assertSee(route('admin.reports.export-pdf', ['period' => 'month', 'type' => null]));
        $response->assertSee(route('admin.reports.export-ledger', ['period' => 'month', 'type' => null]));
        $response->assertSee(route('admin.reports.export-ledger-pdf', ['period' => 'month', 'type' => null]));
    }

    public function test_large_ledger_offers_csv_without_truncating_the_pdf(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $rows = array_map(fn (): array => [
            'id' => (string) Str::uuid(), 'resident_id' => $resident->id,
            'type' => 'deposit', 'total_amount' => 1000, 'created_at' => now(),
        ], range(1, 1001));
        Transaction::insert($rows);

        $this->actingAs($this->admin)->get('/admin/laporan/export-ledger-pdf?period=all&type=deposit')
            ->assertRedirectToRoute('admin.reports.index', ['period' => 'all', 'type' => 'deposit'])
            ->assertSessionHas('error', 'Buku besar PDF dibatasi hingga 1.000 transaksi. Pilih periode yang lebih pendek atau ekspor buku besar sebagai CSV.');

        $csv = $this->get('/admin/laporan/export-ledger?period=all&type=deposit')->assertOk()->streamedContent();
        $this->assertCount(1002, $this->csvRows($csv));
    }

    public function test_ledger_csv_leaves_a_missing_note_and_officer_empty(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        Transaction::create(['resident_id' => $resident->id, 'type' => 'deposit', 'total_amount' => 1000]);

        $rows = $this->csvRows($this->actingAs($this->admin)->get('/admin/laporan/export-ledger?period=all')->assertOk()->streamedContent());

        $this->assertSame('1000', $rows[1][5]);
        $this->assertSame('', $rows[1][6]);
        $this->assertSame('', $rows[1][7]);
    }

    public function test_commodity_csv_writes_a_negative_net_weight_as_a_plain_number(): void
    {
        $category = $this->recordCorrectedDeposit(originalCreatedAt: now()->subYears(2));

        $rows = $this->csvRows($this->actingAs($this->admin)->get('/admin/laporan/export-csv?period=today')->assertOk()->streamedContent());

        $this->assertContains([$category->name, 'kg', '-2,00', '-8000'], $rows);
    }

    public function test_ledger_pdf_counts_a_deposit_correction_against_deposits_not_withdrawals(): void
    {
        $this->recordCorrectedDeposit(originalCreatedAt: now());
        $resident = Profile::where('role', 'resident')->firstOrFail();
        Transaction::create(['resident_id' => $resident->id, 'type' => 'withdrawal', 'total_amount' => 500]);

        $texts = $this->pdfTexts($this->actingAs($this->admin)->get('/admin/laporan/export-ledger-pdf?period=all')->assertOk()->getContent());

        $this->assertSame('+Rp 0', $texts[array_search('TOTAL SETORAN (+)', $texts, true) + 1]);
        $this->assertSame('-Rp 500', $texts[array_search('TOTAL PENCAIRAN (-)', $texts, true) + 1]);
    }

    public function test_ledger_pdf_wraps_long_text_instead_of_cutting_it(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['full_name' => 'Keluarga Besar Raden Mas Sastrowardoyo', 'house_number' => 'Blok C No. 05', 'rt' => '05', 'rw' => '08']);
        $this->admin->update(['full_name' => 'Bambang Hardyansyah']);
        Transaction::create(['resident_id' => $resident->id, 'officer_id' => $this->admin->id, 'type' => 'deposit',
            'total_amount' => 1000, 'notes' => 'Setoran titipan dari tetangga sebelah rumah']);

        $text = implode(' ', $this->pdfTexts($this->actingAs($this->admin)->get('/admin/laporan/export-ledger-pdf?period=all')->assertOk()->getContent()));

        $this->assertStringContainsString('Keluarga Besar Raden Mas Sastrowardoyo (Blok/No. Blok C No. 05 (RT 05/RW 08))', $text);
        $this->assertStringContainsString('Setoran titipan dari tetangga sebelah rumah', $text);
        $this->assertStringContainsString('Bambang Hardyansyah', $text);
    }

    public function test_ledger_pdf_transliterates_accented_names_instead_of_dropping_letters(): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $resident->update(['full_name' => 'José Núñez Ştefan']);
        Transaction::create(['resident_id' => $resident->id, 'officer_id' => $this->admin->id, 'type' => 'deposit', 'total_amount' => 1000]);

        $text = implode(' ', $this->pdfTexts($this->actingAs($this->admin)->get('/admin/laporan/export-ledger-pdf?period=all')->assertOk()->getContent()));

        $this->assertStringContainsString('Jose Nunez Stefan', $text);
    }

    private function recordCorrectedDeposit(\DateTimeInterface $originalCreatedAt): WasteCategory
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $category = WasteCategory::forTenant($this->admin->tenant_id)->where('unit', 'kg')->firstOrFail();
        $original = Transaction::create(['resident_id' => $resident->id, 'type' => 'deposit', 'total_amount' => 8000]);
        $original->forceFill(['created_at' => $originalCreatedAt])->save();
        $original->items()->create(['category_id' => $category->id, 'weight' => 2, 'subtotal' => 8000, 'price_per_unit_at_transaction' => 4000]);
        $correction = Transaction::create(['resident_id' => $resident->id, 'type' => 'deposit', 'total_amount' => -8000, 'reversal_of_id' => $original->id]);
        $correction->items()->create(['category_id' => $category->id, 'weight' => -2, 'subtotal' => -8000, 'price_per_unit_at_transaction' => 4000]);

        return $category;
    }

    /** @return list<list<string>> */
    private function csvRows(string $csv): array
    {
        $file = fopen('php://memory', 'r+');
        fwrite($file, substr($csv, 3));
        rewind($file);
        $rows = [];
        while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($file);

        return $rows;
    }

    /** @return list<string> */
    private function pdfTexts(string $pdf): array
    {
        preg_match_all('/\(((?:[^()\\\\]|\\\\.)*)\) Tj/', $pdf, $matches);

        return array_map(fn (string $text): string => preg_replace('/\\\\(.)/', '$1', $text), $matches[1]);
    }
}
