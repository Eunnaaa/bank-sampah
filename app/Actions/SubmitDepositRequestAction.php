<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\WasteCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubmitDepositRequestAction
{
    public const PENDING_EXISTS_MESSAGE = 'Anda masih punya pengajuan setoran yang menunggu ditimbang. Batalkan dulu jika ingin mengubahnya.';

    /**
     * @param  list<array{category_id: string, weight: string|float}>  $items
     */
    public function execute(Profile $resident, array $items, ?string $notes = null): DepositRequest
    {
        return DB::transaction(function () use ($resident, $items, $notes): DepositRequest {
            $resident = Profile::where('role', 'resident')->active()->lockForUpdate()->findOrFail($resident->id);

            if (DepositRequest::where('resident_id', $resident->id)->pending()->exists()) {
                throw ValidationException::withMessages(['items' => self::PENDING_EXISTS_MESSAGE]);
            }

            $items = collect($items)->map(fn (array $item): array => [
                'category_id' => strtolower($item['category_id']),
                'weight' => round((float) $item['weight'], 2),
            ]);
            $activeCategories = WasteCategory::forTenant($resident->tenant_id)->where('is_active', true)
                ->whereIn('id', $items->pluck('category_id'))->count();
            if ($activeCategories !== $items->count()) {
                throw ValidationException::withMessages(['items' => 'Pilih jenis sampah yang masih aktif di katalog RT Anda.']);
            }

            $depositRequest = DepositRequest::create([
                'tenant_id' => $resident->tenant_id,
                'resident_id' => $resident->id,
                'items' => $items->values()->all(),
                'notes' => $notes,
                'status' => DepositRequest::STATUS_PENDING,
            ]);

            AuditLog::create([
                'actor_id' => $resident->id,
                'tenant_id' => $resident->tenant_id,
                'actor_name' => $resident->full_name,
                'action' => 'RESIDENT_SUBMIT_DEPOSIT_REQUEST',
                'target_type' => 'deposit_request',
                'target_id' => $depositRequest->id,
                'details' => "Nasabah mengajukan setoran {$items->count()} jenis sampah untuk ditimbang petugas.",
                'ip_address' => request()->ip(),
            ]);

            return $depositRequest;
        });
    }
}
