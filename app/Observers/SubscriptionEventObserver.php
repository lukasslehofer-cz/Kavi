<?php

namespace App\Observers;

use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use Illuminate\Support\Facades\Log;

/**
 * Zapisuje události předplatného (zrušení, pauza, obnovení…) do subscription_events pro přehled
 * v administraci. Všechny změny stavu jdou přes $subscription->update(), takže je to jediné místo,
 * které je zachytí - cron, webhook, účet zákazníka i admin.
 *
 * Evidence je jen informativní: chyba se zaloguje a nikdy neshodí zrušení, pauzu ani billing.
 */
class SubscriptionEventObserver
{
    /** Stavy, ve kterých nově vzniklé předplatné opravdu běží (pending ještě není zaplacené) */
    private const STARTED_STATUSES = ['active', 'complimentary'];

    public function created(Subscription $subscription): void
    {
        if (! in_array($subscription->status, self::STARTED_STATUSES, true)) {
            return;
        }

        $this->record($subscription, SubscriptionEvent::TYPE_STARTED, null, $subscription->status);
    }

    public function updated(Subscription $subscription): void
    {
        try {
            if ($subscription->wasChanged('status')) {
                $this->recordStatusChange($subscription);

                return;
            }

            // Prodloužení běžící pauzy: stav zůstává paused, přibudou vynechané rozesílky
            if ($subscription->status === 'paused'
                && $subscription->wasChanged('paused_iterations')
                && (int) $subscription->paused_iterations > (int) $subscription->getOriginal('paused_iterations')) {
                $this->record($subscription, SubscriptionEvent::TYPE_PAUSE_EXTENDED, 'paused', 'paused', $subscription->pause_reason, [
                    'paused_iterations' => $subscription->paused_iterations,
                    'paused_until_date' => $subscription->paused_until_date?->toDateString(),
                ]);

                return;
            }

            // Další neúspěšný pokus o platbu, předplatné už je unpaid
            if ($subscription->status === 'unpaid'
                && $subscription->wasChanged('payment_failure_count')
                && (int) $subscription->payment_failure_count > (int) $subscription->getOriginal('payment_failure_count')) {
                $this->record($subscription, SubscriptionEvent::TYPE_PAYMENT_FAILED, 'unpaid', 'unpaid', null, $this->paymentFailureMeta($subscription));
            }
        } catch (\Throwable $e) {
            $this->logFailure($subscription, $e);
        }
    }

    private function recordStatusChange(Subscription $subscription): void
    {
        $from = $subscription->getOriginal('status');
        $to = $subscription->status;

        if ($to === 'cancelled') {
            // Nezaplacené (pending) předplatné nikdy neběželo, jeho zrušení není odchod zákazníka
            if ($from === 'pending') {
                $this->record($subscription, SubscriptionEvent::TYPE_STATUS_CHANGED, $from, $to);

                return;
            }

            [$source] = $this->source($subscription);
            $this->record($subscription, SubscriptionEvent::TYPE_CANCELLED, $from, $to, $this->cancellationReason($subscription, $source), [
                'ends_at' => $subscription->ends_at?->toDateString(),
            ]);

            return;
        }

        if ($to === 'paused') {
            $this->record($subscription, SubscriptionEvent::TYPE_PAUSED, $from, $to, $subscription->pause_reason, [
                'paused_iterations' => $subscription->paused_iterations,
                'paused_until_date' => $subscription->paused_until_date?->toDateString(),
            ]);

            return;
        }

        if ($to === 'unpaid') {
            $this->record($subscription, SubscriptionEvent::TYPE_PAYMENT_FAILED, $from, $to, null, $this->paymentFailureMeta($subscription));

            return;
        }

        $type = match (true) {
            $to === 'completed' => SubscriptionEvent::TYPE_COMPLETED,
            ! in_array($to, self::STARTED_STATUSES, true) => SubscriptionEvent::TYPE_STATUS_CHANGED,
            $from === 'paused' => SubscriptionEvent::TYPE_RESUMED,
            $from === 'unpaid' => SubscriptionEvent::TYPE_PAYMENT_RECOVERED,
            $from === 'pending' => SubscriptionEvent::TYPE_STARTED,
            in_array($from, ['cancelled', 'expired', 'completed'], true) => SubscriptionEvent::TYPE_REACTIVATED,
            default => SubscriptionEvent::TYPE_STATUS_CHANGED,
        };

        // U obnovení důvod původní pauzy (resume pause_* sloupce maže)
        $reason = $type === SubscriptionEvent::TYPE_RESUMED ? $subscription->getOriginal('pause_reason') : null;

        $this->record($subscription, $type, $from, $to, $reason);
    }

    /**
     * Důvod zrušení zapsaný tímto updatem. Když se sloupec nezměnil (zrušení rozbalovačkou
     * v adminu, okamžité zrušení), může v něm být důvod z dřívějšího zrušení - ten převezmeme
     * jen tehdy, když odpovídá tomu, kdo ruší (zákazník ruší vždy s důvodem customer_*,
     * systém pro neplacení s payment_failure_auto).
     */
    private function cancellationReason(Subscription $subscription, string $source): ?string
    {
        $reason = $subscription->cancellation_reason;

        if ($reason === null || $reason === '' || $subscription->wasChanged('cancellation_reason')) {
            return $reason ?: null;
        }

        $matchesSource = match ($source) {
            SubscriptionEvent::SOURCE_CUSTOMER => str_starts_with($reason, 'customer_'),
            SubscriptionEvent::SOURCE_SYSTEM => $reason === 'payment_failure_auto',
            SubscriptionEvent::SOURCE_ADMIN => $reason === 'admin_manual',
            default => false,
        };

        return $matchesSource ? $reason : null;
    }

    private function paymentFailureMeta(Subscription $subscription): array
    {
        return array_filter([
            'attempt' => $subscription->payment_failure_count ?: null,
            'failure_reason' => $subscription->last_payment_failure_reason,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * Kdo akci provedl: cron, fronta a webhook (bez přihlášení) = systém; přihlášený admin
     * na cizím předplatném = admin (i v náhledu ?view_as=, kde zůstává přihlášený on);
     * jinak zákazník.
     *
     * @return array{0: string, 1: int|null}
     */
    private function source(Subscription $subscription): array
    {
        if (app()->runningInConsole()) {
            return [SubscriptionEvent::SOURCE_SYSTEM, null];
        }

        $user = auth()->user();

        if (! $user) {
            return [SubscriptionEvent::SOURCE_SYSTEM, null];
        }

        if ($user->is_admin && (int) $user->id !== (int) $subscription->user_id) {
            return [SubscriptionEvent::SOURCE_ADMIN, $user->id];
        }

        return [SubscriptionEvent::SOURCE_CUSTOMER, $user->id];
    }

    private function record(
        Subscription $subscription,
        string $type,
        ?string $from,
        ?string $to,
        ?string $reason = null,
        array $meta = [],
    ): void {
        try {
            [$source, $actorId] = $this->source($subscription);

            $meta = array_filter($meta, fn ($value) => $value !== null);

            SubscriptionEvent::create([
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'type' => $type,
                'from_status' => $from,
                'to_status' => $to,
                'reason' => $reason ?: null,
                'source' => $source,
                'actor_user_id' => $actorId,
                'meta' => $meta ?: null,
                'occurred_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->logFailure($subscription, $e);
        }
    }

    private function logFailure(Subscription $subscription, \Throwable $e): void
    {
        Log::warning('Subscription event not recorded', [
            'subscription_id' => $subscription->id,
            'status' => $subscription->status,
            'error' => $e->getMessage(),
        ]);
    }
}
