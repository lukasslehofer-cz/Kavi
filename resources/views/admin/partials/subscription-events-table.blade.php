{{-- Tabulka událostí předplatných. Očekává $events (s načteným subscription a user) a volitelně $emptyText. --}}
<div class="overflow-x-auto">
    <table class="w-full">
        <thead class="bg-gray-50">
            <tr>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Kdy</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Událost</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Zákazník</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Důvod</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Kdo</th>
            </tr>
        </thead>
        <tbody class="bg-white divide-y divide-gray-200">
            @forelse($events as $event)
            <tr class="hover:bg-gray-50 transition-colors">
                <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                    {{ $event->occurred_at->format('d.m.Y H:i') }}
                </td>
                <td class="px-4 py-3 whitespace-nowrap">
                    @include('admin.partials.subscription-event-badge', ['event' => $event])
                </td>
                <td class="px-4 py-3 text-sm">
                    @if($event->subscription)
                    <a href="{{ route('admin.subscriptions.show', $event->subscription) }}" class="font-medium text-gray-900 hover:text-blue-700 whitespace-nowrap">
                        {{ $event->user->name ?? 'Neznámý zákazník' }}
                    </a>
                    <div class="text-xs text-gray-500 font-mono whitespace-nowrap">{{ $event->subscription->subscription_number ?? '#'.$event->subscription_id }}</div>
                    @else
                    <span class="text-gray-500">#{{ $event->subscription_id }}</span>
                    @endif
                </td>
                <td class="px-4 py-3 text-sm text-gray-700">
                    {{ $event->reasonLabel() ?? '–' }}
                    @if(! empty($event->meta['paused_iterations']) && in_array($event->type, ['paused', 'pause_extended'], true))
                    <div class="text-xs text-gray-500">
                        Vynechá {{ $event->meta['paused_iterations'] }}× rozesílku{{ ! empty($event->meta['paused_until_date']) ? ', do '.\Illuminate\Support\Carbon::parse($event->meta['paused_until_date'])->format('d.m.Y') : '' }}
                    </div>
                    @endif
                </td>
                <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-600">
                    {{ $event->sourceLabel() }}
                    @if(! empty($event->meta['email_log_id']))
                    <span class="text-xs text-gray-400" title="Doplněno zpětně z odeslaného e-mailu">(z e-mailu)</span>
                    @elseif(! empty($event->meta['backfilled']))
                    <span class="text-xs text-gray-400" title="Doplněno zpětně podle data založení">(doplněno)</span>
                    @endif
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="5" class="px-6 py-10 text-center text-sm text-gray-500">
                    {{ $emptyText ?? 'Žádné události' }}
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>
</div>
