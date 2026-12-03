<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Události předplatného (zrušení, pauza, obnovení, neúspěšná platba…) s okamžikem, kdy nastaly.
 *
 * Tabulka subscriptions drží jen aktuální stav: obnovení pauzy vymaže pause_* sloupce a ends_at
 * je konec služby, ne okamžik zrušení. Tady zůstává historie pro dashboard adminu. Zapisuje ji
 * SubscriptionEventObserver, starší události doplňuje subscriptions:backfill-events z email_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 30); // started | cancelled | paused | pause_extended | resumed | ...
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->string('reason', 100)->nullable(); // cancellation_reason / pause_reason
            $table->string('source', 20)->nullable(); // customer | admin | system, null = nevíme
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['type', 'occurred_at']);
            $table->index(['subscription_id', 'occurred_at']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
    }
};
