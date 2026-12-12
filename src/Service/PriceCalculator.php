<?php

declare(strict_types=1);

namespace App\Service;

class PriceCalculator
{
    private static ?CurrencyProvider $currencyProvider = null;

    public static function useCurrencyProvider(CurrencyProvider $currencyProvider): void
    {
        self::$currencyProvider = $currencyProvider;
    }

    /**
     * A USD retail amount (Product::$fullPrice, a variant's price, latestPrice...), converted to the storefront
     * currency at CurrencyProvider's live rate (public/data/currency_rate.json). No margin or tax is added: the
     * markup is already priced into the USD amount itself.
     */
    public static function calculate(float $basePrice): float
    {
        return round($basePrice * self::rate());
    }

    /**
     * The largest whole discount (%) on $actualPrice (e.g. Product::getActualPrice()) that still covers $costUsd,
     * converted at the same live rate as the selling price. 0 when even the normal price does not cover it.
     */
    public static function maxDiscountWithoutLoss(float $costUsd, float $actualPrice): int
    {
        if ($costUsd <= 0 || $actualPrice <= 0) {
            return 0;
        }
        $cost = $costUsd * self::rate();

        return max(0, (int) floor((1 - $cost / $actualPrice) * 100));
    }

    private static function rate(): float
    {
        return self::$currencyProvider?->getRate() ?? 600.0;
    }
}
