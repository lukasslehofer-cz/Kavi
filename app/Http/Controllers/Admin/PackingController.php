<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\SubscriptionHelper;
use App\Http\Controllers\Controller;
use App\Models\ShipmentSchedule;
use App\Models\SubscriptionShipment;
use App\Models\SubscriptionShipmentPacking;
use App\Services\PackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Balení rozesílky: složení boxů, letáky CZ / EN a fáze kompletace (odkaz ze stránky Rozesílka)
 */
class PackingController extends Controller
{
    public function __construct(
        private PackingService $packing
    ) {
    }

    public function index(Request $request)
    {
        $targetDate = $request->filled('date')
            ? Carbon::parse($request->input('date'))
            : SubscriptionHelper::getNextShippingDate();

        $schedule = ShipmentSchedule::getForMonth($targetDate->year, $targetDate->month);
        $state = $schedule ? $this->packing->state($schedule) : null;

        return view('admin.subscriptions.packing', [
            'targetDate' => $schedule?->shipment_date ?? $targetDate,
            'schedule' => $schedule,
            'state' => $state,
            'previousDate' => $targetDate->copy()->startOfMonth()->subMonth()->day(20),
            'nextDate' => $targetDate->copy()->startOfMonth()->addMonth()->day(20),
        ]);
    }

    public function state(ShipmentSchedule $schedule): JsonResponse
    {
        return response()->json($this->packing->state($schedule));
    }

    /**
     * Ruční složení jednoho boxu (prázdné = vrátit výchozí)
     */
    public function updateCoffees(Request $request, SubscriptionShipment $shipment): JsonResponse
    {
        $schedule = $shipment->schedule;

        if (!$schedule) {
            return $this->error('Box nepatří k žádné rozesílce.');
        }
        if ($schedule->packing_locked_at) {
            return $this->error('Složení je uzavřené. Pro úpravu ho nejdřív otevřete.');
        }
        if ($shipment->isSent()) {
            return $this->error('Box už je podaný, složení nejde měnit.');
        }

        $validated = $request->validate([
            'coffees' => 'nullable|array',
            'coffees.*' => 'integer',
        ]);
        $coffees = $validated['coffees'] ?? null;

        if ($coffees !== null) {
            $allowed = array_keys($this->packing->coffeesOfMonth($schedule));

            if (array_diff($coffees, $allowed)) {
                return $this->error('Do boxu jdou jen kávy tohoto měsíce.');
            }
            if (count($coffees) !== count($this->packing->defaultCoffees($shipment))) {
                return $this->error('Počet káv musí odpovídat velikosti boxu.');
            }
        }

        $this->packing->setCoffees($shipment->load('packing'), $coffees);

        return response()->json($this->packing->state($schedule));
    }

    /**
     * Fáze balení pro jeden box i celou skupinu najednou
     */
    public function updatePhase(Request $request, ShipmentSchedule $schedule): JsonResponse
    {
        $validated = $request->validate([
            'shipment_ids' => 'required|array|min:1',
            'shipment_ids.*' => 'integer',
            'phase' => 'required|in:' . implode(',', array_keys(SubscriptionShipmentPacking::PHASES)),
            'done' => 'required|boolean',
        ]);

        $shipments = SubscriptionShipment::with('packing')
            ->where('shipment_schedule_id', $schedule->id)
            ->whereIn('id', $validated['shipment_ids'])
            ->get();

        $this->packing->setPhase($shipments, $validated['phase'], (bool) $validated['done']);

        return response()->json($this->packing->state($schedule));
    }

    /**
     * Uzavřít / otevřít složení (po uzavření jsou počty letáků konečné)
     */
    public function lock(Request $request, ShipmentSchedule $schedule): JsonResponse
    {
        $validated = $request->validate(['locked' => 'required|boolean']);

        $schedule->update(['packing_locked_at' => $validated['locked'] ? now() : null]);

        return response()->json($this->packing->state($schedule));
    }

    /**
     * Kolik sáčků kávy je fyzicky k dispozici – jen pro bilanci na této stránce, sklad e-shopu nemění
     */
    public function updateAvailable(Request $request, ShipmentSchedule $schedule): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => 'required|integer',
            'count' => 'nullable|integer|min:0|max:100000',
        ]);

        if (!array_key_exists($validated['product_id'], $this->packing->coffeesOfMonth($schedule))) {
            return $this->error('Tato káva v rozesílce není.');
        }

        $available = $schedule->packing_available ?? [];
        if ($validated['count'] === null) {
            unset($available[$validated['product_id']]);
        } else {
            $available[$validated['product_id']] = (int) $validated['count'];
        }

        $schedule->update(['packing_available' => $available ?: null]);

        return response()->json($this->packing->state($schedule));
    }

    private function error(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
