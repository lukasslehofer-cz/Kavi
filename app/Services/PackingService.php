<?php

namespace App\Services;

use App\Models\ShipmentSchedule;
use App\Models\SubscriptionShipment;
use App\Models\SubscriptionShipmentPacking;
use Illuminate\Support\Collection;

/**
 * Balení měsíční rozesílky (Rozesílka → Balení)
 *
 * Výchozí složení boxu dávají pravidla CoffeeAllocationService (se sloty měsíce,
 * takže bez dvou stejných káv). Ruční úpravu boxu ukládá SubscriptionShipmentPacking
 * a slouží jen k balení a počtu letáků – ledger zásilek, rezervace ani sklad nemění.
 *
 * Letáky: jeden na každý různý produkt v boxu. kavibox.com dostává anglické,
 * kavi.cz i kavibox.sk české.
 */
class PackingService
{
    private const SIZES = [2 => 'M', 3 => 'L', 4 => 'XL'];
    private const TYPE_ORDER = ['espresso' => 1, 'filter' => 2, 'mix' => 3];

    public function __construct(
        private CoffeeAllocationService $allocationService
    ) {
    }

    /**
     * Kávy měsíce, ze kterých se boxy skládají: [product_id => [...]]
     *
     * Druh podle slotů: jen E = espresso, jen F = filtr, E i F = omni, D = decaf.
     */
    public function coffeesOfMonth(ShipmentSchedule $schedule): array
    {
        $slots = array_filter($schedule->getCoffeeSlotsArray());
        $products = \App\Models\Product::with('roastery')->whereIn('id', array_unique($slots))->get()->keyBy('id');

        $coffees = [];
        foreach ($slots as $slot => $productId) {
            $product = $products->get($productId);
            if (!$product) {
                continue;
            }

            $coffees[$productId] ??= [
                'id' => (int) $productId,
                'name' => $product->name,
                'roastery' => $product->roastery?->name,
                'slots' => [],
            ];
            $coffees[$productId]['slots'][] = strtoupper($slot);
        }

        foreach ($coffees as &$coffee) {
            $kinds = array_unique(array_map(fn ($slot) => $slot[0], $coffee['slots']));
            $coffee['kind'] = in_array('D', $kinds, true) ? 'decaf'
                : (count($kinds) > 1 ? 'omni' : ($kinds[0] === 'E' ? 'espresso' : 'filter'));
        }

        return $coffees;
    }

    /**
     * Boxy k balení – stejný výběr jako zásilky na stránce Rozesílka
     * (zaplacené, nebo předplatné, které podle stavu a pauzy odejde)
     */
    public function shipmentsFor(ShipmentSchedule $schedule): Collection
    {
        $billingDate = ShipmentSchedule::getBillingDateForMonth($schedule->year, $schedule->month);

        return SubscriptionShipment::with(['subscription.user', 'packing', 'addonOrders.items'])
            ->where('shipment_schedule_id', $schedule->id)
            ->whereIn('status', ['pending', 'sent', 'delivered'])
            ->where(function ($q) use ($billingDate) {
                $q->whereNotNull('subscription_payment_id')
                    ->orWhereHas('subscription', function ($q2) use ($billingDate) {
                        $q2->whereNotIn('status', ['unpaid', 'cancelled'])
                            ->where(function ($q3) use ($billingDate) {
                                $q3->where('status', '!=', 'paused')
                                    ->orWhere('paused_until_date', '<=', $billingDate);
                            });
                    });
            })
            ->get();
    }

    /**
     * Celý stav stránky Balení pro jednu rozesílku (vykresluje ho JS, vrací ho i každá změna)
     */
    public function state(ShipmentSchedule $schedule): array
    {
        $coffees = $this->coffeesOfMonth($schedule);
        $scheduleSlots = array_filter($schedule->getCoffeeSlotsArray());

        $boxes = $this->shipmentsFor($schedule)
            ->map(fn (SubscriptionShipment $shipment) => $this->box($shipment, $scheduleSlots, $coffees))
            ->filter()
            ->sortBy(fn (array $box) => $box['sort'])
            ->values();

        $groups = $boxes->groupBy('group')->map(fn (Collection $groupBoxes, string $label) => [
            'label' => $label,
            'boxes' => $groupBoxes->values()->all(),
        ])->values()->all();

        return [
            'schedule' => [
                'id' => $schedule->id,
                'shipment_date' => $schedule->shipment_date->format('d.m.Y'),
                'locked' => $schedule->packing_locked_at !== null,
                'locked_at' => $schedule->packing_locked_at?->format('d.m.Y H:i'),
                'slots_configured' => $schedule->hasCoffeeSlotsConfigured(),
            ],
            'coffees' => array_values($coffees),
            'summary' => $this->summary($boxes, $coffees, $schedule->packing_available ?? []),
            'groups' => $groups,
        ];
    }

