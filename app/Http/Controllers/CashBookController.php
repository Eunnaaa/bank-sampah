<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CashEntry;
use App\Models\Tenant;
use App\Services\CashBookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CashBookController extends Controller
{
    public function index(Request $request, CashBookService $cashBook): View
    {
        $tenantId = $request->user()->tenant_id;

        return view('admin.kas', [
            'summary' => $cashBook->summary($tenantId),
            'entries' => CashEntry::forTenant($tenantId)->with('recorder:id,full_name')->latest('entry_date')->latest()->paginate(20),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $categories = $request->input('direction') === CashEntry::EXPENSE ? CashEntry::EXPENSE_CATEGORIES : CashEntry::INCOME_CATEGORIES;
        $validated = $request->validate([
            'direction' => ['required', Rule::in([CashEntry::INCOME, CashEntry::EXPENSE])],
            'category' => ['required', Rule::in(array_keys($categories))],
            'amount' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'entry_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('app.business_timezone'))->toDateString()],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'category.in' => 'Pilih kategori yang sesuai dengan jenis catatan.',
            'entry_date.before_or_equal' => 'Tanggal catatan tidak boleh melewati hari ini.',
        ]);

        DB::transaction(function () use ($request, $validated): void {
            Tenant::query()->lockForUpdate()->findOrFail($request->user()->tenant_id);
            $entry = CashEntry::create($validated + ['tenant_id' => $request->user()->tenant_id, 'recorded_by' => $request->user()->id]);

            AuditLog::create([
                'actor_id' => $request->user()->id,
                'tenant_id' => $entry->tenant_id,
                'actor_name' => $request->user()->full_name,
                'action' => 'RECORD_CASH_ENTRY',
                'target_type' => 'cash_entry',
                'target_id' => $entry->id,
                'details' => ($entry->direction === CashEntry::INCOME ? 'Pemasukan' : 'Pengeluaran').' kas '.$entry->categoryLabel().' Rp '.number_format($entry->amount, 0, ',', '.'),
                'ip_address' => $request->ip(),
            ]);
        });

        return back()->with('success', 'Catatan kas tersimpan.');
    }
}
