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
            $table->string('payout_bank', 50)->nullable();
            $table->text('payout_account_number')->nullable();
            $table->text('payout_account_holder')->nullable();
            $table->timestamp('payout_account_submitted_at')->nullable();
            $table->timestamp('payout_account_verified_at')->nullable();
            $table->foreignUuid('payout_account_verified_by')->nullable()->constrained('profiles')->nullOnDelete();
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('payout_proof_path')->nullable();
            $table->string('payout_reference', 100)->nullable();
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->unsignedBigInteger('withdrawal_transfer_min_amount')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn('withdrawal_transfer_min_amount');
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn(['payout_proof_path', 'payout_reference']);
        });

        Schema::table('profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('payout_account_verified_by');
            $table->dropColumn(['payout_bank', 'payout_account_number', 'payout_account_holder', 'payout_account_submitted_at', 'payout_account_verified_at']);
        });
    }
};
