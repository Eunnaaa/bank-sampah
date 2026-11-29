<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('resident_id')->constrained('profiles')->cascadeOnDelete();
            $table->json('items');
            $table->string('notes', 255)->nullable();
            $table->string('status', 12)->default('pending');
            $table->foreignUuid('transaction_id')->nullable()->unique()->constrained('transactions')->nullOnDelete();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('profiles')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['resident_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_requests');
    }
};
