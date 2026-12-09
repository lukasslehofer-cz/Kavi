{{-- Jak fakturovat odměny: odběratel, text na fakturu a postup. Údaje v config/affiliate.php (invoice). --}}
@php
    $invoice = config('affiliate.invoice');
    $billing = $invoice['billing'];
    $billingLines = [$billing['name'], $billing['street'], $billing['city'], __('affiliate.invoice_country')];
    $billingIds = [
        __('affiliate.invoice_company_id') => $billing['company_id'],
        __('affiliate.invoice_vat_id') => $billing['vat_id'],
    ];
    $billingCopy = implode("\n", array_merge(
        $billingLines,
        array_map(fn ($label, $value) => "{$label}: {$value}", array_keys($billingIds), $billingIds),
    ));
    $invoiceText = __('affiliate.invoice_text', ['brand' => \App\Helpers\Site::current()->name()]);
    $invoiceEmail = \App\Services\EmailService::getContactEmail(app()->getLocale());
    $emailLink = '<a href="mailto:' . e($invoiceEmail) . '" class="font-medium text-blue-600 hover:text-blue-700 underline">' . e($invoiceEmail) . '</a>';
    $payable = $money($statistics['payable_amount']);
@endphp

<div class="bg-white rounded-2xl overflow-hidden border border-gray-200">
    <div class="bg-gray-50 p-6 border-b border-gray-200">
        <h2 class="text-xl font-bold text-gray-900">{{ __('affiliate.invoice_title') }}</h2>
        <p class="text-sm text-gray-600 font-light">{{ __('affiliate.invoice_subtitle') }}</p>
    </div>

    <div class="p-6 space-y-6">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <!-- Odběratel -->
            <div class="bg-gray-50 rounded-lg p-4">
                <div class="flex justify-between items-start gap-3 mb-2">
                    <p class="text-xs text-gray-600">{{ __('affiliate.invoice_billing') }}</p>
                    <button type="button" data-copy="{{ $billingCopy }}" onclick="copyToClipboard(this.dataset.copy, this)"
                            class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs font-medium rounded-lg transition-colors">
                        {{ __('affiliate.copy') }}
                    </button>
                </div>
                <div class="text-sm text-gray-900">
                    @foreach($billingLines as $line)
                        <p class="{{ $loop->first ? 'font-medium' : '' }}">{{ $line }}</p>
                    @endforeach
                    <div class="mt-2">
                        @foreach($billingIds as $label => $value)
                            <p><span class="text-gray-600">{{ $label }}:</span> {{ $value }}</p>
                        @endforeach
                    </div>
                </div>
            </div>

            <!-- Text na fakturu -->
            <div class="bg-gray-50 rounded-lg p-4">
                <div class="flex justify-between items-start gap-3 mb-2">
                    <p class="text-xs text-gray-600">{{ __('affiliate.invoice_text_label') }}</p>
                    <button type="button" data-copy="{{ $invoiceText }}" onclick="copyToClipboard(this.dataset.copy, this)"
                            class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs font-medium rounded-lg transition-colors">
                        {{ __('affiliate.copy') }}
                    </button>
                </div>
                <p class="text-sm font-medium text-gray-900">{{ $invoiceText }}</p>
                <p class="text-xs text-gray-500 mt-2">{{ __('affiliate.invoice_text_hint') }}</p>
            </div>
        </div>

        <!-- Postup -->
        <div>
            <h3 class="text-base font-bold text-gray-900 mb-3">{{ __('affiliate.invoice_steps') }}</h3>
            <ol class="space-y-3 text-sm text-gray-700">
                @php
                    $steps = [
                        // Partner s fixní odměnou fakturuje každý měsíc bez ohledu na hranici (stejně jako v měsíčním souhrnu)
                        e(match (true) {
                            $fixedMonthlyReward > 0 => __('affiliate.invoice_when_fixed', ['fixed' => $money($fixedMonthlyReward), 'label' => __('affiliate.payable'), 'amount' => $payable]),
                            $statistics['payout_threshold_enabled'] => __('affiliate.invoice_when_threshold', ['threshold' => $money($statistics['payout_threshold']), 'label' => __('affiliate.payable'), 'amount' => $payable]),
                            default => __('affiliate.invoice_when_any', ['label' => __('affiliate.payable'), 'amount' => $payable]),
                        }),
                        e(__('affiliate.invoice_vat', ['rate' => $invoice['vat_rate']])),
                        e(__('affiliate.invoice_due', ['days' => $invoice['due_days']])),
                        // Text překladu je náš, e-mail je escapovaný v odkazu
                        __('affiliate.invoice_send', ['email' => $emailLink]),
                    ];
                @endphp
                @foreach($steps as $step)
                    <li class="flex gap-3">
                        <span class="w-6 h-6 rounded-full bg-gray-900 text-white text-xs font-medium flex items-center justify-center flex-shrink-0">{{ $loop->iteration }}</span>
                        <span class="pt-0.5">{!! $step !!}</span>
                    </li>
                @endforeach
            </ol>
        </div>
    </div>
</div>
