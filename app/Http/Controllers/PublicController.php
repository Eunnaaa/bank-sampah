<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\TransactionItem;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class PublicController extends Controller
{
    public function home()
    {
        $tenant = Tenant::where('status', 'active')->where('code', config('app.public_tenant_code'))->first();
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

        $report = [
            'totalAmount' => $totalAmountMonth,
            'totalWeightKg' => (float) $quantities->get('kg', 0),
            'totalLiters' => (float) $quantities->get('liter', 0),
            'totalUnits' => (float) $quantities->get('unit', 0),
            'periodLabel' => Carbon::now(config('app.business_timezone'))->translatedFormat('F Y'),
        ];

        return view('home', compact('categories', 'report', 'tenant'));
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
        $guidedCategories = $tenant?->wasteCategories()->where('is_active', true)
            ->where(fn (Builder $query): Builder => $query->whereNotNull('acceptance_criteria')->orWhereNotNull('preparation_guide'))
            ->orderBy('name')->get() ?? collect();

        return view('syarat-ketentuan', compact('guidedCategories'));
    }
}
