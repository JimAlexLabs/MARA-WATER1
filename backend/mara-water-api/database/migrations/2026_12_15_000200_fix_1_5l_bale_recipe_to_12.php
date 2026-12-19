<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A 1.5L bale holds 12 bottles (confirmed by the director on 14 Dec 2026).
 * The recipe said 24, so every 1.5L bale took twice the bottles, caps,
 * labels and seals off stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bom_items') || ! Schema::hasTable('skus')) {
            return;
        }
        $skuIds = DB::table('skus')->whereBetween('size_liters', [1.45, 1.55])
            ->where('code', 'not like', 'REFILL%')->pluck('id');
        DB::table('bom_items')->whereIn('sku_id', $skuIds)->whereNull('deleted_at')
            ->where('qty_per_unit', 24)->update(['qty_per_unit' => 12, 'updated_at' => now()]);
    }

    public function down(): void
    {
    }
};
