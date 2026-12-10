<?php

namespace App\Services;

use App\Helpers\VatHelper;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\User;

class CouponService
{
    /**
     * Validuje kupón a vrátí chybovou zprávu nebo null pokud je OK
     */
    public function validateCoupon(
        string $code,
        ?User $user,
        string $type = 'order', // 'order' nebo 'subscription'
        ?float $orderValue = null,
        ?float $giftSubscriptionValue = null // dárková předplatná v košíku (jen 'order')
    ): array {
        $coupon = Coupon::where('code', trim($code))->first();

        // Dárkové kódy (XXXX-XXXX) projdou i s mezerami nebo bez pomlčky. Až po přesné
        // shodě, aby se běžný kupon stejného tvaru (VANOCE25) nepřepsal na VANO-CE25.
        if (! $coupon && \App\Helpers\GiftCode::looksLikeGiftCode($code)) {
            $code = \App\Helpers\GiftCode::normalize($code);
            $coupon = Coupon::where('code', $code)->whereNotNull('gift_type')->first();
        }

        if (! $coupon) {
            return ['valid' => false, 'message' => __('checkout.coupon.not_found')];
        }

        // Kód dárkového předplatného se uplatní jen na stránce uplatnění dárku. V běžné
        // pokladně by odemkl 100% slevu na libovolný box a založil placené předplatné.
        if ($coupon->isGiftSubscriptionCode()) {
            return ['valid' => false, 'message' => __('gifts.cart.subscription_code_redeem_only', [
                'url' => \App\Models\GiftPurchase::redeemDisplayFor(app()->getLocale()),
            ])];
        }

        // Poukaz platí jen v měně, ve které byl koupen (na druhé doméně by sleva vyšla 0)
        if ($coupon->gift_type === \App\Models\GiftPurchase::TYPE_VOUCHER
            && $coupon->giftPurchase && $coupon->giftPurchase->currency !== \App\Helpers\CurrencyHelper::code()) {
            return ['valid' => false, 'message' => __('gifts.cart.voucher_other_currency', [
                'site' => \App\Models\GiftPurchase::siteDisplayFor($coupon->giftPurchase->locale),
            ])];
        }

        if (! $coupon->isValid()) {
            return ['valid' => false, 'message' => __('checkout.coupon.expired')];
        }

        if ($coupon->hasReachedTotalLimit()) {
            return ['valid' => false, 'message' => __('checkout.coupon.total_limit')];
        }

        if ($coupon->hasUserReachedLimit($user?->id)) {
            return ['valid' => false, 'message' => __('checkout.coupon.user_limit')];
        }

        // Dárkové předplatné v košíku: kód s příznakem z něj odečte měsíční slevu na
        // předplatné a dárek se započte do minimální hodnoty objednávky. Sleva z objednávky
        // platí dál jen na zboží. Bez příznaku a bez jiného zboží není co zlevnit.
        $physicalValue = $orderValue;
        $giftApplies = $type === 'order' && $giftSubscriptionValue > 0 && $coupon->appliesToGiftSubscriptions();

        if ($type === 'order' && $giftSubscriptionValue > 0) {
            if ($giftApplies) {
                $orderValue = ($orderValue ?? 0) + $giftSubscriptionValue;
            } elseif (! $orderValue) {
                return ['valid' => false, 'message' => __('checkout.coupon.not_for_gifts'), 'reason' => 'not_for_gifts'];
            }
        }

        // Kontrola typu kupónu (kód jen se slevou na předplatné projde, když zlevní dárek)
        if ($type === 'order' && ! $coupon->hasOrderDiscount() && ! $giftApplies) {
            return ['valid' => false, 'message' => __('checkout.coupon.not_for_orders')];
        }

        if ($type === 'subscription' && ! $coupon->hasSubscriptionDiscount()) {
            return ['valid' => false, 'message' => __('checkout.coupon.not_for_subscriptions')];
        }

        // Kontrola, zda uživatel již někdy použil jakýkoliv kupón na předplatné
        if ($type === 'subscription' && $user !== null) {
            if (! $coupon->allow_repeated_subscription_usage && $this->hasUserEverUsedSubscriptionCoupon($user->id)) {
                return [
                    'valid' => false,
                    'message' => __('checkout.coupon.subscription_already_used'),
                ];
            }
        }

        // Kontrola minimální hodnoty objednávky (pouze pro jednorázové objednávky)
        if ($type === 'order' && $orderValue !== null && ! $coupon->meetsMinimumOrderValue($orderValue)) {
            $formattedMin = \App\Helpers\CurrencyHelper::formatAmount($coupon->getMinOrderValue());

            return [
                'valid' => false,
                'message' => __('checkout.coupon.min_order_value', ['min' => $formattedMin]),
            ];
        }

        // Kontrola, zda pevná sleva nepřesahuje hodnotu košíku
        if ($orderValue !== null) {
            $fixedDiscountValue = null;
            $comparedValue = $orderValue;

            // Sleva z objednávky jde jen na zboží (dárek má vlastní měsíční slevu)
            if ($type === 'order' && $coupon->discount_type_order === 'fixed' && $physicalValue > 0) {
                $fixedDiscountValue = $coupon->getOrderDiscountValue();
                $comparedValue = $physicalValue;
            } elseif ($type === 'subscription' && $coupon->discount_type_subscription === 'fixed') {
                $fixedDiscountValue = $coupon->getSubscriptionDiscountValue();
            }

            // Dárkový poukaz na předplatné musí být ostře menší než první platba: platba
            // se zakládá přes Stripe s uložením karty a 0 Kč tam projít nemůže
            $exceeds = $type === 'subscription' && $coupon->gift_type === \App\Models\GiftPurchase::TYPE_VOUCHER
                ? $fixedDiscountValue !== null && $fixedDiscountValue >= $comparedValue
                : $fixedDiscountValue !== null && $fixedDiscountValue > $comparedValue;

            if ($exceeds) {
                $formattedDiscount = \App\Helpers\CurrencyHelper::formatAmount($fixedDiscountValue);
                $formattedTotal = \App\Helpers\CurrencyHelper::formatAmount($comparedValue);

                return [
                    'valid' => false,
                    'message' => __('checkout.coupon.exceeds_cart_value', [
                        'discount' => $formattedDiscount,
                        'total' => $formattedTotal,
                    ]),
                ];
            }
        }

        return ['valid' => true, 'coupon' => $coupon];
    }

