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
        Schema::create('stock_adjustments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('category_id')->constrained('waste_categories')->restrictOnDelete();
            $table->foreignUuid('officer_id')->nullable()->constrained('profiles')->nullOnDelete();
            $table->decimal('system_weight', 12, 2);
            $table->decimal('counted_weight', 12, 2);
            $table->decimal('weight', 12, 2);
            $table->bigInteger('cost_value');
            $table->string('reason', 255);
            $table->timestamps();

            $table->index(['tenant_id', 'category_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_adjustments');
    }
};
