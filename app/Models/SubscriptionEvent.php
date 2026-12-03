<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Jedna událost v životě předplatného (zrušení, pauza, obnovení…) s okamžikem, kdy nastala.
 * Zapisuje ji SubscriptionEventObserver, starší doplnil subscriptions:backfill-events.
 * Slouží jen přehledu v administraci, billing ani rozesílka z ní nic nečtou.
 */
class SubscriptionEvent extends Model
{
    /** Nové předplatné (vzniklo aktivní, nebo přešlo z pending do aktivního) */
    public const TYPE_STARTED = 'started';

    public const TYPE_CANCELLED = 'cancelled';

    public const TYPE_PAUSED = 'paused';

    /** Zákazník prodloužil už běžící pauzu */
    public const TYPE_PAUSE_EXTENDED = 'pause_extended';

    public const TYPE_RESUMED = 'resumed';

    /** Platba neprošla, předplatné přešlo do unpaid */
    public const TYPE_PAYMENT_FAILED = 'payment_failed';

    /** Nezaplacené předplatné se zaplatilo a je zase aktivní */
    public const TYPE_PAYMENT_RECOVERED = 'payment_recovered';

    /** Zrušené nebo expirované předplatné je znovu aktivní */
    public const TYPE_REACTIVATED = 'reactivated';

    /** Jednorázový box nebo dárek doběhl */
    public const TYPE_COMPLETED = 'completed';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const SOURCE_CUSTOMER = 'customer';

    public const SOURCE_ADMIN = 'admin';

    public const SOURCE_SYSTEM = 'system';

    /** Pořadí pro filtr v administraci */
    public const TYPES = [
        self::TYPE_STARTED,
        self::TYPE_CANCELLED,
        self::TYPE_PAUSED,
        self::TYPE_PAUSE_EXTENDED,
        self::TYPE_RESUMED,
        self::TYPE_PAYMENT_FAILED,
        self::TYPE_PAYMENT_RECOVERED,
        self::TYPE_REACTIVATED,
        self::TYPE_COMPLETED,
        self::TYPE_STATUS_CHANGED,
    ];

    public const SOURCES = [
        self::SOURCE_CUSTOMER,
        self::SOURCE_ADMIN,
        self::SOURCE_SYSTEM,
    ];

    protected $fillable = [
        'subscription_id',
        'user_id',
        'type',
        'from_status',
        'to_status',
        'reason',
        'source',
        'actor_user_id',
        'meta',
        'occurred_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'occurred_at' => 'datetime',
    ];

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function scopeBetween($query, $from, $to)
    {
        return $query->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to);
    }

    /**
     * Počet událostí podle typu od daného okamžiku (řádek změn na dashboardu). Počítá stejně
     * jako štítky na stránce Aktivita předplatných, aby čísla po rozkliku seděla.
     *
     * @return array<string, int>
     */
    public static function countsSince($from): array
    {
        return self::where('occurred_at', '>=', $from)
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->pluck('total', 'type')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    public static function typeLabelFor(string $type): string
    {
        return match ($type) {
            self::TYPE_STARTED => 'Nové',
            self::TYPE_CANCELLED => 'Zrušeno',
            self::TYPE_PAUSED => 'Pozastaveno',
            self::TYPE_PAUSE_EXTENDED => 'Pauza prodloužena',
            self::TYPE_RESUMED => 'Obnoveno',
            self::TYPE_PAYMENT_FAILED => 'Neúspěšná platba',
            self::TYPE_PAYMENT_RECOVERED => 'Doplaceno',
            self::TYPE_REACTIVATED => 'Znovu aktivní',
            self::TYPE_COMPLETED => 'Dokončeno',
            default => 'Změna stavu',
        };
    }

    public function typeLabel(): string
    {
        return self::typeLabelFor($this->type);
    }

    public static function sourceLabelFor(?string $source): string
    {
        return match ($source) {
            self::SOURCE_CUSTOMER => 'Zákazník',
            self::SOURCE_ADMIN => 'Admin',
            self::SOURCE_SYSTEM => 'Systém',
            default => '–',
        };
    }

    public function sourceLabel(): string
    {
        return self::sourceLabelFor($this->source);
    }

    public static function pauseReasonLabelFor(?string $reason): ?string
    {
        return match ($reason) {
            null, '' => null,
            'user_request' => 'Žádost zákazníka',
            Subscription::PAUSE_REASON_ADMIN_LOCK => 'Pozastaveno administrátorem',
            Subscription::PAUSE_REASON_PAYMENT_FAILURE => 'Neúspěšná platba (vynechaná rozesílka)',
            default => $reason,
        };
    }

    /** Důvod slovy; u obnovení z pauzy důvod původní pauzy */
    public function reasonLabel(): ?string
    {
        return match ($this->type) {
            self::TYPE_CANCELLED => Subscription::cancellationReasonLabelFor($this->reason),
            self::TYPE_PAUSED, self::TYPE_PAUSE_EXTENDED => self::pauseReasonLabelFor($this->reason),
            self::TYPE_RESUMED => ($label = self::pauseReasonLabelFor($this->reason))
                ? 'Pauza: '.mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1)
                : null,
            self::TYPE_PAYMENT_FAILED => isset($this->meta['failure_reason'])
                ? mb_strimwidth((string) $this->meta['failure_reason'], 0, 80, '…')
                : null,
            default => null,
        };
    }
}
