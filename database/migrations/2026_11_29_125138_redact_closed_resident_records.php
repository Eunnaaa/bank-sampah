<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $redacted = 'Rincian dihapus karena data warga dianonimkan.';
        $anonymized = DB::table('profiles')->whereNotNull('anonymized_at')->select('id');
        $transactions = DB::table('transactions')->whereIn('resident_id', clone $anonymized);
        $requests = DB::table('deposit_requests')->whereIn('resident_id', clone $anonymized);

        (clone $transactions)->update(['notes' => null]);
        (clone $requests)->update(['notes' => null, 'rejection_reason' => null]);

        DB::table('transactions')->join('profiles', 'profiles.id', '=', 'transactions.resident_id')
            ->whereNotNull('profiles.anonymized_at')->whereNotNull('transactions.receipt_snapshot')
            ->select('transactions.id', 'transactions.receipt_snapshot', 'profiles.full_name')
            ->lazyById(250, 'transactions.id', 'id')->each(function (object $transaction): void {
                $receipt = json_decode($transaction->receipt_snapshot, true, flags: JSON_THROW_ON_ERROR);
                unset($receipt['whatsappUrl']);
                $receipt = ['residentName' => $transaction->full_name, 'residentPhone' => '', 'householdCode' => '-', 'notes' => null] + $receipt;
                DB::table('transactions')->where('id', $transaction->id)
                    ->update(['receipt_snapshot' => json_encode($receipt, JSON_THROW_ON_ERROR)]);
            });

        DB::table('audit_logs')->where('target_type', 'transaction')
            ->whereIn('target_id', $transactions->selectRaw('cast(id as varchar)'))->update(['details' => $redacted]);
        DB::table('audit_logs')->where('target_type', 'deposit_request')
            ->whereIn('target_id', $requests->selectRaw('cast(id as varchar)'))->update(['details' => $redacted]);

        $rejected = DB::table('audit_logs')->where('action', 'REJECT_RESIDENT_REGISTRATION')->select('target_id');
        DB::table('audit_logs')->where('action', 'RESIDENT_SELF_REGISTERED')
            ->whereIn('actor_id', $rejected)->update([
                'actor_name' => 'Pendaftar',
                'ip_address' => null,
                'details' => 'Pendaftaran mandiri ditolak.',
            ]);
        DB::table('audit_logs')->where('action', 'REJECT_RESIDENT_REGISTRATION')
            ->update(['details' => 'Menolak pendaftaran mandiri dan menghapus profil pendaftar.']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The removed personal data cannot be restored.
    }
};
