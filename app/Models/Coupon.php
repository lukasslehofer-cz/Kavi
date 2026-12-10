<?php

namespace App\Models;

use App\Helpers\CurrencyHelper;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'discount_type_order',
        'discount_value_order',
        'discount_value_order_eur',
        'discount_type_subscription',
        'discount_value_subscription',
        'discount_value_subscription_eur',
        'subscription_discount_months',
        'allow_repeated_subscription_usage',
        'free_shipping',
        'applies_to_gift_subscriptions',
        'is_gift_voucher',
        'gift_type',
        'min_order_value',
        'min_order_value_eur',
        'valid_from',
        'valid_until',
        'usage_limit_total',
        'usage_limit_per_user',
        'times_used',
        'is_active',
        'affiliate_partner_id',
        'affiliate_code_enabled',
        'affiliate_reward_order_type',
        'affiliate_reward_order_value',
        'affiliate_reward_order_value_eur',
        'affiliate_reward_order_min_value',
        'affiliate_reward_order_min_value_eur',
        'affiliate_reward_subscription_value',
        'affiliate_reward_subscription_value_eur',
        'affiliate_reward_subscription_months',
        'affiliate_reward_subscription_followup_value',
        'affiliate_reward_subscription_followup_value_eur',
    ];

    protected $casts = [
        'discount_value_order' => 'decimal:2',
        'discount_value_order_eur' => 'decimal:2',
        'discount_value_subscription' => 'decimal:2',
        'discount_value_subscription_eur' => 'decimal:2',
        'min_order_value' => 'decimal:2',
        'min_order_value_eur' => 'decimal:2',
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'free_shipping' => 'boolean',
        'applies_to_gift_subscriptions' => 'boolean',
        'is_gift_voucher' => 'boolean',
        'is_active' => 'boolean',
        'allow_repeated_subscription_usage' => 'boolean',
        'affiliate_code_enabled' => 'boolean',
        'affiliate_reward_order_value' => 'decimal:2',
        'affiliate_reward_order_value_eur' => 'decimal:2',
        'affiliate_reward_order_min_value' => 'decimal:2',
        'affiliate_reward_order_min_value_eur' => 'decimal:2',
        'affiliate_reward_subscription_value' => 'decimal:2',
        'affiliate_reward_subscription_value_eur' => 'decimal:2',
        'affiliate_reward_subscription_followup_value' => 'decimal:2',
        'affiliate_reward_subscription_followup_value_eur' => 'decimal:2',
    ];

    /**
     * Get the order discount value in current currency
     */
    public function getOrderDiscountValue(): float
    {
        return CurrencyHelper::price($this->discount_value_order, $this->discount_value_order_eur);
    }

    /**
     * Get the subscription discount value in current currency
     */
    public function getSubscriptionDiscountValue(): float
    {
        return CurrencyHelper::price($this->discount_value_subscription, $this->discount_value_subscription_eur);
    }

    /**
     * Get the minimum order value in current currency
     */
    public function getMinOrderValue(): ?float
    {
        if ($this->min_order_value === null && $this->min_order_value_eur === null) {
            return null;
        }

        return CurrencyHelper::price($this->min_order_value ?? 0, $this->min_order_value_eur ?? 0);
    }

    /**
     * Dárek, ze kterého kupon vznikl (jen u kuponů s gift_type)
     */
    public function giftPurchase()
    {
        return $this->hasOne(GiftPurchase::class);
    }

    /**
     * Kupon vygenerovaný z prodaného dárku (předplatné nebo poukaz)
     */
    public function isGiftCode(): bool
    {
        return $this->gift_type !== null;
    }

    /**
     * Kód dárkového předplatného - uplatní se jen přes stránku uplatnění dárku
     */
    public function isGiftSubscriptionCode(): bool
    {
        return $this->gift_type === GiftPurchase::TYPE_SUBSCRIPTION;
    }

    /**
     * Sleva na předplatné za jeden měsíc se odečte i z dárkového předplatného v košíku
     * (zapíná se u kódu v adminu, jen jednou za objednávku). Kódy vzniklé z prodaného
     * dárku na nákup dárku neplatí nikdy, dárkové poukazy se nezlevňují vůbec.
     */
    public function appliesToGiftSubscriptions(): bool
    {
        return $this->applies_to_gift_subscriptions
            && $this->gift_type === null
            && $this->discount_type_subscription !== 'none';
    }

    /**
     * Popis slevy na dárkové předplatné v pokladně: procento, nebo skutečně odečtená
     * částka (pevná sleva je omezená cenou boxu)
     */
    public function getGiftSubscriptionDiscountDescription(float $appliedDiscount): string
    {
        if ($this->discount_type_subscription === 'percentage') {
            return "-{$this->discount_value_subscription}%";
        }

        return '-'.CurrencyHelper::formatAmount($appliedDiscount);
    }

    /**
     * Vztah k použitím kupónu
     */
    public function usages()
    {
        return $this->hasMany(CouponUsage::class);
    }

    /**
     * Vztah k objednávkám
     */
    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Vztah k předplatným
     */
    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * Affiliate vztahy
     */
    public function affiliatePartner()
    {
        return $this->belongsTo(User::class, 'affiliate_partner_id');
    }

    public function affiliateLinks()
    {
        return $this->hasMany(AffiliateLink::class);
    }

    public function affiliateRewards()
    {
        return $this->hasMany(AffiliateReward::class);
    }

    /**
     * Scope pro aktivní kupóny
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Ověří, zda je kupón platný (aktivní a v platnosti)
     */
    public function isValid(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $now = now();

        if ($this->valid_from && $now->lt($this->valid_from)) {
            return false;
        }

        if ($this->valid_until && $now->gt($this->valid_until)) {
            return false;
        }

        return true;
    }

    /**
     * Ověří, zda není překročený celkový limit použití
     */
    public function hasReachedTotalLimit(): bool
    {
        if ($this->usage_limit_total === null) {
            return false;
        }

        return $this->times_used >= $this->usage_limit_total;
    }

    /**
     * Ověří, zda uživatel nepřekročil svůj limit použití
     */
    public function hasUserReachedLimit(?int $userId): bool
    {
        if ($this->usage_limit_per_user === null) {
            return false;
        }

        if ($userId === null) {
            return false; // Guest nemá omezení
        }

        $userUsageCount = $this->usages()->where('user_id', $userId)->count();

        return $userUsageCount >= $this->usage_limit_per_user;
    }

    /**
     * Ověří, zda je splněna minimální hodnota objednávky
     */
    public function meetsMinimumOrderValue(float $orderValue): bool
    {
        $minValue = $this->getMinOrderValue();
        if ($minValue === null) {
            return true;
        }

        return $orderValue >= $minValue;
    }

    /**
     * Vypočítá slevu pro jednorázový nákup
     */
    public function calculateOrderDiscount(float $subtotal): float
    {
        if ($this->discount_type_order === 'none') {
            return 0;
        }

        if ($this->discount_type_order === 'percentage') {
            return round($subtotal * ($this->discount_value_order / 100), 2);
        }

        if ($this->discount_type_order === 'fixed') {
            $discountValue = $this->getOrderDiscountValue();

            return min($discountValue, $subtotal); // Sleva nemůže být vyšší než subtotal
        }

        return 0;
    }

    /**
     * Vypočítá slevu pro předplatné
     */
    public function calculateSubscriptionDiscount(float $price): float
    {
        if ($this->discount_type_subscription === 'none') {
            return 0;
        }

        if ($this->discount_type_subscription === 'percentage') {
            return round($price * ($this->discount_value_subscription / 100), 2);
        }

        if ($this->discount_type_subscription === 'fixed') {
            $discountValue = $this->getSubscriptionDiscountValue();

            return min($discountValue, $price); // Sleva nemůže být vyšší než cena
        }

        return 0;
    }

    /**
     * Má kupón slevu pro jednorázové objednávky?
     */
    public function hasOrderDiscount(): bool
    {
        return $this->discount_type_order !== 'none' || $this->free_shipping;
    }

    /**
     * Má kupón slevu pro předplatné?
     */
    public function hasSubscriptionDiscount(): bool
    {
        return $this->discount_type_subscription !== 'none';
    }

    /**
     * Zvýší počet použití kupónu
     */
    public function incrementUsage(): void
    {
        $this->increment('times_used');
    }

    /**
     * Získá lidsky čitelný popis slevy pro objednávky
     */
    public function getOrderDiscountDescription(): string
    {
        if ($this->discount_type_order === 'percentage') {
            return "-{$this->discount_value_order}%";
        }

        if ($this->discount_type_order === 'fixed') {
            $value = $this->getOrderDiscountValue();

            return '-'.CurrencyHelper::formatAmount($value);
        }

        if ($this->free_shipping) {
            return __('shop.coupon.free_shipping');
        }

        return __('shop.coupon.no_discount');
    }

    /**
     * Získá lidsky čitelný popis slevy pro předplatné
     */
    public function getSubscriptionDiscountDescription(): string
    {
        if ($this->discount_type_subscription === 'percentage') {
            $desc = "-{$this->discount_value_subscription}%";
        } elseif ($this->discount_type_subscription === 'fixed') {
            $value = $this->getSubscriptionDiscountValue();
            $desc = '-'.CurrencyHelper::formatAmount($value);
        } else {
            return __('shop.coupon.no_discount');
        }

        if ($this->subscription_discount_months) {
            $desc .= trans_choice('shop.coupon.for_months', $this->subscription_discount_months, ['count' => $this->subscription_discount_months]);
        } else {
            $desc .= __('shop.coupon.unlimited');
        }

        return $desc;
    }

    /**
     * Skloňování slova "měsíc"
     */
    private function getMonthsWord(int $count): string
    {
        if ($count === 1) {
            return 'měsíc';
        } elseif ($count >= 2 && $count <= 4) {
            return 'měsíce';
        } else {
            return 'měsíců';
        }
    }

    /**
     * Má kupón aktivní affiliate odměny?
     */
    public function hasAffiliateRewards(): bool
    {
        return $this->affiliate_code_enabled && $this->affiliate_partner_id !== null;
    }

    /**
     * Má affiliate odměnu pro objednávky?
     */
    public function hasAffiliateOrderReward(): bool
    {
        return $this->hasAffiliateRewards() && $this->affiliate_reward_order_type !== 'none';
    }

    /**
     * Má affiliate odměnu pro předplatné?
     */
    public function hasAffiliateSubscriptionReward(): bool
    {
        return $this->hasAffiliateRewards() && $this->affiliate_reward_subscription_value > 0;
    }

    /**
     * Má kupón navazující (dlouhodobou) odměnu za rozesílky nad rámec prvních N?
     */
    public function hasAffiliateSubscriptionFollowupReward(): bool
    {
        return $this->hasAffiliateSubscriptionReward()
            && $this->affiliate_reward_subscription_months !== null
            && $this->affiliate_reward_subscription_followup_value > 0;
    }

    /**
     * Získá hodnotu affiliate odměny pro objednávky
     *
     * @param  string|null  $currency  CZK/EUR – vždy předej explicitně mimo request (webhook, cron)
     */
    public function getAffiliateOrderRewardValue(?string $currency = null): float
    {
        return CurrencyHelper::priceFor($currency, $this->affiliate_reward_order_value, $this->affiliate_reward_order_value_eur);
    }

    /**
     * Získá minimální hodnotu objednávky pro affiliate odměnu
     */
    public function getAffiliateOrderMinValue(?string $currency = null): ?float
    {
        if ($this->affiliate_reward_order_min_value === null && $this->affiliate_reward_order_min_value_eur === null) {
            return null;
        }

        return CurrencyHelper::priceFor($currency, $this->affiliate_reward_order_min_value ?? 0, $this->affiliate_reward_order_min_value_eur ?? 0);
    }

    /**
     * Získá základní hodnotu affiliate odměny pro předplatné (prvních N rozesílek)
     */
    public function getAffiliateSubscriptionRewardValue(?string $currency = null): float
    {
        return CurrencyHelper::priceFor($currency, $this->affiliate_reward_subscription_value, $this->affiliate_reward_subscription_value_eur);
    }

    /**
     * Získá navazující (dlouhodobou) hodnotu affiliate odměny pro předplatné
     */
    public function getAffiliateSubscriptionFollowupRewardValue(?string $currency = null): float
    {
        return CurrencyHelper::priceFor($currency, $this->affiliate_reward_subscription_followup_value, $this->affiliate_reward_subscription_followup_value_eur);
    }

    /**
     * Určí sazbu (tier) pro dané opakování předplatného
     *
     * @return string|null 'initial' | 'followup' | null (bez odměny)
     */
    public function affiliateSubscriptionTierFor(int $paymentNumber): ?string
    {
        if (! $this->hasAffiliateSubscriptionReward()) {
            return null;
        }

        $limit = $this->affiliate_reward_subscription_months;

        // Bez limitu = základní sazba napořád (dosavadní chování)
        if ($limit === null) {
            return 'initial';
        }

        if ($paymentNumber <= $limit) {
            return 'initial';
        }

        return $this->hasAffiliateSubscriptionFollowupReward() ? 'followup' : null;
    }

    /**
     * Vypočítá affiliate odměnu pro objednávku
     */
    public function calculateAffiliateOrderReward(float $orderValue, ?string $currency = null): float
    {
        if (! $this->hasAffiliateOrderReward()) {
            return 0;
        }

        // Kontrola minimální hodnoty
        $minValue = $this->getAffiliateOrderMinValue($currency);
        if ($minValue !== null && $orderValue < $minValue) {
            return 0;
        }

        if ($this->affiliate_reward_order_type === 'percentage') {
            return round($orderValue * ($this->affiliate_reward_order_value / 100), 2);
        }

        if ($this->affiliate_reward_order_type === 'fixed') {
            return $this->getAffiliateOrderRewardValue($currency);
        }

        return 0;
    }

    /**
     * Vypočítá affiliate odměnu za konkrétní opakování předplatného
     */
    public function calculateAffiliateSubscriptionReward(int $paymentNumber = 1, ?string $currency = null): float
    {
        return match ($this->affiliateSubscriptionTierFor($paymentNumber)) {
            'initial' => $this->getAffiliateSubscriptionRewardValue($currency),
            'followup' => $this->getAffiliateSubscriptionFollowupRewardValue($currency),
            default => 0,
        };
    }

    /**
     * Lidský popis schématu odměny za předplatné (pro dashboard, maily a admin)
     *
     * @param  string|null  $locale  Jazyk textu – v mailech předej jazyk e-mailu,
     *                               ten se renderuje mimo request.
     */
    public function getAffiliateSubscriptionRewardDescription(?string $currency = null, ?string $locale = null): ?string
    {
        if (! $this->hasAffiliateSubscriptionReward()) {
            return null;
        }

        $currency = $currency ?? CurrencyHelper::code();

        $initial = CurrencyHelper::formatByCurrency(
            $this->getAffiliateSubscriptionRewardValue($currency),
            $currency
        );

        $limit = $this->affiliate_reward_subscription_months;

        if ($limit === null) {
            return __('affiliate.reward_scheme_unlimited', ['amount' => $initial], $locale);
        }

        if (! $this->hasAffiliateSubscriptionFollowupReward()) {
            return trans_choice('affiliate.reward_scheme_limited', $limit, [
                'amount' => $initial,
                'count' => $limit,
            ], $locale);
        }

        $followup = CurrencyHelper::formatByCurrency(
            $this->getAffiliateSubscriptionFollowupRewardValue($currency),
            $currency
        );

        return trans_choice('affiliate.reward_scheme_tiered', $limit, [
            'amount' => $initial,
            'count' => $limit,
            'followup' => $followup,
        ], $locale);
    }
}
