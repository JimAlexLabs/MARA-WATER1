<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Sku;
use App\Models\SkuProductionCost;
use Illuminate\Support\Facades\DB;

/**
 * Round 7: Cost of Production per bale per SKU. Admin/Manager see COP + GP.
 */
class CopService
{
    public function minBalePrice(): float
    {
        $map = Setting::allAsMap();

        return (float) ($map['min_bale_price'] ?? 350);
    }

    public function floorPriceForSku(Sku $sku): float
    {
        $map = Setting::allAsMap();
        $floors = $map['floor_prices_by_size'] ?? [];
        $size = (string) round((float) $sku->size_liters, 2);
        if (isset($floors[$size])) {
            return (float) $floors[$size];
        }
        $intKey = (string) (int) round((float) $sku->size_liters);
        if (isset($floors[$intKey])) {
            return (float) $floors[$intKey];
        }

        return SalesRevenueService::floorPriceForSku($sku);
    }

    public function copForSku(string $skuId): float
    {
        $row = SkuProductionCost::where('sku_id', $skuId)->first();
        if ($row) {
            return (float) $row->cop_per_bale;
        }

        $sku = Sku::find($skuId);
        if (!$sku) {
            return 0;
        }

        return $this->estimateCopFromOpsModel($sku);
    }

    public function estimateCopFromOpsModel(Sku $sku): float
    {
        try {
            $snap = app(OperationsModelService::class)->snapshot();
            $size = $sku->sizeCode();
            $costs = $snap['cost_build']['rows'] ?? $snap['cost_build'] ?? $snap['costs'] ?? [];
            if (is_array($costs)) {
                foreach ($costs as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $label = (string) ($row['size'] ?? $row['label'] ?? '');
                    if (strcasecmp($label, $size) === 0 || str_contains($label, $size)) {
                        return (float) ($row['cop'] ?? $row['cop_per_bale'] ?? 0);
                    }
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }

        // Fallback materials-ish estimate by size.
        $size = round((float) $sku->size_liters, 2);
        $defaults = [
            ['k' => 0.5, 'v' => 180.0],
            ['k' => 1.0, 'v' => 200.0],
            ['k' => 1.5, 'v' => 220.0],
            ['k' => 5.0, 'v' => 250.0],
            ['k' => 10.0, 'v' => 280.0],
            ['k' => 20.0, 'v' => 320.0],
        ];
        foreach ($defaults as $row) {
            if (abs($row['k'] - $size) < 0.011) {
                return $row['v'];
            }
        }

        return 200.0;
    }

    public function upsertSkuCost(string $skuId, float $cop, ?array $breakdown = null): SkuProductionCost
    {
        return SkuProductionCost::updateOrCreate(
            ['sku_id' => $skuId],
            [
                'cop_per_bale' => round($cop, 4),
                'breakdown_json' => $breakdown,
                'effective_from' => now(),
            ]
        );
    }

    /** Backfill COP + gross_profit on all historical sale lines. */
    public function backfillAllSaleLines(): array
    {
        $min = $this->minBalePrice();
        $skus = Sku::whereNull('deleted_at')->get()->keyBy('id');
        $copBySku = [];
        foreach ($skus as $id => $sku) {
            $cop = $this->estimateCopFromOpsModel($sku);
            $this->upsertSkuCost($id, $cop, ['source' => 'backfill']);
            $copBySku[$id] = $cop;
        }

        $ordersUpdated = 0;
        DB::table('order_items')->whereNull('deleted_at')->orderBy('id')->chunkById(200, function ($rows) use ($copBySku, $min, &$ordersUpdated) {
            foreach ($rows as $row) {
                $cop = (float) ($copBySku[$row->sku_id] ?? 0);
                $net = (float) $row->qty - (float) ($row->qty_returned ?? 0);
                $gp = round(($net * (float) $row->unit_price) - ($net * $cop), 2);
                $below = (float) $row->unit_price > 0 && (float) $row->unit_price < $min;
                DB::table('order_items')->where('id', $row->id)->update([
                    'cop_per_bale' => $cop,
                    'gross_profit' => $gp,
                    'below_min_price' => $below,
                ]);
                $ordersUpdated++;
            }
        });

        $tripsUpdated = 0;
        if (\Schema::hasTable('driver_trip_sale_items')) {
            DB::table('driver_trip_sale_items')->orderBy('id')->chunkById(200, function ($rows) use ($copBySku, $min, &$tripsUpdated) {
                foreach ($rows as $row) {
                    $cop = (float) ($copBySku[$row->sku_id] ?? 0);
                    $qty = (float) ($row->qty_bales ?? 0);
                    $price = (float) ($row->unit_price ?? 0);
                    $gp = round(($qty * $price) - ($qty * $cop), 2);
                    $below = $price > 0 && $price < $min;
                    DB::table('driver_trip_sale_items')->where('id', $row->id)->update([
                        'cop_per_bale' => $cop,
                        'gross_profit' => $gp,
                        'below_min_price' => $below,
                    ]);
                    $tripsUpdated++;
                }
            });
        }

        return [
            'order_items' => $ordersUpdated,
            'trip_sale_items' => $tripsUpdated,
            'sku_costs' => count($copBySku),
        ];
    }

    public function lineProfit(float $qtyBales, float $unitPrice, float $cop): array
    {
        $min = $this->minBalePrice();

        return [
            'cop_per_bale' => round($cop, 4),
            'gross_profit' => round(($qtyBales * $unitPrice) - ($qtyBales * $cop), 2),
            'below_min_price' => $unitPrice > 0 && $unitPrice < $min,
        ];
    }
}
