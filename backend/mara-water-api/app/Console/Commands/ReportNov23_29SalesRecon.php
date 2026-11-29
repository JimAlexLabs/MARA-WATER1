<?php

namespace App\Console\Commands;

use App\Services\SalesRevenueService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Round 7 Module 7: compare 23–29 Nov field/outlet bottled sales to Jim's table.
 * Report only — does not overwrite stock.
 */
class ReportNov23_29SalesRecon extends Command
{
    protected $signature = 'round7:nov-sales-recon';

    protected $description = 'Diff system vs manual daily sales 23–29 Nov 2026 (report only)';

    public function handle(): int
    {
        $expected = [
            '2026-11-23' => ['0.5' => 16, '1' => 1, '1.5' => 53, 'amount' => 25730, 'note' => ''],
            '2026-11-24' => ['0.5' => 28, '1' => 3, '1.5' => 12, 'amount' => 15000, 'note' => ''],
            '2026-11-25' => ['0.5' => 14, '1' => 6, '1.5' => 47, 'amount' => 24590, 'note' => 'two trips: 1+1+1@1090 and 13+5+46@23500'],
            '2026-11-26' => ['0.5' => 0, '1' => 0, '1.5' => 0, 'amount' => 0, 'note' => 'FLAG: no record'],
            '2026-11-27' => ['0.5' => 25, '1' => 5, '1.5' => 48, 'amount' => 28560, 'note' => 'two trips: 20+0+30 and 5+5+18'],
            '2026-11-28' => ['0.5' => 25, '1' => 0, '1.5' => 0, 'amount' => 9000, 'note' => ''],
            '2026-11-29' => ['0.5' => 10, '1' => 0, '1.5' => 5, 'amount' => 9050, 'note' => 'CONFIRM quantities'],
        ];

        $skuIds = DB::table('skus')->whereNull('deleted_at')
            ->whereRaw(SalesRevenueService::bottledSkuSql('skus'))
            ->pluck('id', 'size_liters');

        $this->info('=== Nov 23–29 sales recon (system trip load + outlet, vs manual) ===');
        foreach ($expected as $date => $exp) {
            $trip = DB::table('driver_trip_items as ti')
                ->join('driver_trips as dt', 'dt.id', '=', 'ti.driver_trip_id')
                ->join('skus as sk', 'sk.id', '=', 'ti.sku_id')
                ->whereNull('dt.deleted_at')
                ->whereDate('dt.trip_date', $date)
                ->whereRaw(SalesRevenueService::bottledSkuSql('sk'))
                ->selectRaw('ROUND(sk.size_liters,1) as size, SUM(ti.qty_sold) as bales')
                ->groupBy('size')
                ->pluck('bales', 'size');

            $order = DB::table('order_items as oi')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->join('skus as sk', 'sk.id', '=', 'oi.sku_id')
                ->whereNull('o.deleted_at')->whereNull('oi.deleted_at')
                ->whereDate('o.order_date', $date)
                ->where(function ($q) {
                    $q->whereNull('o.archived_at');
                })
                ->whereRaw(SalesRevenueService::bottledSkuSql('sk'))
                ->selectRaw('ROUND(sk.size_liters,1) as size, SUM(oi.qty - COALESCE(oi.qty_returned,0)) as bales')
                ->groupBy('size')
                ->pluck('bales', 'size');

            $sys = [
                '0.5' => (float) ($trip[0.5] ?? $trip['0.5'] ?? 0),
                '1' => (float) ($trip[1.0] ?? $trip['1'] ?? 0),
                '1.5' => (float) ($trip[1.5] ?? $trip['1.5'] ?? 0),
            ];
            // Also show outlet-only for visibility
            $out = [
                '0.5' => (float) ($order[0.5] ?? $order['0.5'] ?? 0),
                '1' => (float) ($order[1.0] ?? $order['1'] ?? 0),
                '1.5' => (float) ($order[1.5] ?? $order['1.5'] ?? 0),
            ];

            $this->line($date.' '.$exp['note']);
            foreach (['0.5', '1', '1.5'] as $sz) {
                $e = (float) $exp[$sz];
                $s = $sys[$sz];
                $delta = $s - $e;
                $flag = abs($delta) > 0.01 ? ' MISMATCH' : ' ok';
                $this->line("  {$sz}L expected={$e} trip_sold={$s} outlet={$out[$sz]} delta={$delta}{$flag}");
            }
            if ($date === '2026-11-26') {
                $this->warn('  FLAG: Thu 26 — no manual record');
            }
        }

        $this->newLine();
        $this->info('=== Stock mismatch (report only — NO overwrite) ===');
        $manual = ['0.5' => 365, '1' => 45, '1.5' => 76];
        $bals = app(\App\Services\FinishedGoodsService::class)->balances();
        foreach ($bals as $b) {
            $size = round((float) ($b['size_liters'] ?? 0), 1);
            $key = null;
            if (abs($size - 0.5) < 0.05) {
                $key = '0.5';
            }
            if (abs($size - 1.0) < 0.05) {
                $key = '1';
            }
            if (abs($size - 1.5) < 0.05) {
                $key = '1.5';
            }
            if (!$key || !isset($manual[$key])) {
                continue;
            }
            $app = (float) ($b['on_hand_bales'] ?? 0);
            $this->line("{$b['sku_code']}: manual={$manual[$key]} app={$app} delta=".($app - $manual[$key]));
        }
        $this->warn('Do not overwrite warehouse until Jim approves a reversible stock_moves set.');

        return self::SUCCESS;
    }
}
