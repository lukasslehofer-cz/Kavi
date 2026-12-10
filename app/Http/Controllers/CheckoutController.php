<?php

namespace App\Http\Controllers;

use App\Helpers\CurrencyHelper;
use App\Helpers\InvoiceDetails;
use App\Helpers\VatHelper;
use App\Mail\OrderConfirmation;
use App\Models\AnnouncementBanner;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ShippingRate;
use App\Rules\PhoneNumber;
use App\Services\CouponService;
use App\Services\FakturoidService;
use App\Services\GiftCartService;
use App\Services\ShippingService;
use App\Services\StripeService;
use App\Services\SubscriptionAddonService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class CheckoutController extends Controller
{
    // No auth middleware - supports guest checkout

    public function __construct(
        private CouponService $couponService,
        private ShippingService $shippingService,
        private SubscriptionAddonService $addonService,
        private StripeService $stripeService,
        private GiftCartService $giftCart
    ) {}

    public function index(Request $request)
    {
        // Handle return from cancelled payment - restore cart from order
        if ($request->has('order_id')) {
            $orderId = $request->get('order_id');
            $order = Order::find($orderId);

            // SECURITY: only restore the cart when the order belongs to the
            // current user, or to the guest session that created it. Otherwise
            // any order_id could be guessed to leak another customer's cart.
            $ownsOrder = $order && (
                (auth()->check() && $order->user_id === auth()->id())
                || session()->has('pending_order_'.$order->id)
            );

            if ($order && $ownsOrder && $order->payment_status === 'pending') {
                // Restore cart from order backup (stored in admin_notes)
                try {
                    $adminNotes = json_decode($order->admin_notes, true);
                    if (isset($adminNotes['cart_backup'])) {
                        session(['cart' => $adminNotes['cart_backup']]);
                        // Dárky z objednávky zpátky do dárkového košíku
                        $this->giftCart->restoreFromOrder($order);

                        \Log::info('Cart restored from cancelled order', [
                            'order_id' => $order->id,
                            'cart' => $adminNotes['cart_backup'],
                        ]);

                        // Show message that they can try payment again
                        session()->flash('info', 'Platba byla zrušena. Můžete pokračovat v objednávce nebo upravit košík.');
                    }
                } catch (\Exception $e) {
                    \Log::error('Failed to restore cart from order', [
                        'order_id' => $orderId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $cart = session()->get('cart', []);
        // Dárky (dárkové předplatné, poukaz) mají vlastní košík. Doprava se počítá jen
        // z fyzického zboží; kupon k němu přibere dárková předplatná, pokud kód platí
        // i na ně (applies_to_gift_subscriptions). Ostatní dárky se přičtou na konci.
        $giftItems = $this->giftCart->lines();

        if (empty($cart) && empty($giftItems)) {
            return redirect()->localizedRoute('cart.index')
                ->with('error', __('flash.checkout.cart_empty'));
        }

        $cartItems = [];
        $subtotal = 0;
        $discountableSubtotal = 0; // Subtotal produktů, na které se vztahují slevy

        foreach ($cart as $productId => $quantity) {
            $product = Product::find($productId);
            if ($product && $product->is_active) {
                $itemSubtotal = $product->getPrice() * $quantity;
                $cartItems[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'subtotal' => $itemSubtotal,
                    'total' => $itemSubtotal,
                    'vat_rate' => $product->vat_rate,
                ];
                $subtotal += $itemSubtotal;

                // Přičíst k discountable subtotal pouze pokud produkt není vyloučen ze slev
                if (! $product->exclude_from_discounts) {
                    $discountableSubtotal += $itemSubtotal;
                }
            }
        }

        // Check if cart qualifies for free shipping (all products have free_shipping flag)
        // Jen dárky = nic se neposílá balíkem
        $cartQualifiesForFreeShipping = empty($cart) || Product::cartQualifiesForFreeShipping($cart);

        // Check if cart contains only digital products (no physical shipping needed)
        $cartContainsOnlyDigitalProducts = empty($cart) || Product::cartContainsOnlyDigitalProducts($cart);

        // Mezisoučet fyzického zboží (pro dopravu zdarma od částky, AJAX v pokladně)
        $physicalSubtotal = $subtotal;

        // Calculate shipping dynamically based on user country
        $userCountry = auth()->check() && auth()->user()->country ? auth()->user()->country : \App\Helpers\Site::current()->defaultCountry(); // Výchozí země webu (kavi.cz CZ, kavibox.sk SK, kavibox.com žádná)
        // Bez země nebo bez sazby pro ni na tomto webu se cena dopravy ukáže až po výběru země
        // (pro výpočty součtů zatím 0, šablona ale nesmí psát „zdarma“)
        $shippingKnown = $cartQualifiesForFreeShipping
            || ($userCountry && $this->shippingService->getShippingRate($userCountry) !== null);
        $shipping = ($cartQualifiesForFreeShipping || ! $shippingKnown) ? 0 : $this->shippingService->calculateShippingCost($userCountry, $subtotal, false);
        $packetaVendors = $userCountry ? $this->shippingService->getPacketaWidgetVendorsForCountry($userCountry) : [];

        // Odebrat kupón pokud je požadováno
        if (request()->has('remove_coupon')) {
            $this->couponService->clearCouponFromStorage();

            return redirect()->localizedRoute('checkout.index');
        }

        // Zpracovat kupón z query parametru (ručně zadaný)
        $manualCouponCode = null;
        if (request()->has('coupon_code') && request('coupon_code')) {
            $manualCouponCode = strtoupper(trim(request('coupon_code')));
            session(['coupon_code' => $manualCouponCode]);
            // Vymazat affiliate kód, protože uživatel zadal vlastní
            session()->forget('affiliate_code');
        }

        // Zkusit načíst kupón - priorita: ručně zadaný > session > affiliate
        $couponCode = $this->couponService->getCouponFromStorage();
        $isAffiliateCoupon = ! $manualCouponCode && session('affiliate_code') && $couponCode === session('affiliate_code');

        $appliedCoupon = null;
        $discount = 0;
        $isGiftVoucher = false;
        $errorMessage = null;
        $giftCouponNotice = null;
        // Dárková předplatná, na která se kód vztahuje (id řádku => podíl slevy)
        $giftDiscounts = [];

        // Na poukazy se kupony nevztahují nikdy, na dárkové předplatné jen u kódu
        // s příznakem applies_to_gift_subscriptions
        $giftSubscriptionTotal = $this->giftCart->subscriptionTotal();

        if ($couponCode && (! empty($cart) || $giftSubscriptionTotal > 0)) {
            $result = $this->couponService->validateCoupon($couponCode, auth()->user(), 'order', $subtotal, $giftSubscriptionTotal);

            if ($result['valid']) {
                $appliedCoupon = $result['coupon'];
                // Sleva jen z produktů bez vyloučení (discountableSubtotal) a z dárků, na které kód platí
                $couponResult = $this->couponService->applyToCheckout($appliedCoupon, $subtotal, $shipping, $discountableSubtotal, $cartItems, $giftItems);

                $discount = $couponResult['discount'];
                $shipping = $couponResult['shipping'];
                // Kupón s dopravou zdarma: doprava je známá (0) i bez vybrané země
                $shippingKnown = $shippingKnown || $appliedCoupon->free_shipping;
                $totalWithVat = $couponResult['total'];
                $totalWithoutVat = $couponResult['total_without_vat'];
                $vat = $couponResult['vat'];
                $isGiftVoucher = $couponResult['is_gift_voucher'] ?? false;
                $giftDiscounts = $couponResult['gift_discounts'];
            } else {
                // Pokud je to affiliate kód a není platný pro order, ticho ignorovat
                if ($isAffiliateCoupon) {
                    // Nevymazávat, nehlásit chybu - prostě ignorovat pro tento typ
                    \Log::debug('Affiliate coupon not valid for orders, ignoring silently', [
                        'code' => $couponCode,
                        'reason' => $result['message'],
                    ]);
                } elseif (! $manualCouponCode && ($result['reason'] ?? null) === 'not_for_gifts') {
                    // Uložený kód (odkaz, dřívější zadání) na dárek neplatí. Nemazat ho,
                    // zůstane na příští nákup, zákazník jen dostane informaci.
                    $giftCouponNotice = __('gifts.cart.coupon_kept', ['code' => $couponCode]);
                } else {
                    // Ručně zadaný kód - zobrazit chybu
                    $errorMessage = $result['message'];
                    $this->couponService->clearCouponFromStorage();
                }
            }
        }

        if (! $appliedCoupon) {
            // Bez kupónu - dynamický výpočet DPH
            $totalNet = 0;
            $vat = 0;

            // Agregovat podle DPH sazeb
            $itemsByVatRate = [];
            foreach ($cartItems as $item) {
                $vatRate = $item['vat_rate'];
                if (! isset($itemsByVatRate[$vatRate])) {
                    $itemsByVatRate[$vatRate] = 0;
                }
                $itemsByVatRate[$vatRate] += $item['total'];
            }

            // DPH z položek
            foreach ($itemsByVatRate as $vatRate => $amount) {
                $totalNet += VatHelper::calculateNet($amount, $vatRate);
                $vat += VatHelper::calculateVat($amount, $vatRate);
            }

            // DPH z dopravy (proporcionální)
            if ($shipping > 0) {
                $shippingByVat = VatHelper::calculateProportionalShipping($itemsByVatRate, $shipping);
                foreach ($shippingByVat as $vatRate => $shippingPortion) {
                    $totalNet += VatHelper::calculateNet($shippingPortion, $vatRate);
                    $vat += VatHelper::calculateVat($shippingPortion, $vatRate);
                }
            }

            $totalWithoutVat = $totalNet;
            $totalWithVat = $subtotal + $shipping;
        }

        // Dárky, na které se kód nevztahoval (poukazy vždy), se přičtou až teď bez slevy
        // a bez dopravy. Mezisoučet obsahuje všechny dárky v plné ceně.
        $couponGiftNote = null;
        $zeroTotalNotice = null;
        $giftDiscountTotal = array_sum($giftDiscounts);
        if (! empty($giftItems)) {
            $subtotal += $this->giftCart->totals()['total'];
            $giftsOutsideCoupon = array_diff_key($giftItems, $giftDiscounts);
            $giftTotals = $this->giftCart->totals($giftsOutsideCoupon);
            $totalWithVat += $giftTotals['total'];
            $totalWithoutVat += $giftTotals['net'];
            $vat += $giftTotals['vat'];

            if ($appliedCoupon && ! empty($giftsOutsideCoupon)) {
                $couponGiftNote = empty($giftDiscounts)
                    ? __('checkout.coupon.gifts_excluded')
                    : __('checkout.coupon.vouchers_excluded');
            }

            // Objednávku s dárkem za 0 nejde zaplatit (store() ji odmítne)
            if (round($totalWithVat) <= 0) {
                $zeroTotalNotice = __('gifts.cart.zero_total');
            }
        }

        // Calculate adjusted discount for display (same as sent to Stripe)
        // This ensures the displayed discount matches what Stripe receives
        $adjustedDiscount = 0;
        if ($discount > 0) {
            $grossTotal = $subtotal + $shipping;
            $displayedTotal = round($totalWithVat);
            $adjustedDiscount = $grossTotal - $displayedTotal;
        }

        // Pokud je chyba, uložit do session pro zobrazení
        if ($errorMessage) {
            session()->flash('coupon_error', $errorMessage);
        }

        // Zkontrolovat dostupnost volby "s předplatným"
        $canShipWithSubscription = false;
        $subscriptionShipmentInfo = [];
        $availableSubscriptions = [];

        if (auth()->check() && ! empty($cart)) {
            $cartQuantity = array_sum($cart);

            // Získat všechna aktivní předplatná s dostupnými sloty
            $allSlots = $this->addonService->getAllAvailableSlots(auth()->user());

            if (! empty($allSlots)) {
                $canShipWithSubscription = true;

                foreach ($allSlots as $slots) {
                    $availableSubscriptions[] = [
                        'subscription' => $slots['subscription'],
                        'available_slots' => $slots['available'],
                        'used_slots' => $slots['used'],
                        'max_slots' => $slots['max'],
                        'can_add_cart' => $slots['available'] >= $cartQuantity,
                        'next_shipment_date' => $slots['next_shipment']->shipment_date,
                        'next_shipment_formatted' => $slots['next_shipment']->shipment_date->format('d.m.Y'),
                    ];
                }

                // Pro zpětnou kompatibilitu - pokud je jen jedno předplatné
                if (count($availableSubscriptions) === 1) {
                    $subscriptionShipmentInfo = $availableSubscriptions[0];
                    $subscriptionShipmentInfo['cart_quantity'] = $cartQuantity;
                }
            }
        }

        // Get available countries for shipping (filtered by current region)
        // Translate names and sort by translated names for correct alphabetical order
        $availableCountries = ShippingRate::getAllEnabled()
            ->mapWithKeys(fn ($rate) => [$rate->country_code => __('countries.'.$rate->country_name)])
            ->sort()
            ->toArray();

        // Informační hláška z adminu (sekce Hlášky)
        $checkoutNotice = AnnouncementBanner::getCurrentFor(AnnouncementBanner::PLACEMENT_CHECKOUT);

        // Firemní údaje uložené v profilu – předvyplní se v pokladně
        $invoicePrefill = auth()->user()?->invoice_details;

        return view('checkout.index', compact(
            'cartItems',
            'subtotal',
            'shipping',
            'shippingKnown',
            'totalWithVat',
            'totalWithoutVat',
            'vat',
            'appliedCoupon',
            'discount',
            'adjustedDiscount',
            'isGiftVoucher',
            'packetaVendors',
            'canShipWithSubscription',
            'subscriptionShipmentInfo',
            'availableSubscriptions',
            'availableCountries',
            'cartQualifiesForFreeShipping',
            'cartContainsOnlyDigitalProducts',
            'checkoutNotice',
            'invoicePrefill',
            'giftItems',
            'physicalSubtotal',
            'giftSubscriptionTotal',
            'giftDiscountTotal',
            'giftCouponNotice',
            'couponGiftNote',
            'zeroTotalNotice'
        ));
    }

    /**
     * Čekající objednávka jde znovu použít, jen když zákazník po zrušené platbě nezadal
     * jiný kód. Kód objednávky se po jejím založení z úložiště maže, takže bez kódu ho
     * objednávka nese dál. Objednávka bez kódu se použije, jen když se ani teď uložený kód
     * neuplatní (např. affiliate kód, který na objednávku neplatí) – jinak by nově zadaný
     * kód tiše propadl. Ověřuje se proti mezisoučtu čekající objednávky, protože sklad
     * pod ní je už odečtený.
     */
    private function pendingOrderCouponMatches(Order $order, ?string $couponCode): bool
    {
        if ($order->coupon_code) {
            return ! $couponCode || strtoupper(trim($couponCode)) === strtoupper($order->coupon_code);
        }

        if (! $couponCode) {
            return true;
        }

        $physicalSubtotal = (float) $order->subtotal - $order->giftItemsTotal();
        $giftSubscriptionTotal = $this->giftCart->subscriptionTotal();

        if ($physicalSubtotal <= 0 && $giftSubscriptionTotal <= 0) {
            return true;
        }

        return ! $this->couponService->validateCoupon($couponCode, auth()->user(), 'order', $physicalSubtotal, $giftSubscriptionTotal)['valid'];
    }

    /**
     * AJAX: Calculate shipping cost based on country
     */
    public function calculateShipping(Request $request)
    {
        $country = $request->input('country');
        $subtotal = (float) $request->input('subtotal', 0);
        $isSubscription = (bool) $request->input('is_subscription', false);

        if (! $country) {
            return response()->json(['error' => 'Country is required'], 400);
        }

        // Check if cart qualifies for free shipping (all products have free_shipping flag).
        // Jen u jednorázové objednávky – pokladna předplatného má jednorázový košík prázdný
        // a prázdný košík (nákup jen dárků) znamená dopravu zdarma; předplatné se řídí sazbou.
        $cart = session()->get('cart', []);
        $cartQualifiesForFreeShipping = ! $isSubscription
            && (empty($cart) || Product::cartQualifiesForFreeShipping($cart));

        // Calculate shipping (0 if all products have free_shipping)
        $shipping = $cartQualifiesForFreeShipping ? 0 : $this->shippingService->calculateShippingCost($country, $subtotal, $isSubscription);

        // Get shipping rate details
        $rate = ShippingRate::getForCountry($country);

        // Check if shipping is available
        $available = $rate && $rate->enabled;

        if (! $available) {
            return response()->json([
                'error' => 'Shipping to this country is not available',
                'available' => false,
            ], 422);
        }

        // Calculate remaining for free shipping (only for orders, not subscriptions)
        $remaining = null;
        if (! $isSubscription && ! $cartQualifiesForFreeShipping) {
            $remaining = $this->shippingService->getRemainingForFreeShipping($country, $subtotal);
        }

        return response()->json([
            'shipping' => $shipping,
            'shipping_formatted' => $this->shippingService->formatShippingCost($shipping),
            'packeta_vendors' => $rate->getPacketaWidgetVendors(),
            'packeta_carrier_names' => $rate->getPacketaCarrierNames(),
            'available' => true,
            'free_shipping_remaining' => $remaining,
            'cart_free_shipping' => $cartQualifiesForFreeShipping,
        ]);
    }

    public function store(Request $request)
    {
        // Check if cart contains only digital products
        $cart = session()->get('cart', []);
        // Dárky (vlastní košík), přičtou se k objednávce až po výpočtu kuponu a dopravy
        $giftLines = $this->giftCart->lines();
        // Jen dárky = certifikát e-mailem, výdejní místo není potřeba
        $cartContainsOnlyDigitalProducts = empty($cart) ? ! empty($giftLines) : Product::cartContainsOnlyDigitalProducts($cart);

        // Dynamická validace - Packeta data jsou required pouze pokud se neposílá s předplatným
        $rules = [
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'phone' => ['required', 'string', 'max:20', new PhoneNumber],
            'billing_address' => 'required|string',
            'billing_city' => 'required|string',
            'billing_postal_code' => 'required|string',
            'billing_country' => 'required|string|size:2',
            'payment_method' => 'required|in:card,transfer',
            'coupon_code' => 'nullable|string',
            'ship_with_subscription' => 'nullable|boolean',
            'selected_subscription_id' => 'nullable|exists:subscriptions,id',
        ];

        // Packeta fields are required only if NOT shipping with subscription AND NOT digital-only cart
        if (! $request->ship_with_subscription && ! $cartContainsOnlyDigitalProducts) {
            $rules['packeta_point_id'] = 'required|string';
            $rules['packeta_point_name'] = 'required|string';
            $rules['packeta_point_address'] = 'nullable|string';
        }

        // Volitelný nákup na firmu (název, IČ, DIČ, případně jiné sídlo) – jen při doručení do ČR
        $rules = array_merge($rules, InvoiceDetails::rules());
        InvoiceDetails::ignoreUnlessAllowed($request);

        $request->validate($rules);

        $invoiceDetails = InvoiceDetails::fromInput($request->all());

        // Check for existing user if guest checkout
        if (! auth()->check()) {
            $existingUser = \App\Models\User::where('email', $request->email)->first();

            if ($existingUser) {
                return back()
                    ->withInput()
                    ->with('error', __('flash.auth.account_exists_or_use_other'));
            }
        }

        $cart = session()->get('cart', []);

        if (empty($cart) && empty($giftLines)) {
            return redirect()->localizedRoute('cart.index')
                ->with('error', __('flash.checkout.cart_empty'));
        }

        DB::beginTransaction();

        try {
            // Check if there's a recent pending order for this user with same cart
            // This prevents duplicate orders when user returns from cancelled payment
            $existingPendingOrder = null;
            if (auth()->check()) {
                $existingPendingOrder = Order::where('user_id', auth()->id())
                    ->where('payment_status', 'pending')
                    ->where('created_at', '>=', now()->subHours(2)) // Only within last 2 hours
                    ->orderBy('created_at', 'desc')
                    ->first();

                if ($existingPendingOrder) {
                    // Check if cart matches (stored in admin_notes)
                    $adminNotes = json_decode($existingPendingOrder->admin_notes, true);
                    $savedCart = $adminNotes['cart_backup'] ?? [];

                    // If cart matches, reuse this order. U dárků musí sedět i jejich obsah
                    // (jména, věnování, e-mail), jinak by se vystavil certifikát se starými údaji.
                    // Sedět musí i kód, jinak by kód zadaný po zrušené platbě tiše propadl.
                    if ($savedCart === $cart
                        && ($adminNotes['gift_cart_hash'] ?? null) === $this->giftCart->hash()
                        && $this->pendingOrderCouponMatches($existingPendingOrder, $request->coupon_code ?? $this->couponService->getCouponFromStorage())) {
                        \Log::info('Reusing existing pending order', [
                            'order_id' => $existingPendingOrder->id,
                            'order_number' => $existingPendingOrder->order_number,
                        ]);

                        // Zákazník se mohl vrátit ze zrušené platby jen proto, aby zaškrtl
                        // nákup na firmu – faktura se vystaví až z této objednávky.
                        $existingPendingOrder->update(['invoice_details' => $invoiceDetails]);

                        DB::commit();

                        // Proceed to payment
                        if ($request->payment_method === 'card') {
                            return redirect()->route('payment.card', $existingPendingOrder);
                        }

                        return redirect()->route('order.confirmation', $existingPendingOrder)
                            ->with('success', __('flash.checkout.order_created'));
                    }
                }
            }

            $subtotal = 0;
            $discountableSubtotal = 0; // Subtotal produktů, na které se vztahují slevy
            $orderItems = [];
            $itemsByVatRate = []; // Pro výpočet proporcionální dopravy

            foreach ($cart as $productId => $quantity) {
                $product = Product::find($productId);
                if ($product && $product->is_active && $product->stock >= $quantity) {
                    $itemTotal = $product->getPrice() * $quantity;
                    $vatRate = $product->vat_rate;

                    $subtotal += $itemTotal;

                    // Agregovat podle DPH sazeb pro proporcionální dopravu
                    if (! isset($itemsByVatRate[$vatRate])) {
                        $itemsByVatRate[$vatRate] = 0;
                    }
                    $itemsByVatRate[$vatRate] += $itemTotal;

                    // Přičíst k discountable subtotal pouze pokud produkt není vyloučen ze slev
                    if (! $product->exclude_from_discounts) {
                        $discountableSubtotal += $itemTotal;
                    }

                    $orderItems[] = [
                        'product' => $product,
                        'quantity' => $quantity,
                        'price' => $product->getPrice(),
                        'total' => $itemTotal,
                        'vat_rate' => $vatRate,
                    ];
                }
            }

            // Zpracování volby "odeslat s předplatným"
            $shipWithSubscription = false;
            $selectedSubscription = null;
            $shipmentSchedule = null;

            if ($request->ship_with_subscription && auth()->check()) {
                $cartQuantity = array_sum($cart);

                // Pokud je vybrané konkrétní předplatné
                if ($request->selected_subscription_id) {
                    $selectedSubscription = auth()->user()->activeSubscriptions()
                        ->where('id', $request->selected_subscription_id)
                        ->first();
                }

                // Validace možnosti přidat zboží
                if ($selectedSubscription && $this->addonService->canAddItems(auth()->user(), $cartQuantity, $selectedSubscription)) {
                    $slots = $this->addonService->getAvailableSlots(auth()->user(), $selectedSubscription);
                    $shipmentSchedule = $slots['next_shipment'];
                    $shipWithSubscription = true;
                } else {
                    return back()
                        ->withInput()
                        ->with('error', __('flash.checkout.addon_limit_exceeded'));
                }
            }

            // Check if cart qualifies for free shipping (all products have free_shipping flag)
            // Jen dárky = nic se neposílá balíkem
            $cartQualifiesForFreeShipping = empty($cart) || Product::cartQualifiesForFreeShipping($cart);

            // Calculate shipping based on selected country or subscription addon
            // Free shipping if: shipped with subscription OR all products have free_shipping flag
            $shippingCountry = $request->billing_country;
            $shipping = ($shipWithSubscription || $cartQualifiesForFreeShipping) ? 0 : $this->shippingService->calculateShippingCost($shippingCountry, $subtotal, false);
            $shippingRate = ShippingRate::getForCountry($shippingCountry);

            // Zpracování kupónu: fyzické zboží a dárková předplatná, pokud kód platí
            // i na ně (applies_to_gift_subscriptions). Na poukazy se kupony nevztahují.
            $coupon = null;
            $discount = 0;
            $giftDiscounts = []; // id řádku dárkového košíku => podíl slevy
            $couponCode = $request->coupon_code ?? $this->couponService->getCouponFromStorage();
            $giftSubscriptionTotal = $this->giftCart->subscriptionTotal();

            if ($couponCode && (! empty($cart) || $giftSubscriptionTotal > 0)) {
                $result = $this->couponService->validateCoupon($couponCode, auth()->user(), 'order', $subtotal, $giftSubscriptionTotal);

                if ($result['valid']) {
                    $coupon = $result['coupon'];
                    // Sleva jen z produktů bez vyloučení (discountableSubtotal) a z dárků, na které kód platí.
                    // U objednávky s předplatným je doprava už teď 0 a applyToOrder() ji nezvýší.
                    $couponResult = $this->couponService->applyToCheckout($coupon, $subtotal, $shipping, $discountableSubtotal, $orderItems, $giftLines);

                    $discount = $couponResult['discount'];
                    $shipping = $shipWithSubscription ? 0 : $couponResult['shipping'];
                    $totalWithVat = $couponResult['total'];
                    $totalWithoutVat = $couponResult['total_without_vat'];
                    $tax = $couponResult['vat'];
                    $giftDiscounts = $couponResult['gift_discounts'];
                } else {
                    // Kupón není platný, pokračovat bez něj - dynamický výpočet DPH
                    $totalNet = 0;
                    $tax = 0;

                    // DPH z položek
                    foreach ($itemsByVatRate as $vatRate => $amount) {
                        $totalNet += VatHelper::calculateNet($amount, $vatRate);
                        $tax += VatHelper::calculateVat($amount, $vatRate);
                    }

                    // DPH z dopravy (proporcionální)
                    if ($shipping > 0) {
                        $shippingByVat = VatHelper::calculateProportionalShipping($itemsByVatRate, $shipping);
                        foreach ($shippingByVat as $vatRate => $shippingPortion) {
                            $totalNet += VatHelper::calculateNet($shippingPortion, $vatRate);
                            $tax += VatHelper::calculateVat($shippingPortion, $vatRate);
                        }
                    }

                    $totalWithoutVat = $totalNet;
                    $totalWithVat = $subtotal + $shipping;
                }
            } else {
                // Bez kupónu - dynamický výpočet DPH
                $totalNet = 0;
                $tax = 0;

                // DPH z položek
                foreach ($itemsByVatRate as $vatRate => $amount) {
                    $totalNet += VatHelper::calculateNet($amount, $vatRate);
                    $tax += VatHelper::calculateVat($amount, $vatRate);
                }

                // DPH z dopravy (proporcionální)
                if ($shipping > 0) {
                    $shippingByVat = VatHelper::calculateProportionalShipping($itemsByVatRate, $shipping);
                    foreach ($shippingByVat as $vatRate => $shippingPortion) {
                        $totalNet += VatHelper::calculateNet($shippingPortion, $vatRate);
                        $tax += VatHelper::calculateVat($shippingPortion, $vatRate);
                    }
                }

                $totalWithoutVat = $totalNet;
                $totalWithVat = $subtotal + $shipping;
            }

            // Dárky, na které se kód nevztahoval (poukazy vždy), se přičtou až po kuponu
            // a dopravě (ceny přepočítané z aktuálních cen). Mezisoučet má všechny dárky v plné ceně.
            if (! empty($giftLines)) {
                $subtotal += $this->giftCart->totals()['total'];
                $giftTotals = $this->giftCart->totals(array_diff_key($giftLines, $giftDiscounts));
                $totalWithVat += $giftTotals['total'];
                $totalWithoutVat += $giftTotals['net'];
                $tax += $giftTotals['vat'];

                // Objednávku s dárkem za 0 nejde zaplatit (Stripe ani převod)
                if (round($totalWithVat) <= 0) {
                    DB::rollBack();

                    return back()
                        ->withInput()
                        ->with('error', __('gifts.cart.zero_total'));
                }
            }

            // Pokud se posílá s předplatným, použít Packeta údaje z předplatného
            $packetaPointId = $request->packeta_point_id;
            $packetaPointName = $request->packeta_point_name;
            $packetaPointAddress = $request->packeta_point_address;
            $carrierId = $request->carrier_id;
            $carrierPickupPoint = $request->carrier_pickup_point;

            if ($shipWithSubscription && $selectedSubscription) {
                $packetaPointId = $selectedSubscription->packeta_point_id;
                $packetaPointName = $selectedSubscription->packeta_point_name;
                $packetaPointAddress = $selectedSubscription->packeta_point_address;
                $carrierId = $selectedSubscription->carrier_id;
                $carrierPickupPoint = $selectedSubscription->carrier_pickup_point;
            }

            // Create user account for guest orders BEFORE creating the order
            // This ensures user_id is set and if user creation fails, transaction rolls back
            $userId = auth()->id();
            $newUser = null;

            if (! auth()->check()) {
                $newUser = \App\Models\User::create([
                    'name' => $request->name,
                    'email' => $request->email,
                    'locale' => app()->getLocale(),
                    'password' => \Hash::make(\Str::random(32)), // Random password
                    'password_set_by_user' => false, // User didn't set this password
                    'phone' => $request->phone,
                    'address' => $request->billing_address,
                    'city' => $request->billing_city,
                    'postal_code' => $request->billing_postal_code,
                    'country' => $request->billing_country,
                    'packeta_point_id' => $request->packeta_point_id,
                    'packeta_point_name' => $request->packeta_point_name,
                    'packeta_point_address' => $request->packeta_point_address,
                    'invoice_details' => $invoiceDetails,
                ]);

                $userId = $newUser->id;

                \Log::info('Created user account for guest checkout', [
                    'user_id' => $newUser->id,
                    'email' => $newUser->email,
                ]);
            }

            $checkoutNotice = AnnouncementBanner::getCurrentFor(AnnouncementBanner::PLACEMENT_CHECKOUT);

            $orderData = [
                'order_number' => Order::generateOrderNumber(),
                'user_id' => $userId,
                'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code,
                'discount_amount' => $discount,
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'shipping_rate_id' => $shippingRate?->id,
                'shipping_country' => $shippingCountry,
                'tax' => $tax,
                'total' => $totalWithVat,
                'currency' => CurrencyHelper::code(),
                'status' => 'pending',
                'payment_status' => 'pending',
                'payment_method' => $request->payment_method,
                'shipping_address' => [
                    'name' => $request->name,
                    'email' => $request->email,
                    'phone' => $request->phone,
                    'billing_address' => $request->billing_address,
                    'billing_city' => $request->billing_city,
                    'billing_postal_code' => $request->billing_postal_code,
                    'billing_country' => $request->billing_country,
                    'packeta_point_id' => $packetaPointId,
                    'packeta_point_name' => $packetaPointName,
                    'packeta_point_address' => $packetaPointAddress,
                    'carrier_id' => $carrierId,
                    'carrier_pickup_point' => $carrierPickupPoint,
                ],
                'invoice_details' => $invoiceDetails,
                'customer_notes' => $request->notes, // User's actual notes from form
                'admin_notes' => null, // Will be set after order creation with cart backup
                'meta_event_id' => (string) \Illuminate\Support\Str::uuid(),
                'meta_fbp' => $request->cookie('_fbp'),
                'meta_fbc' => $request->cookie('_fbc'),
                'meta_client_ip' => \App\Helpers\MetaPixelHelper::clientIp(),
                'meta_client_user_agent' => \App\Helpers\MetaPixelHelper::clientUserAgent(),
                // Zmrazit hlášku z pokladny, aby email ukázal to, co zákazník viděl
                'checkout_notice_title' => $checkoutNotice?->getTitle(app()->getLocale()),
                'checkout_notice_text' => $checkoutNotice?->getMessage(app()->getLocale()),
            ];

            // Pokud je to addon objednávka, přidat subscription údaje
            if ($shipWithSubscription) {
                $orderData['subscription_id'] = $selectedSubscription->id;
                $orderData['shipment_schedule_id'] = $shipmentSchedule->id;
                $orderData['shipped_with_subscription'] = true;
                $orderData['subscription_addon_slots_used'] = array_sum($cart);

                // KROK 10: robustní vazba přímo na konkrétní řádek zásilky (ne jen měsíc).
                $orderData['subscription_shipment_id'] = app(\App\Services\SubscriptionShipmentService::class)
                    ->getOrCreateForSchedule($selectedSubscription, $shipmentSchedule)
                    ->id;
            }

            $order = Order::create($orderData);

            // Save contact info, billing address and Packeta pickup point to user for future use (if authenticated)
            if (auth()->check()) {
                auth()->user()->update([
                    'phone' => $request->phone,
                    'address' => $request->billing_address,
                    'city' => $request->billing_city,
                    'postal_code' => $request->billing_postal_code,
                    'country' => $request->billing_country,
                    'packeta_point_id' => $request->packeta_point_id,
                    'packeta_point_name' => $request->packeta_point_name,
                    'packeta_point_address' => $request->packeta_point_address,
                ] + ($invoiceDetails
                    // Nákup na firmu uloží firmu do profilu; soukromý nákup ji tam nechá
                    ? ['invoice_details' => $invoiceDetails]
                    : []));
            }

            foreach ($orderItems as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $item['product']->id,
                    'product_name' => $item['product']->getName(),
                    'product_image' => $item['product']->image,
                    'price' => $item['price'],
                    'quantity' => $item['quantity'],
                    'total' => $item['total'],
                    'vat_rate' => $item['vat_rate'],
                ]);

                // Decrease stock
                $item['product']->decrement('stock', $item['quantity']);
            }

            // Dárky: položka objednávky bez produktu (neskladem se nehlídá) a řádek
            // gift_purchases s daty certifikátu. Kód a PDF vzniknou až po zaplacení.
            foreach ($giftLines as $lineId => $line) {
                $giftItem = OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => null,
                    'product_name' => $this->giftCart->itemName($line),
                    'product_image' => $line['type'] === \App\Models\GiftPurchase::TYPE_VOUCHER
                        ? 'images/gifts/cert-voucher.jpg'
                        : 'images/gifts/cert-subscription.jpg',
                    'price' => $line['price'],
                    'quantity' => 1,
                    'total' => $line['price'],
                    'vat_rate' => $line['vat_rate'],
                    'is_gift' => true,
                ]);

                \App\Models\GiftPurchase::create([
                    'order_id' => $order->id,
                    'order_item_id' => $giftItem->id,
                    'type' => $line['type'],
                    'status' => \App\Models\GiftPurchase::STATUS_PENDING,
                    'bags' => $line['bags'],
                    'months' => $line['months'],
                    'amount' => $line['type'] === \App\Models\GiftPurchase::TYPE_VOUCHER ? $line['voucher_amount'] : $line['price'],
                    // Podíl slevy z kódu (null = kód se na dárek nevztahoval)
                    'discount_amount' => $giftDiscounts[$lineId] ?? null,
                    'currency' => $line['currency'],
                    'vat_rate' => $line['vat_rate'],
                    'locale' => $line['locale'],
                    'recipient_name' => $line['recipient_name'],
                    'giver_name' => $line['giver_name'],
                    'note' => $line['note'],
                    'delivery' => $line['delivery'],
                    'recipient_email' => $line['recipient_email'],
                    'send_at' => $line['send_at']
                        ? \Carbon\Carbon::parse($line['send_at'])->setTime((int) config('gifts.recipient_send_hour', 8), 0)
                        : null,
                    'buyer_name' => $request->name,
                    'buyer_email' => $request->email,
                ]);
            }

            // Zaznamenat použití kupónu
            if ($coupon) {
                $this->couponService->recordUsage(
                    $coupon,
                    auth()->user(),
                    'order',
                    $discount,
                    $order
                );

                // Vymazat kupón z cookie/session
                $this->couponService->clearCouponFromStorage();
            }

            DB::commit();

            // Auto-login the new guest user after successful transaction commit
            if ($newUser) {
                // Store order ID in session for secure auto-login on confirmation page
                session(['pending_order_'.$order->id => true]);

                // Auto-login the new user for seamless checkout experience
                auth()->login($newUser);

                \Log::info('Guest user logged in after order creation', [
                    'user_id' => $newUser->id,
                    'order_id' => $order->id,
                ]);
            }

            // Store cart in order's admin_notes (internal use only) for potential restoration if payment fails
            $order->update([
                'admin_notes' => json_encode(array_filter([
                    'cart_backup' => $cart,
                    // Otisk dárkového košíku, viz kontrola znovupoužití čekající objednávky
                    'gift_cart_hash' => $this->giftCart->hash(),
                ], fn ($value) => $value !== null)),
                'customer_notes' => $request->notes, // Preserve user's actual notes
            ]);

            // DO NOT clear cart yet - wait for successful payment
            // DO NOT send email yet - wait for successful payment
            // DO NOT create invoice yet - wait for successful payment

            if ($request->payment_method === 'card') {
                \Log::info('Redirecting to payment.card', [
                    'order_id' => $order->id,
                    'user_id' => $order->user_id,
                    'is_authenticated' => auth()->check(),
                    'auth_user_id' => auth()->id(),
                ]);

                return redirect()->route('payment.card', $order);
            }

            return redirect()->route('order.confirmation', $order)
                ->with('success', __('flash.checkout.order_created'));

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Order creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return back()
                ->withInput()
                ->with('error', __('flash.checkout.order_error', ['error' => $e->getMessage()]));
        }
    }

    public function confirmation(Order $order, Request $request)
    {
        // Auto-login guest user if not already authenticated
        // SECURITY: Only auto-login if this session created the order
        if (! auth()->check() && $order->user_id) {
            if (session()->has('pending_order_'.$order->id)) {
                $user = \App\Models\User::find($order->user_id);
                if ($user) {
                    auth()->login($user);
                    // Clear the pending session after successful login
                    session()->forget('pending_order_'.$order->id);

                    \Log::info('Auto-logged in user for order confirmation', [
                        'user_id' => $user->id,
                        'order_id' => $order->id,
                    ]);
                }
            } else {
                \Log::warning('Auto-login blocked - no session verification', [
                    'order_id' => $order->id,
                    'user_id' => $order->user_id,
                ]);
            }
        }

        // If user is authenticated, check if order belongs to them
        if (auth()->check() && $order->user_id !== auth()->id()) {
            abort(403);
        }

        // If user is not authenticated, verify they have access.
        // Guest (user_id = null) orders are only viewable by the session that
        // created them, preventing enumeration of order details by guessing IDs.
        if (! auth()->check()) {
            if ($order->user_id !== null || ! session()->has('pending_order_'.$order->id)) {
                abort(403, 'Nemáte oprávnění zobrazit tuto stránku. Prosím přihlaste se.');
            }
        }

        // Synchronously verify payment status if returning from Stripe
        $sessionId = $request->get('session_id');
        if ($sessionId && $order->payment_status !== 'paid') {
            try {
                \Stripe\Stripe::setApiKey(config('services.stripe.secret'));
                $session = \Stripe\Checkout\Session::retrieve($sessionId);

                if ($session->payment_status === 'paid' && isset($session->metadata['order_id']) && $session->metadata['order_id'] == $order->id) {
                    // Payment was successful, update order immediately
                    $order->update([
                        'payment_status' => 'paid',
                        'status' => 'processing',
                        'stripe_payment_intent_id' => $session->payment_intent ?? null,
                        'paid_at' => now(),
                    ]);

                    \Log::info('Order payment status updated synchronously', [
                        'order_id' => $order->id,
                        'session_id' => $sessionId,
                    ]);

                    // Reload order to get updated status
                    $order->refresh();

                    // Create invoice in Fakturoid immediately after payment
                    try {
                        $fakturoidService = app(FakturoidService::class);
                        $fakturoidService->processInvoiceForOrder($order);
                        // Refresh order to get updated invoice_pdf_path
                        $order->refresh();

                        \Log::info('Fakturoid invoice created synchronously', [
                            'order_id' => $order->id,
                        ]);
                    } catch (\Exception $e) {
                        \Log::error('Failed to create Fakturoid invoice synchronously', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                        // Continue anyway - webhook will retry
                    }

                    // Send order confirmation email immediately after payment
                    try {
                        $email = $order->shipping_address['email'] ?? $order->user?->email;
                        if ($email) {
                            Mail::to($email)->send(new OrderConfirmation($order));

                            // Mark email as sent
                            $order->update(['confirmation_email_sent_at' => now()]);

                            \Log::info('Order confirmation email sent synchronously', [
                                'order_id' => $order->id,
                                'email' => $email,
                            ]);
                        }
                    } catch (\Exception $e) {
                        \Log::error('Failed to send order confirmation email synchronously', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                        // Continue anyway - webhook will retry
                    }

                    // Meta CAPI Purchase – stejné odeslání jako z webhooku, odejde jen jednou.
                    // IP a prohlížeč z tohoto requestu jen pro objednávky bez uložených meta_client_*.
                    \App\Services\MetaConversionsService::sendOrderPurchase(
                        $order,
                        \App\Helpers\MetaPixelHelper::clientIp(),
                        \App\Helpers\MetaPixelHelper::clientUserAgent(),
                    );
                }
            } catch (\Exception $e) {
                \Log::error('Failed to verify Stripe session synchronously', [
                    'order_id' => $order->id,
                    'session_id' => $sessionId,
                    'error' => $e->getMessage(),
                ]);
                // Continue anyway - webhook will handle it
            }
        }

        // Check if payment was cancelled
        $cancelled = request()->get('cancelled', false);

        // Clear cart only after successful payment (not if cancelled)
        if (! $cancelled && $order->payment_status === 'paid') {
            session()->forget('cart');
            $this->giftCart->clear();
            \Log::info('Cart cleared after successful payment', [
                'order_id' => $order->id,
            ]);
        }

        // Prevent duplicate browser Purchase pixel on page reload. Po 48 h od zaplacení
        // už Meta Pixel s CAPI nespáruje, takže by se znovuotevření počítalo jako nákup.
        $shouldFirePixel = ! session()->has('purchase_tracked_order_'.$order->id)
            && \App\Helpers\MetaPurchaseData::withinBrowserWindow($order->paid_at ?? $order->created_at);
        if ($shouldFirePixel && $order->payment_status === 'paid' && ! $cancelled) {
            session()->put('purchase_tracked_order_'.$order->id, true);
        }

        return view('checkout.confirmation', compact('order', 'cancelled', 'shouldFirePixel'));
    }

    /**
     * Create payment session for unpaid order
     */
    public function payOrder(Order $order)
    {
        // Check if order belongs to authenticated user
        if ($order->user_id !== auth()->id()) {
            abort(403, 'Nemáte oprávnění k této akci.');
        }

        // Check if order needs payment
        if (! in_array($order->payment_status, ['unpaid', 'pending'])) {
            return back()->with('error', __('flash.checkout.order_not_unpaid'));
        }

        try {
            $checkoutUrl = $this->stripeService->createOrderPaymentSession($order);

            if (! $checkoutUrl) {
                return back()->with('error', __('flash.subscription.payment_session_error'));
            }

            return redirect($checkoutUrl);
        } catch (\Exception $e) {
            \Log::error('Failed to create payment session for order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', __('flash.subscription.payment_error'));
        }
    }
}
