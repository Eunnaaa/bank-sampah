<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\WasteCategory;
use App\Notifications\ResidentActivityNotification;
use App\Services\InventoryService;
use App\Services\PublicSiteCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReverseDepositAction
{
    public function __construct(private InventoryService $inventoryService, private PublicSiteCache $publicCache) {}

    public function execute(Profile $admin, string $id, string $reason): Transaction
    {
        abort_unless($admin->isAdmin() && $admin->tenant_id, 403);

        $reversal = DB::transaction(function () use ($admin, $id, $reason): Transaction {
            $original = Transaction::forTenant($admin->tenant_id)->where('type', 'deposit')
                ->whereNull('reversal_of_id')->with('items')->findOrFail($id);
            $resident = Profile::forTenant($admin->tenant_id)->where('role', 'resident')
                ->lockForUpdate()->findOrFail($original->resident_id);

            if ($reversal = $original->reversal()->first()) {
                return $reversal;
            }

            if ($original->total_amount <= 0 || $original->items->isEmpty()) {
                throw ValidationException::withMessages(['reason' => 'Setoran ini tidak memiliki rincian yang dapat dikoreksi.']);
            }

            if ($resident->balance < $original->total_amount) {
                throw ValidationException::withMessages(['reason' => 'Saldo tersedia warga kurang dari nilai setoran yang akan dikoreksi.']);
            }

            $categoryIds = $original->items->pluck('category_id')->unique();
            $categories = WasteCategory::forTenant($admin->tenant_id)->whereIn('id', $categoryIds)
                ->orderBy('id')->lockForUpdate()->get();
            abort_unless($categories->count() === $categoryIds->count(), 404);

            foreach ($categories as $category) {
                $this->inventoryService->assertDepositHasNotBeenSold($category, $original);
            }

            $resident->decrement('balance', $original->total_amount);
            $reversal = $resident->transactions()->create([
                'officer_id' => $admin->id,
                'type' => 'deposit',
                'total_amount' => -$original->total_amount,
                'balance_after' => $resident->balance,
                'reversal_of_id' => $original->id,
                'notes' => $reason,
            ]);

            foreach ($original->items as $item) {
                $reversal->items()->create([
                    'category_id' => $item->category_id,
                    'weight' => -(float) $item->weight,
                    'price_per_unit_at_transaction' => $item->price_per_unit_at_transaction,
                    'subtotal' => -$item->subtotal,
                ]);
            }

            $reversal->setRelation('resident', $resident)->setRelation('officer', $admin);
            $reversal->update(['receipt_snapshot' => $reversal->receiptData()]);

            AuditLog::create([
                'actor_id' => $admin->id,
                'tenant_id' => $admin->tenant_id,
                'actor_name' => $admin->full_name,
                'action' => 'REVERSE_DEPOSIT',
                'target_type' => 'transaction',
                'target_id' => $reversal->id,
                'details' => "Koreksi setoran {$original->id}. Alasan: {$reason}",
                'ip_address' => request()->ip(),
            ]);

            $resident->notify(new ResidentActivityNotification('Setoran dikoreksi',
                'Setoran Rp '.number_format($original->total_amount, 0, ',', '.')." dibatalkan pengurus. Alasan: {$reason}", route('warga.riwayat')));

            return $reversal;
        });

        $this->publicCache->invalidate($admin->tenant_id);

        return $reversal;
    }
}
