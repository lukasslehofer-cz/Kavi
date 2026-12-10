<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use Illuminate\Http\Request;

class CouponController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'admin']);
    }

    /**
     * Display a listing of coupons
     */
    public function index(Request $request)
    {
        // Kupony vygenerované z dárků mají vlastní přehled (Dárky), tady jen na vyžádání
        $coupons = Coupon::withCount('usages')
            ->when(! $request->boolean('gifts'), fn ($q) => $q->whereNull('gift_type'))
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        return view('admin.coupons.index', compact('coupons'));
    }

    /**
     * Show the form for creating a new coupon
     */
    public function create()
    {
        return view('admin.coupons.create');
    }

    /**
     * Store a newly created coupon
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|unique:coupons,code|max:50',
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',

            // Jednorázový nákup
            'discount_type_order' => 'required|in:percentage,fixed,none',
            'discount_value_order' => 'nullable|numeric|min:0',
            'discount_value_order_eur' => 'nullable|numeric|min:0',
            'free_shipping' => 'boolean',
            'applies_to_gift_subscriptions' => 'boolean',
            'is_gift_voucher' => 'boolean',

            // Předplatné
            'discount_type_subscription' => 'required|in:percentage,fixed,none',
            'discount_value_subscription' => 'nullable|numeric|min:0',
            'discount_value_subscription_eur' => 'nullable|numeric|min:0',
            'subscription_discount_months' => 'nullable|integer|min:1',
            'allow_repeated_subscription_usage' => 'boolean',

            // Minimální hodnota
            'min_order_value' => 'nullable|numeric|min:0',
            'min_order_value_eur' => 'nullable|numeric|min:0',

            // Platnost
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',

            // Limity
            'usage_limit_total' => 'nullable|integer|min:1',
            'usage_limit_per_user' => 'nullable|integer|min:1',

            // Affiliate
            'affiliate_code_enabled' => 'boolean',
            'affiliate_partner_id' => 'nullable|exists:users,id',
            'affiliate_reward_order_type' => 'nullable|in:percentage,fixed,none',
            'affiliate_reward_order_value' => 'nullable|numeric|min:0',
            'affiliate_reward_order_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_order_min_value' => 'nullable|numeric|min:0',
            'affiliate_reward_order_min_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_value' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_months' => 'nullable|integer|min:1',
            'affiliate_reward_subscription_followup_value' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_followup_value_eur' => 'nullable|numeric|min:0',

            'is_active' => 'boolean',
        ]);

        // Upravit code na uppercase
        $validated['code'] = strtoupper($validated['code']);

        // Výchozí hodnoty
        $validated['free_shipping'] = $request->has('free_shipping');
        $validated['applies_to_gift_subscriptions'] = $this->appliesToGiftSubscriptions($request);
        $validated['is_gift_voucher'] = $request->has('is_gift_voucher');
        $validated['is_active'] = $request->has('is_active');
        $validated['affiliate_code_enabled'] = $request->has('affiliate_code_enabled');
        $validated['allow_repeated_subscription_usage'] = $request->has('allow_repeated_subscription_usage');

        $coupon = Coupon::create($validated);

        // Vytvořit affiliate link pokud je affiliate enabled
        if ($coupon->affiliate_code_enabled && $coupon->affiliate_partner_id) {
            $affiliateService = app(\App\Services\AffiliateService::class);
            $affiliateService->createAffiliateLink($coupon);
        }

        return redirect()->route('admin.coupons.index')
            ->with('success', 'Kupón byl úspěšně vytvořen!');
    }

    /**
     * Sleva na dárkové předplatné se bere ze slevy na předplatné, bez ní příznak nedává smysl
     */
    private function appliesToGiftSubscriptions(Request $request): bool
    {
        if (! $request->has('applies_to_gift_subscriptions')) {
            return false;
        }

        if ($request->input('discount_type_subscription') === 'none') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'applies_to_gift_subscriptions' => 'Na dárkové předplatné se odečítá sleva na předplatné – nastavte ji výše.',
            ]);
        }

        return true;
    }

    /**
     * Show the form for editing the specified coupon
     */
    public function edit(Coupon $coupon)
    {
        $coupon->loadCount('usages');

        return view('admin.coupons.edit', compact('coupon'));
    }

    /**
     * Update the specified coupon
     */
    public function update(Request $request, Coupon $coupon)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:50|unique:coupons,code,'.$coupon->id,
            'name' => 'nullable|string|max:255',
            'description' => 'nullable|string',

            // Jednorázový nákup
            'discount_type_order' => 'required|in:percentage,fixed,none',
            'discount_value_order' => 'nullable|numeric|min:0',
            'discount_value_order_eur' => 'nullable|numeric|min:0',
            'free_shipping' => 'boolean',
            'applies_to_gift_subscriptions' => 'boolean',
            'is_gift_voucher' => 'boolean',

            // Předplatné
            'discount_type_subscription' => 'required|in:percentage,fixed,none',
            'discount_value_subscription' => 'nullable|numeric|min:0',
            'discount_value_subscription_eur' => 'nullable|numeric|min:0',
            'subscription_discount_months' => 'nullable|integer|min:1',
            'allow_repeated_subscription_usage' => 'boolean',

            // Minimální hodnota
            'min_order_value' => 'nullable|numeric|min:0',
            'min_order_value_eur' => 'nullable|numeric|min:0',

            // Platnost
            'valid_from' => 'nullable|date',
            'valid_until' => 'nullable|date|after_or_equal:valid_from',

            // Limity
            'usage_limit_total' => 'nullable|integer|min:1',
            'usage_limit_per_user' => 'nullable|integer|min:1',

            // Affiliate
            'affiliate_code_enabled' => 'boolean',
            'affiliate_partner_id' => 'nullable|exists:users,id',
            'affiliate_reward_order_type' => 'nullable|in:percentage,fixed,none',
            'affiliate_reward_order_value' => 'nullable|numeric|min:0',
            'affiliate_reward_order_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_order_min_value' => 'nullable|numeric|min:0',
            'affiliate_reward_order_min_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_value' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_value_eur' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_months' => 'nullable|integer|min:1',
            'affiliate_reward_subscription_followup_value' => 'nullable|numeric|min:0',
            'affiliate_reward_subscription_followup_value_eur' => 'nullable|numeric|min:0',

            'is_active' => 'boolean',
        ]);

        // Upravit code na uppercase
        $validated['code'] = strtoupper($validated['code']);

        // Výchozí hodnoty
        $validated['free_shipping'] = $request->has('free_shipping');
        $validated['applies_to_gift_subscriptions'] = $this->appliesToGiftSubscriptions($request);
        $validated['is_gift_voucher'] = $request->has('is_gift_voucher');
        $validated['is_active'] = $request->has('is_active');
        $validated['affiliate_code_enabled'] = $request->has('affiliate_code_enabled');
        $validated['allow_repeated_subscription_usage'] = $request->has('allow_repeated_subscription_usage');

        $coupon->update($validated);

        // Vytvořit affiliate link pokud je affiliate enabled a ještě neexistuje
        if ($coupon->affiliate_code_enabled && $coupon->affiliate_partner_id) {
            $affiliateService = app(\App\Services\AffiliateService::class);
            $affiliateService->getOrCreateAffiliateLink($coupon);
        }

        return redirect()->route('admin.coupons.index')
            ->with('success', 'Kupón byl úspěšně aktualizován!');
    }

    /**
     * Remove the specified coupon
     */
    public function destroy(Coupon $coupon)
    {
        // Kupon dárku je kód na vytištěném certifikátu - jen zneplatnit v přehledu dárků
        if ($coupon->isGiftCode()) {
            return redirect()->route('admin.coupons.index')
                ->with('error', 'Kupón dárku nejde smazat. Zneplatnit ho můžete v sekci Dárky.');
        }

        $coupon->delete();

        return redirect()->route('admin.coupons.index')
            ->with('success', 'Kupón byl úspěšně smazán!');
    }

    /**
     * Show coupon usage statistics
     */
    public function stats(Coupon $coupon)
    {
        $coupon->load(['usages.user', 'usages.order', 'usages.subscription']);

        $stats = [
            'total_uses' => $coupon->usages->count(),
            'total_discount' => $coupon->usages->sum('discount_amount'),
            'order_uses' => $coupon->usages->where('usage_type', 'order')->count(),
            'subscription_uses' => $coupon->usages->where('usage_type', 'subscription')->count(),
            'unique_users' => $coupon->usages->pluck('user_id')->unique()->count(),
        ];

        return view('admin.coupons.stats', compact('coupon', 'stats'));
    }
}
