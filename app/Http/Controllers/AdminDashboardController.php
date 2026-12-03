<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use App\Services\InventoryService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminDashboardController extends Controller
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    public function index(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;
        $tenant = Tenant::find($tenantId);
        $inventorySummary = $this->inventoryService->getInventorySummary($tenantId);
        $inventoryMetrics = $this->inventoryService->getInventoryMetrics($inventorySummary);

        $residentStats = Profile::forTenant($tenantId)->where('role', 'resident')->active()
            ->selectRaw('count(*) as count, coalesce(sum(balance), 0) as balance, count(pin_hash) as activated_pins')
            ->first();
        $totalResidents = (int) ($residentStats->count ?? 0);
        $pendingWithdrawalAmount = (int) Transaction::forTenant($tenantId)->pendingPayout()->sum('total_amount');
        $stalePayoutCount = auth()->user()->isAdmin()
            ? Transaction::forTenant($tenantId)->pendingPayout()->where('created_at', '<', now()->subDays(2))->count()
            : 0;
        $totalSystemBalance = (int) ($residentStats->balance ?? 0) + $pendingWithdrawalAmount;
        $activatedPinsCount = (int) ($residentStats->activated_pins ?? 0);
        $unactivatedPinsCount = $totalResidents - $activatedPinsCount;

        $totalWasteKg = (float) $inventorySummary->where('unit', 'kg')->sum('in_weight');
        $totalWasteLiters = $inventorySummary->where('unit', 'liter')->sum('in_weight');
        $totalWasteUnits = $inventorySummary->where('unit', 'unit')->sum('in_weight');
        $co2ReductionKg = round($totalWasteKg * 2.9, 1);

        // Kas & Arus Keuangan (agregasi tunggal)
        $txStats = Transaction::forTenant($tenantId)->posted()
            ->selectRaw("
                coalesce(sum(case when type = 'deposit' then total_amount else 0 end), 0) as deposit_amount,
                coalesce(sum(case when type = 'withdrawal' then total_amount else 0 end), 0) as withdrawal_amount,
                count(case when type = 'deposit' and reversal_of_id is null then 1 end) as deposit_count,
                count(case when type = 'withdrawal' and reversal_of_id is null then 1 end) as withdrawal_count
            ")
            ->first();
        $totalDepositAmount = (int) ($txStats->deposit_amount ?? 0);
        $totalWithdrawalAmount = (int) ($txStats->withdrawal_amount ?? 0);
        $totalDepositCount = (int) ($txStats->deposit_count ?? 0);
        $totalWithdrawalCount = (int) ($txStats->withdrawal_count ?? 0);

        // Komoditas Aktif & Rekapitulasi per Komoditas (1 kueri terkelompok)
        $categories = WasteCategory::forTenant($tenantId)->where('is_active', true)->orderBy('name')->get();
        $itemsAggregates = TransactionItem::forTenant($tenantId)
            ->whereHas('transaction', fn ($q) => $q->where('type', 'deposit'))
            ->groupBy('category_id')
            ->selectRaw('category_id, sum(weight) as total_weight, sum(subtotal) as total_amount')
            ->get()
            ->keyBy('category_id');

        $commoditiesSummary = $categories->map(function ($cat) use ($itemsAggregates) {
            $agg = $itemsAggregates->get($cat->id);

            return [
                'id' => $cat->id,
                'name' => $cat->name,
                'unit' => $cat->unit,
                'price_per_unit' => $cat->price_per_unit,
                'total_weight' => round((float) ($agg?->total_weight ?? 0), 1),
                'total_amount' => (int) ($agg?->total_amount ?? 0),
            ];
        });

        // Warga & Nasabah Teratas (Leaderboard & Status)
        $topResidents = Profile::forTenant($tenantId)->where('role', 'resident')->active()
            ->orderByDesc('balance')
            ->take(4)
            ->get();

        $pendingRegistrationsCount = Profile::forTenant($tenantId)->where('role', 'resident')->awaitingApproval()->count();
        $pendingDepositRequestsCount = DepositRequest::forTenant($tenantId)->pending()->count();

        // Petugas Lapangan
        $officersCount = Profile::forTenant($tenantId)->where('role', 'officer')->active()->count();

        // Log Audit Terkini (5 Aksi Terakhir)
        $recentAuditLogs = $request->user()->can('admin-only')
            ? AuditLog::forTenant($tenantId)->orderByDesc('created_at')->take(5)->get()
            : collect();

        // Transaksi Setoran Terkini
        $recentTransactions = Transaction::forTenant($tenantId)->posted()->where('type', 'deposit')->with(['resident', 'officer', 'items.category'])
            ->orderByPostedAt()
            ->take(6)
            ->get();

        // Data Chart Mingguan (7 Hari Terakhir - 2 kueri berindeks)
        $timezone = config('app.business_timezone');
        $now = Carbon::now($timezone);
        $start7Days = $now->copy()->subDays(6)->startOfDay();

        $weekDeposits = Transaction::forTenant($tenantId)->activeDeposit()
            ->where('created_at', '>=', $start7Days->utc())
            ->with(['items' => fn ($q) => $q->inKilograms()->select('transaction_id', 'weight')])
            ->get(['id', 'total_amount', 'created_at']);

        $dailyAmounts = [];
        $dailyWeights = [];
        foreach ($weekDeposits as $tx) {
            $dayKey = $tx->created_at->timezone($timezone)->format('Y-m-d');
            $dailyAmounts[$dayKey] = ($dailyAmounts[$dayKey] ?? 0) + $tx->total_amount;
            $dailyWeights[$dayKey] = ($dailyWeights[$dayKey] ?? 0.0) + (float) $tx->items->sum('weight');
        }

        $chartDays = collect(range(6, 0))->map(function ($daysAgo) use ($now, $dailyAmounts, $dailyWeights) {
            $day = $now->copy()->subDays($daysAgo);
            $dayKey = $day->format('Y-m-d');
            $label = $day->translatedFormat('D, d M');

            return [
                'label' => $label,
                'weight' => round($dailyWeights[$dayKey] ?? 0.0, 1),
                'amount' => (int) ($dailyAmounts[$dayKey] ?? 0),
            ];
        });

        return view('admin.dashboard', compact(
            'totalResidents',
            'totalSystemBalance',
            'pendingWithdrawalAmount',
            'stalePayoutCount',
            'totalWasteKg',
            'totalWasteLiters',
            'totalWasteUnits',
            'co2ReductionKg',
            'totalDepositAmount',
            'totalWithdrawalAmount',
            'totalDepositCount',
            'totalWithdrawalCount',
            'commoditiesSummary',
            'topResidents',
            'activatedPinsCount',
            'unactivatedPinsCount',
            'officersCount',
            'pendingRegistrationsCount',
            'pendingDepositRequestsCount',
            'recentAuditLogs',
            'recentTransactions',
            'chartDays',
            'inventoryMetrics',
            'tenant'
        ));
    }

    public function updateSchedule(Request $request): RedirectResponse
    {
        $tenantId = auth()->user()->tenant_id;
        $tenant = Tenant::findOrFail($tenantId);

        $validated = $request->validate([
            'collection_schedule' => ['nullable', 'string', 'max:255'],
            'next_collection_date' => ['nullable', 'date'],
            'collection_weekday' => ['nullable', 'integer', 'between:0,6'],
            'collection_note' => ['nullable', 'string', 'max:255'],
        ], [
            'collection_note.max' => 'Catatan posko maksimal 255 karakter.',
        ]);

        DB::transaction(function () use ($request, $tenant, $tenantId, $validated): void {
            $tenant->update($validated);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => $tenantId,
                'actor_name' => auth()->user()?->full_name ?? 'Pengurus RT',
                'action' => 'UPDATE_SCHEDULE',
                'target_type' => 'tenant',
                'target_id' => $tenant->id,
                'details' => 'Memperbarui jadwal operasional penimbangan: '.($validated['collection_schedule'] ?? 'Dikosongkan').' (Tanggal: '.($validated['next_collection_date'] ?? '-').')',
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', 'Jadwal operasional penimbangan berhasil diperbarui!');
    }
}
