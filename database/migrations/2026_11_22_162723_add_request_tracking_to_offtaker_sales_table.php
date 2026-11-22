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
        Schema::table('offtaker_sales', function (Blueprint $table) {
            $table->uuid('request_id')->nullable();
            $table->string('request_hash', 64)->nullable();
            $table->unique(['tenant_id', 'request_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('offtaker_sales', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'request_id']);
            $table->dropColumn(['request_id', 'request_hash']);
        });
    }
};
