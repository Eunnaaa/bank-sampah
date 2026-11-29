<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use App\Services\PdfReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ReportController extends Controller
{
    private const LEDGER_PDF_LIMIT = 1000;

    public function index(Request $request)
    {
        $query = $this->filteredTransactions($request);
        $period = ($request->input('period') ?: 'month');
        $type = $request->input('type');

        $totalDeposit = (clone $query)->where('type', 'deposit')->sum('total_amount');
        $totalWithdrawal = (clone $query)->where('type', 'withdrawal')->sum('total_amount');
        $totalDepositCount = (clone $query)->where('type', 'deposit')->whereNull('reversal_of_id')->count();

        // Rekapitulasi per komoditas (1 kueri terkelompok menggantikan 2N kueri)
        $categories = WasteCategory::forTenant(auth()->user()->tenant_id)->get();
        $itemsTotals = TransactionItem::whereIn('transaction_id', (clone $query)->select('transactions.id'))
            ->groupBy('category_id')
            ->selectRaw('category_id, sum(weight) as total_weight, sum(subtotal) as total_subtotal')
            ->get()
            ->keyBy('category_id');

        $categoriesSummary = $categories->map(function ($cat) use ($itemsTotals) {
            $item = $itemsTotals->get($cat->id);

            return [
                'name' => $cat->name,
                'unit' => $cat->unit,
                'total_weight' => round((float) ($item?->total_weight ?? 0), 2),
                'total_subtotal' => (int) ($item?->total_subtotal ?? 0),
            ];
        });

        $txQuery = (clone $query)->with(['resident', 'officer', 'items.category'])->withExists('reversal');
        $transactions = $txQuery->orderByPostedAt()->paginate(15)->withQueryString();

        return view('admin.laporan', compact(
            'period',
            'type',
            'totalDeposit',
            'totalWithdrawal',
            'totalDepositCount',
            'categoriesSummary',
            'transactions'
        ));
    }

    public function auditLog(Request $request)
    {
        $query = AuditLog::forTenant(auth()->user()->tenant_id);

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->whereLike('actor_name', "%{$q}%")
                    ->orWhere(fn (Builder $search): Builder => $search->whereNotIn('action', AuditLog::LEGACY_PAYOUT_ACTIONS)
                        ->whereLike('details', "%{$q}%"));
            });
        }

        $logs = $query->orderByDesc('created_at')->paginate(25)->withQueryString();
        $distinctActions = AuditLog::forTenant(auth()->user()->tenant_id)->select('action')->distinct()->orderBy('action')->pluck('action');

        return view('admin.audit-log', compact('logs', 'distinctActions'));
    }

    public function exportCsv(Request $request)
    {
        $filename = 'rekap_komoditas_'.now(config('app.business_timezone'))->format('Ymd_His').'.csv';
        $query = $this->filteredTransactions($request);
        $tenantId = $request->user()->tenant_id;

        $callback = function () use ($query, $tenantId) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
            $this->writeCsvRow($file, ['Nama Komoditas', 'Satuan', 'Total Bobot/Volume', 'Total Nilai (Rp)']);

            $categories = WasteCategory::forTenant($tenantId)->get();
            $itemsTotals = TransactionItem::whereIn('transaction_id', (clone $query)->select('transactions.id'))
                ->groupBy('category_id')
                ->selectRaw('category_id, sum(weight) as total_weight, sum(subtotal) as total_subtotal')
                ->get()
                ->keyBy('category_id');

            foreach ($categories as $cat) {
                $item = $itemsTotals->get($cat->id);
                $weight = (float) ($item?->total_weight ?? 0);
                $subtotal = (int) ($item?->total_subtotal ?? 0);
                $this->writeCsvRow($file, [$cat->name, $cat->unit, number_format($weight, 2, ',', '.'), $subtotal]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function exportLedger(Request $request)
    {
        $filename = 'buku_besar_transaksi_'.now(config('app.business_timezone'))->format('Ymd_His').'.csv';
        $query = $this->filteredTransactions($request);

        $callback = function () use ($query) {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            $this->writeCsvRow($file, ['ID Transaksi', 'Tanggal', 'Jenis', 'Nama Nasabah', 'Alamat/Rumah', 'Nominal (Rp)', 'Petugas', 'Catatan', 'ID Transaksi Asal']);

            $transactions = $query->with(['resident', 'officer'])->orderByPostedAt('asc')->lazy(200);
            foreach ($transactions as $tx) {
                $this->writeCsvRow($file, [
                    $tx->id,
                    $tx->posted_at->timezone(config('app.business_timezone'))->format('Y-m-d H:i:s'),
                    match (true) {
                        $tx->reversal_of_id !== null => 'KOREKSI_SETORAN',
                        $tx->isDepositCredit() => 'SETORAN',
                        default => 'PENCAIRAN_'.strtoupper($tx->withdrawalChannel()),
                    },
                    $tx->resident?->full_name ?? '',
                    $tx->resident?->household_code ?? '',
                    $tx->total_amount,
                    $tx->officer?->full_name ?? '',
                    $tx->notes ?? '',
                    $tx->reversal_of_id,
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function exportPdf(Request $request, PdfReportService $pdfService)
    {
        $user = $request->user();
        $tenant = $user->tenant ?? Tenant::findOrFail($user->tenant_id);

        $query = $this->filteredTransactions($request);
        $period = $request->input('period') ?: 'month';
        $periodLabel = match ($period) {
            'today' => 'Hari Ini',
            'month' => 'Bulan Ini ('.now(config('app.business_timezone'))->translatedFormat('F Y').')',
            default => 'Semua Periode',
        };

        $totalDeposit = (clone $query)->where('type', 'deposit')->sum('total_amount');
        $totalWithdrawal = (clone $query)->where('type', 'withdrawal')->sum('total_amount');
        $totalDepositCount = (clone $query)->where('type', 'deposit')->whereNull('reversal_of_id')->count();

        $categories = WasteCategory::forTenant($user->tenant_id)->get();
        $itemsTotals = TransactionItem::whereIn('transaction_id', (clone $query)->select('transactions.id'))
            ->groupBy('category_id')
            ->selectRaw('category_id, sum(weight) as total_weight, sum(subtotal) as total_subtotal')
            ->get()
            ->keyBy('category_id');

        $categoriesSummary = $categories->map(function ($cat) use ($itemsTotals) {
            $item = $itemsTotals->get($cat->id);

            return [
                'name' => $cat->name,
                'unit' => $cat->unit,
                'total_weight' => round((float) ($item?->total_weight ?? 0), 2),
                'total_subtotal' => (int) ($item?->total_subtotal ?? 0),
            ];
        });

        $pdfContent = $pdfService->generateCommodityReport(
            $tenant,
            $periodLabel,
            $totalDeposit,
            $totalWithdrawal,
            $totalDepositCount,
            $categoriesSummary,
            now(config('app.business_timezone'))
        );

        $filename = 'rekap_komoditas_'.now(config('app.business_timezone'))->format('Ymd_His').'.pdf';

        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => strlen($pdfContent),
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    public function exportLedgerPdf(Request $request, PdfReportService $pdfService): Response|RedirectResponse
    {
        $user = $request->user();
        $tenant = $user->tenant ?? Tenant::findOrFail($user->tenant_id);

        $query = $this->filteredTransactions($request);
        $period = $request->input('period') ?: 'month';
        $periodLabel = match ($period) {
            'today' => 'Hari Ini',
            'month' => 'Bulan Ini ('.now(config('app.business_timezone'))->translatedFormat('F Y').')',
            default => 'Semua Periode',
        };

        $transactionIds = (clone $query)->limit(self::LEDGER_PDF_LIMIT + 1)->pluck('id');
        if ($transactionIds->count() > self::LEDGER_PDF_LIMIT) {
            return redirect()->route('admin.reports.index', $request->only('period', 'type'))
                ->with('error', 'Buku besar PDF dibatasi hingga 1.000 transaksi. Pilih periode yang lebih pendek atau ekspor buku besar sebagai CSV.');
        }

        $transactions = $query->whereKey($transactionIds)->with(['resident', 'officer', 'items.category'])
            ->orderByPostedAt('asc')->lazy(50);

        $pdfContent = $pdfService->generateLedgerReport(
            $tenant,
            $periodLabel,
            $transactions,
            now(config('app.business_timezone'))
        );

        $filename = 'buku_besar_transaksi_'.now(config('app.business_timezone'))->format('Ymd_His').'.pdf';

        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => strlen($pdfContent),
            'Cache-Control' => 'private, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0',
        ]);
    }

    private function filteredTransactions(Request $request): Builder
    {
        $request->validate([
            'period' => 'nullable|in:today,month,all',
            'type' => 'nullable|in:deposit,withdrawal',
        ]);

        return Transaction::forTenant($request->user()->tenant_id)->posted()
            ->inPeriod(($request->input('period') ?: 'month'))
            ->when($request->filled('type'), fn (Builder $query): Builder => $query->where('type', $request->type));
    }

    /**
     * @param  resource  $file
     * @param  array<int, string|int|float|null>  $row
     */
    private function writeCsvRow($file, array $row): void
    {
        $cells = array_map(static function (string|int|float|null $value): string|int|float|null {
            if (is_string($value) && ! preg_match('/^-?\d{1,3}(?:\.\d{3})*(?:,\d+)?$/', $value)
                && preg_match('/^(?:[\x00-\x20]*[=+\-@]|[\t\r\n])/u', $value)) {
                return "'".$value;
            }

            return $value;
        }, $row);
        fputcsv($file, $cells, ',', '"', '');
    }
}