    /**
     * Aplikuje kupón na objednávku a vrátí upravené ceny
     *
     * @param  float  $subtotal  Celková cena produktů
     * @param  float  $shipping  Cena dopravy
     * @param  float|null  $discountableSubtotal  Cena produktů, na které se vztahuje sleva (null = použít subtotal)
     * @param  array|null  $items  Pole položek s 'total' a 'vat_rate' pro proporcionální výpočet DPH
     */
    public function applyToOrder(Coupon $coupon, float $subtotal, float $shipping, ?float $discountableSubtotal = null, ?array $items = null): array
    {
        $discount = 0;
        $freeShipping = false;

        // Pokud není specifikován discountableSubtotal, použít celý subtotal
        $discountableAmount = $discountableSubtotal ?? $subtotal;

        // Sleva z částky - pouze z produktů, které nejsou vyloučeny ze slev
        if ($coupon->hasOrderDiscount()) {
            $discount = $coupon->calculateOrderDiscount($discountableAmount);
        }

        // Doprava zdarma
        if ($coupon->free_shipping) {
            $freeShipping = true;
            $shipping = 0;
        }

        $newSubtotal = $subtotal - $discount;
        $newTotal = $newSubtotal + $shipping;

        // Proporcionální výpočet DPH pokud jsou poskytnuty položky
        if ($items !== null && ! empty($items)) {
            // Agregovat položky podle DPH sazeb
            $itemsByVatRate = [];
            foreach ($items as $item) {
                $vatRate = $item['vat_rate'];
                if (! isset($itemsByVatRate[$vatRate])) {
                    $itemsByVatRate[$vatRate] = 0;
                }
                $itemsByVatRate[$vatRate] += $item['total'];
            }

            $totalNet = 0;
            $vat = 0;

            // DPH z položek po slevě (u dárkového voucheru se DPH počítá z plné ceny)
            foreach ($itemsByVatRate as $vatRate => $amount) {
                if ($coupon->is_gift_voucher) {
                    // Gift voucher: DPH z plné ceny (voucher je platební metoda, ne sleva)
                    $totalNet += VatHelper::calculateNet($amount, $vatRate);
                    $vat += VatHelper::calculateVat($amount, $vatRate);
                } else {
                    $proportion = $amount / $subtotal;
                    $discountPortion = $discount * $proportion;
                    $amountAfterDiscount = $amount - $discountPortion;

                    $totalNet += VatHelper::calculateNet($amountAfterDiscount, $vatRate);
                    $vat += VatHelper::calculateVat($amountAfterDiscount, $vatRate);
                }
            }

            // DPH z dopravy (proporcionální rozdělení)
            if ($shipping > 0) {
                $shippingByVat = VatHelper::calculateProportionalShipping($itemsByVatRate, $shipping);
                foreach ($shippingByVat as $vatRate => $shippingPortion) {
                    $totalNet += VatHelper::calculateNet($shippingPortion, $vatRate);
                    $vat += VatHelper::calculateVat($shippingPortion, $vatRate);
                }
            }

            $totalWithoutVat = $totalNet;
        } else {
            // Fallback na starý výpočet pokud items nejsou poskytnuty
            $totalWithoutVat = round($newTotal / 1.21, 2);
            $vat = round($newTotal - $totalWithoutVat, 2);
        }

        return [
            'discount' => $discount,
            'subtotal' => $newSubtotal,
            'shipping' => $shipping,
            'total' => $newTotal,
            'total_without_vat' => $totalWithoutVat,
            'vat' => $vat,
            'free_shipping' => $freeShipping,
            'is_gift_voucher' => $coupon->is_gift_voucher,
        ];
    }

