<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->timestamp('payout_approved_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('transactions')->whereNotNull('payout_approved_at')
            ->orWhereIn('payout_status', ['requested', 'rejected'])->exists()) {
            throw new RuntimeException('Rollback would remove the approval record for cash withdrawals.');
        }

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn('payout_approved_at');
        });
    }
};
