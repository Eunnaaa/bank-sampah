<?php

namespace Tests\Benchmark;

use App\Models\Profile;
use App\Models\WasteCategory;
use App\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

/**
 * Benchmark performa end-to-end pada database testing terisolasi (bank_sampah_testing).
 * Bukan bagian dari suite reguler — jalankan eksplisit:
 *
 *   vendor/bin/phpunit tests/Benchmark/PerformanceBenchTest.php
 *
 * Hasil ditulis ke docs/benchmarks/bench-results.json (atau path pada env BENCH_OUTPUT).
 * Dataset dibuat sekali per proses lewat migrate:fresh + bulk insert; pengukuran
 * endpoint memakai median dari beberapa iterasi setelah satu kali pemanasan.
 */
class PerformanceBenchTest extends BaseTestCase
{
    private static bool $seeded = false;

    /** @var array<string, mixed> */
    private static array $ids = [];

    /** @var array<string, array<string, float|int>> */
    private array $results = [];

    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");
        if ($database !== 'bank_sampah_testing') {
            $this->markTestSkipped('Benchmark hanya boleh berjalan di database bank_sampah_testing.');
        }

        if (! self::$seeded) {
            $this->artisan('migrate:fresh', ['--force' => true]);
            self::$ids = BenchmarkDataset::seed();
            self::$seeded = true;
        }
    }

    public function test_benchmark_suite(): void
    {
        $admin = Profile::findOrFail(self::$ids['admin_id']);
        $residentId = self::$ids['resident_id'];

        // ---- Endpoint publik ----
        $this->measure('public.home', fn () => $this->get('/')->assertOk(), 5);
        $this->measure('public.terms', fn () => $this->get('/syarat-ketentuan')->assertOk(), 5);
        $this->measure('public.balance_form', fn () => $this->get('/cek-saldo')->assertOk(), 5);

        // ---- Dashboard pengurus ----
        $this->measure('admin.dashboard', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin')->assertOk();
        }, 5);

        $this->measure('admin.reports.month', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin/laporan?period=month')->assertOk();
        }, 5);

        $this->measure('admin.reports.all', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin/laporan?period=all')->assertOk();
        }, 3);

        $this->measure('admin.sales.inventory', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin/penjualan')->assertOk();
        }, 3);

        $this->measure('admin.weighing', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin/timbang')->assertOk();
        }, 3);

        $this->measure('admin.audit_log', function () use ($admin): void {
            $this->be($admin);
            $this->get('/admin/audit-log')->assertOk();
        }, 3);

        // ---- Portal warga ----
        $this->measure('resident.dashboard', function () use ($residentId): void {
            $this->withSession(['resident_id' => $residentId]);
            $this->get('/warga/dashboard')->assertOk();
        }, 5);

        $this->measure('resident.riwayat', function () use ($residentId): void {
            $this->withSession(['resident_id' => $residentId]);
            $this->get('/warga/riwayat')->assertOk();
        }, 5);

        $this->measure('resident.api.summary', function () use ($residentId): void {
            $this->withSession(['resident_id' => $residentId]);
            $this->getJson('/api/warga/ringkasan')->assertOk();
        }, 5);

        // ---- Servis langsung (biaya murni, tanpa HTTP/render) ----
        $this->measure('service.inventory_summary', function (): void {
            app(InventoryService::class)->getInventorySummary(self::$ids['tenant_id']);
        }, 3);

        $this->measure('service.fifo_sale_costs', function (): void {
            $category = WasteCategory::findOrFail(self::$ids['category_ids'][0]);
            app(InventoryService::class)->saleCosts($category, [5000, 7500, 10000], CarbonImmutable::now(config('app.business_timezone')));
        }, 3);

        $this->measure('export.ledger_csv', function () use ($admin): void {
            $this->be($admin);
            $response = $this->get('/admin/laporan/export-ledger?period=all');
            $response->assertOk();
            // streamd response: paksa konsumsi konten agar biaya penuh terukur.
            $response->streamedContent();
        }, 2);

        $this->writeResults();
        $this->assertTrue(true);
    }

    private function measure(string $label, callable $fn, int $iterations): void
    {
        // Pemanasan: kompilasi view, booting relasi, dan koneksi database.
        $fn();
        $this->refreshApplicationState();

        $walls = [];
        $queryCounts = [];
        $queryTimes = [];

        for ($i = 0; $i < $iterations; $i++) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);

            $fn();

            $wallMs = (hrtime(true) - $start) / 1_000_000;
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            DB::flushQueryLog();

            $walls[] = $wallMs;
            $queryCounts[] = count($log);
            $queryTimes[] = array_sum(array_column($log, 'time'));

            $this->refreshApplicationState();
        }

        $this->results[$label] = [
            'wall_ms_median' => round($this->median($walls), 2),
            'wall_ms_min' => round(min($walls), 2),
            'wall_ms_max' => round(max($walls), 2),
            'queries_median' => (int) $this->median($queryCounts),
            'query_ms_median' => round($this->median($queryTimes), 2),
        ];
    }

    /**
     * Reset state antar iterasi agar pengukuran tidak saling mencemari:
     * instance auth/session dibersihkan, koneksi tetap sama.
     */
    private function refreshApplicationState(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /** @param list<float|int> $values */
    private function median(array $values): float
    {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? (float) $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    private function writeResults(): void
    {
        $path = env('BENCH_OUTPUT') ?: base_path('docs/benchmarks/bench-results.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $payload = [
            'measured_at' => now()->toIso8601String(),
            'git_commit' => trim((string) shell_exec('git rev-parse --short HEAD 2>/dev/null')),
            'git_dirty' => trim((string) shell_exec('git status --porcelain 2>/dev/null')) !== '',
            'php_version' => PHP_VERSION,
            'iterations_note' => 'median dari 2-5 iterasi setelah 1 pemanasan, dalam proses phpunit (tanpa opcache produksi)',
            'dataset' => BenchmarkDataset::volumeSummary(),
            'results' => $this->results,
        ];

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $lines = ['', str_pad('LABEL', 28).str_pad('WALL(ms)', 12).str_pad('QUERIES', 10).str_pad('QTIME(ms)', 10)];
        foreach ($this->results as $label => $row) {
            $lines[] = str_pad($label, 28).str_pad((string) $row['wall_ms_median'], 12)
                .str_pad((string) $row['queries_median'], 10).str_pad((string) $row['query_ms_median'], 10);
        }
        $lines[] = '';
        $lines[] = 'Hasil JSON: '.$path;
        fwrite(STDERR, implode(PHP_EOL, $lines).PHP_EOL);
    }
}
