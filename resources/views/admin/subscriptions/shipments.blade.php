@extends('layouts.admin')

@section('title', 'Rozesílka předplatných')

@section('content')
<div class="p-6">
    <!-- Header -->
    <div class="mb-8 flex items-center justify-between">
        <div>
            <h1 class="text-3xl font-bold text-gray-900">Rozesílka {{ $targetDate->format('d.m.Y') }}</h1>
            <p class="text-gray-600 mt-1">Seznam předplatných k rozeslání</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('admin.subscriptions.packing', ['date' => $targetDate->format('Y-m-d')]) }}" class="inline-flex items-center gap-2 px-4 py-2 bg-gray-900 text-white text-sm font-medium rounded-lg hover:bg-gray-800 transition-colors">
                Balení
            </a>
            <a href="{{ route('admin.subscriptions.index') }}" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                Všechna předplatná
            </a>
        </div>
    </div>

    <!-- Stats Grid -->
    <div class="grid grid-cols-2 md:grid-cols-6 gap-4 mb-8">
        <!-- Celkem k rozeslání - Extended with breakdown -->
        <div class="relative overflow-hidden bg-gradient-to-br from-blue-500 to-blue-600 rounded-xl p-6 text-white shadow-sm md:col-span-2">
            <div class="relative z-10">
                <!-- Main total -->
                <div class="flex items-baseline gap-2 mb-3">
                    <p class="text-4xl font-bold">{{ $stats['total'] }}</p>
                    <p class="text-2xl font-semibold text-white/80">({{ $nextMonthStats['total'] }})</p>
                </div>
                <p class="text-sm text-white/80 mb-3">Celkem k rozeslání</p>

                <!-- Box size breakdown -->
                <div class="flex flex-wrap gap-3 text-xs border-t border-white/20 pt-3">
                    <div class="flex items-center gap-1.5">
                        <span class="font-semibold text-white/90">M Box:</span>
                        <span class="font-bold">{{ $stats['m_box'] ?? 0 }}</span>
                        <span class="text-white/70">({{ $nextMonthStats['m_box'] ?? 0 }})</span>
                    </div>
                    <div class="text-white/40">|</div>
                    <div class="flex items-center gap-1.5">
                        <span class="font-semibold text-white/90">L Box:</span>
                        <span class="font-bold">{{ $stats['l_box'] ?? 0 }}</span>
                        <span class="text-white/70">({{ $nextMonthStats['l_box'] ?? 0 }})</span>
                    </div>
                    <div class="text-white/40">|</div>
                    <div class="flex items-center gap-1.5">
                        <span class="font-semibold text-white/90">XL Box:</span>
                        <span class="font-bold">{{ $stats['xl_box'] ?? 0 }}</span>
                        <span class="text-white/70">({{ $nextMonthStats['xl_box'] ?? 0 }})</span>
                    </div>
                </div>
            </div>
            <div class="absolute top-0 right-0 w-32 h-32 bg-white/10 rounded-full -mr-16 -mt-16"></div>
        </div>

        <!-- Frequency cards -->
        <div class="bg-white rounded-xl p-6 shadow-sm border border-gray-200">
            <div class="flex items-baseline gap-2">
                <p class="text-3xl font-bold text-gray-900">{{ $stats['one_time'] ?? 0 }}</p>
                <p class="text-xl font-semibold text-gray-500">({{ $nextMonthStats['one_time'] ?? 0 }})</p>
            </div>
            <p class="text-sm text-gray-600 mt-1">Jednorázově</p>

            <!-- Coffee slots breakdown: E1, F1 -->
            <div class="mt-3 pt-3 border-t border-gray-200">
                <div class="flex flex-wrap gap-2 text-xs">
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">E1:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['e1'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['e1'] ?? 0 }})</span>
                    </div>
                    <div class="text-gray-300">|</div>
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">F1:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['f1'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['f1'] ?? 0 }})</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="bg-white rounded-xl p-6 shadow-sm border border-gray-200">
            <div class="flex items-baseline gap-2">
                <p class="text-3xl font-bold text-gray-900">{{ $stats['monthly'] }}</p>
                <p class="text-xl font-semibold text-gray-500">({{ $nextMonthStats['monthly'] }})</p>
            </div>
            <p class="text-sm text-gray-600 mt-1">Měsíční</p>

            <!-- Coffee slots breakdown: E2, F2 -->
            <div class="mt-3 pt-3 border-t border-gray-200">
                <div class="flex flex-wrap gap-2 text-xs">
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">E2:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['e2'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['e2'] ?? 0 }})</span>
                    </div>
                    <div class="text-gray-300">|</div>
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">F2:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['f2'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['f2'] ?? 0 }})</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="bg-white rounded-xl p-6 shadow-sm border border-gray-200">
            <div class="flex items-baseline gap-2">
                <p class="text-3xl font-bold text-gray-900">{{ $stats['bimonthly'] }}</p>
                <p class="text-xl font-semibold text-gray-500">({{ $nextMonthStats['bimonthly'] }})</p>
            </div>
            <p class="text-sm text-gray-600 mt-1">Jednou za 2 měsíce</p>

            <!-- Coffee slots breakdown: E3, F3 -->
            <div class="mt-3 pt-3 border-t border-gray-200">
                <div class="flex flex-wrap gap-2 text-xs">
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">E3:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['e3'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['e3'] ?? 0 }})</span>
                    </div>
                    <div class="text-gray-300">|</div>
                    <div class="flex items-center gap-1">
                        <span class="text-gray-600">F3:</span>
                        <span class="font-semibold text-gray-900">{{ $stats['f3'] ?? 0 }}</span>
                        <span class="text-gray-500">({{ $nextMonthStats['f3'] ?? 0 }})</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="bg-white rounded-xl p-6 shadow-sm border border-gray-200">
            <div class="flex items-baseline gap-2">
                <p class="text-3xl font-bold text-gray-900">{{ $stats['quarterly'] }}</p>
                <p class="text-xl font-semibold text-gray-500">({{ $nextMonthStats['quarterly'] }})</p>
            </div>
            <p class="text-sm text-gray-600 mt-1">Jednou za 3 měsíce</p>

            <!-- Coffee slots breakdown: Decaf only -->
            <div class="mt-3 pt-3 border-t border-gray-200">
                <div class="flex items-center gap-1 text-xs">
                    <span class="text-gray-600">Decaf:</span>
                    <span class="font-semibold text-gray-900">{{ $stats['d'] ?? 0 }}</span>
                    <span class="text-gray-500">({{ $nextMonthStats['d'] ?? 0 }})</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Coffee Usage Statistics -->
    @if(!empty($coffeeUsage))
    <div class="bg-white rounded-xl p-6 shadow-sm border border-gray-200 mb-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-xl font-bold text-gray-900 flex items-center gap-2">
                <svg class="w-6 h-6 text-gray-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                </svg>
                Spotřeba káv pro rozesílku {{ $targetDate->format('d.m.Y') }}
            </h2>
            <form action="{{ route('admin.subscriptions.recalculate-reservations') }}" method="POST" class="inline">
                @csrf
                <input type="hidden" name="year" value="{{ $targetDate->year }}">
                <input type="hidden" name="month" value="{{ $targetDate->month }}">
                <button type="submit" onclick="return confirm('Opravdu chcete přepočítat rezervace káv? Toto může trvat několik sekund.')" 
                        class="inline-flex items-center gap-2 px-3 py-1.5 bg-gray-100 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-200 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                    </svg>
                    Přepočítat rezervace
                </button>
            </form>
        </div>
        
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold text-gray-900">Káva</th>
                        <th class="px-4 py-3 text-left font-semibold text-gray-900">Pražírna</th>
                        <th class="px-4 py-3 text-left font-semibold text-gray-900">Sloty</th>
                        <th class="px-4 py-3 text-right font-semibold text-gray-900">Rezervováno</th>
                        <th class="px-4 py-3 text-right font-semibold text-gray-900">Zbývá</th>
                        <th class="px-4 py-3 text-center font-semibold text-gray-900">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @foreach($coffeeUsage as $usage)
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3">
                            <div class="font-medium text-gray-900">{{ $usage['product_name'] }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="text-sm text-gray-600">{{ $usage['roastery_name'] }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-1">
                                @foreach($usage['slots'] as $slot)
                                    <span class="inline-flex items-center px-2 py-1 rounded text-xs font-medium bg-blue-100 text-blue-800">
                                        {{ $slot }}
                                    </span>
                                @endforeach
                            </div>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <span class="font-semibold text-blue-600">{{ $usage['reserved'] }}</span>
                            <span class="text-gray-600"> ks</span>
                        </td>
                        <td class="px-4 py-3 text-right">
                            <span class="font-semibold {{ $usage['stock'] <= 0 ? 'text-red-600' : ($usage['stock'] < 10 ? 'text-orange-600' : 'text-green-600') }}">
                                {{ $usage['stock'] }}
                            </span>
                            <span class="text-gray-600"> ks</span>
                        </td>
                        <td class="px-4 py-3 text-center">
                            @if($usage['status'] === 'ok')
                                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                    <svg class="w-4 h-4 mr-1" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                    </svg>
                                    OK
                                </span>
                            @else
                                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium bg-red-100 text-red-800">
                                    <svg class="w-4 h-4 mr-1" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
                                    </svg>
                                    NEDOSTATEK
                                </span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        
        @if(empty($coffeeUsage))
        <div class="text-center py-8 text-gray-500">
            <svg class="w-16 h-16 mx-auto mb-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4"/>
            </svg>
            <p class="text-lg font-medium">Žádné rezervace káv</p>
            <p class="text-sm mt-1">Pro tuto rozesílku zatím nejsou nakonfigurované sloty káv nebo nejsou žádná aktivní předplatná.</p>
        </div>
        @endif
    </div>
    @elseif(isset($schedule) && !$schedule->hasCoffeeSlotsConfigured())
    <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-6 mb-6">
        <div class="flex items-start gap-3">
            <svg class="w-6 h-6 text-yellow-600 flex-shrink-0 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
            </svg>
            <div>
                <h3 class="font-bold text-yellow-900 text-lg mb-1">Sloty káv nejsou nakonfigurované</h3>
                <p class="text-yellow-800 text-sm">Pro tuto rozesílku zatím nejsou vyplněné sloty káv měsíce. Přejděte do <a href="{{ route('admin.subscription-config.index') }}" class="underline font-medium">konfigurace harmonogramu</a> a nastavte kávy pro jednotlivé sloty (E1, E2, E3, F1, F2, F3, D).</p>
            </div>
        </div>
    </div>
    @endif

    <!-- Date Selector -->
    <div class="bg-white rounded-xl p-6 mb-6 shadow-sm border border-gray-200">
        <form action="{{ route('admin.subscriptions.shipments') }}" method="GET" class="flex items-end gap-4">
            <div class="flex-1 max-w-xs">
                <label class="block text-sm font-medium text-gray-700 mb-2">Zobrazit rozesílku pro:</label>
                <input 
                    type="date" 
                    name="date" 
                    value="{{ $targetDate->format('Y-m-d') }}" 
                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                >
            </div>
            <button type="submit" class="px-4 py-2 bg-gray-900 text-white text-sm font-medium rounded-lg hover:bg-gray-800 transition-colors">Zobrazit</button>
        </form>
        <p class="flex items-center gap-2 text-sm text-gray-600 mt-4 bg-blue-50 p-3 rounded-lg">
            <svg class="w-5 h-5 text-blue-600 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
            </svg>
            <span>Rozesílka probíhá vždy <strong>20. den v měsíci</strong>. Zobrazují se jen předplatná, která mají být odeslána v daném termínu podle frekvence.</span>
        </p>
    </div>

    <!-- Subscriptions Table -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200">
        <div class="overflow-x-auto">
            <form id="shipments-form" action="{{ route('admin.subscriptions.send-to-packeta') }}" method="POST">
                @csrf
                <input type="hidden" name="target_date" value="{{ $targetDate->format('Y-m-d') }}">
                <table class="w-full">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-6 py-3 text-left">
                                <input type="checkbox" id="select-all" class="w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                            </th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Zákazník</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Konfigurace</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Frekvence</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Výdejní místo</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Rozměry balíku</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Faktura</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Stav</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Poslední dodávka</th>
                            <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Akce</th>
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        @forelse($subscriptions as $subscription)
                        @php
                            $shipment = $subscription->shipments->first();
                        @endphp
                        <tr class="hover:bg-gray-50 transition-colors {{ $shipment && $shipment->isSent() ? 'bg-green-50' : '' }}">
                            <td class="px-6 py-4 whitespace-nowrap">
                                @if(!$shipment || !$shipment->isSent())
                                <input type="checkbox" name="subscription_ids[]" value="{{ $subscription->id }}" class="shipment-checkbox w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500">
                                @endif
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <span class="font-mono text-sm font-medium text-gray-900">{{ $subscription->subscription_number ?? '#' . $subscription->id }}</span>
                            </td>
                        <td class="px-6 py-4">
                            <div class="text-sm">
                                @if($subscription->user)
                                <div class="font-medium text-gray-900">{{ $subscription->user->name }}</div>
                                <div class="text-gray-500 text-xs">{{ $subscription->user->email }}</div>
                                @else
                                <div class="text-gray-500 italic">Host</div>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4">
                            <div class="text-sm">
                                @if($subscription->plan)
                                <div class="font-medium text-gray-900">{{ $subscription->plan->name }}</div>
                                @else
                                @if($subscription->configuration)
                                    @php
                                        $config = is_string($subscription->configuration) 
                                            ? json_decode($subscription->configuration, true) 
                                            : $subscription->configuration;
                                    @endphp
                                    <div class="font-medium text-gray-900">{{ $config['amount'] ?? '' }}× balení</div>
                                    <div class="text-xs text-gray-600">
                                        @if($config['type'] === 'espresso')
                                            Espresso
                                        @elseif($config['type'] === 'filter')
                                            Filter
                                        @else
                                            Mix
                                        @endif
                                        @if(!empty($config['isDecaf']))
                                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-xs font-medium bg-yellow-100 text-yellow-800">Decaf</span>
                                        @endif
                                    </div>
                                @endif
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                            @if($subscription->frequency_months == 0)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-800">
                                <svg class="w-3 h-3 mr-1" fill="currentColor" viewBox="0 0 20 20">
                                    <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/>
                                </svg>
                                Jednorázově
                            </span>
                            @elseif($subscription->frequency_months == 1)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">Měsíční</span>
                            @elseif($subscription->frequency_months == 2)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">2 měsíce</span>
                            @elseif($subscription->frequency_months == 3)
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800">3 měsíce</span>
                            @endif
                        </td>
                        <td class="px-6 py-4">
                            @if($subscription->packeta_point_name)
                            <div class="text-sm">
                                <div class="font-medium text-gray-900">{{ $subscription->packeta_point_name }}</div>
                                <div class="text-xs text-gray-500">ID: {{ $subscription->packeta_point_id }}</div>
                            </div>
                            @else
                            <span class="text-sm text-gray-500">-</span>
                            @endif
                        </td>
                        <td class="px-6 py-4">
                            @if($shipment)
                            <div class="text-sm">
                                <div class="font-medium text-gray-900">{{ $shipment->package_length }}×{{ $shipment->package_width }}×{{ $shipment->package_height }} cm</div>
                                <div class="text-xs text-gray-500">{{ $shipment->package_weight }} kg</div>
                                @if(!$shipment->isSent())
                                <button type="button" onclick="openEditShipmentModal({{ $shipment->id }}, {{ $shipment->package_length }}, {{ $shipment->package_width }}, {{ $shipment->package_height }}, {{ $shipment->package_weight }}, '{{ addslashes($shipment->notes ?? '') }}')" class="text-xs text-blue-600 hover:text-blue-800 mt-1">
                                    Upravit
                                </button>
                                @endif
                            </div>
                            @else
                            <span class="text-sm text-gray-500">-</span>
                            @endif
                        </td>
                        <td class="px-6 py-4">
                            @if($shipment && $shipment->payment)
                            <div class="text-sm">
                                <div class="font-medium text-gray-900">{{ $shipment->payment->invoice_number ?? 'FID ' . $shipment->payment->fakturoid_invoice_id }}</div>
                                @if($shipment->payment->paid_at)
                                <div class="text-xs text-gray-500">Zaplaceno: {{ $shipment->payment->paid_at->format('d.m.Y') }}</div>
                                @endif
                                @if($shipment->payment->invoice_pdf_path)
                                <a href="{{ route('admin.subscription-payment.invoice', $shipment->payment) }}" target="_blank" class="text-xs text-blue-600 hover:text-blue-800">
                                    Stáhnout PDF
                                </a>
                                @endif
                            </div>
                            @else
                            <span class="text-sm text-gray-500">-</span>
                            @endif
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap">
                            @if($shipment && $shipment->isSent())
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                <svg class="w-3 h-3 mr-1" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Podáno
                            </span>
                            @if($shipment->packeta_packet_id)
                            <div class="text-xs text-gray-600 mt-1">ID: {{ $shipment->packeta_packet_id }}</div>
                            @endif
                            @else
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                                Čeká
                            </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-sm text-gray-600">
                            <div class="flex flex-col gap-1">
                                @if($subscription->last_shipment_date)
                                <span>{{ $subscription->last_shipment_date->format('d.m.Y') }}</span>
                                @else
                                <span class="text-gray-500 italic">První dodávka</span>
                                @endif
                                
                                @php
                                    $addonOrders = collect();
                                    if ($subscription->user) {
                                        $addonOrders = $subscription->user->orders()
                                            ->where('shipment_schedule_id', $schedule?->id ?? null)
                                            ->where('shipped_with_subscription', true)
                                            ->where('subscription_id', $subscription->id)
                                            ->get();
                                    }
                                @endphp
                                
                                @if($addonOrders->isNotEmpty())
                                <div class="mt-2 bg-purple-50 border border-purple-200 rounded-lg px-2 py-1.5">
                                    <div class="flex items-center gap-1 text-xs font-medium text-purple-800">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                                        </svg>
                                        Doplňkové zboží ({{ $addonOrders->sum('subscription_addon_slots_used') }} ks)
                                    </div>
                                    <div class="text-xs text-purple-700 mt-1">
                                        @foreach($addonOrders as $addonOrder)
                                            <a href="{{ route('admin.orders.show', $addonOrder) }}" 
                                               class="text-purple-600 hover:underline font-medium">
                                                {{ $addonOrder->order_number }}
                                            </a>{{ !$loop->last ? ', ' : '' }}
                                        @endforeach
                                    </div>
                                </div>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm">
                            <a href="{{ route('admin.subscriptions.show', $subscription) }}" class="text-blue-600 hover:text-blue-800 font-medium">
                                Detail →
                            </a>
                        </td>
                    </tr>
                        @empty
                        <tr>
                            <td colspan="9" class="px-6 py-12 text-center text-gray-500">
                                <svg class="mx-auto h-12 w-12 text-gray-400 mb-3" fill="currentColor" viewBox="0 0 20 20">
                                    <path d="M8 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0zM15 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0z"/>
                                    <path d="M3 4a1 1 0 00-1 1v10a1 1 0 001 1h1.05a2.5 2.5 0 014.9 0H10a1 1 0 001-1V5a1 1 0 00-1-1H3zM14 7a1 1 0 00-1 1v6.05A2.5 2.5 0 0115.95 16H17a1 1 0 001-1v-5a1 1 0 00-.293-.707l-2-2A1 1 0 0015 7h-1z"/>
                                </svg>
                                Pro toto datum není naplánována žádná rozesílka
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </form>
        </div>
    </div>

    @if($subscriptions->isNotEmpty())
    <!-- Export/Print Options -->
    <div class="mt-6 bg-white rounded-xl p-6 shadow-sm border border-gray-200">
        <h3 class="font-semibold text-gray-900 mb-4">Akce</h3>
        <div class="flex gap-3 flex-wrap">
            <button type="button" id="send-to-packeta-btn" class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-lg hover:bg-blue-700 transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                </svg>
                Odeslat vybrané do Packety
            </button>
            <button type="button" id="mark-shipped-manually-btn" class="inline-flex items-center gap-2 px-4 py-2 bg-orange-600 text-white text-sm font-medium rounded-lg hover:bg-orange-700 transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                </svg>
                Označit jako doručené (osobní předání)
            </button>
            <button type="button" id="send-preparing-emails-btn" class="inline-flex items-center gap-2 px-4 py-2 bg-green-600 text-white text-sm font-medium rounded-lg hover:bg-green-700 transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                </svg>
                Poslat email "Připravujeme box"
            </button>
            <button type="button" id="bulk-edit-dimensions-btn" class="inline-flex items-center gap-2 px-4 py-2 bg-gray-700 text-white text-sm font-medium rounded-lg hover:bg-gray-800 transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                </svg>
                Hromadně upravit rozměry
            </button>
            <button onclick="window.print()" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/>
                </svg>
                Tisknout seznam
            </button>
            <button class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50 transition-colors" onclick="alert('Export do CSV bude implementován')">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                </svg>
                Exportovat CSV
            </button>
        </div>
        <p class="flex items-center gap-2 text-sm text-gray-600 mt-4 bg-blue-50 p-3 rounded-lg">
            <svg class="w-5 h-5 text-blue-600 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
            </svg>
            <span>Zaškrtněte zásilky, které chcete odeslat do systému Packeta. Po odeslání budou označeny jako "Podáno".</span>
        </p>
    </div>
    @endif
</div>

<!-- Edit Shipment Modal -->
<div id="editShipmentModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 hidden overflow-y-auto h-full w-full z-50">
    <div class="relative top-20 mx-auto p-5 border w-96 shadow-lg rounded-lg bg-white">
        <div class="mt-3">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-lg font-medium text-gray-900">Upravit rozměry balíku</h3>
                <button type="button" onclick="closeEditShipmentModal()" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            
            <form id="editShipmentForm" class="space-y-4">
                <input type="hidden" id="shipmentId" name="shipment_id">
                
                <div>
                    <label for="package_length" class="block text-sm font-medium text-gray-700">Délka (cm)</label>
                    <input type="number" step="0.01" id="package_length" name="package_length" required
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                
                <div>
                    <label for="package_width" class="block text-sm font-medium text-gray-700">Šířka (cm)</label>
                    <input type="number" step="0.01" id="package_width" name="package_width" required
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                
                <div>
                    <label for="package_height" class="block text-sm font-medium text-gray-700">Výška (cm)</label>
                    <input type="number" step="0.01" id="package_height" name="package_height" required
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                
                <div>
                    <label for="package_weight" class="block text-sm font-medium text-gray-700">Hmotnost (kg)</label>
                    <input type="number" step="0.01" id="package_weight" name="package_weight" required
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>
                
                <div>
                    <label for="notes" class="block text-sm font-medium text-gray-700">Poznámka</label>
                    <textarea id="notes" name="notes" rows="3"
                              class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
                </div>
                
                <div class="flex gap-2 mt-6">
                    <button type="button" onclick="saveShipment()"
                            class="flex-1 bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition-colors">
                        Uložit
                    </button>
                    <button type="button" onclick="closeEditShipmentModal()"
                            class="flex-1 bg-gray-200 text-gray-800 px-4 py-2 rounded-lg hover:bg-gray-300 transition-colors">
                        Zrušit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bulk Edit Dimensions Modal -->
<div id="bulkEditDimensionsModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 hidden overflow-y-auto h-full w-full z-50">
    <div class="relative top-20 mx-auto p-5 border w-96 shadow-lg rounded-lg bg-white">
        <div class="mt-3">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-lg font-medium text-gray-900">Hromadná úprava rozměrů</h3>
                <button type="button" onclick="closeBulkEditDimensionsModal()" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <p class="text-sm text-gray-600 bg-blue-50 p-3 rounded-lg mb-4">
                Změna se použije na <strong id="bulkSelectedCount">0</strong> vybraných zásilek.
                <span class="block mt-1 text-gray-500">Prázdné pole = hodnota zůstane beze změny.</span>
            </p>

            <form id="bulk-dimensions-form" action="{{ route('admin.subscriptions.bulk-update-dimensions') }}" method="POST" class="space-y-4">
                @csrf
                <input type="hidden" name="target_date" value="{{ $targetDate->format('Y-m-d') }}">
                <div id="bulk-selected-ids"></div>

                <div>
                    <label for="bulk_package_length" class="block text-sm font-medium text-gray-700">Délka (cm)</label>
                    <input type="number" step="0.01" id="bulk_package_length" name="package_length"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>

                <div>
                    <label for="bulk_package_width" class="block text-sm font-medium text-gray-700">Šířka (cm)</label>
                    <input type="number" step="0.01" id="bulk_package_width" name="package_width"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>

                <div>
                    <label for="bulk_package_height" class="block text-sm font-medium text-gray-700">Výška (cm)</label>
                    <input type="number" step="0.01" id="bulk_package_height" name="package_height"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>

                <div>
                    <label for="bulk_package_weight" class="block text-sm font-medium text-gray-700">Hmotnost (kg)</label>
                    <input type="number" step="0.01" id="bulk_package_weight" name="package_weight"
                           class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500">
                </div>

                <div>
                    <label for="bulk_notes" class="block text-sm font-medium text-gray-700">Poznámka</label>
                    <textarea id="bulk_notes" name="notes" rows="2"
                              class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"></textarea>
                </div>

                <div class="flex gap-2 mt-6">
                    <button type="submit" id="bulk-dimensions-submit"
                            class="flex-1 bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition-colors">
                        Uložit u vybraných
                    </button>
                    <button type="button" onclick="closeBulkEditDimensionsModal()"
                            class="flex-1 bg-gray-200 text-gray-800 px-4 py-2 rounded-lg hover:bg-gray-300 transition-colors">
                        Zrušit
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openEditShipmentModal(shipmentId, length, width, height, weight, notes) {
    document.getElementById('shipmentId').value = shipmentId;
    document.getElementById('package_length').value = length;
    document.getElementById('package_width').value = width;
    document.getElementById('package_height').value = height;
    document.getElementById('package_weight').value = weight;
    document.getElementById('notes').value = notes || '';
    document.getElementById('editShipmentModal').classList.remove('hidden');
}

function closeEditShipmentModal() {
    document.getElementById('editShipmentModal').classList.add('hidden');
}

function closeBulkEditDimensionsModal() {
    document.getElementById('bulkEditDimensionsModal').classList.add('hidden');
}

async function saveShipment() {
    const shipmentId = document.getElementById('shipmentId').value;
    const formData = {
        package_length: parseFloat(document.getElementById('package_length').value),
        package_width: parseFloat(document.getElementById('package_width').value),
        package_height: parseFloat(document.getElementById('package_height').value),
        package_weight: parseFloat(document.getElementById('package_weight').value),
        notes: document.getElementById('notes').value,
    };
    
    try {
        const response = await fetch(`/admin/subscription-shipments/${shipmentId}`, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
            body: JSON.stringify(formData)
        });
        
        const data = await response.json();
        
        if (data.success) {
            alert(data.message);
            closeEditShipmentModal();
            location.reload(); // Refresh to show updated data
        } else {
            alert(data.message || 'Chyba při ukládání');
        }
    } catch (error) {
        console.error('Error:', error);
        alert('Nastala chyba při ukládání dat');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    // Select all checkbox functionality
    const selectAllCheckbox = document.getElementById('select-all');
    const shipmentCheckboxes = document.querySelectorAll('.shipment-checkbox');
    const sendButton = document.getElementById('send-to-packeta-btn');
    const shipmentsForm = document.getElementById('shipments-form');

    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function() {
            shipmentCheckboxes.forEach(checkbox => {
                checkbox.checked = selectAllCheckbox.checked;
            });
        });
    }

    // Send to Packeta button
    if (sendButton) {
        sendButton.addEventListener('click', function() {
            const checkedBoxes = document.querySelectorAll('.shipment-checkbox:checked');
            
            if (checkedBoxes.length === 0) {
                alert('Prosím vyberte alespoň jednu zásilku k odeslání.');
                return;
            }

            const count = checkedBoxes.length;
            const message = `Opravdu chcete odeslat ${count} ${count === 1 ? 'zásilku' : (count < 5 ? 'zásilky' : 'zásilek')} do systému Packeta?`;
            
            if (confirm(message)) {
                // Show loading state
                sendButton.disabled = true;
                sendButton.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Odesílání...';
                
                shipmentsForm.submit();
            }
        });
    }

    // Send preparing emails button
    const sendPreparingEmailsBtn = document.getElementById('send-preparing-emails-btn');
    if (sendPreparingEmailsBtn) {
        sendPreparingEmailsBtn.addEventListener('click', function() {
            const checkedBoxes = document.querySelectorAll('.shipment-checkbox:checked');
            
            if (checkedBoxes.length === 0) {
                alert('Prosím vyberte alespoň jedno předplatné pro odeslání emailu.');
                return;
            }

            const count = checkedBoxes.length;
            const message = `Opravdu chcete odeslat email "Připravujeme váš kávový box" na ${count} ${count === 1 ? 'předplatné' : (count < 5 ? 'předplatná' : 'předplatných')}?`;
            
            if (confirm(message)) {
                // Show loading state
                sendPreparingEmailsBtn.disabled = true;
                sendPreparingEmailsBtn.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Odesílání emailů...';
                
                // Change form action to preparing emails endpoint
                const originalAction = shipmentsForm.action;
                shipmentsForm.action = '{{ route('admin.subscriptions.send-preparing-emails') }}';
                shipmentsForm.submit();
                
                // Restore original action (in case submit is prevented)
                shipmentsForm.action = originalAction;
            }
        });
    }

    // Mark as shipped manually button
    const markShippedManuallyBtn = document.getElementById('mark-shipped-manually-btn');
    if (markShippedManuallyBtn) {
        markShippedManuallyBtn.addEventListener('click', function() {
            const checkedBoxes = document.querySelectorAll('.shipment-checkbox:checked');

            if (checkedBoxes.length === 0) {
                alert('Prosím vyberte alespoň jednu zásilku.');
                return;
            }

            const count = checkedBoxes.length;
            const message = `Opravdu chcete označit ${count} ${count === 1 ? 'zásilku' : (count < 5 ? 'zásilky' : 'zásilek')} jako doručené (osobní předání)?\n\nZákazníkům bude odeslán email o doručení.`;

            if (confirm(message)) {
                // Show loading state
                markShippedManuallyBtn.disabled = true;
                markShippedManuallyBtn.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Zpracování...';

                // Change form action to manual shipment endpoint
                const originalAction = shipmentsForm.action;
                shipmentsForm.action = '{{ route('admin.subscriptions.mark-shipped-manually') }}';
                shipmentsForm.submit();

                // Restore original action (in case submit is prevented)
                shipmentsForm.action = originalAction;
            }
        });
    }

    // Bulk edit dimensions - vlastní formulář, aby se rozměrová pole neposílala
    // s ostatními hromadnými akcemi (Packeta, osobní předání, emaily).
    const bulkEditBtn = document.getElementById('bulk-edit-dimensions-btn');
    const bulkForm = document.getElementById('bulk-dimensions-form');

    if (bulkEditBtn && bulkForm) {
        bulkEditBtn.addEventListener('click', function() {
            const checkedBoxes = document.querySelectorAll('.shipment-checkbox:checked');

            if (checkedBoxes.length === 0) {
                alert('Prosím vyberte alespoň jednu zásilku.');
                return;
            }

            document.getElementById('bulkSelectedCount').textContent = checkedBoxes.length;
            document.getElementById('bulkEditDimensionsModal').classList.remove('hidden');
        });

        bulkForm.addEventListener('submit', function(event) {
            const checkedBoxes = document.querySelectorAll('.shipment-checkbox:checked');
            const hasValue = ['bulk_package_length', 'bulk_package_width', 'bulk_package_height', 'bulk_package_weight', 'bulk_notes']
                .some(id => document.getElementById(id).value.trim() !== '');

            if (checkedBoxes.length === 0) {
                event.preventDefault();
                alert('Prosím vyberte alespoň jednu zásilku.');
                return;
            }

            if (!hasValue) {
                event.preventDefault();
                alert('Vyplňte alespoň jeden rozměr, hmotnost nebo poznámku.');
                return;
            }

            // Znovu poskládat ID vybraných předplatných (kontejner nejdřív vyprázdnit,
            // aby se při opakovaném otevření modalu nesčítala).
            const idsContainer = document.getElementById('bulk-selected-ids');
            idsContainer.innerHTML = '';
            checkedBoxes.forEach(checkbox => {
                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'subscription_ids[]';
                hidden.value = checkbox.value;
                idsContainer.appendChild(hidden);
            });

            const submitBtn = document.getElementById('bulk-dimensions-submit');
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<svg class="animate-spin h-5 w-5 inline-block mr-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>Ukládám...';
        });
    }

});
</script>

<style>
@media print {
    .btn, nav, header, footer {
        display: none !important;
    }
}
</style>
@endsection

