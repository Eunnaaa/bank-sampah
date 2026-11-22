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
            $table->foreignUuid('reversal_of_id')->nullable()->unique()->constrained('transactions')->restrictOnDelete();
        });

        Schema::table('offtaker_sales', function (Blueprint $table): void {
            $table->foreignUuid('reversal_of_id')->nullable()->unique()->constrained('offtaker_sales')->restrictOnDelete();
            $table->unsignedBigInteger('inventory_sequence')->nullable();
            $table->unique(['tenant_id', 'inventory_sequence']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('transactions')->whereNotNull('reversal_of_id')->exists()
            || DB::table('offtaker_sales')->whereNotNull('reversal_of_id')->exists()) {
            throw new LogicException('Cannot remove reversal links while corrections exist.');
        }

        Schema::table('offtaker_sales', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'inventory_sequence']);
            $table->dropUnique(['reversal_of_id']);
            $table->dropConstrainedForeignId('reversal_of_id');
            $table->dropColumn('inventory_sequence');
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropUnique(['reversal_of_id']);
            $table->dropConstrainedForeignId('reversal_of_id');
        });
    }
};
