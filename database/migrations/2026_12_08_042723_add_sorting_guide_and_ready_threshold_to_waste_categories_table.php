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
        Schema::table('waste_categories', function (Blueprint $table): void {
            $table->string('acceptance_criteria', 255)->nullable();
            $table->string('preparation_guide', 255)->nullable();
            $table->decimal('ready_threshold', 10, 2)->nullable();
        });

        // Gudang sebelumnya menandai Siap Angkut untuk stok minimal 50 kg. Komoditas kg yang sudah ada mempertahankan ambang itu.
        DB::table('waste_categories')->where('unit', 'kg')->update(['ready_threshold' => 50]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('waste_categories', function (Blueprint $table): void {
            $table->dropColumn(['acceptance_criteria', 'preparation_guide', 'ready_threshold']);
        });
    }
};
