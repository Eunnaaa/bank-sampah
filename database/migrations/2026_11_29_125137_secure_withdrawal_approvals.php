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
        Schema::table('profiles', function (Blueprint $table) {
            // Existing codes were issued without the independent withdrawal key.
            $table->dropColumn('withdrawal_approval');
        });

        Schema::table('profiles', function (Blueprint $table): void {
            $table->text('withdrawal_approval')->nullable();
            $table->timestamp('withdrawal_approval_expires_at')->nullable()->index();
            $table->string('withdrawal_key_hash')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn(['withdrawal_approval', 'withdrawal_approval_expires_at', 'withdrawal_key_hash']);
        });

        Schema::table('profiles', function (Blueprint $table): void {
            $table->json('withdrawal_approval')->nullable();
        });
    }
};
