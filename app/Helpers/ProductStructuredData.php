<?php

namespace App\Helpers;

use App\Models\Product;
use App\Models\ShippingRate;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Strukturovaná data (schema.org JSON-LD) produktové stránky pro aktuální web.
 *
 * Pole se skládá v PHP a do stránky jde přes json_encode. Dřív se JSON psal ručně
 * v Blade a {{ }} ho escapovalo pro HTML: zalomení řádku v popisu dělalo neplatný
 * JSON (29. 11. 2026 na produkci 36 ze 40 produktů) a apostrofy chodily jako &#039;.
 *
 * Doprava a vrácení (Search Console „Záznamy obchodníka“) se berou ze sazeb
 * v admin Doprava pro daný web, takže kavi.cz má CZK a CZ/SK, kavibox.com
 * a kavibox.sk EUR a své země.
 */
class ProductStructuredData
{
    /** Lhůta pro odstoupení podle obchodních podmínek (čl. VII). */
    public const RETURN_DAYS = 14;

    /** Kam se zboží vrací. */
    public const RETURN_COUNTRY = 'CZ';

    public static function graph(Product $product): array
    {
        $url = url()->current();
        $site = Site::current();
        $currency = CurrencyHelper::code();
        // getPrice() počítá slevu v obou měnách (dřív CZK četlo neexistující sale_price → 0)
        $price = $product->getPrice();

        $offer = [
            '@type' => 'Offer',
            'url' => $url,
            'priceCurrency' => $currency,
            'price' => number_format($price, 2, '.', ''),
            'availability' => self::availability($product),
            'seller' => [
                '@type' => 'Organization',
                'name' => $site->name(),
            ],
        ];

        // Dárkové poukazy se neposílají ani nevracejí
        $rates = ShippingRate::getAllEnabled();
        if (! $product->is_digital && $rates->isNotEmpty()) {
            $offer['shippingDetails'] = self::shippingDetails($product, $price, $currency, $rates);
            $offer['hasMerchantReturnPolicy'] = self::returnPolicy($rates);
        }

        $attributes = $product->attributes ?? [];

        $productNode = [
            '@type' => 'Product',
            '@id' => $url.'#product',
            'name' => $product->getName(),
            'description' => self::plainText($product->getDescription(), 500),
            'image' => $product->image ? url($product->image) : $site->url().'/images/og-image.jpg',
            'sku' => $product->sku ?? 'KAVI-'.$product->id,
            'brand' => [
                '@type' => 'Brand',
                'name' => $product->roastery
                    ? $product->roastery->getName()
                    : ($attributes['roaster'] ?? ($attributes['manufacturer'] ?? 'KAVI')),
            ],
            'offers' => $offer,
        ];

        if ($product->roastery) {
            $productNode['manufacturer'] = [
                '@type' => 'Organization',
                'name' => $product->roastery->getName(),
                'url' => localizedRoute('roasteries.show', $product->roastery),
            ];
        }

        if (! empty($attributes['origin'])) {
            $productNode['countryOfOrigin'] = [
                '@type' => 'Country',
                'name' => $product->getTranslatedAttribute('origin'),
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $productNode,
                [
                    '@type' => 'BreadcrumbList',
                    'itemListElement' => [
                        self::breadcrumb(1, __('messages.general.home'), $site->url()),
                        self::breadcrumb(2, __('products.shop'), localizedRoute('products.index')),
                        self::breadcrumb(3, $product->getName(), $url),
                    ],
                ],
            ],
        ];
    }

    private static function availability(Product $product): string
    {
        if (! $product->is_active) {
            return 'https://schema.org/Discontinued';
        }

        return $product->stock > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
    }

    /**
     * Cena dopravy jednoho kusu do každé země webu. Země se stejnou cenou jsou
     * v jednom bloku (na kavibox.com 22 zemí ≈ 13 cen). calculateShipping()
     * uplatní práh dopravy zdarma, takže dražší káva má do CZ dopravu 0.
     */
    private static function shippingDetails(Product $product, float $price, string $currency, Collection $rates): array
    {
        $countriesByCost = [];
        foreach ($rates as $rate) {
            $cost = $product->free_shipping ? 0.0 : $rate->calculateShipping($price, false, $currency);
            $countriesByCost[number_format($cost, 2, '.', '')][] = $rate->country_code;
        }
        ksort($countriesByCost, SORT_NUMERIC);

        $details = [];
        foreach ($countriesByCost as $cost => $countries) {
            $details[] = [
                '@type' => 'OfferShippingDetails',
                'shippingRate' => [
                    '@type' => 'MonetaryAmount',
                    'value' => (string) $cost,
                    'currency' => $currency,
                ],
                'shippingDestination' => array_map(fn (string $country) => [
                    '@type' => 'DefinedRegion',
                    'addressCountry' => $country,
                ], $countries),
            ];
        }

        return $details;
    }

    /**
     * 14 dní od převzetí poštou, vrácení zdarma (rozhodnutí 29. 11. 2026).
     */
    private static function returnPolicy(Collection $rates): array
    {
        return [
            '@type' => 'MerchantReturnPolicy',
            'applicableCountry' => $rates->pluck('country_code')->values()->all(),
            'returnPolicyCountry' => self::RETURN_COUNTRY,
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays' => self::RETURN_DAYS,
            'returnMethod' => 'https://schema.org/ReturnByMail',
            'returnFees' => 'https://schema.org/FreeReturn',
            'merchantReturnLink' => localizedRoute('terms-of-service'),
        ];
    }

    private static function breadcrumb(int $position, string $name, string $url): array
    {
        return [
            '@type' => 'ListItem',
            'position' => $position,
            'name' => $name,
            'item' => $url,
        ];
    }

    /**
     * HTML popis jako jeden řádek prostého textu (entity dekódované, bílé znaky sloučené).
     */
    private static function plainText(?string $html, int $limit): string
    {
        $text = html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text));

        return Str::limit($text, $limit);
    }
}
