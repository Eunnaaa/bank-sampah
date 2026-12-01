<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table): void {
            $table->timestamp('withdrawal_key_issued_at')->nullable();
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignUuid('payout_resolved_by')->nullable()->constrained('profiles')->nullOnDelete();
            $table->timestamp('payout_cancelled_at')->nullable();
            $table->string('payout_cancellation_reason', 255)->nullable();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedBigInteger('withdrawal_min_amount')->nullable();
            $table->unsignedBigInteger('withdrawal_daily_limit')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['withdrawal_min_amount', 'withdrawal_daily_limit']);
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payout_resolved_by');
            $table->dropColumn(['payout_cancelled_at', 'payout_cancellation_reason']);
        });

        Schema::table('profiles', function (Blueprint $table): void {
            $table->dropColumn('withdrawal_key_issued_at');
        });
    }
};
