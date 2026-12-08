<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use App\Services\PublicSiteCache;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PublicController extends Controller
{
    public function __construct(private PublicSiteCache $publicCache) {}

    public function home()
    {
        $tenant = Tenant::where('status', 'active')->where('code', config('app.public_tenant_code'))->first();

        // Bulan menjadi bagian kunci agar total berganti sendiri saat pergantian bulan.
        $month = Carbon::now(config('app.business_timezone'))->format('Y-m');
        $payload = $tenant
            ? $this->publicCache->remember($tenant->id, "home:{$month}", function () use ($tenant): array {
                $fresh = $this->homePayload($tenant);

                // Hanya array polos yang boleh masuk cache: driver database menserialisasi
                // nilai, dan objek model berseri rapuh di lintas deploy/opcache.
                return ['categories' => $fresh['categories']->toArray(), 'report' => $fresh['report']];
            })
            : $this->homePayload(null);

        $categories = $payload['categories'] instanceof Collection
            ? $payload['categories']
            : WasteCategory::hydrate($payload['categories']);

        return view('home', [
            'categories' => $categories,
            'report' => $payload['report'],
            'tenant' => $tenant,
        ]);
    }

    /**
     * @return array{categories: Collection, report: array<string, mixed>}
     */
    private function homePayload(?Tenant $tenant): array
    {
        $categories = $tenant?->wasteCategories()->where('is_active', true)->orderBy('name')->get() ?? collect();

        $totalAmountMonth = $tenant ? Transaction::forTenant($tenant->id)->activeDeposit()
            ->inPeriod('month')
            ->sum('total_amount') : 0;

        $quantities = $tenant ? TransactionItem::forTenant($tenant->id)
            ->whereHas('transaction', fn (Builder $query): Builder => $query->activeDeposit()->inPeriod('month'))
            ->join('waste_categories', 'waste_categories.id', '=', 'transaction_items.category_id')
            ->groupBy('waste_categories.unit')
            ->selectRaw('waste_categories.unit, sum(transaction_items.weight) as quantity')
            ->pluck('quantity', 'unit') : collect();

        return [
            'categories' => $categories,
            'report' => [
                'totalAmount' => $totalAmountMonth,
                'totalWeightKg' => (float) $quantities->get('kg', 0),
                'totalLiters' => (float) $quantities->get('liter', 0),
                'totalUnits' => (float) $quantities->get('unit', 0),
                'periodLabel' => Carbon::now(config('app.business_timezone'))->translatedFormat('F Y'),
            ],
        ];
    }

    public function warga(Request $request)
    {
        $search = $request->validate(['q' => ['nullable', 'string', 'max:255']])['q'] ?? null;
        $query = Profile::where('role', 'resident')->active();
        $tenantId = $request->user()?->isOfficer() ? $request->user()->tenant_id : null;
        $query->when($tenantId, fn (Builder $query): Builder => $query->forTenant($tenantId))
            ->when(! $tenantId, fn (Builder $query): Builder => $query->whereRaw('1 = 0'));

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereLike('full_name', $this->containsPattern($search))
                    ->orWhereLike('house_number', $this->containsPattern($search));
            });
        }

        $residents = $query->orderBy('full_name')->paginate(12)->withQueryString();

        return view('warga', compact('residents', 'search'));
    }

    public function terms()
    {
        $tenant = Tenant::where('status', 'active')->where('code', config('app.public_tenant_code'))->first();
        $guidedRows = $tenant
            ? $this->publicCache->remember($tenant->id, 'terms', fn () => $tenant->wasteCategories()->where('is_active', true)
                ->where(fn (Builder $query): Builder => $query->whereNotNull('acceptance_criteria')->orWhereNotNull('preparation_guide'))
                ->orderBy('name')->get()->toArray())
            : [];
        $guidedCategories = $guidedRows === [] ? collect() : WasteCategory::hydrate($guidedRows);

        return view('syarat-ketentuan', compact('guidedCategories'));
    }
}
