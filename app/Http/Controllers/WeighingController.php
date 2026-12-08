<?php

namespace App\Http\Controllers;

use App\Actions\ApproveDepositRequestAction;
use App\Actions\RecordDepositAction;
use App\Actions\ReverseDepositAction;
use App\Http\Requests\ApproveDepositRequestRequest;
use App\Http\Requests\StoreWeighingRequest;
use App\Models\AuditLog;
use App\Models\CollectionSchedule;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use App\Notifications\ResidentActivityNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class WeighingController extends Controller
{
    public function index()
    {
        $residents = Profile::forTenant(auth()->user()->tenant_id)
            ->where('role', 'resident')
            ->active()
            ->select('id', 'full_name', 'phone_number', 'rt', 'rw', 'house_number')
            ->orderBy('full_name')
            ->get();
        $allCategories = WasteCategory::forTenant(auth()->user()->tenant_id)
            ->select('id', 'name', 'unit', 'price_per_unit', 'is_active')
            ->orderBy('name')
            ->get();
        $categories = $allCategories->where('is_active', true)->values();
        $categoriesById = $allCategories->keyBy('id');
        $pendingRequests = DepositRequest::forTenant(auth()->user()->tenant_id)->pending()
            ->whereHas('resident', fn (Builder $resident): Builder => $resident->active())
            ->with(['resident:id,full_name,phone_number,house_number,rt,rw', 'schedule.officer:id,full_name'])
            ->oldest()->orderBy('id')->get();
        $scheduleFilters = $pendingRequests->pluck('schedule')->filter()->unique('id')
            ->sortBy(fn (CollectionSchedule $schedule): string => $schedule->collection_date->toDateString().' '.$schedule->start_time)
            ->map(fn (CollectionSchedule $schedule): array => ['id' => $schedule->id, 'label' => $schedule->summaryLabel()])->values();
        $pendingRequests = $pendingRequests
            ->map(fn (DepositRequest $depositRequest): array => [
                'id' => $depositRequest->id,
                'resident_id' => $depositRequest->resident_id,
                'resident_name' => $depositRequest->resident->full_name,
                'house_number' => $depositRequest->resident->house_number,
                'notes' => $depositRequest->notes,
                'schedule_id' => $depositRequest->collection_schedule_id,
                'schedule_label' => $depositRequest->schedule
                    ? ($depositRequest->schedule->status === CollectionSchedule::STATUS_CANCELLED ? 'Jadwal dibatalkan: ' : 'Jadwal: ').$depositRequest->schedule->summaryLabel()
                    : 'Tanpa jadwal',
                'is_my_schedule' => $depositRequest->schedule?->officer_id === auth()->id(),
                'submitted_at' => $depositRequest->created_at->timezone(config('app.business_timezone'))->translatedFormat('d F Y, H:i'),
                'items' => collect($depositRequest->items)->map(fn (array $item): array => $item + [
                    'name' => $categoriesById->get($item['category_id'])?->name ?? 'Komoditas tidak tersedia',
                    'unit' => $categoriesById->get($item['category_id'])?->unit ?? '',
                ])->all(),
            ]);

        $residentDefaults = [
            'full_name' => '',
            'phone_number' => '',
            'rt' => auth()->user()->rt,
            'rw' => auth()->user()->rw,
            'house_number' => '',
        ];

        return view('admin.timbang', compact('residents', 'categories', 'residentDefaults', 'pendingRequests', 'scheduleFilters'));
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

    public function printReceipt(string $id): View
    {
        $tx = Transaction::forTenant(auth()->user()->tenant_id)->posted()->with(['resident', 'officer', 'items.category'])->findOrFail($id);

        return view('admin.struk-cetak', ['receipt' => $tx->receiptData(), 'tenant' => auth()->user()->tenant]);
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

    public function approveRequest(ApproveDepositRequestRequest $request, ApproveDepositRequestAction $action, string $id): JsonResponse
    {
        $validated = $request->validated();

        try {
            $result = $action->execute($request->user(), $id, $validated['items'], $validated['notes'] ?? null, $validated['request_id']);

            return response()->json([
                'success' => true,
                'message' => 'Pengajuan disetujui. Setoran dicatat ke saldo tabungan warga.',
                'data' => $result,
            ])->header('X-Next-Request-ID', (string) Str::uuid());
        } catch (UniqueConstraintViolationException $exception) {
            return response()->json(['success' => false, 'message' => 'Identitas transaksi sudah digunakan. Muat ulang formulir.'], 409);
        } catch (ModelNotFoundException|\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e instanceof ModelNotFoundException
                ? 'Pengajuan atau nasabah tidak ditemukan atau sudah tidak aktif.'
                : $e->getMessage()], 422);
        }
    }

    public function rejectRequest(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']], [
            'reason.required' => 'Tulis alasan penolakan agar warga tahu apa yang perlu diperbaiki.',
            'reason.max' => 'Alasan penolakan maksimal 255 karakter.',
        ]);

        return DB::transaction(function () use ($request, $validated, $id): RedirectResponse {
            $depositRequest = DepositRequest::forTenant($request->user()->tenant_id)->pending()
                ->with('resident:id,full_name')->lockForUpdate()->findOrFail($id);
            $depositRequest->update([
                'status' => DepositRequest::STATUS_REJECTED,
                'rejection_reason' => $validated['reason'],
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            AuditLog::create([
                'actor_id' => $request->user()->id,
                'tenant_id' => $request->user()->tenant_id,
                'actor_name' => $request->user()->full_name,
                'action' => 'REJECT_DEPOSIT_REQUEST',
                'target_type' => 'deposit_request',
                'target_id' => $depositRequest->id,
                'details' => "Menolak pengajuan setoran {$depositRequest->resident?->full_name}. Alasan: {$validated['reason']}",
                'ip_address' => $request->ip(),
            ]);

            $depositRequest->resident?->notify(new ResidentActivityNotification('Pengajuan setoran ditolak',
                "Alasan dari petugas: {$validated['reason']}", route('warga.deposits.index')));

            return back()->with('success', "Pengajuan setoran {$depositRequest->resident?->full_name} ditolak.");
        });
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
