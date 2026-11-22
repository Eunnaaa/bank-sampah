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
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('payout_status', 12)->nullable();
            $table->string('payout_channel', 20)->nullable();
            $table->text('payout_destination')->nullable();
            $table->timestamp('payout_paid_at')->nullable();
            $table->index(['payout_status', 'resident_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('transactions')->whereNotNull('payout_status')->exists()) {
            throw new LogicException('Cannot roll back payout tracking while recorded payouts use it.');
        }

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['payout_status', 'resident_id']);
            $table->dropColumn(['payout_status', 'payout_channel', 'payout_destination', 'payout_paid_at']);
        });
    }
};
