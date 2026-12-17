@extends('layouts.admin')

@section('title', 'Balení rozesílky')

@section('content')
<div class="p-4 sm:p-6">
    <!-- Header -->
    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl sm:text-3xl font-bold text-gray-900">Balení {{ $targetDate->format('d.m.Y') }}</h1>
            <p class="text-gray-600 mt-1">Složení boxů, letáky CZ / EN a postup kompletace</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="{{ route('admin.subscriptions.packing', ['date' => $previousDate->format('Y-m-d')]) }}" class="inline-flex items-center px-3 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50" title="Předchozí měsíc">&larr;</a>
            <a href="{{ route('admin.subscriptions.packing', ['date' => $nextDate->format('Y-m-d')]) }}" class="inline-flex items-center px-3 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50" title="Další měsíc">&rarr;</a>
            <a href="{{ route('admin.subscriptions.shipments', ['date' => $targetDate->format('Y-m-d')]) }}" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50">
                Zpět na Rozesílku
            </a>
        </div>
    </div>

    @if(!$schedule)
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4 text-yellow-800 text-sm">
            Pro tento měsíc není v harmonogramu žádná rozesílka.
        </div>
    @else
    @if(!$state['schedule']['slots_configured'])
        <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-4 text-yellow-800 text-sm mb-6">
            Pro tuto rozesílku zatím nejsou vyplněné sloty káv měsíce, složení boxů proto nejde spočítat.
            Nastavte je v <a href="{{ route('admin.subscription-config.index') }}" class="underline font-medium">konfiguraci harmonogramu</a>.
        </div>
    @endif

    <div id="packing-error" class="hidden mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-lg text-sm"></div>

    <!-- Stats -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-6">
        <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200">
            <p class="text-sm text-gray-600">Zabaleno</p>
            <p class="text-2xl font-bold text-gray-900" id="stat-packed">–</p>
        </div>
        <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200">
            <p class="text-sm text-gray-600">Sáčků kávy</p>
            <p class="text-2xl font-bold text-gray-900" id="stat-bags">–</p>
        </div>
        <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200">
            <p class="text-sm text-gray-600">Letáky CZ</p>
            <p class="text-2xl font-bold text-gray-900" id="stat-cs">–</p>
        </div>
        <div class="bg-white rounded-xl p-4 shadow-sm border border-blue-200">
            <p class="text-sm text-blue-700">Letáky EN</p>
            <p class="text-2xl font-bold text-blue-800" id="stat-en">–</p>
            <p class="text-xs text-blue-700" id="stat-en-boxes"></p>
        </div>
    </div>

    <!-- Summary per coffee -->
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6">
        <div class="flex flex-wrap items-center justify-between gap-3 px-4 sm:px-6 py-4 border-b border-gray-200">
            <div>
                <h2 class="text-lg font-bold text-gray-900">Kávy a letáky k tisku</h2>
                <p class="text-sm text-gray-600" id="lock-note"></p>
            </div>
            <button type="button" id="lock-button" class="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium rounded-lg"></button>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-gray-600">
                    <tr>
                        <th class="px-3 sm:px-6 py-2 text-left font-medium">Káva</th>
                        <th class="px-2 sm:px-3 py-2 text-right font-medium">Sáčky</th>
                        <th class="px-2 sm:px-3 py-2 text-right font-medium" title="Kolik sáčků máte fyzicky k dispozici – jen pro tuto bilanci, sklad e-shopu se nemění">Mám</th>
                        <th class="px-2 sm:px-3 py-2 text-right font-medium">Rozdíl</th>
                        <th class="px-2 sm:px-3 py-2 text-right font-medium" title="Letáky CZ (kavi.cz a kavibox.sk)"><span class="hidden sm:inline">Letáky </span>CZ</th>
                        <th class="px-2 sm:px-6 py-2 text-right font-medium text-blue-700" title="Letáky EN (kavibox.com)"><span class="hidden sm:inline">Letáky </span>EN</th>
                    </tr>
                </thead>
                <tbody id="summary-body" class="divide-y divide-gray-100"></tbody>
            </table>
        </div>
        <p class="px-4 sm:px-6 py-3 text-xs text-gray-500 border-t border-gray-100">
            Leták je jeden na každou různou kávu v boxu. CZ dostávají kavi.cz i kavibox.sk, EN kavibox.com.
            Sloupec „Mám“ slouží jen pro bilanci, sklad v e-shopu nemění.
        </p>
    </div>

    <!-- Filters -->
    <div class="flex flex-wrap items-center gap-2 mb-3">
        <button type="button" data-filter="en" class="filter-button px-3 py-1.5 text-sm font-medium rounded-lg border border-gray-300 bg-white text-gray-700">Jen EN</button>
        <button type="button" data-filter="unpacked" class="filter-button px-3 py-1.5 text-sm font-medium rounded-lg border border-gray-300 bg-white text-gray-700">Skrýt zabalené</button>
        <button type="button" data-filter="changed" class="filter-button px-3 py-1.5 text-sm font-medium rounded-lg border border-gray-300 bg-white text-gray-700">Jen upravené</button>
    </div>

    <!-- Boxes -->
    <div id="groups" class="space-y-4"></div>
    @endif
