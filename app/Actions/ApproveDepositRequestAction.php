<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use Illuminate\Support\Facades\DB;

class ApproveDepositRequestAction
{
    public function __construct(private RecordDepositAction $recordDeposit) {}

    /**
     * @param  list<array{category_id: string, weight: string|float}>  $items  Bobot hasil timbangan petugas.
     * @return array<string, mixed>
     */
    public function execute(Profile $officer, string $id, array $items, ?string $notes, string $requestId): array
    {
        abort_unless($officer->isOfficer() && $officer->tenant_id, 403);

        return DB::transaction(function () use ($officer, $id, $items, $notes, $requestId): array {
            $residentId = DepositRequest::forTenant($officer->tenant_id)->findOrFail($id)->resident_id;
            Profile::whereKey($residentId)->lockForUpdate()->firstOrFail();
            $depositRequest = DepositRequest::forTenant($officer->tenant_id)->with('resident:id,full_name')->lockForUpdate()->findOrFail($id);
            if ($depositRequest->status !== DepositRequest::STATUS_PENDING) {
                if ($depositRequest->status === DepositRequest::STATUS_APPROVED
                    && $depositRequest->transaction()->where('request_id', $requestId)->exists()) {
                    return $this->recordDeposit->execute($residentId, $officer->id, $items, $notes, $requestId, $depositRequest->id);
                }

                throw new \InvalidArgumentException('Pengajuan setoran ini sudah diproses. Muat ulang halaman timbang.');
            }

            $result = $this->recordDeposit->execute($residentId, $officer->id, $items, $notes, $requestId, $depositRequest->id);

            $depositRequest->update([
                'status' => DepositRequest::STATUS_APPROVED,
                'transaction_id' => $result['transaction_id'],
                'reviewed_by' => $officer->id,
                'reviewed_at' => now(),
            ]);

            AuditLog::create([
                'actor_id' => $officer->id,
                'tenant_id' => $officer->tenant_id,
                'actor_name' => $officer->full_name,
                'action' => 'APPROVE_DEPOSIT_REQUEST',
                'target_type' => 'deposit_request',
                'target_id' => $depositRequest->id,
                'details' => "Menyetujui pengajuan setoran {$depositRequest->resident?->full_name} setelah ditimbang. Total Rp ".number_format($result['total_amount'], 0, ',', '.'),
                'ip_address' => request()->ip(),
            ]);

            return $result;
        });
    }
}
