@extends('layouts.admin')

@section('title', 'Aktivita předplatných - Admin Panel')

@section('content')
@php
    $periodLabels = [7 => '7 dní', 30 => '30 dní', 90 => '90 dní', 365 => 'Rok', 0 => 'Celá historie'];
    $baseParams = array_filter(['obdobi' => $days, 'zdroj' => $source, 'hledat' => $search !== '' ? $search : null], fn ($v) => $v !== null);
    $totalCount = $typeCounts->sum();
@endphp
<div class="p-6">
    <div class="mb-6">
        <h1 class="text-3xl font-bold text-gray-900">Aktivita předplatných</h1>
        <p class="text-gray-600 mt-1">Nová předplatná, zrušení, pauzy, obnovení a neúspěšné platby</p>
    </div>

    <!-- Filtry -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-6">
        <form action="{{ route('admin.activity.index') }}" method="GET" class="flex flex-wrap gap-4">
            @if($type)
            <input type="hidden" name="typ" value="{{ $type }}">
            @endif
            <div class="flex-1 min-w-[200px]">
                <label class="block text-sm font-medium text-gray-700 mb-2">Hledat</label>
                <input type="text" name="hledat" value="{{ $search }}" placeholder="Jméno, e-mail nebo číslo předplatného"
                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
            </div>
            <div class="min-w-[150px]">
                <label class="block text-sm font-medium text-gray-700 mb-2">Období</label>
                <select name="obdobi" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    @foreach(\App\Http\Controllers\Admin\ActivityController::PERIODS as $period)
                    <option value="{{ $period }}" @selected($period === $days)>{{ $periodLabels[$period] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="min-w-[150px]">
                <label class="block text-sm font-medium text-gray-700 mb-2">Kdo</label>
                <select name="zdroj" class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                    <option value="">Všichni</option>
                    @foreach(\App\Models\SubscriptionEvent::SOURCES as $sourceOption)
                    <option value="{{ $sourceOption }}" @selected($sourceOption === $source)>{{ \App\Models\SubscriptionEvent::sourceLabelFor($sourceOption) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="flex items-end gap-2">
                <button type="submit" class="px-4 py-2 bg-gray-900 text-white text-sm font-medium rounded-lg hover:bg-gray-800 transition-colors">
                    Filtrovat
                </button>
                @if($type || $source || $search !== '' || $days !== 30)
                <a href="{{ route('admin.activity.index') }}" class="px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                    Zrušit
                </a>
                @endif
            </div>
        </form>

        <!-- Typy událostí -->
        <div class="flex flex-wrap gap-2 mt-5">
            <a href="{{ route('admin.activity.index', $baseParams) }}"
               class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full text-sm font-medium border transition-colors {{ $type === null ? 'bg-gray-900 text-white border-gray-900' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' }}">
                Vše <span class="{{ $type === null ? 'text-white/70' : 'text-gray-400' }}">{{ $totalCount }}</span>
            </a>
            @foreach(\App\Models\SubscriptionEvent::TYPES as $typeOption)
            @php $count = (int) ($typeCounts[$typeOption] ?? 0); @endphp
            @if($count > 0 || $type === $typeOption)
            <a href="{{ route('admin.activity.index', $baseParams + ['typ' => $typeOption]) }}"
               class="inline-flex items-center gap-2 px-3 py-1.5 rounded-full text-sm font-medium border transition-colors {{ $type === $typeOption ? 'bg-gray-900 text-white border-gray-900' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50' }}">
                {{ \App\Models\SubscriptionEvent::typeLabelFor($typeOption) }} <span class="{{ $type === $typeOption ? 'text-white/70' : 'text-gray-400' }}">{{ $count }}</span>
            </a>
            @endif
            @endforeach
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200">
        @include('admin.partials.subscription-events-table', [
            'events' => $events,
            'emptyText' => 'Žádné události pro zvolený filtr.',
        ])
        @if($events->hasPages())
        <div class="px-6 py-4 border-t border-gray-200">
            {{ $events->links() }}
        </div>
        @endif
    </div>

    <p class="text-xs text-gray-500 mt-4">
        Události se zapisují od 3. 12. 2026. Starší zrušení a pauzy jsou doplněné z odeslaných e-mailů
        (označené „z e-mailu“), obnovení z pauzy a ruční změny stavu z doby před tím v historii nejsou.
    </p>
</div>
@endsection