</div>

@if($schedule)
<script>
(function () {
    const urls = {
        state: @json(route('admin.subscriptions.packing.state', $schedule)),
        phase: @json(route('admin.subscriptions.packing.phase', $schedule)),
        lock: @json(route('admin.subscriptions.packing.lock', $schedule)),
        available: @json(route('admin.subscriptions.packing.available', $schedule)),
        coffees: @json(route('admin.subscriptions.packing.coffees', ['shipment' => '__ID__'])),
    };
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const PHASES = [['coffees', 'Kávy'], ['leaflets', 'Letáky'], ['packed', 'Zabaleno']];

    let state = @json($state);
    let busy = false;
    const filters = { en: false, unpacked: false, changed: false };
    const collapsed = {};

    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const boxWord = (n) => n === 1 ? 'box' : (n > 1 && n < 5 ? 'boxy' : 'boxů');
    const coffeeName = (id) => (state.coffees.find((c) => c.id === id) || {}).name || ('#' + id);

    function showError(message) {
        const box = document.getElementById('packing-error');
        box.textContent = message;
        box.classList.toggle('hidden', !message);
    }

    async function send(url, payload) {
        busy = true;
        showError('');
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(payload),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                showError(data.message || 'Změnu se nepodařilo uložit. Zkuste to znovu.');
                render();
                return;
            }
            state = data;
            render();
        } catch (e) {
            showError('Změnu se nepodařilo uložit, zkontrolujte připojení.');
            render();
        } finally {
            busy = false;
        }
    }

    function renderStats() {
        const s = state.summary;
        const bags = s.coffees.reduce((sum, c) => sum + c.bags, 0);
        const cs = s.coffees.reduce((sum, c) => sum + c.leaflets_cs, 0);
        const en = s.coffees.reduce((sum, c) => sum + c.leaflets_en, 0);
        document.getElementById('stat-packed').textContent = s.phases.packed + ' / ' + s.boxes;
        document.getElementById('stat-bags').textContent = bags;
        document.getElementById('stat-cs').textContent = cs;
        document.getElementById('stat-en').textContent = en;
        document.getElementById('stat-en-boxes').textContent = s.en_boxes ? s.en_boxes + ' ' + boxWord(s.en_boxes) + ' z kavibox.com' : 'žádný box z kavibox.com';

        let rows = s.coffees.map((c) => {
            const diff = c.available === null ? null : c.available - c.bags;
            const diffCell = diff === null ? '<span class="text-gray-400">–</span>'
                : `<span class="font-semibold ${diff < 0 ? 'text-red-600' : 'text-green-700'}">${diff > 0 ? '+' + diff : diff}</span>`;
            return `<tr>
                <td class="px-3 sm:px-6 py-2"><div class="font-medium text-gray-900">${esc(c.name)}</div><div class="text-xs text-gray-500">${esc(c.roastery || '')} · ${esc(c.slots)}</div></td>
                <td class="px-2 sm:px-3 py-2 text-right font-semibold text-gray-900">${c.bags}</td>
                <td class="px-2 sm:px-3 py-2 text-right"><input type="number" min="0" step="1" inputmode="numeric" data-available="${c.id}" value="${c.available ?? ''}" class="w-12 px-1 py-1 text-right border border-gray-300 rounded-md text-sm" aria-label="Mám k dispozici: ${esc(c.name)}"></td>
                <td class="px-2 sm:px-3 py-2 text-right">${diffCell}</td>
                <td class="px-2 sm:px-3 py-2 text-right">${c.leaflets_cs || '–'}</td>
                <td class="px-2 sm:px-6 py-2 text-right font-semibold text-blue-700">${c.leaflets_en || '–'}</td>
            </tr>`;
        }).join('');
        rows += `<tr class="bg-gray-50 font-semibold">
            <td class="px-3 sm:px-6 py-2">Celkem</td><td class="px-2 sm:px-3 py-2 text-right">${bags}</td><td></td><td></td>
            <td class="px-2 sm:px-3 py-2 text-right">${cs}</td><td class="px-2 sm:px-6 py-2 text-right text-blue-700">${en}</td></tr>`;
        if (s.awaiting_payment) {
            rows += `<tr><td colspan="6" class="px-4 sm:px-6 py-2 text-xs text-amber-700">${s.awaiting_payment} ${boxWord(s.awaiting_payment)} ${s.awaiting_payment > 1 && s.awaiting_payment < 5 ? 'čekají' : 'čeká'} na platbu (nezapočítáno).</td></tr>`;
        }
        document.getElementById('summary-body').innerHTML = rows;

        const locked = state.schedule.locked;
        document.getElementById('lock-note').textContent = locked
            ? 'Složení uzavřeno ' + state.schedule.locked_at + '. Počty letáků jsou konečné.'
            : 'Složení je otevřené. Po uzavření budou počty letáků konečné.';
        const lockButton = document.getElementById('lock-button');
        lockButton.textContent = locked ? 'Otevřít složení' : 'Uzavřít složení';
        lockButton.className = 'inline-flex items-center gap-2 px-4 py-2 text-sm font-medium rounded-lg ' + (locked
            ? 'bg-white border border-gray-300 text-gray-700 hover:bg-gray-50'
            : 'bg-gray-900 text-white hover:bg-gray-800');
    }

    function variants(boxes) {
        const counts = {};
        boxes.forEach((b) => {
            const key = b.coffees.map(coffeeName).join(' + ');
            counts[key] = (counts[key] || 0) + 1;
        });
        return Object.entries(counts).map(([k, n]) => n + '× ' + k).join(' · ');
    }

    function boxRow(b) {
        const locked = state.schedule.locked || b.sent;
        const selects = b.coffees.map((id, i) => `
            <select data-box="${b.id}" data-index="${i}" ${locked ? 'disabled' : ''}
                class="max-w-full px-2 py-1.5 text-sm rounded-md border ${id !== b.default[i] ? 'border-blue-500 text-blue-800 bg-blue-50' : 'border-gray-300 text-gray-800 bg-white'} disabled:bg-gray-100 disabled:text-gray-500"
                aria-label="Káva ${i + 1} v boxu ${esc(b.number)}">
                ${state.coffees.map((c) => `<option value="${c.id}" ${c.id === id ? 'selected' : ''}>${esc(c.name)} (${esc(c.slots.join(' '))})</option>`).join('')}
            </select>`).join('');

        const badges = [];
        if (b.lang === 'en') badges.push('<span class="px-2 py-0.5 text-xs font-bold rounded bg-blue-600 text-white">EN</span>');
        if (b.changed) badges.push('<span class="px-2 py-0.5 text-xs font-medium rounded bg-amber-100 text-amber-800">upraveno</span>');
        if (b.awaiting_payment) badges.push('<span class="px-2 py-0.5 text-xs font-medium rounded bg-amber-100 text-amber-800">čeká na platbu</span>');
        if (b.complimentary) badges.push('<span class="px-2 py-0.5 text-xs font-medium rounded bg-gray-100 text-gray-700">zdarma</span>');
        if (b.sent) badges.push('<span class="px-2 py-0.5 text-xs font-medium rounded bg-green-100 text-green-800">podáno</span>');

        const addons = b.addons.length ? `<div class="mt-1 text-xs text-purple-700">Doplňky: ${b.addons.map((a) => `<a href="${esc(a.url)}" class="underline" target="_blank">${esc(a.number)}</a> ${esc(a.items)}`).join('; ')}</div>` : '';
        const warnings = b.warnings.length ? `<div class="mt-1 text-xs text-amber-700">${esc(b.warnings.join(', '))}</div>` : '';
        const reset = b.changed && !locked ? `<button type="button" data-reset="${b.id}" class="text-xs text-gray-500 underline">výchozí</button>` : '';

        const checks = PHASES.map(([key, label]) => `
            <label class="flex flex-col items-center gap-0.5 cursor-pointer" title="${label}${b.phases[key] ? ': ' + esc(b.phases[key]) : ''}">
                <input type="checkbox" data-phase="${key}" data-box="${b.id}" ${b.phases[key] ? 'checked' : ''} class="w-6 h-6 rounded border-gray-300 text-green-600 focus:ring-green-500">
                <span class="text-[11px] text-gray-500">${label}</span>
            </label>`).join('');

        return `<div class="px-4 py-3 border-t border-gray-100 ${b.phases.packed ? 'bg-green-50/50' : ''}">
            <div class="flex flex-col sm:flex-row sm:items-center gap-3">
                <div class="sm:w-56 shrink-0">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <a href="${esc(b.url)}" target="_blank" class="font-mono text-sm font-semibold text-gray-900 hover:underline">${esc(b.number)}</a>
                        ${badges.join('')}
                    </div>
                    <div class="text-sm text-gray-600 truncate">${esc(b.customer)}</div>
                    ${b.awaiting_payment ? `<div class="text-xs text-gray-500">${esc(b.type)}</div>` : ''}
                </div>
                <div class="flex-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5">${selects} ${reset}</div>
                    ${warnings}${addons}
                </div>
                <div class="flex items-center justify-between sm:justify-end gap-4 shrink-0">
                    <span class="text-sm text-gray-700 whitespace-nowrap">${b.leaflets}× <span class="${b.lang === 'en' ? 'font-bold text-blue-700' : ''}">${b.lang === 'en' ? 'EN' : 'CZ'}</span></span>
                    <div class="flex items-start gap-3">${checks}</div>
                </div>
            </div>
        </div>`;
    }

    function renderGroups() {
        const html = state.groups.map((g, gi) => {
            let boxes = g.boxes.filter((b) => (!filters.en || b.lang === 'en') && (!filters.unpacked || !b.phases.packed) && (!filters.changed || b.changed));
            if (!boxes.length) return '';
            const all = g.boxes;
            const open = !collapsed[g.label];
            const buttons = PHASES.map(([key, label]) => {
                const done = all.filter((b) => b.phases[key]).length;
                const complete = done === all.length;
                return `<button type="button" data-group="${gi}" data-group-phase="${key}" data-done="${complete ? 0 : 1}"
                    class="px-2.5 py-1 text-xs font-medium rounded-md border ${complete ? 'border-green-300 bg-green-50 text-green-800' : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50'}"
                    title="${complete ? 'Zrušit u celé skupiny' : 'Označit celou skupinu'}">${label} ${done}/${all.length}</button>`;
            }).join('');
            return `<div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2 px-4 py-3 bg-gray-50">
                    <button type="button" data-toggle="${esc(g.label)}" class="text-left min-w-0">
                        <div class="font-bold text-gray-900">${open ? '&#9662;' : '&#9656;'} ${esc(g.label)} <span class="font-normal text-gray-500 text-sm">${all.length} ${boxWord(all.length)}</span></div>
                        <div class="text-xs text-gray-600 mt-0.5">${esc(variants(all))}</div>
                    </button>
                    <div class="flex flex-wrap gap-1.5">${buttons}</div>
                </div>
                ${open ? boxes.map(boxRow).join('') : ''}
            </div>`;
        }).join('');
        document.getElementById('groups').innerHTML = html || '<div class="bg-white rounded-xl border border-gray-200 p-6 text-sm text-gray-600">Žádné boxy k zobrazení.</div>';
    }

    function render() {
        renderStats();
        renderGroups();
    }

    function findBox(id) {
        for (const g of state.groups) {
            const b = g.boxes.find((x) => x.id === id);
            if (b) return b;
        }
        return null;
    }

    document.getElementById('groups').addEventListener('change', (e) => {
        const t = e.target;
        if (t.matches('select[data-box]')) {
            const box = findBox(+t.dataset.box);
            const coffees = box.coffees.slice();
            coffees[+t.dataset.index] = +t.value;
            send(urls.coffees.replace('__ID__', box.id), { coffees });
        } else if (t.matches('input[data-phase]')) {
            send(urls.phase, { shipment_ids: [+t.dataset.box], phase: t.dataset.phase, done: t.checked });
        }
    });

    document.getElementById('groups').addEventListener('click', (e) => {
        const reset = e.target.closest('[data-reset]');
        if (reset) {
            send(urls.coffees.replace('__ID__', reset.dataset.reset), { coffees: null });
            return;
        }
        const groupButton = e.target.closest('[data-group-phase]');
        if (groupButton) {
            const group = state.groups[+groupButton.dataset.group];
            send(urls.phase, { shipment_ids: group.boxes.map((b) => b.id), phase: groupButton.dataset.groupPhase, done: groupButton.dataset.done === '1' });
            return;
        }
        const toggle = e.target.closest('[data-toggle]');
        if (toggle) {
            collapsed[toggle.dataset.toggle] = !collapsed[toggle.dataset.toggle];
            renderGroups();
        }
    });

    document.getElementById('summary-body').addEventListener('change', (e) => {
        const t = e.target;
        if (!t.matches('input[data-available]')) return;
        const value = t.value.trim();
        send(urls.available, { product_id: +t.dataset.available, count: value === '' ? null : Math.max(0, Math.round(+value)) });
    });

    document.getElementById('lock-button').addEventListener('click', () => {
        const locking = !state.schedule.locked;
        if (locking && !confirm('Uzavřít složení boxů? Počty letáků budou konečné a složení nepůjde měnit, dokud ho znovu neotevřete.')) return;
        send(urls.lock, { locked: locking });
    });

    document.querySelectorAll('.filter-button').forEach((button) => {
        button.addEventListener('click', () => {
            const key = button.dataset.filter;
            filters[key] = !filters[key];
            button.classList.toggle('bg-gray-900', filters[key]);
            button.classList.toggle('text-white', filters[key]);
            button.classList.toggle('border-gray-900', filters[key]);
            button.classList.toggle('bg-white', !filters[key]);
            button.classList.toggle('text-gray-700', !filters[key]);
            renderGroups();
        });
    });

    // Balí-li víc lidí najednou, stav se každých 30 s načte znovu (ne během úprav)
    setInterval(async () => {
        if (busy || document.hidden) return;
        const active = document.activeElement;
        if (active && (active.tagName === 'SELECT' || active.tagName === 'INPUT')) return;
        try {
            const response = await fetch(urls.state, { headers: { 'Accept': 'application/json' } });
            if (response.ok && !busy) {
                state = await response.json();
                render();
            }
        } catch (e) { /* další pokus za 30 s */ }
    }, 30000);

    render();
})();
</script>
@endif
@endsection
