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
        Schema::table('collection_schedules', function (Blueprint $table): void {
            $table->foreignUuid('officer_id')->nullable()->after('created_by')->constrained('profiles')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('collection_schedules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('officer_id');
        });
    }
};
