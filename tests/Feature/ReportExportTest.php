<?php

namespace Tests\Feature;

use App\Actions\RecordDepositAction;
use App\Models\CashEntry;
use App\Models\OfftakerSale;
use App\Models\Profile;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\WasteCategory;
use App\Services\AccountingWorkbook;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use SimpleXMLElement;
use Tests\TestCase;
use ZipArchive;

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
        $this->assertStringEndsWith('/admin/laporan/pembukuan.xlsx', route('admin.reports.export-excel', [], false));
        $this->get(route('admin.reports.export-excel'))->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-csv')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-ledger')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-pdf')->assertRedirect(route('login'));
        $this->get('/admin/laporan/export-ledger-pdf')->assertRedirect(route('login'));
    }

    public function test_excel_head_request_does_not_generate_a_workbook(): void
    {
        $this->mock(AccountingWorkbook::class)->shouldNotReceive('export');

        $this->actingAs($this->admin)->head(route('admin.reports.export-excel'))
            ->assertNoContent(200)
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_guest_cannot_download_a_resident_workbook(): void
    {
        $this->get('/warga/riwayat/pembukuan.xlsx')->assertRedirect(route('warga.login'));
    }

    public function test_resident_workbook_exports_all_matching_posted_transactions_for_the_signed_in_resident(): void
    {
        $this->travelTo(now(config('app.business_timezone'))->startOfMonth()->addDays(7));
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $other = Profile::factory()->create(['tenant_id' => $resident->tenant_id]);
        $category = WasteCategory::forTenant($resident->tenant_id)->whereLike('name', 'Kardus%')->firstOrFail();
        $deposit = app(RecordDepositAction::class)->execute($resident->id, $this->admin->id, [
            ['category_id' => $category->id, 'weight' => 5],
        ], '=1+1 <&');
        $matching = ['type' => 'deposit', 'total_amount' => 1000, 'notes' => 'Kardus'];
        for ($row = 0; $row < 10; $row++) {
            $resident->transactions()->create($matching);
        }
        $resident->transactions()->create(['notes' => 'Kardus bulan lalu'] + $matching)
            ->forceFill(['created_at' => now()->subMonth()])->save();
        $resident->transactions()->create(['notes' => 'Plastik saja'] + $matching);
        $resident->transactions()->create(['type' => 'withdrawal', 'total_amount' => 500, 'notes' => 'Kardus dibayar']);
        $resident->transactions()->create([
            'type' => 'withdrawal', 'total_amount' => 700, 'notes' => 'Kardus menunggu', 'payout_status' => Transaction::PAYOUT_REQUESTED,
        ]);
        $other->transactions()->create(['notes' => 'Kardus warga lain'] + $matching);
        $filters = ['type' => 'all', 'period' => 'month', 'q' => 'Kardus'];
        $this->withSession(['resident_id' => $resident->id])->get(route('warga.riwayat', $filters))
            ->assertOk()->assertSee(route('warga.riwayat.export', $filters));

        $response = $this->get(route('warga.riwayat.export', $filters + ['page' => 2, 'resident_id' => $other->id]));

        $response->assertOk()->assertDownload()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertHeader('Cache-Control', 'no-store, private');

        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $sheet = $this->workbookXml($zip, 'xl/worksheets/sheet1.xml');
            $this->assertCount(12, $sheet->xpath('//s:row[@r >= 6]'));
            $this->assertSame([], $sheet->xpath('//s:f'));
            $this->assertSame('=1+1 <&', (string) $sheet->xpath('//s:c[starts-with(@r, "H")]/s:is/s:t[text() = "=1+1 <&"]')[0]);
            $this->assertNotEmpty($sheet->xpath('//s:c[starts-with(@r, "E")]/s:v[text() = "'.$deposit['total_amount'].'"]'));
            $this->assertNotEmpty($sheet->xpath('//s:c[starts-with(@r, "E")]/s:v[text() = "-500"]'));
            $this->assertStringNotContainsString('Kardus warga lain', $sheet->asXML());
            $this->assertStringNotContainsString('Kardus menunggu', $sheet->asXML());
            $this->assertStringNotContainsString('Kardus bulan lalu', $sheet->asXML());
            $this->assertStringNotContainsString('Plastik saja', $sheet->asXML());
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    #[TestWith(['admin'])]
    #[TestWith(['officer'])]
    public function test_excel_workbook_reconciles_tenant_accounts_and_keeps_user_text_out_of_formulas(string $role): void
    {
        $resident = Profile::where('role', 'resident')->firstOrFail();
        $category = WasteCategory::forTenant($this->admin->tenant_id)->where('unit', 'kg')->firstOrFail();
        $notes = '=1+1 <&';
        $deposit = app(RecordDepositAction::class)->execute($resident->id, $this->admin->id, [
            ['category_id' => $category->id, 'weight' => 5],
        ], $notes);
        $pending = $this->approvedCashWithdrawal($resident->fresh(), 1000);
        $other = Profile::factory()->create(['full_name' => 'Warga RT Lain', 'balance' => 90000]);
        $other->transactions()->create(['type' => 'deposit', 'total_amount' => 90000]);
        CashEntry::create([
            'tenant_id' => $this->admin->tenant_id, 'recorded_by' => $this->admin->id, 'direction' => 'income',
            'category' => 'modal', 'amount' => 5000, 'entry_date' => today(),
        ]);
        $sale = OfftakerSale::create([
            'tenant_id' => $this->admin->tenant_id, 'officer_id' => $this->admin->id, 'buyer_name' => 'Pengepul Uji',
            'sale_date' => today(), 'total_weight' => 1, 'total_revenue' => 7000, 'total_cost' => $category->price_per_unit,
            'gross_profit' => 7000 - $category->price_per_unit,
        ]);
        $sale->items()->create([
            'category_id' => $category->id, 'weight' => 1, 'selling_price_per_unit' => 7000,
            'buying_price_per_unit' => $category->price_per_unit, 'subtotal' => 7000,
            'cost_subtotal' => $category->price_per_unit, 'profit_subtotal' => 7000 - $category->price_per_unit,
        ]);
        StockAdjustment::create([
            'tenant_id' => $this->admin->tenant_id, 'category_id' => $category->id, 'officer_id' => $this->admin->id,
            'system_weight' => 4, 'counted_weight' => 3.5, 'weight' => -0.5, 'cost_value' => 500, 'reason' => 'Susut uji',
        ]);

        $staff = Profile::forTenant($resident->tenant_id)->where('role', $role)->firstOrFail();
        $this->actingAs($staff)->get(route('admin.reports.index'))
            ->assertSee(route('admin.reports.export-excel'));
        $response = $this->get(route('admin.reports.export-excel', [
            'period' => 'today', 'type' => 'withdrawal', 'tenant_id' => $other->tenant_id,
        ]))
            ->assertOk()->assertDownload()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $path = tempnam(sys_get_temp_dir(), 'pembukuan-test-');
        $this->assertNotFalse($path);
        $this->assertGreaterThan(0, file_put_contents($path, $response->streamedContent()));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        try {
            $workbook = $this->workbookXml($zip, 'xl/workbook.xml');
            $names = array_map(static fn (SimpleXMLElement $sheet): string => (string) $sheet['name'], $workbook->xpath('//s:sheet'));
            $this->assertSame(['Ringkasan', 'Setoran', 'Rincian Setoran', 'Pencairan', 'Kas Manual', 'Penjualan', 'Rincian Penjualan', 'Stok', 'Stok Opname', 'Saldo Warga'], $names);

            $summary = $this->workbookXml($zip, 'xl/worksheets/sheet1.xml');
            $this->assertSame((string) $deposit['total_amount'], (string) $summary->xpath('//s:c[@r="C9"]/s:v')[0]);
            $this->assertSame('0', (string) $summary->xpath('//s:c[@r="C10"]/s:v')[0]);
            $this->assertSame('12000', (string) $summary->xpath('//s:c[@r="C17"]/s:v')[0]);
            $this->assertSame('11000', (string) $summary->xpath('//s:c[@r="C19"]/s:v')[0]);

            $deposits = $this->workbookXml($zip, 'xl/worksheets/sheet2.xml');
            $this->assertCount(1, $deposits->xpath('//s:row[@r >= 6]'));
            $this->assertSame($deposit['transaction_id'], (string) $deposits->xpath('//s:c[@r="B6"]/s:is/s:t')[0]);
            $this->assertGreaterThan(40000, (float) $deposits->xpath('//s:c[@r="C6"]/s:v')[0]);
            $this->assertSame($notes, (string) $deposits->xpath('//s:c[@r="I6"]/s:is/s:t')[0]);
            $this->assertSame([], $deposits->xpath('//s:f'));
            $this->assertSame('B5:J6', (string) $deposits->xpath('//s:autoFilter')[0]['ref']);

            $payouts = $this->workbookXml($zip, 'xl/worksheets/sheet4.xml');
            $this->assertSame($pending->id, (string) $payouts->xpath('//s:c[@r="B6"]/s:is/s:t')[0]);
            $this->assertSame('Siap Diambil di Pos RT', (string) $payouts->xpath('//s:c[@r="E6"]/s:is/s:t')[0]);
            $this->assertStringNotContainsString($other->full_name, $zip->getFromName('xl/worksheets/sheet10.xml'));
            $this->assertStringNotContainsString($resident->phone_number, $zip->getFromName('xl/worksheets/sheet10.xml'));
            foreach ([3, 5, 6, 7, 8, 9, 10] as $sheet) {
                $this->assertNotEmpty($this->workbookXml($zip, "xl/worksheets/sheet{$sheet}.xml")->xpath('//s:row[@r="6"]/s:c'));
            }
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    private function workbookXml(ZipArchive $zip, string $entry): SimpleXMLElement
    {
        $sheet = new SimpleXMLElement($zip->getFromName($entry));
        $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $sheet;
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
