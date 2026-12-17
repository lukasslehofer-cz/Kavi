<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Balení jednoho boxu: ruční složení káv a fáze kompletace (stránka Rozesílka → Balení)
 */
class SubscriptionShipmentPacking extends Model
{
    public const PHASES = [
        'coffees' => 'coffees_ready_at',
        'leaflets' => 'leaflets_ready_at',
        'packed' => 'packed_at',
    ];

    protected $fillable = [
        'subscription_shipment_id',
        'coffees',
        'coffees_ready_at',
        'leaflets_ready_at',
        'packed_at',
    ];

    protected $casts = [
        'coffees' => 'array',
        'coffees_ready_at' => 'datetime',
        'leaflets_ready_at' => 'datetime',
        'packed_at' => 'datetime',
    ];

    public function shipment()
    {
        return $this->belongsTo(SubscriptionShipment::class, 'subscription_shipment_id');
    }
}
