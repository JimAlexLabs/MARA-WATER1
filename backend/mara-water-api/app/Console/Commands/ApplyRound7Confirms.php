<?php

namespace App\Console\Commands;

use App\Models\Batch;
use App\Models\DebtTicket;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Setting;
use App\Models\Sku;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FinishedGoodsService;
use App\Services\MainWarehouse;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Round 7 CONFIRM batch (Jim 30 Nov 2026):
 * - Masara 740 compensation archive (2 × PREM-1.5L) — no double stock deduct
 * - Warehouse finished-goods set to manual 365 / 45 / 76
 * - 3 bales PREM-5L produced + sold on 27 Nov
 * - Mark amount-only debt tickets + Sun 29 / seals / manager defaults confirmed
 */
class ApplyRound7Confirms extends Command
{
    protected $signature = 'round7:apply-confirms {--dry-run}';

    protected $description = 'Apply Round 7 CONFIRMed writes (Masara, warehouse counts, 5L 27 Nov, debt markers)';

    private const MASARA_ORDER_ID = '01a22466-d97a-712a-9e18-3bbe7813d194';

    private const TARGETS = [
        'PREM-0.5L' => 365,
        'PREM-1L' => 45,
        'PREM-1.5L' => 76,
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->warn('Dry run — no writes');
        }

        $adminId = User::whereHas('role', fn ($q) => $q->where('code', 'ADMIN'))->value('id')
            ?: User::value('id');
        $wh = MainWarehouse::id();

        DB::transaction(function () use ($dry, $adminId, $wh) {
            $this->confirmMasara($dry, $adminId, $wh);
            $this->setWarehouseCounts($dry, $adminId, $wh);
            $this->recordFiveLitreThree($dry, $adminId, $wh);
            $this->markDebtAndSettings($dry);
        });

        $this->info('Round 7 CONFIRM apply complete.');
        $bals = app(FinishedGoodsService::class)->balances();
        foreach ($bals as $b) {
            $code = $b['sku_code'] ?? '';
            if (isset(self::TARGETS[$code]) || str_contains($code, '5L')) {
                $this->line("  {$code}: on_hand=".($b['on_hand_bales'] ?? '?'));
            }
        }

