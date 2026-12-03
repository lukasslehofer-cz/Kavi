<?php

namespace App\Services;

use App\Models\ShipmentSchedule;
use App\Models\Subscription;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionShipment;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;

/**
 * DTO: Complete shipment information for a subscription
 */
class SubscriptionShipmentInfo
{
    public function __construct(
        public Subscription $subscription,
        public ?SubscriptionShipment $lastSentShipment,
        public ?SubscriptionShipment $nextShipment,
        public ?PauseInfo $pauseInfo,
        public Collection $history,
    ) {}

    /**
     * Get the date of the last sent shipment
     */
    public function lastSentDate(): ?Carbon
    {
        return $this->lastSentShipment?->shipment_date;
    }

    /**
     * Get the date of the next scheduled shipment
     */
    public function nextShipmentDate(): ?Carbon
    {
        return $this->nextShipment?->shipment_date;
    }

    /**
     * Check if subscription is currently paused
     */
    public function isPaused(): bool
    {
        return $this->pauseInfo !== null;
    }

    /**
     * Check if there's an upcoming shipment
     */
    public function hasUpcomingShipment(): bool
    {
        return $this->nextShipment !== null;
    }

    /**
     * Get tracking URL if last shipment was sent
     */
    public function lastTrackingUrl(): ?string
    {
        return $this->lastSentShipment?->packeta_tracking_url;
    }

    /**
     * Check if next shipment is paid
     */
    public function isNextShipmentPaid(): bool
    {
        return $this->nextShipment?->subscription_payment_id !== null;
    }
}

/**
 * DTO: Pause information
 */
class PauseInfo
{
    public function __construct(
        public ?Carbon $pausedUntil,
        public int $skippedCount,
        public Collection $skippedDates,
        public ?Carbon $resumeDate,
    ) {}
}

/**
 * DTO: Náhled zrušení předplatného. Popisuje PŘESNĚ to, co cancelSubscription() udělá –
 * modal na dashboardu čerpá z téhož výpočtu, aby se informace nemohla rozejít s akcí.
 */
class CancellationPreview
{
    public function __construct(
        /** @var Collection<SubscriptionShipment> Zaplacené pending zásilky, které BUDOU ještě doručeny (dle data). */
        public Collection $paidShipments,
        /** Datum poslední zaplacené zásilky = budoucí ends_at (null když se ruší okamžitě). */
        public ?Carbon $lastPaidDate,
        public int $paidCount,
        /** Počet nezaplacených pending zásilek, které se zruší. */
        public int $unpaidToCancelCount,
        /** Počet addon objednávek, které se odpojí k ruční revizi. */
        public int $addonToDetachCount,
        /** True = žádné zaplacené pokrytí → předplatné skončí okamžitě. */
        public bool $endsImmediately,
    ) {}
}

/**
 * Central service for all subscription shipment operations
 * Uses subscription_shipments table as the single source of truth
 */
class SubscriptionShipmentService
{
    /**
     * Jak dlouho po datu rozesílky drží zaplacený, ale neodeslaný box změnu konfigurace
     * (viz lockedShipment). Rozesílka je 20., další billing date 15. - čtrnáct dní pokryje
     * opožděné odeslání a skončí s rezervou před další platbou.
     */
    public const PAID_SHIPMENT_LOCK_GRACE_DAYS = 14;

    /**
     * Get complete shipment information for a subscription
     * Use this from dashboards, emails, admin panels
     */
    public function getShipmentInfo(Subscription $subscription): SubscriptionShipmentInfo
    {
        return new SubscriptionShipmentInfo(
            subscription: $subscription,
            lastSentShipment: $this->getLastSentShipment($subscription),
            nextShipment: $this->getNextShipment($subscription),
            pauseInfo: $this->getPauseInfo($subscription),
            history: $this->getShipmentHistory($subscription),
        );
    }

    /**
     * Get the last sent shipment
     */
    public function getLastSentShipment(Subscription $subscription): ?SubscriptionShipment
    {
        return $subscription->shipments()
            ->whereIn('status', ['sent', 'delivered'])
            ->orderBy('shipment_date', 'desc')
            ->first();
    }

    /**
     * Get the next scheduled shipment (creates one if needed)
     */
    public function getNextShipment(Subscription $subscription): ?SubscriptionShipment
    {
        // U pauzy od admina je jediná legitimní nadcházející zásilka ta už zaplacená.
        // Nezaplacené pending řádky pauza zneplatnila, ale prošlé řádky z dřívějška
        // (nikdy neodeslané) v tabulce zůstávají a bez tohohle by je zákazník viděl
        // jako "další rozesílku".
        if ($subscription->isAdminLocked()) {
            return $subscription->shipments()
                ->where('status', 'pending')
                ->whereNotNull('subscription_payment_id')
                ->orderBy('shipment_date', 'asc')
                ->first();
        }

        // First look for existing pending shipment
        $pending = $subscription->shipments()
            ->where('status', 'pending')
            ->orderBy('shipment_date', 'asc')
            ->first();

        if ($pending) {
            return $pending;
        }

        // For cancelled/completed subscriptions, don't create new shipments
        if (in_array($subscription->status, ['cancelled', 'completed'])) {
            return null;
        }

        // Create pending shipment for active/paused subscriptions
        return $this->ensurePendingShipmentExists($subscription);
    }

    /**
     * Shortcut: Get just the next shipment date
     */
    public function getNextShipmentDate(Subscription $subscription): ?Carbon
    {
        return $this->getNextShipment($subscription)?->shipment_date;
    }

    /**
     * Get the first UNPAID shipment date (for pause modal)
     * Returns the first pending shipment without a linked payment
     */
    public function getFirstUnpaidShipmentDate(Subscription $subscription): ?Carbon
    {
        // Look for pending shipment without payment
        $unpaidPending = $subscription->shipments()
            ->where('status', 'pending')
            ->whereNull('subscription_payment_id')
            ->where('shipment_date', '>', now())
            ->orderBy('shipment_date', 'asc')
            ->first();

        if ($unpaidPending) {
            return $unpaidPending->shipment_date;
        }

        // All pending shipments are paid - calculate next date after last paid
        $lastPaidPending = $subscription->shipments()
            ->where('status', 'pending')
            ->whereNotNull('subscription_payment_id')
            ->where('shipment_date', '>', now())
            ->orderBy('shipment_date', 'desc')
            ->first();

        if ($lastPaidPending) {
            // Calculate the next shipment date after the last paid one
            $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));
            $nextDate = $lastPaidPending->shipment_date->copy()->addMonths($frequencyMonths);
            $schedule = ShipmentSchedule::getForMonth($nextDate->year, $nextDate->month);

