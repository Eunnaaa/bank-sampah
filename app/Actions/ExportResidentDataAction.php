<?php

namespace App\Actions;

use App\Models\AuditLog;
use App\Models\DepositRequest;
use App\Models\Profile;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\WasteCategory;
use Carbon\CarbonInterface;

class ExportResidentDataAction
{
    /**
     * @return array{dibuat_pada: string, bank_sampah: ?string, profil: array<string, mixed>, transaksi: list<array<string, mixed>>, pengajuan_setoran: list<array<string, mixed>>, aktivitas_akun: list<array<string, mixed>>}
     */
    public function execute(Profile $resident): array
    {
        $timezone = config('app.business_timezone');
        $time = fn (?CarbonInterface $moment): ?string => $moment?->timezone($timezone)->toIso8601String();

        $resident->loadMissing('tenant:id,name');
        $transactions = $resident->transactions()->with(['items.category:id,name,unit', 'officer:id,full_name'])
            ->orderBy('created_at')->orderBy('id')->get();
        $depositRequests = DepositRequest::where('resident_id', $resident->id)->oldest()->orderBy('id')->get();
        $categoryNames = WasteCategory::whereIn('id', $depositRequests->pluck('items')->flatten(1)->pluck('category_id')->unique())
            ->pluck('name', 'id');
        $activity = AuditLog::forTenant($resident->tenant_id)->where('actor_id', $resident->id)
            ->orderBy('created_at')->orderBy('id')->get();

        $export = [
            'dibuat_pada' => $time(now()),
            'bank_sampah' => $resident->tenant?->name,
            'profil' => [
                'id' => $resident->id,
                'nama_lengkap' => $resident->full_name,
                'nomor_whatsapp' => $resident->phone_number,
                'nomor_rumah' => $resident->house_number,
                'rt' => $resident->rt,
                'rw' => $resident->rw,
                'jenis_tabungan' => $resident->savings_type_label,
                'saldo' => (int) $resident->balance,
                'terdaftar_pada' => $time($resident->created_at),
                'rekening_transfer' => $resident->payout_account_number === null ? null : [
                    'rekening' => $resident->maskedPayoutAccount(),
                    'status' => $resident->hasVerifiedPayoutAccount() ? 'terverifikasi' : 'menunggu_verifikasi',
                    'diverifikasi_pada' => $time($resident->payout_account_verified_at),
                ],
            ],
            'transaksi' => $transactions->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'jenis' => match (true) {
                    $transaction->reversal_of_id !== null => $transaction->type === 'deposit' ? 'koreksi_setoran' : 'koreksi_pencairan',
                    $transaction->type === 'deposit' => 'setoran',
                    default => 'pencairan',
                },
                'nominal' => (int) $transaction->total_amount,
                'saldo_setelah' => $transaction->balance_after,
                'status_pencairan' => $transaction->payout_status,
                'metode_pencairan' => $transaction->type === 'withdrawal' ? $transaction->withdrawalChannelLabel() : null,
                'rekening_tujuan' => $transaction->type === 'withdrawal' ? $transaction->maskedPayoutDestination() : null,
                'nomor_referensi_transfer' => $transaction->payout_reference,
                'catatan' => $transaction->notes,
                'petugas' => $transaction->officer?->full_name,
                'waktu' => $time($transaction->created_at),
                'rincian' => $transaction->items->map(fn (TransactionItem $item): array => [
                    'komoditas' => $item->category?->name,
                    'bobot' => (float) $item->weight,
                    'satuan' => $item->category?->unit,
                    'harga_per_satuan' => (int) $item->price_per_unit_at_transaction,
                    'subtotal' => (int) $item->subtotal,
                ])->all(),
            ])->all(),
            'pengajuan_setoran' => $depositRequests->map(fn (DepositRequest $depositRequest): array => [
                'id' => $depositRequest->id,
                'status' => $depositRequest->statusLabel(),
                'perkiraan_sampah' => collect($depositRequest->items)->map(fn (array $item): array => [
                    'komoditas' => $categoryNames->get($item['category_id']),
                    'perkiraan_bobot' => (float) $item['weight'],
                ])->all(),
                'catatan' => $depositRequest->notes,
                'alasan_penolakan' => $depositRequest->rejection_reason,
                'waktu' => $time($depositRequest->created_at),
            ])->all(),
            'aktivitas_akun' => $activity->map(fn (AuditLog $log): array => [
                'aksi' => $log->action,
                'rincian' => $log->details,
                'alamat_ip' => $log->ip_address,
                'waktu' => $time($log->created_at),
            ])->all(),
        ];

        AuditLog::create([
            'actor_id' => $resident->id,
            'tenant_id' => $resident->tenant_id,
            'actor_name' => $resident->full_name,
            'action' => 'RESIDENT_EXPORT_DATA',
            'target_type' => 'profile',
            'target_id' => $resident->id,
            'details' => 'Nasabah mengunduh salinan data pribadinya.',
            'ip_address' => request()->ip(),
        ]);

        return $export;
    }
}
