<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offtaker_sale_items', function (Blueprint $table): void {
            $table->jsonb('inventory_allocations')->nullable();
        });
        Schema::table('stock_adjustments', function (Blueprint $table): void {
            $table->jsonb('inventory_allocations')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('offtaker_sale_items')->whereNotNull('inventory_allocations')->exists()
            || DB::table('stock_adjustments')->whereNotNull('inventory_allocations')->exists()) {
            throw new RuntimeException('Rollback would discard recorded inventory allocations.');
        }

        Schema::table('stock_adjustments', function (Blueprint $table): void {
            $table->dropColumn('inventory_allocations');
        });
        Schema::table('offtaker_sale_items', function (Blueprint $table): void {
            $table->dropColumn('inventory_allocations');
        });
    }
};