    /**
     * Kupón v pokladně e-shopu. Zboží dostane slevu z objednávky jako dosud. Dárková
     * předplatná jen u kódu s applies_to_gift_subscriptions: jednou za objednávku se
     * odečte sleva na předplatné za jeden měsíc (z ceny jednoho boxu), a to u dárku
     * s nejdražším boxem. Poukazy se nezlevňují nikdy, volající je přičte k součtům
     * až potom stejně jako dárky, na které kód neplatí.
     *
     * @param  array  $items  Fyzické položky s 'total' a 'vat_rate'
     * @param  array<string, array<string, mixed>>  $giftLines  Řádky dárkového košíku (klíč = id řádku)
     * @return array Výsledek applyToOrder() a navíc 'gift_discounts' => [id řádku => sleva]
     *               se všemi dárkovými předplatnými, na která kód platí (ostatní mají 0)
     */
    public function applyToCheckout(Coupon $coupon, float $subtotal, float $shipping, float $discountableSubtotal, array $items, array $giftLines = []): array
    {
        $result = ! empty($items)
            ? $this->applyToOrder($coupon, $subtotal, $shipping, $discountableSubtotal, $items)
            : [
                'discount' => 0.0,
                'subtotal' => 0.0,
                'shipping' => $shipping,
                'total' => $shipping,
                'total_without_vat' => 0.0,
                'vat' => 0.0,
                'free_shipping' => false,
                'is_gift_voucher' => $coupon->is_gift_voucher,
            ];
        $result['gift_discounts'] = [];

        $giftSubscriptions = $coupon->appliesToGiftSubscriptions()
            ? array_filter($giftLines, fn ($line) => $line['type'] === \App\Models\GiftPurchase::TYPE_SUBSCRIPTION)
            : [];

        if (empty($giftSubscriptions)) {
            return $result;
        }

        // Sleva jen jednou za objednávku: u dárku s nejdražším boxem
        $boxPrice = fn ($line) => $line['price'] / max(1, (int) $line['months']);
        $discountedId = null;
        foreach ($giftSubscriptions as $id => $line) {
            if ($discountedId === null || $boxPrice($line) > $boxPrice($giftSubscriptions[$discountedId])) {
                $discountedId = $id;
            }
        }

        foreach ($giftSubscriptions as $id => $line) {
            $discount = $id === $discountedId
                ? round(min($coupon->calculateSubscriptionDiscount($boxPrice($line)), $line['price']), 2)
                : 0.0;
            $paid = $line['price'] - $discount;
            // Dárkový voucher je platební metoda: DPH z plné ceny
            $vatBase = $coupon->is_gift_voucher ? $line['price'] : $paid;

            $result['gift_discounts'][$id] = $discount;
            $result['discount'] += $discount;
            $result['subtotal'] += $paid;
            $result['total'] += $paid;
            $result['total_without_vat'] += VatHelper::calculateNet($vatBase, $line['vat_rate']);
            $result['vat'] += VatHelper::calculateVat($vatBase, $line['vat_rate']);
        }

        return $result;
    }

