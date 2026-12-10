<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kód s tímto příznakem odečte slevu z objednávky i z dárkového předplatného v košíku
        Schema::table('coupons', function (Blueprint $table) {
            $table->boolean('applies_to_gift_subscriptions')->default(false)->after('free_shipping');
        });

        // Podíl slevy z kódu připadlý na dárek (null = kód se na dárek nevztahoval)
        Schema::table('gift_purchases', function (Blueprint $table) {
            $table->decimal('discount_amount', 10, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('gift_purchases', function (Blueprint $table) {
            $table->dropColumn('discount_amount');
        });

        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('applies_to_gift_subscriptions');
        });
    }
};
