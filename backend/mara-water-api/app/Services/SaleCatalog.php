<?php

namespace App\Services;

use App\Models\Sku;

/**
 * Bottled / PET sellable finished goods: 0.5L, 1L, 1.5L, 5L, 10L, 20L.
 * Customer-owned REFILL jerricans stay off the sales catalog (Refills page).
 */
class SaleCatalog
{
    public static function isBottled(?Sku $sku): bool
    {
        if (! $sku || $sku->isRefill()) {
            return false;
        }
        $code = strtoupper(trim((string) $sku->code));
        if (str_contains($code, 'CUSTOM')) {
            // Premium Custom 0.5L is operational stock alias — allow.
            if ($code !== 'PREM-CUSTOM-0.5L') {
                return false;
            }
        }
        $size = round((float) $sku->size_liters, 2);

        return in_array($size, [0.5, 1.0, 1.5, 5.0, 10.0, 20.0], true);
    }

    /** "5", "10" or "20" when this line belongs on the refill tally (REFILL brand only). */
    public static function refillSize(?Sku $sku): ?string
    {
        if (! $sku || ! $sku->isRefill()) {
            return null;
        }
        $size = round((float) $sku->size_liters, 2);
        foreach ([5.0 => '5', 10.0 => '10', 20.0 => '20'] as $liters => $label) {
            if (abs($size - $liters) < 0.011) {
                return $label;
            }
        }

        return null;
    }
}
