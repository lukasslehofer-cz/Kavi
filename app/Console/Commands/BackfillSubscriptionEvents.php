<?php

namespace App\Console\Commands;

use App\Models\EmailLog;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Jednorázově doplní historii do subscription_events (od nasazení ji zapisuje
 * SubscriptionEventObserver):
 *  - nová předplatná podle subscriptions.created_at,
 *  - zrušení a pauzy podle odeslaných e-mailů SubscriptionCancelled / SubscriptionPaused
 *    v email_logs (okamžik = sent_at).
 *
 * Obnovení a zrušení bez e-mailu (rozbalovačka v adminu, adminská pauza bez upozornění)
 * v e-mailech nejsou, takže je doplnit nejde. Idempotentní: už vložené přeskočí.
 */
class BackfillSubscriptionEvents extends Command
{
    protected $signature = 'subscriptions:backfill-events {--dry-run : Jen vypíše, co by vložil}';

    protected $description = 'Doplní historii událostí předplatných (nová, zrušení, pauzy) z created_at a email_logs';

    private const CANCELLED_MAIL = 'App\\Mail\\SubscriptionCancelled';

    private const PAUSED_MAIL = 'App\\Mail\\SubscriptionPaused';

    /** Jak daleko od odeslání e-mailu hledat poznámku vynechané rozesílky s důvodem pauzy */
    private const PAUSE_NOTE_WINDOW_MINUTES = 60;

    private const DUPLICATE_MAIL_MINUTES = 10;

    private bool $dryRun = false;

    private array $counts = ['started' => 0, 'cancelled' => 0, 'paused' => 0, 'skipped' => 0];

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        if ($this->dryRun) {
            $this->warn('DRY RUN - nic se nezapíše.');
        }

        $this->backfillStarted();
        $this->backfillFromEmails();

        $this->newLine();
        $this->table(['Typ', $this->dryRun ? 'Vložilo by se' : 'Vloženo'], [
            ['Nová předplatná', $this->counts['started']],
            ['Zrušení', $this->counts['cancelled']],
            ['Pauzy', $this->counts['paused']],
            ['Přeskočeno (už existuje / zdvojený e-mail / smazané)', $this->counts['skipped']],
        ]);