        return self::SUCCESS;
    }

    private function confirmMasara(bool $dry, ?string $adminId, ?string $wh): void
    {
        $order = Order::with('items')->find(self::MASARA_ORDER_ID);
        if (! $order) {
            $this->warn('Masara order not found — skip');

            return;
        }
        if ($order->archived_at || ($order->sale_kind ?? '') === 'compensation_archived') {
            $this->line('Masara already archived — skip');

            return;
        }

        $items = $order->items->map(fn ($i) => [
            'sku_id' => $i->sku_id,
            'qty' => (float) $i->qty - (float) ($i->qty_returned ?? 0),
        ])->filter(fn ($i) => $i['qty'] > 0)->values()->all();

        $this->info('Masara compensation: archive ORD '.$order->order_no.' ('.count($items).' lines, stock_posted='.($order->stock_posted ? 'yes' : 'no').')');

        if ($dry) {
            return;
        }

        // Sale already drew stock — archive only, then audit move without a second deduct.
        $order->update([
            'sale_kind' => 'compensation_archived',
            'archived_at' => now(),
            'updated_by' => $adminId,
        ]);
        AuditLogger::log('archive_compensation', 'orders', $order->id, [
            'order_no' => $order->order_no,
            'amount' => (float) $order->total_amount,
            'note' => 'Masara compensation CONFIRM — removed from sales; stock already posted by original sale',
        ]);

        foreach ($items as $line) {
            $move = StockMove::create([
                'move_type' => 'adjust',
                'item_type' => 'sku',
                'sku_id' => $line['sku_id'],
                'warehouse_from_id' => $wh,
                'warehouse_to_id' => null,
                'qty' => 0, // documentary — physical qty already reduced by the sale
                'uom' => 'bale',
                'ref_entity' => 'compensation',
                'ref_id' => 'Masara-740',
                'moved_by' => $adminId,
                'created_by' => $adminId,
                'updated_by' => $adminId,
            ]);
            AuditLogger::log('compensation', 'stock_moves', $move->id, [
                'sku_id' => $line['sku_id'],
                'qty_bales_documented' => $line['qty'],
                'amount' => 740,
                'date' => '2026-11-27',
                'notes' => 'Masara compensation CONFIRM — 2×1.5L @ 370; no second stock deduct',
            ]);
        }
    }

    private function setWarehouseCounts(bool $dry, ?string $adminId, ?string $wh): void
    {
        foreach (self::TARGETS as $code => $target) {
            $sku = Sku::where('code', $code)->whereNull('deleted_at')->first();
            if (! $sku) {
                $this->warn("SKU {$code} missing");
                continue;
            }
            $rows = StockItem::where('item_type', 'sku')
                ->where('sku_id', $sku->id)
                ->whereNull('deleted_at')
                ->get();
            $current = round((float) $rows->sum('qty'), 3);
            $delta = round($target - $current, 3);
            $this->info("Warehouse {$code}: {$current} → {$target} (delta {$delta})");
            if ($dry || abs($delta) < 0.001) {
                continue;
            }

            // Collapse plant qty onto MAIN warehouse row.
            $keeper = $rows->first(fn ($r) => (string) $r->warehouse_id === (string) $wh) ?: $rows->first();
            foreach ($rows as $row) {
                if ($keeper && $row->id === $keeper->id) {
                    continue;
                }
                if ((float) $row->qty != 0.0) {
                    $row->update(['qty' => 0, 'updated_by' => $adminId]);
                }
            }
            if ($keeper) {
                $keeper->update(['qty' => $target, 'updated_by' => $adminId]);
            } else {
                $keeper = StockItem::create([
                    'item_type' => 'sku',
                    'sku_id' => $sku->id,
                    'warehouse_id' => $wh,
                    'qty' => $target,
                    'created_by' => $adminId,
                    'updated_by' => $adminId,
                ]);
            }

            StockMove::create([
                'move_type' => 'adjust',
                'item_type' => 'sku',
                'sku_id' => $sku->id,
                'warehouse_from_id' => $delta < 0 ? $wh : null,
                'warehouse_to_id' => $delta > 0 ? $wh : ($delta == 0.0 ? $wh : null),
                'qty' => abs($delta),
                'uom' => 'BALE',
                'ref_entity' => 'round7_confirm_count',
                'ref_id' => 'R7-WH-'.str_replace('.', '', $code),
                'moved_by' => $adminId,
                'created_by' => $adminId,
                'updated_by' => $adminId,
            ]);
            AuditLogger::log('stock_confirm_count', 'stock_items', $keeper->id, [
                'sku' => $code,
                'from' => $current,
                'to' => $target,
                'delta' => $delta,
            ]);
        }
    }

    private function recordFiveLitreThree(bool $dry, ?string $adminId, ?string $wh): void
    {
        $sku = Sku::where('code', 'PREM-5L')->whereNull('deleted_at')->first()
            ?: Sku::where('code', 'WATER-5L')->whereNull('deleted_at')->first();
        if (! $sku) {
            $this->warn('No 5L SKU — skip 3-bale produce/sale');

            return;
        }

        $marker = 'R7-CONFIRM-5L-27NOV';
        $exists = Order::withTrashed()->where('payment_reference', $marker)->exists()
            || Batch::withTrashed()->where('code', 'like', 'BATCH-R7-5L-%')->exists();
        if ($exists) {
            $this->line('5L 27 Nov 3-bale already recorded — skip');

            return;
        }

        $this->info('Record 3 bales PREM-5L produced + sold 27 Nov');
        if ($dry) {
            return;
        }

        $when = '2026-11-27';

        $batch = Batch::create([
            'code' => 'BATCH-R7-5L-27NOV',
            'sku_id' => $sku->id,
            'manufacture_date' => $when,
            'expiry_date' => '2027-11-27',
            'planned_qty' => 3,
            'actual_qty' => 3,
            'status' => 'completed',
            'opened_by' => $adminId,
            'closed_by' => $adminId,
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);

        // Post finished goods +3 then sell -3 (net zero FG; sales + production recorded).
        $stock = StockItem::firstOrCreate(
            ['item_type' => 'sku', 'sku_id' => $sku->id, 'warehouse_id' => $wh, 'deleted_at' => null],
            ['qty' => 0, 'created_by' => $adminId]
        );
        $stock->update(['qty' => (float) $stock->qty + 3, 'updated_by' => $adminId]);
        StockMove::create([
            'move_type' => 'produce',
            'item_type' => 'sku',
            'sku_id' => $sku->id,
            'warehouse_to_id' => $wh,
            'qty' => 3,
            'uom' => 'BALE',
            'ref_entity' => 'batches',
            'ref_id' => $batch->id,
            'moved_by' => $adminId,
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);

        $order = Order::create([
            'order_no' => 'ORD-R7-5L-27NOV',
            'customer_id' => null,
            'warehouse_id' => $wh,
            'sales_officer_id' => $adminId,
            'status' => 'delivered',
            'order_date' => $when,
            'total_amount' => 3 * 350,
            'payment_method' => 'cash',
            'sale_channel' => 'outlet',
            'sale_kind' => 'sale',
            'payment_status' => 'paid',
            'stock_posted' => true,
            'payment_reference' => $marker,
            'stock_lot_tag' => 'PET-5L-27NOV',
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'sku_id' => $sku->id,
            'qty' => 3,
            'unit_price' => 350,
            'discount' => 0,
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);
        $stock->update(['qty' => max(0, (float) $stock->qty - 3), 'updated_by' => $adminId]);
        StockMove::create([
            'move_type' => 'issue',
            'item_type' => 'sku',
            'sku_id' => $sku->id,
            'warehouse_from_id' => $wh,
            'qty' => 3,
            'uom' => 'BALE',
            'ref_entity' => 'orders',
            'ref_id' => $order->id,
            'moved_by' => $adminId,
            'created_by' => $adminId,
            'updated_by' => $adminId,
        ]);
        AuditLogger::log('round7_confirm_5l', 'orders', $order->id, [
            'marker' => $marker,
            'batch_id' => $batch->id,
            'qty' => 3,
        ]);
    }

    private function markDebtAndSettings(bool $dry): void
    {
        if ($dry) {
            $this->line('Would mark amount-only debts + confirm settings');

            return;
        }

        DebtTicket::where('items_pending', true)
            ->whereNull('deleted_at')
            ->where('notes', 'like', '%CONFIRM pending%')
            ->each(function (DebtTicket $t) {
                $t->update([
                    'notes' => trim(str_replace('SKU/price CONFIRM pending', 'amount-only CONFIRMED (no SKU lines)', (string) $t->notes)),
                ]);
            });

        Setting::putMany([
            'round7_confirms' => [
                'confirmed_at' => now('Africa/Nairobi')->toDateTimeString(),
                'manager_salary' => 18000,
                'seals_receipt_date' => '2026-11-27',
                'sun_29' => ['0.5L' => 10, '1L' => 0, '1.5L' => 5, 'amount' => 9050],
                'warehouse_manual' => ['0.5L' => 365, '1L' => 45, '1.5L' => 76],
                'ardalliance_prices' => [370, 370],
                'tom_rodi_prices' => [350, 350],
                'profit_tab' => 'kept_live',
                'amount_only_debts' => 'confirmed_without_sku_lines',
            ],
        ]);
        $this->info('Settings + debt notes marked CONFIRMED');
    }
}
