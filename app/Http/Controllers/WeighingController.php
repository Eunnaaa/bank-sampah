<?php

namespace App\Http\Controllers;

use App\Actions\RecordDepositAction;
use App\Actions\ReverseDepositAction;
use App\Http\Requests\StoreWeighingRequest;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class WeighingController extends Controller
{
    public function index()
    {
        $residents = Profile::forTenant(auth()->user()->tenant_id)
            ->where('role', 'resident')
            ->select('id', 'full_name', 'phone_number', 'rt', 'rw', 'house_number')
            ->orderBy('full_name')
            ->get();
        $categories = WasteCategory::forTenant(auth()->user()->tenant_id)
            ->where('is_active', true)
            ->select('id', 'name', 'unit', 'price_per_unit')
            ->orderBy('name')
            ->get();

        $residentDefaults = [
            'full_name' => '',
            'phone_number' => '',
            'rt' => auth()->user()->rt,
            'rw' => auth()->user()->rw,
            'house_number' => '',
        ];

        return view('admin.timbang', compact('residents', 'categories', 'residentDefaults'));
    }

    public function show(string $id)
    {
        $tx = Transaction::forTenant(auth()->user()->tenant_id)->posted()->with(['resident', 'officer', 'items.category'])->findOrFail($id);

        $data = $tx->receiptData();

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function store(StoreWeighingRequest $request, RecordDepositAction $action)
    {
        $validated = $request->validated();

        try {
            $result = $action->execute(
                $validated['resident_id'],
                auth()->id(),
                $validated['items'],
                $validated['notes'] ?? null,
                $validated['request_id']
            );

            return response()->json([
                'success' => true,
                'message' => 'Setoran berhasil dicatat ke saldo tabungan warga.',
                'data' => $result,
            ])->header('X-Next-Request-ID', (string) Str::uuid());
        } catch (UniqueConstraintViolationException $exception) {
            return response()->json(['success' => false, 'message' => 'Identitas transaksi sudah digunakan. Muat ulang formulir.'], 409);
        } catch (ModelNotFoundException|\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function showReversal(Request $request, string $id): View
    {
        $deposit = Transaction::forTenant($request->user()->tenant_id)->where('type', 'deposit')->whereNull('reversal_of_id')
            ->with(['resident', 'officer', 'items.category', 'reversal'])->findOrFail($id);

        return view('admin.koreksi-setoran', compact('deposit'));
    }

    public function reverse(Request $request, ReverseDepositAction $action, string $id): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $action->execute($request->user(), $id, $validated['reason']);

        return redirect()->route('admin.deposits.reversal.show', $id)->with('success', 'Koreksi setoran tercatat.');
    }
}
