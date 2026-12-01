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
        Schema::create('cash_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('recorded_by')->nullable()->constrained('profiles')->nullOnDelete();
            $table->string('direction', 10);
            $table->string('category', 30);
            $table->unsignedBigInteger('amount');
            $table->date('entry_date');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'entry_date']);
        });

        Schema::table('tenants', function (Blueprint $table): void {
            $table->date('eid_withdrawal_opens_on')->nullable();
            $table->date('eid_withdrawal_closes_on')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['eid_withdrawal_opens_on', 'eid_withdrawal_closes_on']);
        });

        Schema::dropIfExists('cash_entries');
    }
};