        return self::SUCCESS;
    }

    /**
     * Nové předplatné = vzniklo a opravdu běželo. Nezaplacený převod (pending), který se pak
     * zrušil, se nepočítá: u zrušených/expirovaných musí existovat platba nebo zaplacená rozesílka.
     */
    private function backfillStarted(): void
    {
        $alreadyStarted = SubscriptionEvent::where('type', SubscriptionEvent::TYPE_STARTED)
            ->pluck('subscription_id')
            ->flip();

        Subscription::query()
            ->where('status', '!=', 'pending')
            ->where(function ($query) {
                $query->whereNotIn('status', ['cancelled', 'expired'])
                    ->orWhereHas('payments')
                    ->orWhereHas('shipments', fn ($q) => $q->whereNotNull('subscription_payment_id'));
            })
            ->orderBy('id')
            ->each(function (Subscription $subscription) use ($alreadyStarted) {
                if ($alreadyStarted->has($subscription->id)) {
                    $this->counts['skipped']++;

                    return;
                }

                $this->insert($subscription, [
                    'type' => SubscriptionEvent::TYPE_STARTED,
                    'occurred_at' => $subscription->created_at,
                ]);
                $this->counts['started']++;
            });
    }

    private function backfillFromEmails(): void
    {
        $alreadyImported = SubscriptionEvent::whereNotNull('meta->email_log_id')
            ->pluck('meta')
            ->map(fn ($meta) => (int) ($meta['email_log_id'] ?? 0))
            ->flip();

        $logs = EmailLog::query()
            ->whereIn('mailable_class', [self::CANCELLED_MAIL, self::PAUSED_MAIL])
            ->whereNotNull('subscription_id')
            ->orderBy('sent_at')
            ->get();

        // Poslední e-mail o zrušení u každého předplatného - jen k němu patří aktuální cancellation_reason
        $lastCancelLogIds = $logs->where('mailable_class', self::CANCELLED_MAIL)
            ->groupBy('subscription_id')
            ->map(fn ($group) => $group->last()->id);

        $subscriptions = Subscription::whereIn('id', $logs->pluck('subscription_id')->unique())->get()->keyBy('id');

        // Zdvojený e-mail (stejné předplatné a typ během pár minut) je jedna událost
        $lastSentAt = [];

        foreach ($logs as $log) {
            $subscription = $subscriptions->get($log->subscription_id);
            $key = $log->subscription_id.'|'.$log->mailable_class;
            $isDuplicate = isset($lastSentAt[$key])
                && $lastSentAt[$key]->diffInMinutes(Carbon::parse($log->sent_at)) < self::DUPLICATE_MAIL_MINUTES;
            $lastSentAt[$key] = Carbon::parse($log->sent_at);

            if (! $subscription || $isDuplicate || $alreadyImported->has($log->id)) {
                $this->counts['skipped']++;

                continue;
            }

            if ($log->mailable_class === self::CANCELLED_MAIL) {
                $isLatestCancel = $lastCancelLogIds->get($subscription->id) === $log->id && $subscription->status === 'cancelled';
                $reason = $isLatestCancel ? ($subscription->cancellation_reason ?: null) : null;

                $this->insert($subscription, [
                    'type' => SubscriptionEvent::TYPE_CANCELLED,
                    'to_status' => 'cancelled',
                    'reason' => $reason,
                    'source' => $this->sourceForCancelReason($reason),
                    'occurred_at' => $log->sent_at,
                ], ['email_log_id' => $log->id]);
                $this->counts['cancelled']++;

                continue;
            }

            $reason = $this->pauseReason($log, $subscription);

            $this->insert($subscription, [
                'type' => SubscriptionEvent::TYPE_PAUSED,
                'to_status' => 'paused',
                'reason' => $reason,
                'source' => $this->sourceForPauseReason($reason),
                'occurred_at' => $log->sent_at,
            ], ['email_log_id' => $log->id]);
            $this->counts['paused']++;
        }
    }

    /**
     * Důvod pauzy: podle textu e-mailu (adminská a neplatební pauza mají vlastní odstavec,
     * zákaznická potvrzení), jinak podle poznámky vynechané rozesílky z téže chvíle.
     */
    private function pauseReason(EmailLog $log, Subscription $subscription): ?string
    {
        $text = $this->plainText($log->body_html);

        if ($text !== '') {
            foreach (['cs', 'en', 'sk'] as $locale) {
                $texts = [
                    Subscription::PAUSE_REASON_ADMIN_LOCK => __('emails.subscription_paused.reason_admin_lock', [], $locale),
                    Subscription::PAUSE_REASON_PAYMENT_FAILURE => __('emails.subscription_paused.reason_payment_failure', [], $locale),
                    'user_request' => __('emails.subscription_paused.confirmed_text', [], $locale),
                ];

                foreach ($texts as $reason => $needle) {
                    $needle = $this->plainText($needle);

                    if ($needle !== '' && str_contains($text, $needle)) {
                        return $reason;
                    }
                }
            }
        }

        $sentAt = Carbon::parse($log->sent_at);

        $note = $subscription->shipments()
            ->where('notes', 'like', 'Paused by%')
            ->whereBetween('updated_at', [
                $sentAt->copy()->subMinutes(self::PAUSE_NOTE_WINDOW_MINUTES),
                $sentAt->copy()->addMinutes(self::PAUSE_NOTE_WINDOW_MINUTES),
            ])
            ->value('notes');

        if ($note && preg_match('/^Paused by \w+: (\w+)/', $note, $match)) {
            $known = ['user_request', Subscription::PAUSE_REASON_ADMIN_LOCK, Subscription::PAUSE_REASON_PAYMENT_FAILURE];

            return in_array($match[1], $known, true) ? $match[1] : null;
        }

        return null;
    }

    private function plainText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function sourceForCancelReason(?string $reason): ?string
    {
        return match (true) {
            $reason === null => null,
            str_starts_with($reason, 'customer_'), $reason === 'user_request' => SubscriptionEvent::SOURCE_CUSTOMER,
            $reason === 'payment_failure_auto' => SubscriptionEvent::SOURCE_SYSTEM,
            $reason === 'admin_manual' => SubscriptionEvent::SOURCE_ADMIN,
            default => null,
        };
    }

    private function sourceForPauseReason(?string $reason): ?string
    {
        return match ($reason) {
            'user_request' => SubscriptionEvent::SOURCE_CUSTOMER,
            Subscription::PAUSE_REASON_PAYMENT_FAILURE => SubscriptionEvent::SOURCE_SYSTEM,
            Subscription::PAUSE_REASON_ADMIN_LOCK => SubscriptionEvent::SOURCE_ADMIN,
            default => null,
        };
    }

    private function insert(Subscription $subscription, array $attributes, array $meta = []): void
    {
        $occurredAt = Carbon::parse($attributes['occurred_at']);

        if ($this->output->isVerbose() || $this->dryRun) {
            $this->line(sprintf(
                '  %s  #%d %-10s %s',
                $occurredAt->format('Y-m-d H:i'),
                $subscription->id,
                $attributes['type'],
                $attributes['reason'] ?? ''
            ));
        }

        if ($this->dryRun) {
            return;
        }

        SubscriptionEvent::create($attributes + [
            'subscription_id' => $subscription->id,
            'user_id' => $subscription->user_id,
            'meta' => ['backfilled' => true] + $meta,
        ]);
    }
}