    /**
     * Uloží ruční složení boxu (null nebo shodné s výchozím = výchozí)
     */
    public function setCoffees(SubscriptionShipment $shipment, ?array $productIds): void
    {
        $packing = $shipment->packing ?? new SubscriptionShipmentPacking(['subscription_shipment_id' => $shipment->id]);
        $coffees = $productIds ? array_map('intval', array_values($productIds)) : null;

        // Stejné kávy jako výchozí složení (v jakémkoli pořadí) = žádná ruční úprava
        if ($coffees !== null) {
            $sorted = $coffees;
            $default = $this->defaultCoffees($shipment);
            sort($sorted);
            sort($default);
            if ($sorted === $default) {
                $coffees = null;
            }
        }

        $packing->coffees = $coffees;

        $packing->save();
    }

    /**
     * Fáze balení (kávy / letáky / zabaleno) pro jeden nebo víc boxů
     */
    public function setPhase(Collection $shipments, string $phase, bool $done): void
    {
        $column = SubscriptionShipmentPacking::PHASES[$phase];

        foreach ($shipments as $shipment) {
            $packing = $shipment->packing ?? new SubscriptionShipmentPacking(['subscription_shipment_id' => $shipment->id]);

            // Při hromadném odškrtnutí zachovat čas u boxů, které už hotové byly
            if ($done && $packing->{$column}) {
                continue;
            }

            $packing->{$column} = $done ? now() : null;
            $packing->save();
        }
    }

    /**
     * Výchozí složení boxu po sáčcích: [product_id, ...]
     */
    public function defaultCoffees(SubscriptionShipment $shipment): array
    {
        $schedule = $shipment->schedule;
        $config = $this->configuration($shipment);

        if (!$schedule || !$config) {
            return [];
        }

        return $this->expandSlots($config, array_filter($schedule->getCoffeeSlotsArray()))['products'];
    }

    /**
     * Počet sáčků v boxu podle konfigurace
     */
    public function bagCount(SubscriptionShipment $shipment): int
    {
        return (int) ($this->configuration($shipment)['amount'] ?? 0);
    }

    private function box(SubscriptionShipment $shipment, array $scheduleSlots, array $coffees): ?array
    {
        $subscription = $shipment->subscription;
        $config = $this->configuration($shipment);

        if (!$subscription || !$config) {
            return null;
        }

        $amount = (int) ($config['amount'] ?? 0);
        $type = $config['type'] ?? '';
        $isDecaf = (bool) ($config['isDecaf'] ?? false);

        try {
            $default = $this->expandSlots($config, $scheduleSlots);
        } catch (\Exception $e) {
            return null; // Neznámý typ boxu
        }

        // Ruční složení platí, jen dokud sedí počet sáčků (předplatné mohlo změnit velikost boxu)
        $override = $shipment->packing?->coffees;
        if ($override && count($override) !== count($default['products'])) {
            $override = null;
        }
        $current = $override ?: $default['products'];
        $lang = $subscription->locale === 'en' ? 'en' : 'cs';
        $packing = $shipment->packing;
        $awaitingPayment = !$shipment->subscription_payment_id && $subscription->status !== 'complimentary';

        return [
            'id' => $shipment->id,
            // Nezaplacené boxy zvlášť na konci – do počtů se nezapočítávají
            'group' => $awaitingPayment
                ? 'Čeká na platbu (nezapočítáno)'
                : $this->groupLabel($amount, $type, $isDecaf, $config['mix'] ?? null),
            'sort' => sprintf('%d-%d-%d-%d-%s-%s-%06d', $awaitingPayment ? 1 : 0, $amount, self::TYPE_ORDER[$type] ?? 9,
                $isDecaf ? 1 : 0, $this->mixLabel($config['mix'] ?? null), $lang === 'en' ? 'b' : 'a', $subscription->id),
            'type' => $this->groupLabel($amount, $type, $isDecaf, $config['mix'] ?? null),
            'subscription_id' => $subscription->id,
            'number' => $subscription->subscription_number ?? '#' . $subscription->id,
            'customer' => $subscription->user?->name ?? 'Host',
            'url' => route('admin.subscriptions.show', $subscription),
            'lang' => $lang,
            'site' => $subscription->locale ?? 'cs',
            'bags' => count($default['products']) ?: $amount,
            'default' => $default['products'],
            'coffees' => array_map('intval', $current),
            'changed' => (bool) $override,
            'leaflets' => count(array_unique($current)),
            'warnings' => $this->warnings($current, $default['kinds'], $amount, $coffees),
            'phases' => [
                'coffees' => $packing?->coffees_ready_at?->format('d.m. H:i'),
                'leaflets' => $packing?->leaflets_ready_at?->format('d.m. H:i'),
                'packed' => $packing?->packed_at?->format('d.m. H:i'),
            ],
            'sent' => $shipment->isSent(),
            'awaiting_payment' => $awaitingPayment,
            'complimentary' => $subscription->status === 'complimentary',
            'addons' => $shipment->addonOrders->map(fn ($order) => [
                'number' => $order->order_number,
                'url' => route('admin.orders.show', $order),
                'items' => $order->items->map(fn ($item) => $item->quantity . '× ' . $item->product_name)->implode(', '),
            ])->values()->all(),
        ];
    }

