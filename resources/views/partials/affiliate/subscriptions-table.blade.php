{{--
    Tabulka předplatných, která partnerovi vydělávají – po skupinách běžící,
    pozastavená a skončená (pořadí určuje AffiliateService::getPartnerSubscriptions).

    Očekává: $referredSubscriptions (z AffiliateService::getPartnerSubscriptions)
    Volitelně: $customers – mapa subscription_id => jméno zákazníka.
               Předává se JEN v administraci; partner osobní údaje nevidí.
               V administraci je číslo předplatného zároveň odkaz na jeho detail.
--}}
@php
    $customers = $customers ?? collect();
    $isAdmin = $customers->isNotEmpty();
    $money = fn ($amount, $currency) => \App\Helpers\CurrencyHelper::formatByCurrency($amount, $currency);
    $groups = $referredSubscriptions->groupBy('state');
    $columns = $isAdmin ? 6 : 5;
    $badges = [
        'running' => 'bg-green-100 text-green-800',
        'paused' => 'bg-amber-100 text-amber-800',
        'ended' => 'bg-gray-100 text-gray-600',
    ];
@endphp

@if($referredSubscriptions->isNotEmpty())
<div class="overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.subscription_number') }}</th>
                @if($isAdmin)
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.customer') }}</th>
                @endif
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.status') }}</th>
                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.rewarded_shipments') }}</th>
                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.earned') }}</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('affiliate.next_reward') }}</th>
            </tr>
        </thead>
        @foreach(['running', 'paused', 'ended'] as $state)
            @continue(! $groups->has($state))
            <tbody class="bg-white divide-y divide-gray-100 border-t border-gray-200">
                {{-- Nadpis skupiny jen tam, kde je skupin víc – u jediné by nic neodlišoval --}}
                @if($groups->count() > 1)
                <tr class="bg-gray-50">
                    <td colspan="{{ $columns }}" class="px-4 py-2 text-xs font-semibold text-gray-600 uppercase tracking-wider">
                        {{ __('affiliate.group_'.$state) }} &middot; {{ $groups[$state]->count() }}
                    </td>
                </tr>
                @endif

                @foreach($groups[$state] as $item)
                @php
                    $ended = $item->state === 'ended';
                @endphp
                <tr class="{{ $ended ? 'text-gray-500' : 'text-gray-900' }}">
                    <td class="px-4 py-4 whitespace-nowrap">
                        @if($isAdmin)
                            <a href="{{ route('admin.subscriptions.show', $item->subscription_id) }}" class="text-sm font-medium text-purple-700 hover:underline">{{ $item->subscription_number }}</a>
                        @else
                            <div class="text-sm font-medium">{{ $item->subscription_number }}</div>
                        @endif
                        <div class="text-xs text-gray-500">
                            {{ $item->coupon_code }} &middot; {{ trans_choice('affiliate.frequency', $item->frequency_months, ['count' => $item->frequency_months]) }}
                        </div>
                    </td>
                    @if($isAdmin)
                    <td class="px-4 py-4 whitespace-nowrap text-sm">
                        {{ $customers->get($item->subscription_id) ?? '—' }}
                    </td>
                    @endif
                    <td class="px-4 py-4 whitespace-nowrap">
                        <span class="px-2 py-0.5 text-xs font-medium rounded-full {{ $badges[$item->state] }}">{{ __('affiliate.state_'.$item->state) }}</span>
                        <div class="text-xs text-gray-500 mt-1">
                            @if($ended)
                                {{ $item->started_at?->format('d.m.Y') }} – {{ $item->ended_at?->format('d.m.Y') }}
                            @else
                                {{ __('affiliate.since_date', ['date' => $item->started_at?->format('d.m.Y')]) }}
                            @endif
                        </div>
                        @if($item->paused_until)
                            <div class="text-xs text-amber-700">{{ __('affiliate.paused_until', ['date' => $item->paused_until->format('d.m.Y')]) }}</div>
                        @endif
                    </td>
                    <td class="px-4 py-4 whitespace-nowrap text-right">
                        <div class="text-sm">{{ $item->rewarded_payments }}</div>
                        @if($item->followup_payments > 0)
                            <div class="text-xs text-gray-500">
                                {{ __('affiliate.tier_split', ['initial' => $item->rewarded_payments - $item->followup_payments, 'followup' => $item->followup_payments]) }}
                            </div>
                        @endif
                    </td>
                    <td class="px-4 py-4 whitespace-nowrap text-sm text-right {{ $ended ? '' : 'font-medium' }}">
                        {{ $money($item->total_earned, $item->currency) }}
                    </td>
                    <td class="px-4 py-4 whitespace-nowrap">
                        @if($item->current_tier)
                            <div class="text-sm">
                                <span class="font-medium">{{ $money($item->current_rate, $item->currency) }}</span>
                                @if($item->next_reward_date)
                                    <span class="text-gray-500">&middot; {{ $item->next_reward_date->format('d.m.Y') }}</span>
                                @endif
                            </div>
                            @if($item->state === 'paused')
                                <div class="text-xs text-amber-700">{{ __('affiliate.after_pause') }}</div>
                            @endif
                            <div class="text-xs {{ $item->current_tier === 'followup' ? 'text-blue-600' : 'text-green-600' }}">
                                @if($item->current_tier === 'followup')
                                    {{ __('affiliate.tier_followup') }}
                                @elseif($item->is_unlimited)
                                    {{ __('affiliate.reward_every_shipment') }}
                                @elseif($item->has_followup)
                                    {{ trans_choice('affiliate.remaining_then_followup', $item->remaining_initial, [
                                        'count' => $item->remaining_initial,
                                        'followup' => $money($item->followup_rate, $item->currency),
                                    ]) }}
                                @else
                                    {{ trans_choice('affiliate.remaining_then_end', $item->remaining_initial, ['count' => $item->remaining_initial]) }}
                                @endif
                            </div>
                        @elseif(! $ended && $item->frequency_months > 0)
                            {{-- Předplatné běží, ale počet odměněných rozesílek je vyčerpaný --}}
                            <span class="text-sm text-gray-400">{{ __('affiliate.no_further_reward') }}</span>
                        @else
                            {{-- Skončené předplatné nebo jednorázový box – další platba nepřijde --}}
                            <span class="text-sm text-gray-400">&mdash;</span>
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        @endforeach
    </table>
</div>
@else
<div class="p-8 text-center">
    <p class="text-gray-900 font-medium">{{ __('affiliate.no_subscriptions') }}</p>
    <p class="text-sm text-gray-500 mt-1">{{ __('affiliate.no_subscriptions_text') }}</p>
</div>
@endif
