<?php

namespace App\Services;

use App\Models\Sku;

/**
 * List prices with Masara / Nyatike −10.
 * Hard floor is the adjustable min_bale_price setting (default 350).
 * Size guide floors (360/360/370/400 for 5L…) are for revenue reporting only — sales
 * at or above min_bale_price are allowed; below that is rejected / flagged.
 */
class MarketPrice
{
    public static function minFloor(): float
    {
        return SalesRevenueService::minBalePrice();
    }

    public static function sizeKey(?Sku $sku): ?string
    {
        if (! $sku || $sku->isRefill() || (stripos((string) $sku->code, 'CUSTOM') !== false
            && strtoupper((string) $sku->code) !== 'PREM-CUSTOM-0.5L')) {
            return null;
        }
        if (! SaleCatalog::isBottled($sku)) {
            return null;
        }

        return number_format(round((float) $sku->size_liters, 2), 2, '.', '');
    }

    public static function isDiscountMarket(?string $place): bool
    {
        $place = strtolower((string) $place);

        return str_contains($place, 'masara') || str_contains($place, 'nyatike');
    }

    /**
     * List price, minus 10 in Masara / Nyatike, never under min_bale_price.
     */
    public static function adjust(?Sku $sku, ?float $listPrice, ?string $place): ?float
    {
        if ($listPrice === null) {
            return null;
        }
        $key = self::sizeKey($sku);
        if ($key === null) {
            return $listPrice;
        }
        $price = $listPrice;
        if (self::isDiscountMarket($place)) {
            $price -= 10;
        }

        return max(self::minFloor(), $price);
    }

    public static function floorError(?Sku $sku, float $price): ?string
    {
        if (! SaleCatalog::isBottled($sku)) {
            return null;
        }
        $floor = self::minFloor();
        if ($price + 0.001 < $floor) {
            return 'Price cannot be below the minimum of KES '.number_format($floor, 0)
                .' per bale (adjustable in settings).';
        }

        return null;
    }
}
