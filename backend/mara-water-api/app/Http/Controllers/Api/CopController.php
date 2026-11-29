<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SkuProductionCost;
use App\Services\AuditLogger;
use App\Services\CopService;
use Illuminate\Http\Request;

class CopController extends Controller
{
    public function index(CopService $cop)
    {
        $rows = SkuProductionCost::with('sku')->get()->map(fn ($r) => [
            'sku_id' => $r->sku_id,
            'sku_code' => $r->sku?->code,
            'sku_name' => $r->sku?->name,
            'cop_per_bale' => (float) $r->cop_per_bale,
            'breakdown' => $r->breakdown_json,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'costs' => $rows,
                'min_bale_price' => $cop->minBalePrice(),
            ],
        ]);
    }

    public function backfill(CopService $cop)
    {
        $result = $cop->backfillAllSaleLines();
        AuditLogger::log('backfill', 'sku_production_costs', null, $result);

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function setMinPrice(Request $request)
    {
        $data = $request->validate(['min_bale_price' => 'required|numeric|min:0']);
        Setting::putMany(['min_bale_price' => (float) $data['min_bale_price']]);
        AuditLogger::log('update', 'settings', 'min_bale_price', $data);

        return response()->json(['success' => true, 'data' => ['min_bale_price' => (float) $data['min_bale_price']]]);
    }
}