            return $schedule?->shipment_date ?? $nextDate->copy()->day(20);
        }

        // Fallback to regular next shipment date
        return $this->getNextShipmentDate($subscription);
    }

    /**
     * Get pause information for a subscription
     */
    public function getPauseInfo(Subscription $subscription): ?PauseInfo
    {
        if ($subscription->status !== 'paused') {
            return null;
        }

        $skippedShipments = $subscription->shipments()
            ->where('status', 'skipped')
            ->orderBy('shipment_date', 'asc')
            ->get();

        $firstAfterPause = $subscription->shipments()
            ->where('status', 'pending')
            ->orderBy('shipment_date', 'asc')
            ->first();

        return new PauseInfo(
            pausedUntil: $subscription->paused_until_date,
            skippedCount: $skippedShipments->count(),
            skippedDates: $skippedShipments->pluck('shipment_date'),
            resumeDate: $firstAfterPause?->shipment_date,
        );
    }

    /**
     * Get shipment history for display
     */
    public function getShipmentHistory(Subscription $subscription): Collection
    {
        return $subscription->shipments()
            ->with('payment')
            ->orderBy('shipment_date', 'desc')
            ->get();
    }

    /**
     * Ensure a pending shipment exists for the next scheduled date
     * Creates one if missing
     */
    public function ensurePendingShipmentExists(Subscription $subscription): ?SubscriptionShipment
    {
        // Pauza od admina nemá koncové datum, takže tu nelze plánovat další zásilku.
        // Bez tohohle guardu by stačilo, aby si zákazník otevřel dashboard (getShipmentInfo
        // -> getNextShipment), vznikl by pending řádek a ten v shouldShipOn() přebíjí status
        // předplatného - zámek by vydržel do prvního načtení účtu.
        if ($subscription->isAdminLocked()) {
            return null;
        }

        // Zrušené/dokončené předplatné další box neplánuje - doběhnutí zaplaceného období
        // drží řádky založené už při platbě. Bez guardu odeslání posledního boxu
        // (markAsShipped) založilo neplacený pending na další měsíc a ten zůstal v rozesílce.
        if (in_array($subscription->status, ['cancelled', 'completed'], true)) {
            return null;
        }

        // Dárkové předplatné: další box jen do vyčerpání dárku, bez kadence a plateb
        if ($subscription->gift_purchase_id) {
            return $this->ensureGiftPendingShipment($subscription);
        }

        $nextDate = $this->calculateNextShipmentDate($subscription);

        if (! $nextDate) {
            return null;
        }

        $schedule = ShipmentSchedule::getOrCreateForMonth($nextDate->year, $nextDate->month);
        $payment = $this->findPaymentForShipment($subscription, $schedule->shipment_date);

        return $this->getOrCreateForSchedule($subscription, $schedule, [
            'subscription_payment_id' => $payment?->id,
        ]);
    }

    /**
     * Calculate the next shipment date based on history and frequency
     * This is the core logic that replaces SubscriptionHelper::calculateNextShipmentDate
     *
     * @param  bool  $paidPendingOnly  Ber jen zaplacené pending - stav, jaký zbude po úklidu v resume
     */
    public function calculateNextShipmentDate(Subscription $subscription, bool $paidPendingOnly = false): ?Carbon
    {
        if ($subscription->gift_purchase_id) {
            return $this->giftNextShipmentDate($subscription);
        }

        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));

        // One-time boxes (frequency = 0) ship once
        if ($subscription->frequency_months == 0) {
            if ($subscription->last_shipment_date) {
                return null; // Already shipped
            }

            return $this->getFirstShipmentDate($subscription);
        }

        // Prefer the first future 'pending' shipment if one exists.
        // The subscription_shipments table is the single source of truth and already
        // reflects pauses (skipped rows) and post-pause planning (pending rows).
        // Without this, last_sent + frequency can point at an already-skipped month
        // and downstream availability checks then fail against a month nobody will ship.
        $firstPending = $subscription->shipments()
            ->where('status', 'pending')
            ->when($paidPendingOnly, fn ($q) => $q->whereNotNull('subscription_payment_id'))
            ->where('shipment_date', '>=', today()->startOfDay())
            ->orderBy('shipment_date', 'asc')
            ->first();

        if ($firstPending) {
            return $firstPending->shipment_date->copy()->startOfDay();
        }

        // Get last sent shipment from history
        $lastSent = $this->getLastSentShipment($subscription);

        if (! $lastSent) {
            // No shipments yet - calculate first shipment date
            return $this->getFirstShipmentDate($subscription);
        }

        // Calculate next based on last shipment + frequency
        $nextMonth = $lastSent->shipment_date->copy()->addMonths($frequencyMonths);
        $schedule = ShipmentSchedule::getForMonth($nextMonth->year, $nextMonth->month);

        if ($schedule) {
            return $schedule->shipment_date->copy()->startOfDay();
        }

        // Fallback to 20th
        return $nextMonth->day(20)->startOfDay();
    }

    /**
     * Calculate first shipment date for new subscription
     */
    protected function getFirstShipmentDate(Subscription $subscription): Carbon
    {
        $createdAt = $subscription->starts_at ?? $subscription->created_at;
        $year = $createdAt->year;
        $month = $createdAt->month;

        $schedule = ShipmentSchedule::getForMonth($year, $month);

        // If created before or on billing date, ship this month
        if ($schedule && $createdAt->lte($schedule->billing_date)) {
            return $schedule->shipment_date->copy()->startOfDay();
        }

        // Otherwise, ship next month
        $nextMonth = $createdAt->copy()->addMonthNoOverflow();
        $nextSchedule = ShipmentSchedule::getForMonth($nextMonth->year, $nextMonth->month);

        if ($nextSchedule) {
            return $nextSchedule->shipment_date->copy()->startOfDay();
        }

        // Fallback
        if ($createdAt->day > 15) {
            return $createdAt->copy()->addMonthNoOverflow()->day(20)->startOfDay();
        }

        return $createdAt->copy()->day(20)->startOfDay();
    }

    /**
     * Pause subscription for N iterations
     * Respects already paid shipments - pause starts from first UNPAID shipment
     */
    public function pauseSubscription(Subscription $subscription, int $iterations, string $reason = 'user_request'): void
    {
        // Dárkové předplatné se nepozastavuje (počet boxů je daný dárkem), kontrolery to
        // odmítnou dřív - tohle je jen pojistka
        if ($subscription->gift_purchase_id) {
            \Log::warning('Pause refused for gift subscription', ['subscription_id' => $subscription->id]);

            return;
        }

        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));

        // 1. Find all paid pending shipments - these should NOT be affected
        $paidPendingShipments = $subscription->shipments()
            ->where('status', 'pending')
            ->whereNotNull('subscription_payment_id')
            ->where('shipment_date', '>=', today())
            ->orderBy('shipment_date', 'asc')
            ->get();

        \Log::info('Paid pending shipments found', [
            'subscription_id' => $subscription->id,
            'count' => $paidPendingShipments->count(),
            'dates' => $paidPendingShipments->pluck('shipment_date')->map->toDateString(),
        ]);

        // 2. Calculate upcoming dates starting from AFTER any paid shipments
        $lastPaidDate = $paidPendingShipments->last()?->shipment_date;
        $startDate = $lastPaidDate
            ? $lastPaidDate->copy()->addMonths($frequencyMonths)
            : $this->calculateNextShipmentDate($subscription);

        if (! $startDate) {
            $startDate = $this->getFirstShipmentDate($subscription);
        }

        // Ensure we start from future date
        $today = Carbon::now()->startOfDay();
        while ($startDate->lt($today)) {
            $startDate = $startDate->copy()->addMonths($frequencyMonths);
        }

        // 3. Generate dates for skipped shipments (starting from first unpaid)
        $skippedDates = collect();
        $candidate = $startDate->copy();

        for ($i = 0; $i < $iterations; $i++) {
            $schedule = ShipmentSchedule::getForMonth($candidate->year, $candidate->month);
            $shipmentDate = $schedule?->shipment_date ?? $candidate->copy()->day(20);
            $skippedDates->push($shipmentDate->copy()->startOfDay());
            $candidate = $candidate->copy()->addMonths($frequencyMonths);
        }

        // 4. Mark these dates as skipped (but preserve already paid shipments)
        foreach ($skippedDates as $date) {
            $schedule = ShipmentSchedule::getOrCreateForMonth($date->year, $date->month);

            // Check if this shipment already has a payment - if so, don't skip it
            $existingShipment = $subscription->shipments()
                ->where('shipment_schedule_id', $schedule->id)
                ->first();

            if ($existingShipment && $existingShipment->subscription_payment_id) {
                \Log::info('Preserving paid shipment during pause', [
                    'subscription_id' => $subscription->id,
                    'shipment_id' => $existingShipment->id,
                    'shipment_date' => $date->toDateString(),
                    'payment_id' => $existingShipment->subscription_payment_id,
                ]);

                continue; // Skip this one, it's already paid
            }

            $skippedShipment = $this->updateOrCreateForSchedule($subscription, $schedule, [
                'status' => 'skipped',
                'notes' => 'Paused by user: '.$reason,
            ]);

            // KROK 10: addon objednávky přeskočeného boxu odpojit k ruční revizi.
            $this->detachAddonOrders($skippedShipment, 'pause_skip');
        }

        // 5. Create pending shipment for date after pause
        $resumeSchedule = ShipmentSchedule::getOrCreateForMonth($candidate->year, $candidate->month);
        $resumeDate = $resumeSchedule->shipment_date;

        $this->updateOrCreateForSchedule($subscription, $resumeSchedule, [
            'status' => 'pending',
        ]);

        // 6. Update subscription status
        // Use day after last skipped shipment so resume doesn't collide with shipment date (20th -> 21st)
        $pausedUntilDate = $skippedDates->last()?->copy()->addDay();
        // Prodloužení už běžící pauzy (zákazník ji prodlužuje z účtu) rozesílky přičítá
        $alreadyPaused = $subscription->isPaused() && $subscription->pause_reason === $reason;
        $subscription->update([
            'status' => 'paused',
            'paused_iterations' => ($alreadyPaused ? (int) $subscription->paused_iterations : 0) + $iterations,
            'paused_until_date' => $pausedUntilDate?->endOfDay(),
            'pause_reason' => $reason,
        ]);

        // 7. Update coffee reservations for all skipped months (release reserved stock)
        $reservationService = app(StockReservationService::class);
        $updatedSchedules = collect();

        foreach ($skippedDates as $skippedDate) {
            $schedule = ShipmentSchedule::getForMonth($skippedDate->year, $skippedDate->month);
            if ($schedule && ! $updatedSchedules->contains($schedule->id)) {
                try {
                    $reservationService->updateReservationsForSchedule($schedule);
                    $updatedSchedules->push($schedule->id);
                } catch (\Exception $e) {
                    \Log::error('Failed to update reservations after pause', [
                        'subscription_id' => $subscription->id,
                        'schedule_id' => $schedule->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        \Log::info('Subscription paused', [
            'subscription_id' => $subscription->id,
            'iterations' => $iterations,
            'paid_shipments_preserved' => $paidPendingShipments->pluck('shipment_date')->map->toDateString(),
            'skipped_dates' => $skippedDates->map->toDateString(),
            'resume_date' => $resumeDate?->toDateString(),
            'reservations_updated_for_schedules' => $updatedSchedules->toArray(),
        ]);
    }

    /**
     * Pause subscription indefinitely (admin lock)
     *
     * Na rozdíl od pauseSubscription() se neplánuje N přeskočených rozesílek ani
     * navazující pending řádek - předplatné stojí, dokud ho admin ručně neobnoví.
     * paused_until_date proto zůstává NULL, čímž předplatné vypadne z billing cronu
     * i ze subscriptions:resume-paused.
     */
    public function pauseIndefinitely(Subscription $subscription, string $reason = Subscription::PAUSE_REASON_ADMIN_LOCK): void
    {
        if ($subscription->gift_purchase_id) {
            \Log::warning('Indefinite pause refused for gift subscription', ['subscription_id' => $subscription->id]);

            return;
        }

        // 1. Zaplacené zásilky zůstávají - zákazník za ně zaplatil a mají mu dojít
        // (stejný přístup jako pauseSubscription()).
        $paidPendingShipments = $subscription->shipments()
            ->where('status', 'pending')
            ->whereNotNull('subscription_payment_id')
            ->where('shipment_date', '>=', today())
            ->orderBy('shipment_date', 'asc')
            ->get();

        // 2. Všechny budoucí NEZAPLACENÉ zásilky zneplatnit
        $upcomingUnpaid = $subscription->shipments()
            ->where('status', 'pending')
            ->whereNull('subscription_payment_id')
            ->where('shipment_date', '>=', today())
            ->orderBy('shipment_date', 'asc')
            ->get();

        $affectedScheduleIds = collect();

        foreach ($upcomingUnpaid as $shipment) {
            $shipment->update([
                'status' => 'skipped',
                'notes' => 'Paused by admin: '.$reason,
            ]);

            $this->detachAddonOrders($shipment, 'pause_skip');

            if ($shipment->shipment_schedule_id) {
                $affectedScheduleIds->push($shipment->shipment_schedule_id);
            }
        }

        // 3. next_billing_date záměrně neměníme - kombinace status='paused' a
        // paused_until_date=NULL nespadne do žádné větve billing query, a nulování
        // data by rozbilo šablony, které ho formátují.
        $subscription->update([
            'status' => 'paused',
            'paused_iterations' => null,
            'paused_until_date' => null,
            'pause_reason' => $reason,
        ]);

        // 4. Uvolnit rezervace kávy za zneplatněné měsíce
        $reservationService = app(StockReservationService::class);
        $updatedSchedules = collect();

        foreach ($affectedScheduleIds->unique() as $scheduleId) {
            $schedule = ShipmentSchedule::find($scheduleId);

            if (! $schedule) {
                continue;
            }

            try {
                $reservationService->updateReservationsForSchedule($schedule);
                $updatedSchedules->push($schedule->id);
            } catch (\Exception $e) {
                \Log::error('Failed to update reservations after indefinite pause', [
                    'subscription_id' => $subscription->id,
                    'schedule_id' => $schedule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        \Log::info('Subscription paused indefinitely', [
            'subscription_id' => $subscription->id,
            'subscription_number' => $subscription->subscription_number,
            'reason' => $reason,
            'skipped_dates' => $upcomingUnpaid->pluck('shipment_date')->map->toDateString(),
            'paid_shipments_preserved' => $paidPendingShipments->pluck('shipment_date')->map->toDateString(),
            'reservations_updated_for_schedules' => $updatedSchedules->toArray(),
        ]);
    }

    /**
     * Resume subscription from pause
     * Handles early resume by cleaning up future skipped/pending records
     * and creating a new pending record for the nearest available shipment
     *
     * @param  bool  $byAdmin  Admin obnovení - jediná cesta, jak uvolnit pauzu od admina
     * @return array ['success' => bool, 'message' => string, 'next_shipment' => ?Carbon]
     */
    public function resumeSubscription(Subscription $subscription, bool $byAdmin = false): array
    {
        // 0. Pauzu vyvolanou adminem smí uvolnit zase jen admin. Default false drží
        // v bezpečí zákaznickou cestu i cron subscriptions:resume-paused.
        if ($subscription->isAdminLocked() && ! $byAdmin) {
            \Log::warning('Blocked customer attempt to resume admin-locked subscription', [
                'subscription_id' => $subscription->id,
                'subscription_number' => $subscription->subscription_number,
            ]);

            return [
                'success' => false,
                'message' => __('flash.subscription.resume_admin_locked'),
                'next_shipment' => null,
            ];
        }

        // 1. Měsíc, do kterého resume předplatné skutečně obnoví - kontrola skladu
        // i nový pending řádek níže míří na stejné datum
        $passedDates = [];
        $nextShipmentDate = $this->resolveResumeShipmentDate($subscription, $passedDates);

        if (! $nextShipmentDate) {
            return [
                'success' => false,
                'message' => __('flash.subscription.resume_no_date'),
                'next_shipment' => null,
            ];
        }

        // 2. Check if the next shipment is already paid - if so, skip availability check
        $existingPaidShipment = $subscription->shipments()
            ->whereDate('shipment_date', $nextShipmentDate->toDateString())
            ->where('status', 'pending')
            ->whereNotNull('subscription_payment_id')
            ->first();

        if ($existingPaidShipment) {
            \Log::info('Skipping availability check - shipment already paid', [
                'subscription_id' => $subscription->id,
                'shipment_id' => $existingPaidShipment->id,
                'shipment_date' => $nextShipmentDate->toDateString(),
            ]);
        } else {
            // 3. Check coffee availability for this shipment month (only for unpaid shipments)
            $schedule = ShipmentSchedule::getForMonth($nextShipmentDate->year, $nextShipmentDate->month);

            if ($schedule && $schedule->hasCoffeeSlotsConfigured()) {
                $config = is_string($subscription->configuration)
                    ? json_decode($subscription->configuration, true)
                    : $subscription->configuration;

                if ($config) {
                    $subscriptionType = $config['type'] ?? 'espresso';
                    $isDecaf = $config['isDecaf'] ?? false;

                    // Check the subscription's exact configuration - box size decides
                    // whether E3/F3 are needed, so a type-level check is not enough
                    $reservationService = app(\App\Services\StockReservationService::class);
                    $configAvailability = $reservationService->checkAvailability($config, $schedule);

                    if (! $configAvailability['available']) {
                        $typeName = match ($subscriptionType) {
                            'espresso' => __('subscriptions.coffee_types.espresso'),
                            'filter' => __('subscriptions.coffee_types.filter'),
                            'mix' => __('subscriptions.coffee_types.mix'),
                            default => $subscriptionType,
                        };

                        \Log::warning('Cannot resume subscription - coffees out of stock', [
                            'subscription_id' => $subscription->id,
                            'next_shipment' => $nextShipmentDate->toDateString(),
                            'type' => $subscriptionType,
                            'amount' => $config['amount'] ?? null,
                            'is_decaf' => $isDecaf,
                            'out_of_stock' => $configAvailability['out_of_stock'],
                            'missing_slots' => $configAvailability['missing_slots'],
                        ]);

                        return [
                            'success' => false,
                            'message' => __('flash.subscription.resume_out_of_stock', [
                                'month' => $nextShipmentDate->translatedFormat('F Y'),
                                'coffees' => $typeName.($isDecaf ? ' + decaf' : ''),
                            ]),
                            'next_shipment' => $nextShipmentDate,
                        ];
                    }
                }
            }
        }

        // Rozesílky mezi dneškem a obnovenou, jejichž billing date už prošel (obnovení
        // mezi billing date a dnem rozesílky). Úklid níže na ně nesahá a krok 5b je
        // zapíše jako skipped - bez řádku by je stránka rozesílky dopočítala z kadence
        // jako nezaplacený pending a box by odešel bez platby.
        $passedSchedules = collect($passedDates)
            ->map(fn (Carbon $date) => ShipmentSchedule::getOrCreateForMonth($date->year, $date->month))
            ->keyBy('id');
        $passedScheduleIds = $passedSchedules->keys()->all();
        $keepPassed = function ($query) use ($passedScheduleIds) {
            if ($passedScheduleIds) {
                $query->where(fn ($q) => $q->whereNull('shipment_schedule_id')
                    ->orWhereNotIn('shipment_schedule_id', $passedScheduleIds));
            }
        };

        // 4. Delete all future skipped shipments (those that haven't happened yet)
        $deletedSkipped = $subscription->shipments()
            ->where('status', 'skipped')
            ->where('shipment_date', '>=', today()->startOfDay())
            ->tap($keepPassed)
            ->delete();

        // 5. Delete all future pending shipments (created when pause was set up)
        // BUT preserve paid pending shipments
        $deletedPending = $subscription->shipments()
            ->where('status', 'pending')
            ->where('shipment_date', '>', now())
            ->whereNull('subscription_payment_id') // Don't delete paid shipments
            ->tap($keepPassed)
            ->delete();

        \Log::info('Cleaned up future shipments on resume', [
            'subscription_id' => $subscription->id,
            'deleted_skipped' => $deletedSkipped,
            'deleted_pending' => $deletedPending,
        ]);

        // 5b. Nezaplacené rozesílky s prošlým billing date zůstanou skipped
        foreach ($passedSchedules as $passedSchedule) {
            $existing = $subscription->shipments()
                ->where('shipment_schedule_id', $passedSchedule->id)
                ->first();

            // Zaplacený, už přeskočený nebo odeslaný řádek nech být
            if ($existing && ($existing->subscription_payment_id || $existing->status !== 'pending')) {
                continue;
            }

            $skippedShipment = $this->updateOrCreateForSchedule($subscription, $passedSchedule, [
                'status' => 'skipped',
                'notes' => 'Skipped on resume (billing date passed): '.($subscription->pause_reason ?? 'unknown'),
            ]);

            $this->detachAddonOrders($skippedShipment, 'pause_skip');

            \Log::info('Kept shipment skipped on resume - billing date already passed', [
                'subscription_id' => $subscription->id,
                'shipment_id' => $skippedShipment->id,
                'shipment_date' => $passedSchedule->shipment_date?->toDateString(),
            ]);
        }

        // 6. Clear pause-related fields
        $subscription->update([
            'status' => 'active',
            'paused_iterations' => null,
            'paused_until_date' => null,
            'pause_reason' => null,
        ]);

        // 7. Ensure pending shipment exists for the date resolved in step 1
        $schedule = ShipmentSchedule::getForMonth($nextShipmentDate->year, $nextShipmentDate->month);
        $billingDate = $schedule?->billing_date ?? $nextShipmentDate->copy()->day(15);

        // Ensure pending shipment exists for the correct date (idempotentní, klíč = schedule)
        $resumeSchedule = ShipmentSchedule::getOrCreateForMonth($nextShipmentDate->year, $nextShipmentDate->month);
        $existingForNewDate = $subscription->shipments()
            ->where('shipment_schedule_id', $resumeSchedule->id)
            ->first();

        $nextPending = null;
        if (! $existingForNewDate) {
            $nextPending = $this->getOrCreateForSchedule($subscription, $resumeSchedule, [
                'status' => 'pending',
            ]);

            \Log::info('Created pending shipment after resume', [
                'subscription_id' => $subscription->id,
                'shipment_date' => $nextShipmentDate->toDateString(),
            ]);
        } elseif ($existingForNewDate->status === 'pending') {
            $nextPending = $existingForNewDate;
        }

        // 8. Set next_billing_date
        $subscription->update([
            'next_billing_date' => $billingDate,
        ]);

        // 9. Update coffee reservations for this schedule (i pro měsíce zapsané v 5b)
        $reservationSchedules = $passedSchedules->values();
        if ($schedule) {
            $reservationSchedules->push($schedule);
        }

        foreach ($reservationSchedules->unique('id') as $reservationSchedule) {
            try {
                $reservationService = app(\App\Services\StockReservationService::class);
                $reservationService->updateReservationsForSchedule($reservationSchedule);
            } catch (\Exception $e) {
                \Log::error('Failed to update reservations after resume', [
                    'subscription_id' => $subscription->id,
                    'schedule_id' => $reservationSchedule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        \Log::info('Subscription resumed', [
            'subscription_id' => $subscription->id,
            'next_shipment' => $nextShipmentDate?->toDateString(),
            'next_billing_date' => $billingDate?->toDateString(),
        ]);

        return [
            'success' => true,
            'message' => __('flash.subscription.resumed'),
            'next_shipment' => $nextShipmentDate,
        ];
    }

    /**
     * Datum rozesílky, do které resumeSubscription() předplatné skutečně obnoví.
     *
     * Počítá se PŘED úklidem a nic nezapisuje, aby kontrola skladu mířila na stejný
     * měsíc jako nový pending řádek. Úklid smaže budoucí skipped a nezaplacené pending,
     * proto se tu berou jen zaplacené pending. Bez toho u pauzy od admina (vše skipped)
     * vycházel poslední odeslaný box + frekvence, tedy měsíc dávno po billing date,
     * a resume padal na vyprodané kávě z minulé rozesílky.
     *
     * Do $passedDates vrací rozesílky, které ještě nenastaly, ale přeskočily se kvůli
     * prošlému billing date - resume je nenaúčtuje, takže se nesmí odeslat.
     */
    protected function resolveResumeShipmentDate(Subscription $subscription, array &$passedDates = []): ?Carbon
    {
        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));
        $nextShipmentDate = $this->calculateNextShipmentDate($subscription, paidPendingOnly: true);

        if (! $nextShipmentDate) {
            // Jednorázový box, který už odešel, nemá kam obnovit
            if ($subscription->frequency_months == 0) {
                return null;
            }

            $nextShipmentDate = $this->getFirstShipmentDate($subscription);
        }

        // Skipped řádky přežijí úklid jen v minulosti
        $survivingSkipped = fn (Carbon $date) => $subscription->shipments()
            ->where('status', 'skipped')
            ->where('shipment_date', '<', today()->startOfDay())
            ->whereDate('shipment_date', $date->toDateString())
            ->exists();

        $schedule = ShipmentSchedule::getForMonth($nextShipmentDate->year, $nextShipmentDate->month);
        $billingDate = $schedule?->billing_date ?? $nextShipmentDate->copy()->day(15);

        // Skip forward until we find a month with a future billing date and no skipped shipment
        $skippedMonths = 0;
        while ($billingDate->lte(today()) || $survivingSkipped($nextShipmentDate)) {
            // Přeživší skipped jsou jen v minulosti, budoucí datum tu je tedy kvůli billing date
            if ($nextShipmentDate->gte(today()->startOfDay())) {
                $passedDates[] = $nextShipmentDate->copy();
            }

            $nextMonth = $nextShipmentDate->copy()->addMonths($frequencyMonths);
            $schedule = ShipmentSchedule::getForMonth($nextMonth->year, $nextMonth->month);
            $nextShipmentDate = $schedule?->shipment_date->copy()->startOfDay() ?? $nextMonth->copy()->day(20)->startOfDay();
            $billingDate = $schedule?->billing_date ?? $nextShipmentDate->copy()->day(15);

            $skippedMonths++;
            // Pojistka proti zacyklení hlídá datum, ne počet kroků - dlouho stojící
            // předplatné startuje od posledního boxu i víc než rok zpátky
            if ($nextShipmentDate->gt(today()->addYear())) {
                \Log::error('Resume skip loop went more than a year ahead, breaking', [
                    'subscription_id' => $subscription->id,
                ]);
                break;
            }
        }

        if ($skippedMonths > 0) {
            \Log::info('Skipped months after resume to find future billing date', [
                'subscription_id' => $subscription->id,
                'skipped_months' => $skippedMonths,
                'new_shipment_date' => $nextShipmentDate->toDateString(),
                'new_billing_date' => $billingDate->toDateString(),
            ]);
        }

        return $nextShipmentDate;
    }

    /**
     * Rozesílka vynechaná kvůli neplacení, kterou zákazník ještě může doplatit
     * (výzva k platbě z adminu). Uživatelské pauzy se záměrně nepočítají - poznámku
     * s payment_failure_skip píše pauseSubscription i krok 5b v resume.
     */
    public function skippedShipmentAwaitingPayment(Subscription $subscription): ?SubscriptionShipment
    {
        if ($subscription->status === 'cancelled' || $subscription->gift_purchase_id) {
            return null;
        }

        return $subscription->shipments()
            ->where('status', 'skipped')
            ->whereNull('subscription_payment_id')
            ->where('notes', 'like', '%'.Subscription::PAUSE_REASON_PAYMENT_FAILURE.'%')
            ->reorder('shipment_date', 'desc')
            ->first();
    }

    /**
     * Náhled zrušení – jediný zdroj pravdy o tom, co zrušení udělá. Použije se pro
     * informativní modal na dashboardu i pro samotné cancelSubscription().
     */
    public function getCancellationPreview(Subscription $subscription): CancellationPreview
    {
        // Zaplacené pending zásilky (payment.status='paid') = budou ještě doručeny.
        // reorder() zruší default desc řazení z relace shipments(), ať ->last() = nejzazší box.
        $paidShipments = $subscription->shipments()
            ->where('status', 'pending')
            ->whereHas('payment', fn ($q) => $q->where('status', 'paid'))
            ->reorder('shipment_date', 'asc')
            ->get();

        // Nezaplacené pending = zruší se.
        $unpaid = $subscription->shipments()
            ->where('status', 'pending')
            ->whereDoesntHave('payment', fn ($q) => $q->where('status', 'paid'))
            ->get();

        // Addon objednávky navázané na rušené (nezaplacené) boxy = odpojí se.
        $addonToDetach = 0;
        foreach ($unpaid as $ship) {
            $addonToDetach += $ship->addonOrders()
                ->whereNotIn('status', ['shipped', 'delivered', 'cancelled'])
                ->count();
        }

        $lastPaidDate = $paidShipments->last()?->shipment_date;

        return new CancellationPreview(
            paidShipments: $paidShipments,
            lastPaidDate: $lastPaidDate,
            paidCount: $paidShipments->count(),
            unpaidToCancelCount: $unpaid->count(),
            addonToDetachCount: $addonToDetach,
            endsImmediately: $paidShipments->isEmpty(),
        );
    }

    /**
     * Cancel subscription – ke konci zaplaceného období. Konzumuje getCancellationPreview(),
     * takže se nemůže rozejít s tím, co bylo uživateli ukázáno v modalu.
     *
     * $reason a $note uvádí zákazník v okně zrušení (Subscription::CUSTOMER_CANCEL_REASONS).
     * Bez nich zůstane cancellation_reason, jak je - admin a cancel-cleanly si ho řeší sami.
     */
    public function cancelSubscription(Subscription $subscription, ?string $reason = null, ?string $note = null): void
    {
        $preview = $this->getCancellationPreview($subscription);

        // Nezaplacené pending zásilky → cancelled (a odpojit jejich addon objednávky).
        $unpaid = $subscription->shipments()
            ->where('status', 'pending')
            ->whereDoesntHave('payment', fn ($q) => $q->where('status', 'paid'))
            ->get();

        $this->cancelPendingShipments($subscription, $unpaid, 'subscription_cancelled', 'Subscription cancelled');

        // ends_at = poslední zaplacená zásilka (doběhne do konce období), jinak teď.
        $endsAt = $preview->lastPaidDate ?? now();

        $subscription->update([
            'status' => 'cancelled',
            'ends_at' => $endsAt,
        ] + ($reason !== null ? [
            'cancellation_reason' => $reason,
            'cancellation_note' => $note,
        ] : []));

        \Log::info('Subscription cancelled', [
            'subscription_id' => $subscription->id,
            'reason' => $reason,
            'ends_at' => $endsAt->toDateString(),
            'last_paid_shipment' => $preview->lastPaidDate?->toDateString(),
            'ends_immediately' => $preview->endsImmediately,
        ]);
    }

    /**
     * Okamžité zrušení (admin) bez ohledu na zaplacené období. Ruší VŠECHNY pending boxy
     * včetně zaplacených - vrácení peněz řeší admin ručně. Jinak by zaplacený box zůstal
     * v rozesílce a odešel.
     */
    public function cancelSubscriptionImmediately(Subscription $subscription, ?string $reason = null): void
    {
        $pending = $subscription->shipments()
            ->where('status', 'pending')
            ->get();

        $this->cancelPendingShipments($subscription, $pending, 'subscription_cancelled_immediately', 'Subscription cancelled immediately');

        $subscription->update([
            'status' => 'cancelled',
            'ends_at' => now(),
        ] + ($reason !== null ? [
            'cancellation_reason' => $reason,
            'cancellation_note' => null,
        ] : []));

        \Log::info('Subscription cancelled immediately', [
            'subscription_id' => $subscription->id,
            'cancelled_shipment_ids' => $pending->pluck('id')->all(),
        ]);
    }

    /**
     * KROK 10: Zruší dané pending zásilky a addon objednávky rušených boxů odpojí k ruční revizi.
     */
    protected function cancelPendingShipments(Subscription $subscription, Collection $shipments, string $reason, string $note): void
    {
        foreach ($shipments as $ship) {
            $this->detachAddonOrders($ship, $reason);
        }

        $subscription->shipments()
            ->whereIn('id', $shipments->pluck('id'))
            ->update(['status' => 'cancelled', 'notes' => $note]);
    }

    /**
     * Link a payment to its corresponding shipment (or create one)
     * Called after successful payment to ensure shipment record exists and is linked
     */
    public function linkPaymentToShipment(SubscriptionPayment $payment, Subscription $subscription): ?SubscriptionShipment
    {
        // Get expected shipment date for this payment
        $shipmentDate = $payment->expected_shipment_date;

        if (! $shipmentDate) {
            \Log::warning('Cannot link payment to shipment - no expected shipment date', [
                'payment_id' => $payment->id,
                'subscription_id' => $subscription->id,
            ]);

            return null;
        }

        // Jediný idempotentní creator, klíčovaný na měsíc (schedule). Unique index
        // zaručí, že se trefíme do existujícího řádku místo vytvoření duplicitního.
        $schedule = ShipmentSchedule::getOrCreateForMonth($shipmentDate->year, $shipmentDate->month);
        $shipment = $this->getOrCreateForSchedule($subscription, $schedule, [
            'subscription_payment_id' => $payment->id,
            'notes' => 'Created after payment',
        ]);

        // Navázat platbu, pokud řádek existoval bez ní. Zaplacený box "oživí"
        // případný přeskočený/zrušený měsíc.
        if (! $shipment->subscription_payment_id) {
            $updates = ['subscription_payment_id' => $payment->id];
            if (in_array($shipment->status, ['skipped', 'cancelled'], true)) {
                $updates['status'] = 'pending';
            }
            $shipment->update($updates);

            \Log::info('Linked existing shipment to payment', [
                'shipment_id' => $shipment->id,
                'payment_id' => $payment->id,
                'shipment_date' => optional($shipment->shipment_date)->toDateString(),
                'reactivated' => isset($updates['status']),
            ]);
        }

        return $shipment;
    }

    /**
     * KROK 6: Explicitní navázání platby na KONKRÉTNÍ řádek zásilky (bez odvozování
     * z period_end / expected_shipment_date). Volá se z billing cronu, který zásilku
     * vybral jako due. Zaplacený box "oživí" případný přeskočený/zrušený měsíc.
     */
    public function linkPaymentToShipmentRow(SubscriptionPayment $payment, SubscriptionShipment $shipment): SubscriptionShipment
    {
        if ($shipment->subscription_payment_id === $payment->id) {
            return $shipment;
        }

        $updates = ['subscription_payment_id' => $payment->id];
        if (in_array($shipment->status, ['skipped', 'cancelled'], true)) {
            $updates['status'] = 'pending';
        }

        $shipment->update($updates);

        \Log::info('Linked payment to explicit shipment row', [
            'shipment_id' => $shipment->id,
            'payment_id' => $payment->id,
            'reactivated' => isset($updates['status']),
        ]);

        return $shipment;
    }

    /**
     * Propíše aktuální výdejní místo předplatného do dosud neodeslaných zásilek.
     *
     * Řádek zásilky dostane snapshot dopravce při svém vzniku (getPackageDimensions). Když zákazník
     * potom změní výdejní místo, zůstal by na řádku starý dopravce a ledger by tvrdil něco jiného,
     * než co se reálně pošle do Packety. Odeslaných/doručených zásilek se to netýká – tam je
     * zmrazený dopravce záznam o tom, kam balík skutečně jel.
     *
     * @return int Počet aktualizovaných řádků
     */
    public function syncPickupPointToPendingShipments(Subscription $subscription): int
    {
        $updated = $subscription->shipments()
            ->where('status', 'pending')
            ->update([
                'carrier_id' => $subscription->carrier_id,
                'carrier_pickup_point' => $subscription->carrier_pickup_point,
            ]);

        if ($updated > 0) {
            \Log::info('Pickup point synced to pending shipments', [
                'subscription_id' => $subscription->id,
                'shipments_updated' => $updated,
                'carrier_id' => $subscription->carrier_id,
                'carrier_pickup_point' => $subscription->carrier_pickup_point,
            ]);
        }

        return $updated;
    }

    /*
    |--------------------------------------------------------------------------
    | Změna konfigurace předplatného (velikost, druh, frekvence)
    |--------------------------------------------------------------------------
    |
    | Ledger nemá snapshot konfigurace - rozesílka, sklad i faktura čtou předplatné živě.
    | Tyhle metody proto odpovídají na dvě otázky: smí se živá konfigurace změnit teď
    | (lockedShipment, isBillingInFlight) a kam se má při změně frekvence přesunout
    | další nezaplacený box (replanNextUnpaidShipment). Rozhoduje a zapisuje
    | SubscriptionConfigurationService.
    |
    | Pozor: relace shipments() má v sobě orderBy(shipment_date desc), takže další
    | orderBy(..., 'asc') se jen připojí za něj. Tady se proto všude řadí přes reorder().
    */

    /**
     * Zamčený box = box, který musí odejít ve STÁVAJÍCÍ konfiguraci.
     *
     * Je to buď zaplacený pending řádek (zákazník ho koupil v původní podobě), nebo
     * řádek odeslaný dnes / s dnešním či budoucím dnem rozesílky - "sent" znamená jen
     * vytvořený štítek a stránka rozesílky ho dál ukazuje (i v tisku a CSV) s živou
     * konfigurací předplatného.
     *
     * Zaplacený pending řádek zamyká nejdéle PAID_SHIPMENT_LOCK_GRACE_DAYS po datu své
     * rozesílky. Box, který se předal osobně a nikdo ho neoznačil jako odeslaný, by jinak
     * změnu držel napořád (na produkci takové řádky jsou) - takhle se změna použije
     * s rezervou před dalším billing date a další box se strhne už v nové ceně.
     */
    public function lockedShipment(Subscription $subscription): ?SubscriptionShipment
    {
        return $subscription->shipments()
            ->reorder('shipment_date', 'asc')
            ->where(function ($q) {
                $q->where(function ($paid) {
                    $paid->where('status', 'pending')
                        ->whereNotNull('subscription_payment_id')
                        ->whereDate('shipment_date', '>=', today()->subDays(self::PAID_SHIPMENT_LOCK_GRACE_DAYS));
                })->orWhere(function ($sent) {
                    $sent->where('status', 'sent')
                        ->where(function ($day) {
                            $day->whereDate('shipment_date', '>=', today())
                                ->orWhere('sent_at', '>=', today()->startOfDay());
                        });
                });
            })
            ->first();
    }

    /**
     * Nejbližší nezaplacený pending řádek - stejný predikát, jakým si ho hledá billing cron.
     */
    public function nextUnpaidShipment(Subscription $subscription): ?SubscriptionShipment
    {
        return $subscription->shipments()
            ->reorder('shipment_date', 'asc')
            ->where('status', 'pending')
            ->whereNull('subscription_payment_id')
            ->whereDate('shipment_date', '>=', today())
            ->first();
    }

    /**
     * Je právě splatná platba za další box?
     *
     * Zrcadlí bránu v subscriptions:charge-payments (next_billing_date <= dnes a billing
     * date nezaplaceného řádku už nastal). V tom okně cron buď za chvíli strhne, nebo už
     * má předplatné načtené v paměti - změna ceny by se s platbou minula a retry by pod
     * stejným Stripe idempotency klíčem poslal jinou částku.
     */
    public function isBillingInFlight(Subscription $subscription): bool
    {
        if (! $subscription->next_billing_date || $subscription->next_billing_date->gt(today())) {
            return false;
        }

        $nextUnpaid = $this->nextUnpaidShipment($subscription);

        if (! $nextUnpaid) {
            return true;
        }

        $schedule = ShipmentSchedule::getForMonth($nextUnpaid->shipment_date->year, $nextUnpaid->shipment_date->month);
        $billingDate = $schedule?->billing_date ?? $nextUnpaid->shipment_date->copy()->day(15);

        return today()->gte($billingDate);
    }

    /**
     * Má box, který by změna frekvence přesunula, přibalenou doplňkovou objednávku?
     */
    public function nextUnpaidShipmentHasAddons(Subscription $subscription): bool
    {
        $nextUnpaid = $this->nextUnpaidShipment($subscription);

        return $nextUnpaid !== null
            && $nextUnpaid->addonOrders()
                ->whereNotIn('status', ['shipped', 'delivered', 'cancelled'])
                ->exists();
    }

    /**
     * Datum boxu, na které by další nezaplacený box připadl při dané frekvenci.
     * Nic nezapisuje - slouží náhledu ve formuláři. Null = není od čeho počítat
     * (žádný odeslaný ani zaplacený box), datum se pak nemění.
     */
    public function previewReplannedShipmentDate(Subscription $subscription, int $frequencyMonths): ?Carbon
    {
        return $this->resolveReplanTarget($subscription, $frequencyMonths)['shipment_date'] ?? null;
    }

    /**
     * Billing date rozesílky z previewReplannedShipmentDate().
     */
    public function previewReplannedBillingDate(Subscription $subscription, int $frequencyMonths): ?Carbon
    {
        return $this->resolveReplanTarget($subscription, $frequencyMonths)['billing_date'] ?? null;
    }

    /**
     * Přesune další nezaplacený box podle AKTUÁLNÍ frequency_months předplatného:
     * poslední zaplacený/odeslaný box + frekvence, nejdřív ale rozesílka, jejíž billing
     * date je ještě v budoucnu.
     *
     * Volá se uvnitř transakce ze SubscriptionConfigurationService, až když je nová
     * frekvence na modelu. next_billing_date nenastavuje - to dělá volající z vráceného
     * billing_date (obě hodnoty musí sedět, jinak catch-up smyčka v
     * StripeService::chargeSubscriptionPayment posune celý cyklus).
     *
     * Starý nezaplacený řádek se MAŽE, nepřepíná se na cancelled/skipped: klíč řádku je
     * (subscription, schedule) přes všechny statusy a getOrCreateForSchedule by takový
     * náhrobek vracel jako platnou zásilku, takže by měsíc zůstal navždy zablokovaný.
     *
     * @return array{old_date: ?Carbon, new_date: Carbon, billing_date: Carbon, shipment: SubscriptionShipment, moved: bool}|null
     *                                                                                                                             Null = není kotva, nic se nepřesouvá.
     *
     * @throws \RuntimeException když v cílovém měsíci leží zaplacený nebo odeslaný řádek
     */
    public function replanNextUnpaidShipment(Subscription $subscription, string $reason = 'frequency_change'): ?array
    {
        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));
        $target = $this->resolveReplanTarget($subscription, $frequencyMonths);

        if (! $target) {
            return null;
        }

        $targetSchedule = ShipmentSchedule::getOrCreateForMonth($target['year'], $target['month']);
        $oldDate = $this->nextUnpaidShipment($subscription)?->shipment_date?->copy();

        // 1. Budoucí nezaplacené pending řádky mimo cílový měsíc pryč
        $obsolete = $subscription->shipments()
            ->reorder('shipment_date', 'asc')
            ->where('status', 'pending')
            ->whereNull('subscription_payment_id')
            ->whereDate('shipment_date', '>=', today())
            ->where(fn ($q) => $q->whereNull('shipment_schedule_id')
                ->orWhere('shipment_schedule_id', '!=', $targetSchedule->id))
            ->get();

        foreach ($obsolete as $shipment) {
            // Bez odpojení by FK nullOnDelete addon osiřel bez poznámky pro admina
            $this->detachAddonOrders($shipment, $reason);
            $shipment->delete();
        }

        // 2. Cílový řádek: oživit nezaplacený skipped/cancelled, jinak založit
        $existing = $subscription->shipments()
            ->where('shipment_schedule_id', $targetSchedule->id)
            ->first();

        if ($existing && ($existing->subscription_payment_id || in_array($existing->status, ['sent', 'delivered'], true))) {
            throw new \RuntimeException(
                "Replan target schedule {$targetSchedule->id} already holds a paid or sent shipment #{$existing->id}"
            );
        }

        $shipment = $this->updateOrCreateForSchedule($subscription, $targetSchedule, [
            'status' => 'pending',
        ]);

        \Log::info('Next unpaid shipment replanned', [
            'subscription_id' => $subscription->id,
            'reason' => $reason,
            'frequency_months' => $frequencyMonths,
            'old_date' => $oldDate?->toDateString(),
            'new_date' => $shipment->shipment_date?->toDateString(),
            'removed_shipments' => $obsolete->pluck('id')->all(),
        ]);

        return [
            'old_date' => $oldDate,
            'new_date' => $shipment->shipment_date->copy(),
            'billing_date' => $targetSchedule->billing_date->copy(),
            'shipment' => $shipment,
            'moved' => ! $oldDate || ! $oldDate->isSameDay($shipment->shipment_date),
        ];
    }

    /**
     * Po změně velikosti boxu srovná váhu a rozměry balíku na nezaplacených pending řádcích
     * (snapshot z doby vzniku řádku, který sendToPacketa posílá do Packety).
     *
     * @return int Počet aktualizovaných řádků
     */
    public function syncPackageDimensionsToUnpaidShipments(Subscription $subscription): int
    {
        $dimensions = collect($this->getPackageDimensions($subscription))
            ->only(['package_weight', 'package_length', 'package_width', 'package_height'])
            ->all();

        return $subscription->shipments()
            ->where('status', 'pending')
            ->whereNull('subscription_payment_id')
            ->update($dimensions);
    }

    /**
     * Cílová rozesílka pro přeplánování, bez zápisu (rozvrh, který ještě neexistuje,
     * se jen dopočítá na 15./20.).
     *
     * Kotva = poslední box, který už odešel nebo je zaplacený. Od ní se přičte frekvence
     * a pak se po JEDNOM měsíci přeskakují rozesílky s billing date dnes nebo v minulosti
     * (stejný predikát jako resolveResumeShipmentDate). Po měsíci, ne po frekvenci: při
     * zrychlení má box přijít do nejbližší otevřené rozesílky, ne o celý cyklus později.
     *
     * @return array{year: int, month: int, shipment_date: Carbon, billing_date: Carbon}|null
     */
    protected function resolveReplanTarget(Subscription $subscription, int $frequencyMonths): ?array
    {
        $anchor = $subscription->shipments()
            ->reorder()
            ->where(function ($q) {
                $q->whereIn('status', ['sent', 'delivered'])
                    ->orWhere(fn ($paid) => $paid->where('status', 'pending')
                        ->whereNotNull('subscription_payment_id'));
            })
            ->max('shipment_date');

        if (! $anchor) {
            return null;
        }

        $month = Carbon::parse($anchor)->startOfMonth()->addMonthsNoOverflow(max(1, $frequencyMonths));

        for ($i = 0; $i < 24; $i++) {
            $schedule = ShipmentSchedule::getForMonth($month->year, $month->month);
            $billingDate = $schedule?->billing_date?->copy() ?? $month->copy()->day(15);
            $shipmentDate = $schedule?->shipment_date?->copy() ?? $month->copy()->day(20);

            if ($billingDate->gt(today())) {
                return [
                    'year' => $month->year,
                    'month' => $month->month,
                    'shipment_date' => $shipmentDate->startOfDay(),
                    'billing_date' => $billingDate->startOfDay(),
                ];
            }

            $month->addMonthNoOverflow();
        }

        \Log::error('Replan target not found within 24 months', [
            'subscription_id' => $subscription->id,
            'anchor' => (string) $anchor,
            'frequency_months' => $frequencyMonths,
        ]);

        return null;
    }

    /**
     * Mark shipment as shipped (called from admin when sending to Packeta or manually)
     */
    public function markAsShipped(
        SubscriptionShipment $shipment,
        ?string $packetId = null,
        ?string $trackingUrl = null
    ): void {
        $updateData = [
            'status' => 'sent',
            'sent_at' => now(),
            // KROK 8: zmrazit skutečně použitého dopravce/výdejní místo z AKTUÁLNÍ
            // konfigurace předplatného v čase odeslání (ne ze zastaralé cache na řádku).
            'carrier_id' => $shipment->subscription->carrier_id,
            'carrier_pickup_point' => $shipment->subscription->carrier_pickup_point,
        ];

        if ($packetId !== null) {
            $updateData['packeta_packet_id'] = $packetId;
        }
        if ($trackingUrl !== null) {
            $updateData['packeta_tracking_url'] = $trackingUrl;
        }

        $shipment->update($updateData);

        // KROK 9: last_shipment_date se už neukládá – odvozuje se z ledgeru
        // (accessor Subscription::last_shipment_date = MAX sent/delivered).

        // For one-time boxes, mark as completed
        if ($shipment->subscription->frequency_months == 0) {
            $shipment->subscription->update(['status' => 'completed']);
        } else {
            // For recurring subscriptions, ensure next pending shipment exists
            $subscription = $shipment->subscription->fresh();
            $next = $this->ensurePendingShipmentExists($subscription);

            // Dárkové předplatné po posledním boxu končí (nic se neobnoví ani nestrhne)
            if ($subscription->gift_purchase_id && ! $next
                && ! $subscription->shipments()->where('status', 'pending')->exists()) {
                $subscription->update([
                    'status' => 'completed',
                    'ends_at' => $shipment->shipment_date,
                ]);

                \Log::info('Gift subscription completed after last box', [
                    'subscription_id' => $subscription->id,
                    'gift_purchase_id' => $subscription->gift_purchase_id,
                ]);
            }
        }

        \Log::info('Shipment marked as sent', [
            'shipment_id' => $shipment->id,
            'subscription_id' => $shipment->subscription_id,
            'packeta_packet_id' => $packetId,
        ]);
    }

    /**
     * KROK 10: Odpojí addon objednávky navázané na zásilku a podrží je k RUČNÍMU řešení
     * (dle rozhodnutí – žádné auto-přepojení). Volá se, když se box přeskočí/zruší, aby
     * addon nezůstal tiše navázaný na měsíc, který se neodešle.
     */
    public function detachAddonOrders(SubscriptionShipment $shipment, string $reason): int
    {
        $orders = $shipment->addonOrders()
            ->whereNotIn('status', ['shipped', 'delivered', 'cancelled'])
            ->get();

        foreach ($orders as $order) {
            $order->update([
                'subscription_shipment_id' => null,
                'admin_notes' => trim(($order->admin_notes ? $order->admin_notes."\n" : '')
                    .'['.now()->toDateString().'] Addon odpojen od zásilky #'.$shipment->id.' ('.$reason.') – k ruční revizi.'),
            ]);

            \Log::warning('Addon order detached from shipment for manual handling', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'shipment_id' => $shipment->id,
                'reason' => $reason,
            ]);
        }

        return $orders->count();
    }

    /**
     * KROK 8: Jediný zápis stavu "doručeno". Nastaví status/delivered_at (a doplní sent_at,
     * pokud chybí). Observer na základě změny delivered_at odešle e-mail o doručení boxu.
     */
    public function markAsDelivered(SubscriptionShipment $shipment, ?Carbon $deliveredAt = null): void
    {
        $when = $deliveredAt ?? now();

        $shipment->update([
            'status' => 'delivered',
            'delivered_at' => $when,
            'sent_at' => $shipment->sent_at ?? $when,
        ]);

        \Log::info('Shipment marked as delivered', [
            'shipment_id' => $shipment->id,
            'subscription_id' => $shipment->subscription_id,
        ]);
    }

    /**
     * Get subscriptions that should ship on a specific date
     * Used by admin shipments page and cron jobs
     */
    public function getSubscriptionsForShipmentDate(Carbon $date): Collection
    {
        return SubscriptionShipment::with(['subscription.user', 'subscription.plan', 'payment'])
            ->whereDate('shipment_date', $date->toDateString())
            ->where('status', 'pending')
            // Never ship an unpaid subscription (no successful payment yet)
            ->whereHas('subscription', fn ($q) => $q->where('status', '!=', 'unpaid'))
            ->get()
            ->map(fn ($shipment) => $shipment->subscription)
            ->filter() // Remove nulls
            ->unique('id');
    }

    /**
     * KROK 5: Jediný idempotentní creator zásilek, klíčovaný na (subscription, schedule).
     *
     * Díky unique(subscription_id, shipment_schedule_id) nemůže vzniknout duplicita:
     * pro daný měsíc téhož předplatného existuje vždy nejvýš jeden řádek. shipment_date
     * je denormalizovaná kopie z rozvrhu (nikdy match-klíč). $createAttributes se použijí
     * jen při vytvoření nového řádku; existující se vrací beze změny.
     */
    public function getOrCreateForSchedule(Subscription $subscription, ShipmentSchedule $schedule, array $createAttributes = []): SubscriptionShipment
    {
        try {
            return $subscription->shipments()->firstOrCreate(
                ['shipment_schedule_id' => $schedule->id],
                array_merge([
                    'shipment_date' => $schedule->shipment_date->copy()->startOfDay(),
                    'status' => 'pending',
                    ...$this->getPackageDimensions($subscription),
                ], $createAttributes)
            );
        } catch (QueryException $e) {
            // Souběh: řádek vznikl mezi SELECT a INSERT (chytí unique index) – dohledej ho.
            $existing = $subscription->shipments()
                ->where('shipment_schedule_id', $schedule->id)
                ->first();

            if ($existing) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * KROK 5: get-or-create klíčovaný na schedule + aktualizace existujícího řádku danými
     * hodnotami (např. status 'skipped'/'pending' při pauze/resume).
     */
    public function updateOrCreateForSchedule(Subscription $subscription, ShipmentSchedule $schedule, array $values = []): SubscriptionShipment
    {
        $shipment = $this->getOrCreateForSchedule($subscription, $schedule, $values);

        // Při vytvoření už jsou $values aplikované přes firstOrCreate; na existující je doplň.
        if (! $shipment->wasRecentlyCreated && ! empty($values)) {
            $shipment->fill($values);
            if ($shipment->isDirty()) {
                $shipment->save();
            }
        }

        return $shipment;
    }

    /**
     * KROK 5: convenience – vyřeší schedule z měsíce data a deleguje na getOrCreateForSchedule.
     * Datum řádku se vždy srovná na schedule.shipment_date.
     */
    public function getOrCreateForDate(Subscription $subscription, Carbon $date, array $createAttributes = []): SubscriptionShipment
    {
        $schedule = ShipmentSchedule::getOrCreateForMonth($date->year, $date->month);

        return $this->getOrCreateForSchedule($subscription, $schedule, $createAttributes);
    }

    /**
     * Get or create shipment record for a subscription and date
     * Used when preparing shipments in admin
     */
    public function getOrCreateShipment(Subscription $subscription, Carbon $shipmentDate): SubscriptionShipment
    {
        $schedule = ShipmentSchedule::getOrCreateForMonth($shipmentDate->year, $shipmentDate->month);
        $shipment = $this->getOrCreateForSchedule($subscription, $schedule);

        // Admin příprava umí vazbu jen DOPLNIT, nikdy ne zrušit. Tahle metoda běží i při
        // hromadném odesílání do Zásilkovny (sendToPacketa) a při ručním označení jako
        // odeslané, takže dřívější bezpodmínečný přepis odpojil fakturu od každého
        // odeslaného boxu. Odpojování patří výhradně subscriptions:dedupe-payment-links.
        $payment = $this->findPaymentForShipment($subscription, $schedule->shipment_date);

        if (! $shipment->subscription_payment_id && $payment) {
            \Log::info('Updated shipment payment link', [
                'shipment_id' => $shipment->id,
                'old_payment_id' => null,
                'new_payment_id' => $payment->id,
            ]);
            $shipment->update(['subscription_payment_id' => $payment->id]);
        } elseif ($payment && $shipment->subscription_payment_id !== $payment->id) {
            // Neshodu jen ohlásíme - existující vazba je závazná a přepis by byl ztráta dat.
            \Log::warning('Shipment payment link differs from derived payment; keeping existing link', [
                'shipment_id' => $shipment->id,
                'linked_payment_id' => $shipment->subscription_payment_id,
                'derived_payment_id' => $payment->id,
            ]);
        }

        return $shipment;
    }

    /**
     * Calculate upcoming shipment dates for a subscription
     */
    protected function calculateUpcomingShipmentDates(Subscription $subscription, int $count): Collection
    {
        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));
        $dates = collect();

        // Start from next unpaid shipment
        $candidate = $this->calculateNextShipmentDate($subscription);

        if (! $candidate) {
            $candidate = $this->getFirstShipmentDate($subscription);
        }

        // Ensure we start from future date
        $today = Carbon::now()->startOfDay();
        while ($candidate->lt($today)) {
            $candidate = $candidate->copy()->addMonths($frequencyMonths);
        }

        // Collect N dates
        $guard = 0;
        while ($dates->count() < $count && $guard < 24) {
            $schedule = ShipmentSchedule::getForMonth($candidate->year, $candidate->month);
            $shipmentDate = $schedule?->shipment_date ?? $candidate->copy()->day(20);

            $dates->push($shipmentDate->copy()->startOfDay());
            $candidate = $candidate->copy()->addMonths($frequencyMonths);
            $guard++;
        }

        return $dates;
    }

    /**
     * Find payment that covers a specific shipment date.
     *
     * Platba patří k boxu podle MĚSÍCE svého period_end: period_end je billing date daného
     * cyklu (15.), zatímco box odchází 20. téhož měsíce. Původní test na rozsah period
     * (period_end > shipment_date) proto u opakované platby nemohl nikdy vyjít a vracel null -
     * přežily jen první platby přes fallback níže. Stejné pravidlo (měsíc z period_end)
     * používá i zápis, viz SubscriptionPayment::getExpectedShipmentDateAttribute().
     */
    protected function findPaymentForShipment(Subscription $subscription, Carbon $shipmentDate): ?SubscriptionPayment
    {
        $payment = $subscription->payments()
            ->where('status', 'paid')
            ->whereYear('period_end', $shipmentDate->year)
            ->whereMonth('period_end', $shipmentDate->month)
            ->orderBy('paid_at', 'desc')
            ->first();

        if ($payment) {
            return $payment;
        }

        // Fallback pro historickou konvenci: starší platby psaly period jako [tento billing,
        // příští billing), takže datum boxu leží UVNITŘ období. Nové platby se sem nedostanou,
        // ty už zachytilo pravidlo podle měsíce výše.
        $legacy = $subscription->payments()
            ->where('status', 'paid')
            ->whereDate('period_start', '<=', $shipmentDate->toDateString())
            ->whereDate('period_end', '>', $shipmentDate->toDateString())
            ->orderBy('paid_at', 'desc')
            ->first();

        if ($legacy) {
            return $legacy;
        }

        // Fallback pro první zásilku: platba z checkoutu nemusí mít period_end ve stejném
        // měsíci a legacy řádky ho nemají vůbec. Až sem, ne dřív - dřív by fallback přebil
        // korektní shodu podle měsíce.
        // Jen platba, která ještě nekryje žádný box: dokud první box nového předplatného
        // neodejde, platí podmínka i pro další měsíc a checkoutová platba by se navázala
        // podruhé - box by se tvářil zaplacený a billing cron by ho nevzal jako due.
        if (! $subscription->last_shipment_date && ! $subscription->shipments()->where('status', 'sent')->exists()) {
            return $subscription->payments()
                ->where('status', 'paid')
                ->whereDoesntHave('shipment')
                ->orderBy('paid_at', 'asc')
                ->first();
        }

        return null;
    }

    /**
     * Check if a subscription should ship on a specific date
     * Used for coffee reservation calculations
     *
     * Includes:
     * - Subscriptions with existing pending shipment for this date
     * - Active/complimentary subscriptions matching cadence for this date
     * - Paused subscriptions whose pause ends ON or BEFORE the billing_date
     * - Cancelled subscriptions with paid coverage for this date
     */
    public function shouldShipOn(Subscription $subscription, Carbon $date): bool
    {
        // 1. Check for existing shipment record (pending or skipped)
        $shipment = $subscription->shipments()
            ->whereDate('shipment_date', $date->toDateString())
            ->whereIn('status', ['pending', 'skipped'])
            ->first();

        if ($shipment) {
            // If skipped, don't ship. If pending, ship.
            if ($shipment->status !== 'pending') {
                return false;
            }

            // Zrušené předplatné odešle jen zaplacený box (doběhnutí období). Neplacený
            // pending řádek nesmí přebít status, jinak zůstane v rozesílce i v rezervaci kávy.
            if ($subscription->status === 'cancelled') {
                return optional($shipment->payment)->status === 'paid';
            }

            return true;
        }

        // Dárkové předplatné: jen měsíce, na které ještě dárek zbývá (bez kadence).
        // Jinak by rezervace kávy počítaly i měsíce před startem dárku a po posledním boxu.
        if ($subscription->gift_purchase_id) {
            return $this->giftWouldShipOn($subscription, $date);
        }

        // 2. For paused subscriptions: check if pause ends before/on billing_date
        // If so, the subscription WILL be active when billing occurs
        if ($subscription->status === 'paused' && $subscription->paused_until_date) {
            $billingDate = ShipmentSchedule::getBillingDateForMonth($date->year, $date->month);

            // paused_until_date <= billing_date → subscription will be active for this shipment
            if ($subscription->paused_until_date->lte($billingDate)) {
                return $this->wouldShipOnDateIfActive($subscription, $date);
            }

            return false;
        }

        // 3. For active/complimentary subscriptions, check cadence
        if (in_array($subscription->status, ['active', 'complimentary'])) {
            return $this->wouldShipOnDateIfActive($subscription, $date);
        }

        // 4. For cancelled subscriptions with paid coverage
        if ($subscription->status === 'cancelled') {
            if ($this->hasPaidCoverageForDate($subscription, $date)) {
                return $this->wouldShipOnDateIfActive($subscription, $date);
            }
        }

        return false;
    }

    /**
     * Check if subscription WOULD ship on date if it were active
     * Used to determine if paused subscription should be counted in reservations
     *
     * Takes into account pending shipments before the target date to correctly
     * calculate cadence for future shipments.
     */
    protected function wouldShipOnDateIfActive(Subscription $subscription, Carbon $date): bool
    {
        // One-time boxes
        if ($subscription->frequency_months == 0) {
            if ($subscription->last_shipment_date) {
                return false;
            }
            // Check if there's already a shipment record for any date
            $existingShipment = $subscription->shipments()
                ->whereIn('status', ['pending', 'sent', 'delivered'])
                ->first();
            if ($existingShipment) {
                // Only match if the existing shipment is for this exact date
                return $existingShipment->shipment_date->isSameDay($date);
            }
            // No shipment exists yet - calculate where it should go
            $firstDate = $this->getFirstShipmentDate($subscription);

            return $firstDate->isSameDay($date);
        }

        // Recurring subscription - check frequency alignment
        $frequencyMonths = max(1, (int) ($subscription->frequency_months ?? 1));

        // Find pending shipment BEFORE target date (more recent than last_shipment_date)
        // This ensures we calculate cadence from the most recent planned shipment
        $pendingBeforeTarget = $subscription->shipments()
            ->where('status', 'pending')
            ->whereDate('shipment_date', '<', $date->toDateString())
            ->orderBy('shipment_date', 'desc')
            ->first();

        if ($pendingBeforeTarget) {
            $lastShipment = $pendingBeforeTarget->shipment_date;
        } else {
            $lastShipment = $subscription->last_shipment_date
                ?? $subscription->starts_at
                ?? $subscription->created_at;
        }

        // Calculate expected next shipment dates from the base
        $candidate = $lastShipment->copy();

        for ($i = 0; $i < 24; $i++) { // Max 2 years
            $candidate = $candidate->copy()->addMonths($frequencyMonths);
            $schedule = ShipmentSchedule::getForMonth($candidate->year, $candidate->month);
            $shipDate = $schedule?->shipment_date ?? $candidate->copy()->day(20);

            // Found matching date
            if ($shipDate->isSameDay($date)) {
                return true;
            }

            // Past the target date
            if ($shipDate->gt($date)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Check if subscription has paid coverage for a specific date
     * Legacy method for backward compatibility
     */
    public function hasPaidCoverageForDate(Subscription $subscription, Carbon $date): bool
    {
        // 1) AUTORITATIVNĚ: má zásilka pro tento měsíc (schedule) navázanou zaplacenou platbu?
        //    Ledger je jediný zdroj pravdy o zaplacení konkrétního boxu.
        $schedule = ShipmentSchedule::getForMonth($date->year, $date->month);
        if ($schedule) {
            $shipment = $subscription->shipments()
                ->where('shipment_schedule_id', $schedule->id)
                ->first();

            if ($shipment && $shipment->subscription_payment_id) {
                return optional($shipment->payment)->status === 'paid';
            }
        }

        // 2) První zásilka je krytá aktivační platbou i bez navázaného řádku.
        if ($this->isInitialShipmentCovered($subscription, $date)) {
            return true;
        }

        // 3) Přechodný fallback pro řádky ještě bez FK: zaplacené období pokrývající datum.
        //    Dřívější zkratka `date < next_billing_date` byla odstraněna – rozcházela se
        //    s reálným zaplacením konkrétního boxu a byla zdrojem chyb.
        // period_end is EXCLUSIVE (it's the next billing date), so use > not >=
        return $subscription->payments()
            ->where('status', 'paid')
            ->whereDate('period_start', '<=', $date->toDateString())
            ->whereDate('period_end', '>', $date->toDateString())
            ->exists();
    }

    /**
     * Check if date is the initial shipment covered by first payment
     */
    public function isInitialShipmentCovered(Subscription $subscription, Carbon $date): bool
    {
        // Has shipments sent - not initial
        if ($subscription->shipments()->whereIn('status', ['sent', 'delivered'])->exists()) {
            return false;
        }

        $firstScheduled = $this->getFirstShipmentDate($subscription);

        return $firstScheduled->isSameDay($date);
    }

    /**
     * Get package dimensions based on subscription configuration
     */
    /**
     * Plán dárkového předplatného: kolik boxů zbývá a od kterého měsíce.
     *
     * Počítají se řádky ledgeru (pending/sent/delivered), ne kalendářní okno, takže
     * box přeskočený adminem dárek prodlouží, místo aby propadl.
     *
     * @return array{months: int, consumed: int, remaining: int, next: Carbon}|null
     */
    public function giftPlan(Subscription $subscription): ?array
    {
        if (! $subscription->gift_purchase_id) {
            return null;
        }

        $gift = $subscription->giftPurchase;
        $months = max(1, (int) ($gift?->months ?? 1));
        $rows = $subscription->shipments()->reorder('shipment_date', 'desc')->get(['id', 'status', 'shipment_date']);
        $consumed = $rows->whereIn('status', ['pending', 'sent', 'delivered'])->count();

        $latest = $rows->first();
        if ($latest) {
            $next = $latest->shipment_date->copy()->startOfMonth()->addMonthNoOverflow();
        } else {
            [$year, $month] = array_map('intval', explode('-', $gift?->start_month ?? now()->format('Y-m')));
            $next = Carbon::create($year, $month, 1)->startOfDay();
        }

        // Do měsíce, jehož uzávěrka už proběhla, se další box plánovat nemůže
        $target = \App\Helpers\SubscriptionHelper::getOrderingTargetMonth()->copy()->startOfMonth();
        if ($next->lt($target)) {
            $next = $target;
        }

        return [
            'months' => $months,
            'consumed' => $consumed,
            'remaining' => max(0, $months - $consumed),
            'next' => $next,
        ];
    }

    protected function ensureGiftPendingShipment(Subscription $subscription): ?SubscriptionShipment
    {
        $pending = $subscription->shipments()
            ->where('status', 'pending')
            ->reorder('shipment_date', 'asc')
            ->first();

        if ($pending) {
            return $pending;
        }

        $plan = $this->giftPlan($subscription);

        if (! $plan || $plan['remaining'] <= 0 || $subscription->status !== 'complimentary') {
            return null;
        }

        $schedule = ShipmentSchedule::getOrCreateForMonth($plan['next']->year, $plan['next']->month);

        return $this->getOrCreateForSchedule($subscription, $schedule);
    }

    protected function giftNextShipmentDate(Subscription $subscription): ?Carbon
    {
        $pending = $subscription->shipments()
            ->where('status', 'pending')
            ->reorder('shipment_date', 'asc')
            ->first();

        if ($pending) {
            return $pending->shipment_date->copy()->startOfDay();
        }

        $plan = $this->giftPlan($subscription);

        if (! $plan || $plan['remaining'] <= 0 || $subscription->status !== 'complimentary') {
            return null;
        }

        $schedule = ShipmentSchedule::getForMonth($plan['next']->year, $plan['next']->month);

        return $schedule
            ? $schedule->shipment_date->copy()->startOfDay()
            : $plan['next']->copy()->day(20)->startOfDay();
    }

    /**
     * Pošle se dárkové předplatné v měsíci daného data? (bez existujícího řádku zásilky)
     */
    protected function giftWouldShipOn(Subscription $subscription, Carbon $date): bool
    {
        if ($subscription->status !== 'complimentary') {
            return false;
        }

        $plan = $this->giftPlan($subscription);

        if (! $plan || $plan['remaining'] <= 0) {
            return false;
        }

        $month = $date->copy()->startOfMonth();
        $last = $plan['next']->copy()->addMonthsNoOverflow($plan['remaining'] - 1);

        return $month->gte($plan['next']) && $month->lte($last);
    }

    protected function getPackageDimensions(Subscription $subscription): array
    {
        $config = is_string($subscription->configuration)
            ? json_decode($subscription->configuration, true)
            : $subscription->configuration;

        $amount = $config['amount'] ?? 2;

        return [
            'package_weight' => \App\Models\SubscriptionConfig::get("package_{$amount}_weight", $amount * 0.25),
            'package_length' => (int) \App\Models\SubscriptionConfig::get("package_{$amount}_length", 30),
            'package_width' => (int) \App\Models\SubscriptionConfig::get("package_{$amount}_width", 20),
            'package_height' => (int) \App\Models\SubscriptionConfig::get("package_{$amount}_height", 10),
            'carrier_id' => $subscription->carrier_id,
            'carrier_pickup_point' => $subscription->carrier_pickup_point,
        ];
    }
}
