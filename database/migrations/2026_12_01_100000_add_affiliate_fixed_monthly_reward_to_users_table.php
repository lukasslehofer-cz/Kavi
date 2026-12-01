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
        Schema::table('users', function (Blueprint $table) {
            // Fixní měsíční odměna podle smlouvy s partnerem. NULL = partner fixní odměnu nemá
            $table->decimal('affiliate_fixed_monthly_reward', 10, 2)
                ->nullable()
                ->after('affiliate_payout_threshold')
                ->comment('Fixní měsíční odměna podle smlouvy (v měně partnera), NULL = žádná');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('affiliate_fixed_monthly_reward');
        });
    }
};
