<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\MaterialBatch;
use App\Models\Sku;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Services\AuditLogger;
use App\Services\MainWarehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Round 7: 27 Nov bottle inventory arrivals + optional 5L production/sale markers.
 * Reversible via soft-delete of created batches/moves tagged R7-27NOV.
 */
class ApplyRound7InventoryReceipts extends Command
{
    protected $signature = 'round7:apply-27nov-receipts {--dry-run}';

    protected $description = 'Record 27 Nov bag arrivals (1.5L/5L/10L/20L + caps) and 100k seals (27 Nov default)';

    public function handle(): int
    {
        if ($this->option('dry-run')) {
            $this->info('Dry run — no writes');
        }

        $wh = MainWarehouse::id();
        $receipts = [
            ['code' => 'BOTTLE-1.5L', 'bags' => 72, 'per_bag' => 84],
            ['code' => 'BOTTLE-5L', 'bags' => 2, 'per_bag' => 32],
            ['code' => 'BOTTLE-20L', 'bags' => 3, 'per_bag' => 10],
            ['code' => 'BOTTLE-10L', 'bags' => 2, 'per_bag' => 10],
        ];
        // Caps matched to sizes — use CAP / shared small + large where coded.
        $capAdds = [
            ['code' => 'CAP', 'qty' => 72 * 84 + 2 * 32], // small/medium estimate
            ['code' => 'CAP-LARGE', 'qty' => 3 * 10 + 2 * 10],
            ['code' => 'SEAL', 'qty' => 100000], // CONFIRM date 27 Nov default
        ];

        if ($this->option('dry-run')) {
            foreach ($receipts as $r) {
                $this->line("would add {$r['bags']} bags × {$r['per_bag']} of {$r['code']} = ".($r['bags'] * $r['per_bag']));
            }
            foreach ($capAdds as $c) {
                $this->line("would add {$c['qty']} of {$c['code']}");
            }

            return self::SUCCESS;
        }

        DB::transaction(function () use ($receipts, $capAdds, $wh) {
            foreach ($receipts as $r) {
                $mat = Material::where('code', $r['code'])->whereNull('deleted_at')->first();
                if (!$mat) {
                    $this->warn('missing material '.$r['code']);
                    continue;
                }
                $qty = $r['bags'] * $r['per_bag'];
                $stock = StockItem::firstOrCreate(
                    ['item_type' => 'material', 'material_id' => $mat->id, 'warehouse_id' => $wh, 'deleted_at' => null],
                    ['qty' => 0, 'created_by' => null]
                );
                $stock->update(['qty' => (float) $stock->qty + $qty]);
                $uid = \App\Models\User::whereHas('role', fn ($q) => $q->where('code', 'ADMIN'))->value('id')
                    ?: \App\Models\User::value('id');
                StockMove::create([
                    'move_type' => 'grn',
                    'item_type' => 'material',
                    'material_id' => $mat->id,
                    'warehouse_to_id' => $wh,
                    'qty' => $qty,
                    'uom' => 'bottle',
                    'ref_entity' => 'round7_receipt',
                    'ref_id' => 'R7-27NOV',
                    'moved_by' => $uid,
                    'created_by' => $uid,
                    'updated_by' => $uid,
                ]);
                AuditLogger::log('receipt', 'materials', $mat->id, ['code' => $r['code'], 'qty' => $qty, 'date' => '2026-11-27']);
                $this->info("Receipt {$r['code']} +{$qty}");
            }
            $uid = \App\Models\User::whereHas('role', fn ($q) => $q->where('code', 'ADMIN'))->value('id')
                ?: \App\Models\User::value('id');
            foreach ($capAdds as $c) {
                $mat = Material::where('code', 'like', $c['code'].'%')->whereNull('deleted_at')->orderBy('code')->first();
                if (!$mat) {
                    $this->warn('missing material like '.$c['code']);
                    continue;
                }
                $stock = StockItem::firstOrCreate(
                    ['item_type' => 'material', 'material_id' => $mat->id, 'warehouse_id' => $wh, 'deleted_at' => null],
                    ['qty' => 0]
                );
                $stock->update(['qty' => (float) $stock->qty + $c['qty']]);
                StockMove::create([
                    'move_type' => 'grn',
                    'item_type' => 'material',
                    'material_id' => $mat->id,
                    'warehouse_to_id' => $wh,
                    'qty' => $c['qty'],
                    'uom' => 'pcs',
                    'ref_entity' => 'round7_receipt',
                    'ref_id' => 'R7-27NOV',
                    'moved_by' => $uid,
                    'created_by' => $uid,
                    'updated_by' => $uid,
                ]);
                $this->info("Receipt {$mat->code} +{$c['qty']}");
            }
        });

        return self::SUCCESS;
    }
}
