<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Services\DepositTrend;
use App\Services\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminDashboardController extends Controller
{
    private const SENSITIVE_OFFICER_ACTIONS = [
        'DELETE_RESIDENT', 'DEACTIVATE_RESIDENT', 'UPDATE_PRICE', 'APPROVE_RESIDENT_REGISTRATION',
        'REJECT_RESIDENT_REGISTRATION', 'ISSUE_WITHDRAWAL_KEY', 'VERIFY_PAYOUT_ACCOUNT', 'REJECT_PAYOUT_ACCOUNT',
    ];

    public function __construct(
        protected InventoryService $inventoryService
    ) {}

    public function index(Request $request, DepositTrend $depositTrend)
    {
        $tenantId = auth()->user()->tenant_id;
        $tenant = Tenant::find($tenantId);
        $inventorySummary = $this->inventoryService->getInventorySummary($tenantId);
        $inventoryMetrics = $this->inventoryService->getInventoryMetrics($inventorySummary);

        // Satu pemindaian tabel profiles untuk seluruh statistik peran.
        $profileStats = Profile::forTenant($tenantId)
            ->selectRaw("
                count(case when role = 'resident' and deactivated_at is null and registration_requested_at is null then 1 end) as resident_count,
                coalesce(sum(case when role = 'resident' and deactivated_at is null and registration_requested_at is null then balance else 0 end), 0) as resident_balance,
                count(case when role = 'resident' and deactivated_at is null and registration_requested_at is null and pin_hash is not null then 1 end) as activated_pins,
                count(case when role = 'resident' and deactivated_at is null and registration_requested_at is not null then 1 end) as pending_registrations,
                count(case when role = 'officer' and deactivated_at is null and registration_requested_at is null then 1 end) as officers_count
            ")
            ->first();
        $totalResidents = (int) ($profileStats->resident_count ?? 0);

        // Satu kueri untuk jumlah dan umur tunggakan pencairan.
        $payoutStats = Transaction::forTenant($tenantId)->pendingPayout()
            ->selectRaw('coalesce(sum(total_amount), 0) as amount, count(case when coalesce(payout_approved_at, created_at) < ? then 1 end) as stale_count', [now()->subDays(2)])
            ->first();
        $pendingWithdrawalAmount = (int) ($payoutStats->amount ?? 0);
        $stalePayoutCount = auth()->user()->isAdmin() ? (int) ($payoutStats->stale_count ?? 0) : 0;
        $totalSystemBalance = (int) ($profileStats->resident_balance ?? 0) + $pendingWithdrawalAmount;
        $activatedPinsCount = (int) ($profileStats->activated_pins ?? 0);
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

        $commoditiesSummary = $inventorySummary->where('is_active', true)->values()->map(fn (array $category): array => [
            'id' => $category['category_id'],
            'name' => $category['name'],
            'unit' => $category['unit'],
            'price_per_unit' => $category['buying_price'],
            'total_weight' => round($category['in_weight'], 1),
            'total_amount' => $category['in_amount'],
        ]);

        // Warga & Nasabah Teratas (Leaderboard & Status)
        $topResidents = Profile::forTenant($tenantId)->where('role', 'resident')->active()
            ->orderByDesc('balance')
            ->take(4)
            ->get();

        $pendingRegistrationsCount = (int) ($profileStats->pending_registrations ?? 0);
        $pendingDepositRequestsCount = DepositRequest::forTenant($tenantId)->pending()->count();

        // Petugas Lapangan
        $officersCount = (int) ($profileStats->officers_count ?? 0);

        // Log Audit Terkini (5 Aksi Terakhir)
        $recentAuditLogs = $request->user()->can('admin-only')
            ? AuditLog::forTenant($tenantId)->orderByDesc('created_at')->take(5)->get()
            : collect();

        // Transaksi Setoran Terkini
        $recentTransactions = Transaction::forTenant($tenantId)->posted()->where('type', 'deposit')->with(['resident', 'officer', 'items.category'])
            ->orderByPostedAt()
            ->take(6)
            ->get();

        $now = CarbonImmutable::now(config('app.business_timezone'));
        $dailyTotals = $depositTrend->lastSevenDays(Transaction::forTenant($tenantId), $now);
        $chartDays = collect(range(6, 0))->map(function (int $daysAgo) use ($now, $dailyTotals): array {
            $day = $now->subDays($daysAgo);
            $totals = $dailyTotals->get($day->toDateString());

            return [
                'label' => $day->translatedFormat('D, d M'),
                'weight' => round((float) ($totals?->weight ?? 0), 1),
                'amount' => (int) ($totals?->amount ?? 0),
            ];
        });

        // Pengurus perlu memantau tindakan petugas yang dapat memengaruhi data warga, harga, dan rekening pencairan.
        $sensitiveOfficerActivity = auth()->user()->isAdmin()
            ? AuditLog::forTenant($tenantId)->whereIn('action', self::SENSITIVE_OFFICER_ACTIONS)
                ->whereIn('actor_id', Profile::forTenant($tenantId)->where('role', 'officer')->selectRaw('cast(id as varchar)'))
                ->where('created_at', '>=', now()->subDays(7))->latest()->orderByDesc('id')->limit(8)->get()
            : collect();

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
            'sensitiveOfficerActivity',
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
