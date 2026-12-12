<?php

namespace App\Services;

use App\Helpers\ShipmentCycle;
use App\Helpers\ShipmentCycles;
use App\Models\Roastery;
use App\Models\Subscription;
use Carbon\Carbon;

/**
 * Co přijde v dalším nezaplaceném boxu předplatného: měsíc, termíny a pražírny měsíce.
 *
 * Pražírny jsou pro všechny zákazníky stejné. Konkrétní kávy ani počty balení se tu
 * záměrně nedopočítávají ze slotů rozesílky: výčet "na míru" v e-mailech neseděl s tím,
 * co zákazník opravdu dostal.
 *
 * Jen čte. Používají ho e-maily posílané z cronu, takže nesmí zakládat řádky ledgeru
 * ani rozvrh rozesílek - getNextShipment(), getShipmentInfo() a
 * ShipmentSchedule::getOrCreateForMonth() zapisují, proto se tu nevolají.
 */
class SubscriptionBoxPreview
{
    public function __construct(
        private SubscriptionShipmentService $shipmentService,
        private CoffeeOfMonthService $coffeeOfMonth,
    ) {}

    /**
     * @return array{
     *     month: Carbon,
     *     shipment_date: Carbon,
     *     billing_date: Carbon,
     *     roasteries: array<int, array{name: string, place: string, slug: ?string, image: ?string}>
     * }|null Null = další box nejde určit (předplatné nemá nezaplacený řádek ani datum platby)
     */
    public function for(Subscription $subscription, string $locale): ?array
    {
        $cycle = $this->nextCycle($subscription);

        if (! $cycle) {
            return null;
        }

        return [
            'month' => $cycle->month(),
            'shipment_date' => $cycle->shipmentDate->copy(),
            'billing_date' => $cycle->cutoffAt->copy()->startOfDay(),
            // Názvy, města a země pražíren se překládají podle app()->getLocale(), e-mail
            // ale z cronu odchází v jazyce příjemce
            'roasteries' => $this->withLocale($locale, fn () => $this->roasteriesOf($cycle)),
        ];
    }

    /**
     * Cyklus dalšího nezaplaceného boxu. U pozastaveného předplatného je to první
     * pending řádek po pauze - next_billing_date pauza neaktualizuje, proto se z něj
     * měsíc bere jen u aktivního předplatného, kterému řádek chybí.
     */
    private function nextCycle(Subscription $subscription): ?ShipmentCycle
    {
        $nextUnpaid = $this->shipmentService->nextUnpaidShipment($subscription);

        if ($nextUnpaid) {
            return ShipmentCycles::forMonth($nextUnpaid->shipment_date->year, $nextUnpaid->shipment_date->month);
        }

        // Platba strhávaná 15. platí box rozesílaný 20. téhož měsíce
        if ($subscription->isActive() && $subscription->next_billing_date) {
            return ShipmentCycles::forMonth($subscription->next_billing_date->year, $subscription->next_billing_date->month);
        }

        return null;
    }

    /**
     * Pražírny měsíce - stejné jako na stránce Káva měsíce
     */
    private function roasteriesOf(ShipmentCycle $cycle): array
    {
        return $this->coffeeOfMonth->lineup($cycle->month())
            ->displayRoasteries()
            ->map(fn (Roastery $roastery) => [
                'name' => $roastery->getName(),
                'place' => collect([$roastery->getCity(), $roastery->getCountry()])->filter()->implode(', '),
                // Neaktivní pražírna nemá veřejnou stránku
                'slug' => $roastery->is_active ? $roastery->slug : null,
                'image' => $roastery->image ?: null,
            ])
            ->values()
            ->all();
    }

    private function withLocale(string $locale, callable $callback): mixed
    {
        $original = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $callback();
        } finally {
            app()->setLocale($original);
        }
    }
}
