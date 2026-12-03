<?php

namespace App\Models;

use App\Helpers\Site;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        // Jazyk webu, na kterém vzniklo (jazyk e-mailů a faktury), viz Site::localeForNewRecord()
        static::creating(function (self $model) {
            if (blank($model->locale)) {
                $model->locale = Site::localeForNewRecord($model->currency);
            }
        });
    }

    /**
     * Pauza vyvolaná adminem. Na rozdíl od ostatních důvodů nemá koncové datum
     * (paused_until_date = NULL), takže ji žádný cron sám neobnoví - odemknout
     * ji může jen admin z detailu předplatného.
     */
    public const PAUSE_REASON_ADMIN_LOCK = 'admin_lock';

    /**
     * Pauza po 3 neúspěšných platbách - vynechá jednu rozesílku a obnoví ji cron
     * subscriptions:resume-paused. Zákazník ji sám neobnovuje, jen vymění kartu.
     */
    public const PAUSE_REASON_PAYMENT_FAILURE = 'payment_failure_skip';

    /**
     * Důvody, které zákazník vybírá při zrušení v účtu (cancellation_reason). Vedle nich
     * do sloupce píše systém: payment_failure_auto (zrušení pro neplacení) a admin_manual.
     */
    public const CANCEL_REASON_TOO_MUCH = 'customer_too_much';

    public const CANCEL_REASON_TOO_LITTLE = 'customer_too_little';

    public const CANCEL_REASON_PRICE = 'customer_price';

    public const CANCEL_REASON_TASTE = 'customer_taste';

    public const CANCEL_REASON_OTHER = 'customer_other';

    /** Zákazník zrušil bez výběru důvodu - výběr je dobrovolný, proto není mezi volbami níže. */
    public const CANCEL_REASON_UNSPECIFIED = 'customer_unspecified';

    /** Pořadí odpovídá pořadí voleb v okně zrušení. */
    public const CUSTOMER_CANCEL_REASONS = [
        self::CANCEL_REASON_TOO_MUCH,
        self::CANCEL_REASON_TOO_LITTLE,
        self::CANCEL_REASON_PRICE,
        self::CANCEL_REASON_TASTE,
        self::CANCEL_REASON_OTHER,
    ];

    protected $fillable = [
        'subscription_number',
        'user_id',
        'subscription_plan_id',
        'coupon_id',
        'coupon_code',
        'gift_purchase_id',
        'discount_amount',
        'discount_months_remaining',
        'discount_months_total',
        'stripe_subscription_id',
        'stripe_session_id',
        'stripe_payment_intent_id',
        'status',
        'payment_failure_count',
        'consecutive_unpaid_shipments',
        'last_payment_failure_at',
        'last_payment_failure_reason',
        'pending_invoice_id',
        'pending_invoice_amount',
        'cancellation_reason',
        'cancellation_note',
        'starts_at',
        'next_billing_date',
        // KROK 9: last_shipment_date se už neukládá – je to accessor odvozený z ledgeru
        // (MAX shipment_date z sent/delivered zásilek). Viz getLastShipmentDateAttribute.
        'ends_at',
        'delivery_notes',
        'configuration',
        'configured_price',
        'vat_rate',
        'currency',
        'locale',
        'frequency_months',
        'paused_iterations',
        'paused_until_date',
        'pause_reason',
        'shipping_address',
        'invoice_details',
        'payment_method',
        'packeta_point_id',
        'packeta_point_name',
        'packeta_point_address',
        'carrier_id',
        'carrier_pickup_point',
        // KROK 8: per-box Packeta tracking (packet_id, tracking_url, shipment_status, sent_at)
        // se už NEukládá na subscription – žije na subscription_shipments (ledger).
        // Čtení "posledního trackingu" jde přes accessor packeta_* → latestShipment.
        'shipping_cost',
        'gift_voucher_shipping_credit',
        'shipping_country',
        'shipping_rate_id',
        'meta_event_id',
        'meta_fbp',
        'meta_fbc',
        'meta_client_ip',
        'meta_client_user_agent',
        'meta_capi_sent_at',
    ];

    protected $casts = [
        'starts_at' => 'date',
        'next_billing_date' => 'date',
        'ends_at' => 'date',
        'paused_until_date' => 'date',
        'meta_capi_sent_at' => 'datetime',
        'last_payment_failure_at' => 'datetime',
        'configuration' => 'array',
        'shipping_address' => 'array',
        'invoice_details' => 'array',
        'configured_price' => 'decimal:2',
        'payment_failure_count' => 'integer',
        'consecutive_unpaid_shipments' => 'integer',
        'vat_rate' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'pending_invoice_amount' => 'decimal:2',
        'shipping_cost' => 'decimal:2',
        'gift_voucher_shipping_credit' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function plan()
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /**
     * Dárek, jehož uplatněním předplatné vzniklo
     */
    public function giftPurchase()
    {
        return $this->belongsTo(GiftPurchase::class);
    }

    /**
     * Dárkové předplatné: N boxů zdarma, nic se neúčtuje ani neobnovuje
     */
    public function isGift(): bool
    {
        return $this->gift_purchase_id !== null;
    }

    /**
     * Důvod zrušení slovy pro administraci (ta je jen česky). Null = důvod není uložen.
     */
    public function cancellationReasonLabel(): ?string
    {
        return self::cancellationReasonLabelFor($this->cancellation_reason);
    }

    /**
     * Totéž pro libovolnou hodnotu důvodu (např. uloženou v SubscriptionEvent).
     */
    public static function cancellationReasonLabelFor(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        return match ($reason) {
            self::CANCEL_REASON_TOO_MUCH => 'Zákazník: má kávy moc',
            self::CANCEL_REASON_TOO_LITTLE => 'Zákazník: má kávy málo',
            self::CANCEL_REASON_PRICE => 'Zákazník: je to drahé',
            self::CANCEL_REASON_TASTE => 'Zákazník: káva mu nechutná',
            self::CANCEL_REASON_OTHER => 'Zákazník: jiný důvod',
            self::CANCEL_REASON_UNSPECIFIED => 'Zákazník: bez udání důvodu',
            'user_request' => 'Žádost zákazníka',
            'payment_failure_auto' => 'Automaticky pro neplacení',
            'admin_manual' => 'Ručně administrátorem',
            default => $reason,
        };
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function payments()
    {
        return $this->hasMany(SubscriptionPayment::class)->orderBy('paid_at', 'desc');
    }

    public function shipments()
    {
        return $this->hasMany(SubscriptionShipment::class)->orderBy('shipment_date', 'desc');
    }

    /**
     * KROK 8: Poslední odeslaná/doručená zásilka – jediný zdroj "aktuálního" trackingu.
     */
    public function latestShipment()
    {
        return $this->hasOne(SubscriptionShipment::class)
            ->whereIn('status', ['sent', 'delivered'])
            ->orderByDesc('shipment_date')
            ->orderByDesc('id');
    }

    /**
     * KROK 8: "Poslední Packeta tracking předplatného" se odvozuje z ledgeru,
     * ne z (odstraněných) sloupců na subscription. Zachovává API $subscription->packeta_*
     * pro stávající čtenáře (např. e-mail o odeslání boxu).
     */
    public function getPacketaTrackingUrlAttribute(): ?string
    {
        return $this->latestShipment?->packeta_tracking_url;
    }

    public function getPacketaPacketIdAttribute(): ?string
    {
        return $this->latestShipment?->packeta_packet_id;
    }

    /**
     * KROK 9: last_shipment_date je odvozený z ledgeru = MAX(shipment_date) přes
     * odeslané/doručené zásilky. Rodičovský sloupec byl odstraněn; tímto accessorem
     * zůstává API $subscription->last_shipment_date funkční pro čtenáře (blade, cadence).
     */
    public function getLastShipmentDateAttribute(): ?\Carbon\Carbon
    {
        $max = $this->relationLoaded('shipments')
            ? $this->shipments->whereIn('status', ['sent', 'delivered'])->max('shipment_date')
            : $this->shipments()->whereIn('status', ['sent', 'delivered'])->max('shipment_date');

        return $max ? \Carbon\Carbon::parse($max) : null;
    }

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * Historie změn konfigurace (velikost, druh, frekvence) včetně té naplánované
     */
    public function configurationChanges()
    {
        return $this->hasMany(SubscriptionConfigurationChange::class)->orderByDesc('id');
    }

    /**
     * Změna, která čeká na odeslání už zaplaceného boxu. Nejvýš jedna -
     * novější žádost tu starší nahradí (SubscriptionConfigurationService::request).
     */
    public function scheduledConfigurationChange()
    {
        return $this->hasOne(SubscriptionConfigurationChange::class)
            ->where('status', SubscriptionConfigurationChange::STATUS_SCHEDULED)
            ->orderByDesc('id');
    }

    public function shippingRate()
    {
        return $this->belongsTo(ShippingRate::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isPaused(): bool
    {
        return $this->status === 'paused';
    }

    public function isUnpaid(): bool
    {
        return $this->status === 'unpaid';
    }

    /**
     * Pozastaveno adminem - zákazník takovou pauzu nesmí sám obnovit.
     */
    public function isAdminLocked(): bool
    {
        return $this->isPaused() && $this->pause_reason === self::PAUSE_REASON_ADMIN_LOCK;
    }

    /**
     * Pozastaveno po 3 neúspěšných platbách - zákazník takovou pauzu nesmí sám obnovit.
     */
    public function isPaymentFailurePause(): bool
    {
        return $this->isPaused() && $this->pause_reason === self::PAUSE_REASON_PAYMENT_FAILURE;
    }

    /**
     * Smí zákazník předplatné sám pozastavit nebo už běžící pauzu prodloužit?
     * Aktivní ano, pozastavené jen když pauzu vyvolal sám. Dárek, bezplatné
     * předplatné a jednorázový box se nepozastavují vůbec.
     */
    public function customerCanPause(): bool
    {
        if ($this->isGift() || $this->isComplimentary() || (int) $this->frequency_months === 0) {
            return false;
        }

        if ($this->isPaused()) {
            return ! $this->isAdminLocked() && ! $this->isPaymentFailurePause();
        }

        return $this->isActive();
    }

    public function hasPaymentIssue(): bool
    {
        return $this->isUnpaid() || $this->payment_failure_count > 0;
    }

    public function isComplimentary(): bool
    {
        return $this->status === 'complimentary';
    }

    public function scopeComplimentary($query)
    {
        return $query->where('status', 'complimentary');
    }

    public function requiresBilling(): bool
    {
        return !$this->isComplimentary();
    }

    /**
     * Zrušení ke konci zaplaceného období. Jediná implementace je
     * SubscriptionShipmentService::cancelSubscription() - ruší i neplacené pending boxy,
     * které by jinak zůstaly viset v rozesílce.
     */
    public function cancel()
    {
        app(\App\Services\SubscriptionShipmentService::class)->cancelSubscription($this);
    }

    /**
     * Get the next shipment date for this subscription
     */
    public function getNextShipmentDateAttribute(): ?\Carbon\Carbon
    {
        // KROK 7: jediný zdroj pravdy = SubscriptionShipmentService (ledger-first).
        return app(\App\Services\SubscriptionShipmentService::class)
            ->calculateNextShipmentDate($this);
    }

    /**
     * Check if this subscription should ship on the given date
     * Uses the central SubscriptionShipmentService for consistent logic
     */
    public function shouldShipOn(\Carbon\Carbon $date): bool
    {
        return app(\App\Services\SubscriptionShipmentService::class)
            ->shouldShipOn($this, $date);
    }

    /**
     * Generate unique subscription number
     */
    public static function generateSubscriptionNumber(): string
    {
        $year = date('Y');
        $prefix = 'KVS-' . $year . '-';
        
        // Get the highest number for today
        $lastSubscription = static::where('subscription_number', 'like', $prefix . '%')
            ->orderBy('subscription_number', 'desc')
            ->first();
        
        if ($lastSubscription) {
            // Extract the number from the last subscription number
            $lastNumber = (int) str_replace($prefix, '', $lastSubscription->subscription_number);
            $nextNumber = $lastNumber + 1;
        } else {
            $nextNumber = 1;
        }
        
        return $prefix . str_pad($nextNumber, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Calculate pause end date based on iterations and subscription frequency
     */
    public function calculatePauseEndDate(int $iterations): \Carbon\Carbon
    {
        $frequencyMonths = max(1, (int)($this->frequency_months ?? 1));

        // Start pause from the first UNPAID shipment date
        $firstUnpaid = \App\Helpers\SubscriptionHelper::getFirstUnpaidShipmentDate($this);

        // Pause covers 'iterations' shipment dates, end date is the date of the last paused shipment
        $pausedUntil = $firstUnpaid->copy()->addMonths(($iterations - 1) * $frequencyMonths);

        return $pausedUntil->endOfDay();
    }

    /**
     * Pause for N iterations with reason
     */
    public function pauseFor(int $iterations, string $reason = 'user_request'): void
    {
        $endDate = $this->calculatePauseEndDate($iterations);

        $this->update([
            'status' => 'paused',
            'paused_iterations' => $iterations,
            'paused_until_date' => $endDate,
            'pause_reason' => $reason,
        ]);
    }

    /**
     * Whether the subscription can be resumed (end date has passed)
     */
    public function canResume(): bool
    {
        return $this->status === 'paused' && $this->paused_until_date && $this->paused_until_date->isPast();
    }
}


