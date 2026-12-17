<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stránka Balení (Rozesílka → Balení): co skutečně jde do boxu a jak daleko je jeho kompletace.
 *
 * Ledger zásilek (subscription_shipments) ani sklad se tím nemění – ruční úpravy složení
 * jsou jen pro balení a počty letáků.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Jeden řádek na box: ruční složení (null = výchozí podle pravidel) a fáze balení
        Schema::create('subscription_shipment_packings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_shipment_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('coffees')->nullable(); // ID produktů po sáčcích, např. [161, 157, 166]
            $table->timestamp('coffees_ready_at')->nullable();
            $table->timestamp('leaflets_ready_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->timestamps();
        });

        // Za celou rozesílku: uzavřené složení (letáky k tisku) a kolik sáčků je fyzicky k dispozici
        Schema::table('shipment_schedules', function (Blueprint $table) {
            $table->timestamp('packing_locked_at')->nullable()->after('coffee_slot_d');
            $table->json('packing_available')->nullable()->after('packing_locked_at'); // {product_id: počet}
        });
    }

    public function down(): void
    {
        Schema::table('shipment_schedules', function (Blueprint $table) {
            $table->dropColumn(['packing_locked_at', 'packing_available']);
        });

        Schema::dropIfExists('subscription_shipment_packings');
    }
};