    /**
     * Aplikuje kupón na předplatné a vrátí upravenou cenu
     */
    public function applyToSubscription(Coupon $coupon, float $price): array
    {
        $discount = $coupon->calculateSubscriptionDiscount($price);
        $newPrice = $price - $discount;

        // Přepočet DPH - předplatné je vždy káva = 12% DPH
        // U dárkového voucheru se DPH počítá z plné ceny (voucher je platební metoda)
        $subscriptionVatRate = 12.00;
        $vatBase = $coupon->is_gift_voucher ? $price : $newPrice;
        $priceWithoutVat = VatHelper::calculateNet($vatBase, $subscriptionVatRate);
        $vat = VatHelper::calculateVat($vatBase, $subscriptionVatRate);

        return [
            'discount' => $discount,
            'price' => $newPrice,
            'price_without_vat' => $priceWithoutVat,
            'vat' => $vat,
            'months' => $coupon->subscription_discount_months, // null = neomezeně
            'is_gift_voucher' => $coupon->is_gift_voucher,
        ];
    }

    /**
     * Zaznamená použití kupónu
     */
    /**
     * Uvolní použití dárkového kódu (poukazu) u nezaplacené objednávky, která propadla
     * nebo ji zrušil admin. Použití se zapisuje už při vytvoření objednávky, takže
     * jednorázový kód by jinak spálila i opuštěná platba.
     *
     * Záměrně jen pro kupony z dárků (gift_type), účetnictví ostatních kuponů a
     * statistiky partnerů zůstávají beze změny.
     */
    public function releaseOrderUsage(Order $order): int
    {
        if ($order->payment_status === 'paid') {
            return 0;
        }

        $released = 0;

        $usages = CouponUsage::with('coupon')->where('order_id', $order->id)->get();

        foreach ($usages as $usage) {
            if (! $usage->coupon || ! $usage->coupon->isGiftCode()) {
                continue;
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($usage) {
                $coupon = Coupon::lockForUpdate()->find($usage->coupon_id);
                $usage->delete();
                if ($coupon && $coupon->times_used > 0) {
                    $coupon->decrement('times_used');
                }
            });

            $released++;

            \Log::info('Gift coupon usage released for unpaid order', [
                'order_id' => $order->id,
                'coupon_id' => $usage->coupon_id,
            ]);
        }

        return $released;
    }

