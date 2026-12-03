{{-- Štítek typu události předplatného. Třídy musí být v Blade, Tailwind PHP modely neprochází. --}}
@php
    $badgeClasses = match ($event->type) {
        \App\Models\SubscriptionEvent::TYPE_STARTED, \App\Models\SubscriptionEvent::TYPE_REACTIVATED => 'bg-green-100 text-green-800',
        \App\Models\SubscriptionEvent::TYPE_CANCELLED => 'bg-red-100 text-red-800',
        \App\Models\SubscriptionEvent::TYPE_PAUSED, \App\Models\SubscriptionEvent::TYPE_PAUSE_EXTENDED => 'bg-yellow-100 text-yellow-800',
        \App\Models\SubscriptionEvent::TYPE_RESUMED, \App\Models\SubscriptionEvent::TYPE_PAYMENT_RECOVERED => 'bg-blue-100 text-blue-800',
        \App\Models\SubscriptionEvent::TYPE_PAYMENT_FAILED => 'bg-orange-100 text-orange-800',
        default => 'bg-gray-100 text-gray-800',
    };
@endphp
<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium whitespace-nowrap {{ $badgeClasses }}">{{ $event->typeLabel() }}</span>