    /**
     * Sáčky boxu po jednom: produkty a druh místa (e / f / d) podle pravidel
     *
     * @return array ['products' => [product_id, ...], 'kinds' => ['e' => n, 'f' => n, 'd' => n]]
     */
    private function expandSlots(array $config, array $scheduleSlots): array
    {
        $products = [];
        $kinds = ['e' => 0, 'f' => 0, 'd' => 0];

        foreach ($this->allocationService->getRequiredSlots($config, $scheduleSlots) as $slot => $quantity) {
            for ($i = 0; $i < $quantity; $i++) {
                $kinds[$slot[0]]++;
                if (!empty($scheduleSlots[$slot])) {
                    $products[] = (int) $scheduleSlots[$slot];
                }
            }
        }

        return ['products' => $products, 'kinds' => $kinds];
    }

    /**
     * Upozornění u ručně složeného boxu – nic nezakazují
     */
    private function warnings(array $current, array $kinds, int $amount, array $coffees): array
    {
        $warnings = [];
        $count = ['espresso' => 0, 'filter' => 0, 'decaf' => 0];

        foreach ($current as $productId) {
            $kind = $coffees[$productId]['kind'] ?? 'omni';
            if (isset($count[$kind])) {
                $count[$kind]++;
            }
        }

        // Omni káva se hodí na espresso i filtr, ostatní musí sedět na místa svého druhu
        if ($count['espresso'] > $kinds['e'] || $count['filter'] > $kinds['f'] || $count['decaf'] !== $kinds['d']) {
            $warnings[] = 'nesedí na typ boxu';
        }

        if ($amount < 4 && count(array_unique($current)) < count($current)) {
            $warnings[] = 'stejná káva 2×';
        }

        return $warnings;
    }

    /**
     * Souhrn po kávách: sáčky, letáky CZ / EN a kolik sáčků je k dispozici
     * (boxy čekající na platbu se nezapočítávají)
     */
    private function summary(Collection $boxes, array $coffees, array $available): array
    {
        $rows = [];
        foreach ($coffees as $productId => $coffee) {
            $rows[$productId] = [
                'id' => $productId,
                'name' => $coffee['name'],
                'roastery' => $coffee['roastery'],
                'slots' => implode(' ', $coffee['slots']),
                'bags' => 0,
                'leaflets_cs' => 0,
                'leaflets_en' => 0,
                'available' => isset($available[$productId]) ? (int) $available[$productId] : null,
            ];
        }

        $counted = $boxes->reject(fn (array $box) => $box['awaiting_payment']);

        foreach ($counted as $box) {
            foreach ($box['coffees'] as $productId) {
                if (isset($rows[$productId])) {
                    $rows[$productId]['bags']++;
                }
            }
            foreach (array_unique($box['coffees']) as $productId) {
                if (isset($rows[$productId])) {
                    $rows[$productId]['leaflets_' . $box['lang']]++;
                }
            }
        }

        $phase = fn (string $name) => $counted->filter(fn (array $box) => $box['phases'][$name] !== null)->count();

        return [
            'coffees' => array_values($rows),
            'boxes' => $counted->count(),
            'awaiting_payment' => $boxes->count() - $counted->count(),
            'en_boxes' => $counted->where('lang', 'en')->count(),
            'phases' => [
                'coffees' => $phase('coffees'),
                'leaflets' => $phase('leaflets'),
                'packed' => $phase('packed'),
            ],
            'sent' => $counted->where('sent', true)->count(),
        ];
    }

    private function groupLabel(int $amount, string $type, bool $isDecaf, ?array $mix): string
    {
        $label = (self::SIZES[$amount] ?? $amount . ' ks') . ' · ' . match ($type) {
            'espresso' => 'Espresso',
            'filter' => 'Filtr',
            'mix' => 'Mix ' . $this->mixLabel($mix),
            default => $type,
        };

        return $isDecaf ? $label . ' · decaf' : $label;
    }

    private function mixLabel(?array $mix): string
    {
        if (!$mix) {
            return '';
        }

        $filter = (int) ($mix['filter'] ?? 0);
        $espresso = (int) ($mix['espresso'] ?? 0);

        return ($filter || $espresso) ? "{$filter}F + {$espresso}E" : '';
    }

    private function configuration(SubscriptionShipment $shipment): ?array
    {
        $config = $shipment->subscription?->configuration;
        $config = is_string($config) ? json_decode($config, true) : $config;

        return is_array($config) && isset($config['type'], $config['amount']) ? $config : null;
    }
}