    public function recordUsage(
        Coupon $coupon,
        ?User $user,
        string $type,
        float $discountAmount,
        ?Order $order = null,
        ?Subscription $subscription = null
    ): CouponUsage {
        // IDEMPOTENCE: Check if usage already exists
        $existingUsage = null;

        if ($order) {
            $existingUsage = CouponUsage::where('coupon_id', $coupon->id)
                ->where('order_id', $order->id)
                ->first();
        } elseif ($subscription) {
            $existingUsage = CouponUsage::where('coupon_id', $coupon->id)
                ->where('subscription_id', $subscription->id)
                ->first();
        }

        if ($existingUsage) {
            \Log::info('Coupon usage already recorded (idempotent)', [
                'coupon_id' => $coupon->id,
                'order_id' => $order?->id,
                'subscription_id' => $subscription?->id,
                'existing_usage_id' => $existingUsage->id,
            ]);

            return $existingUsage;
        }

        // Zvýšit počítadlo použití
        $coupon->incrementUsage();

        // Vytvořit záznam o použití
        return CouponUsage::create([
            'coupon_id' => $coupon->id,
            'user_id' => $user?->id,
            'order_id' => $order?->id,
            'subscription_id' => $subscription?->id,
            'usage_type' => $type,
            'discount_amount' => $discountAmount,
        ]);
    }

    /**
     * Získá kupón z cookie nebo session
     */
    public function getCouponFromStorage(): ?string
    {
        // 1. Nejprve ručně zadaný kód (nejvyšší priorita)
        $code = session('coupon_code');

        if (! $code) {
            // 2. Zkusit cookie (uložené z linku)
            $code = request()->cookie('coupon_code');
        }

        if (! $code) {
            // 3. Fallback na affiliate kód ze session
            $code = session('affiliate_code');
        }

        return $code;
    }

    /**
     * Uloží kupón do cookie (pro aktivaci přes link)
     */
    public function storeCouponInCookie(string $code): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie('coupon_code', $code, 60 * 24 * 7); // 7 dní
    }

    /**
     * Smaže kupón z cookie a session
     */
    public function clearCouponFromStorage(): void
    {
        session()->forget('coupon_code');
        cookie()->queue(cookie()->forget('coupon_code'));
    }

    /**
     * Zkontroluje, zda předplatné má aktivní slevu
     */
    public function hasActiveDiscount(Subscription $subscription): bool
    {
        if (! $subscription->coupon_id || ! $subscription->discount_amount) {
            return false;
        }

        // Pokud je discount_months_remaining null, sleva je neomezená
        if ($subscription->discount_months_remaining === null) {
            return true;
        }

        // Pokud zbývají měsíce se slevou
        return $subscription->discount_months_remaining > 0;
    }

    /**
     * Sníží počet zbývajících měsíců slevy předplatného
     */
    public function decrementSubscriptionDiscountMonth(Subscription $subscription): void
    {
        if ($subscription->discount_months_remaining === null) {
            // Neomezená sleva, nic nedělat
            return;
        }

        if ($subscription->discount_months_remaining > 0) {
            $subscription->decrement('discount_months_remaining');

            // Pokud došly měsíce, vymazat slevu
            if ($subscription->discount_months_remaining <= 0) {
                $subscription->update([
                    'discount_amount' => 0,
                    'discount_months_remaining' => 0,
                ]);
            }
        }
    }

    /**
     * Získá aktuální cenu předplatného (s případnou slevou)
     */
    public function getSubscriptionPrice(Subscription $subscription): float
    {
        // Fallback na plán jde přes SubscriptionPricing, aby se u EUR předplatného
        // nevzal syrový CZK sloupec plan->price.
        $basePrice = \App\Helpers\SubscriptionPricing::boxPrice($subscription);

        return max(0, $basePrice - \App\Helpers\SubscriptionPricing::discount($subscription));
    }

    /**
     * Zkontroluje, zda uživatel již někdy použil jakýkoliv kupón na předplatné
     */
    public function hasUserEverUsedSubscriptionCoupon(int $userId): bool
    {
        return CouponUsage::where('user_id', $userId)
            ->where('usage_type', 'subscription')
            ->exists();
    }
}
