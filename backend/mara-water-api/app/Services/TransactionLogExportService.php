<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\DirectorLedgerEntry;
use App\Models\FuelLog;
use App\Models\Material;
use App\Models\MaterialBatch;
use App\Models\Order;
use App\Models\PettyCashEntry;
use App\Models\Sku;
use App\Models\SupplyOrder;
use App\Support\DisplayDate;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Full operational transaction log — every money / stock movement the app
 * records, ordered by date, from first books day through a chosen end date.
 * Used by Planning, Operations, Finance and dashboard downloads (live + v4.7).
 */
class TransactionLogExportService
{
    /** First day money appears on the AfriGig statement / capital books. */
    public const OPS_START = '2026-10-01';

    /**
     * @return array{
     *   date_from:string,
     *   date_to:string,
     *   as_of:string,
     *   counts:array<string,int>,
     *   rows:list<array<string,mixed>>,
     *   daily:list<array<string,mixed>>
     * }
     */
    public function collect(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $from = Carbon::parse($dateFrom ?: self::OPS_START)->startOfDay();
        $to = Carbon::parse($dateTo ?: now('Africa/Nairobi')->toDateString())->endOfDay();
        $fromStr = $from->toDateString();
        $toStr = $to->toDateString();

        $rows = [];
        $push = function (
            string $date,
            string $time,
            string $source,
            string $kind,
            string $description,
            float $moneyIn,
            float $moneyOut,
            string $reference = '',
            string $party = '',
            string $extra = ''
        ) use (&$rows, $fromStr, $toStr) {
            if ($date === '' || $date < $fromStr || $date > $toStr) {
                return;
            }
            $rows[] = [
                'date' => $date,
                'time' => $time,
                'source' => $source,
                'kind' => $kind,
                'description' => $description,
                'money_in' => round($moneyIn, 2),
                'money_out' => round($moneyOut, 2),
                'reference' => $reference,
                'party' => $party,
                'extra' => $extra,
            ];
        };

        // 1) AfriGig utility / Paybill statement (source of truth for account money)
        foreach (UtilityAccountStatement::rows() as $row) {
            $in = (float) $row['paid_in'];
            $out = (float) $row['withdrawn'];
            $kind = $out > 0 ? ($in > 0 ? 'paybill_mixed' : 'paybill_out') : 'paybill_in';
            $push(
                (string) $row['date'],
                (string) ($row['time'] ?? ''),
                'Paybill statement',
                $kind,
                trim(($row['party'] ?? '').' '.($row['account'] ?? '')),
                $in,
                $out,
                (string) ($row['receipt'] ?? ''),
                (string) ($row['party'] ?? ''),
                'Balance after: '.number_format((float) ($row['balance'] ?? 0), 2)
            );
        }

        // 2) Petty cash (includes tokens / salaries / bottle purchases on the cash book)
        if (Schema::hasTable('petty_cash_entries')) {
            $petty = PettyCashEntry::with('account')
                ->whereNull('deleted_at')
                ->whereBetween('entry_date', [$fromStr, $toStr])
                ->orderBy('entry_date')
                ->orderBy('created_at')
                ->get();
            foreach ($petty as $e) {
                $code = $e->account->code ?? '';
                $acct = $e->account->description ?? '';
                $push(
                    optional($e->entry_date)->toDateString() ?: '',
                    optional($e->created_at)?->timezone('Africa/Nairobi')->format('H:i:s') ?: '',
                    'Petty cash',
                    'petty',
                    (string) $e->description,
                    (float) $e->amount_in,
                    (float) $e->amount_out,
                    (string) ($e->mpesa_reference ?? ''),
                    (string) ($e->requestor_name ?? ''),
                    trim($code.' '.$acct)
                );
            }
        }

        // 3) Fuel log
        if (Schema::hasTable('fuel_logs')) {
            FuelLog::query()
                ->whereNull('deleted_at')
                ->whereBetween('date', [$fromStr, $toStr])
                ->orderBy('date')
                ->get()
                ->each(function (FuelLog $fuel) use ($push) {
                    $push(
                        optional($fuel->date)->toDateString() ?: '',
                        '',
                        'Fuel log',
                        'fuel',
                        'Diesel '.round((float) $fuel->liters, 2).' L',
                        0,
                        (float) $fuel->cost,
                        (string) ($fuel->id ?? ''),
                        '',
                        $fuel->odometer ? 'Odo '.$fuel->odometer : ''
                    );
                });
        }

        // 4) Director planning ledger notes (manual expense / withdrawal / loan / payable)
        if (Schema::hasTable('director_ledger_entries')) {
            DirectorLedgerEntry::query()
                ->whereNull('deleted_at')
                ->whereBetween('entry_date', [$fromStr, $toStr])
                ->orderBy('entry_date')
                ->get()
                ->each(function (DirectorLedgerEntry $n) use ($push) {
                    $push(
                        optional($n->entry_date)->toDateString() ?: '',
                        '',
                        'Planning ledger',
                        (string) $n->kind,
                        (string) $n->title,
                        0,
                        (float) $n->amount,
                        (string) $n->id,
                        '',
                        (string) $n->explanation
                    );
                });
        }

        // 5) Material arrivals (bottle / cap / packaging purchases + transport)
        if (Schema::hasTable('material_batches')) {
            $materials = Material::query()->pluck('name', 'id');
            MaterialBatch::query()
                ->whereBetween('purchase_date', [$fromStr, $toStr])
                ->orderBy('purchase_date')
                ->get()
                ->each(function (MaterialBatch $b) use ($push, $materials) {
                    $name = $materials[$b->material_id] ?? 'Material';
                    $goods = round((float) $b->unit_cost * (float) $b->qty_received, 2);
                    $transport = (float) ($b->transport_cost ?? 0);
                    $desc = sprintf(
                        '%s · qty %s · bales expected %s · %s',
                        $name,
                        rtrim(rtrim(number_format((float) $b->qty_received, 3, '.', ''), '0'), '.'),
                        rtrim(rtrim(number_format((float) ($b->bales_expected ?? 0), 3, '.', ''), '0'), '.'),
                        (string) ($b->supplier_name ?? '')
                    );
                    $push(
                        optional($b->purchase_date)->toDateString() ?: '',
                        '',
                        'Stock arrival',
                        'purchase',
                        $desc,
                        0,
                        $goods,
                        (string) ($b->batch_number ?? $b->id),
                        (string) ($b->supplier_name ?? ''),
                        (string) ($b->notes ?? '')
                    );
                    if ($transport > 0) {
                        $push(
                            optional($b->purchase_date)->toDateString() ?: '',
                            '',
                            'Stock arrival',
                            'transport',
                            'Transport for '.$name.' ('.$b->batch_number.')',
                            0,
                            $transport,
                            (string) ($b->batch_number ?? $b->id).'-TR',
                            (string) ($b->supplier_name ?? ''),
                            ''
                        );
                    }
                });
        }

        // 6) Supply orders
        if (Schema::hasTable('supply_orders')) {
            SupplyOrder::query()
                ->whereNull('deleted_at')
                ->whereBetween('order_date', [$fromStr, $toStr])
                ->orderBy('order_date')
                ->get()
                ->each(function (SupplyOrder $o) use ($push) {
                    $amt = (float) ($o->total_cost ?? 0);
                    $push(
                        optional($o->order_date)->toDateString() ?: '',
                        '',
                        'Supply order',
                        (string) ($o->kind ?? 'supply'),
                        trim(($o->supplier ?? '').' '.($o->reference_no ?? '').' '.($o->notes ?? '')),
                        0,
                        $amt,
                        (string) ($o->reference_no ?? $o->id),
                        (string) ($o->supplier ?? ''),
                        (string) ($o->status ?? '')
                    );
                });
        }

        // 7) Sales (outlet / field logSale orders)
        if (Schema::hasTable('orders')) {
            Order::query()
                ->whereNull('deleted_at')
                ->whereNotNull('payment_method')
                ->whereBetween('order_date', [$fromStr, $toStr])
                ->orderBy('order_date')
                ->orderBy('created_at')
                ->get()
                ->each(function (Order $o) use ($push) {
                    $push(
                        optional($o->order_date)->toDateString() ?: '',
                        optional($o->created_at)?->timezone('Africa/Nairobi')->format('H:i:s') ?: '',
                        'Sales',
                        (string) ($o->payment_method ?? 'sale'),
                        trim(($o->order_no ?? '').' '.($o->sale_channel ?? '').' '.($o->sale_kind ?? '').' · '.$o->payment_status),
                        (float) $o->total_amount,
                        0,
                        (string) ($o->payment_reference ?: $o->order_no ?: $o->id),
                        '',
                        (string) ($o->status ?? '')
                    );
                });
        }

        // 8) Production batches (bale counts — no cash, for the stock trail)
        if (Schema::hasTable('batches')) {
            $skus = Sku::query()->pluck('code', 'id');
            Batch::query()
                ->whereNull('deleted_at')
                ->whereBetween('manufacture_date', [$fromStr, $toStr])
                ->orderBy('manufacture_date')
                ->get()
                ->each(function (Batch $b) use ($push, $skus) {
                    $qty = (int) ($b->actual_qty ?? $b->planned_qty ?? 0);
                    if ($qty <= 0) {
                        return;
                    }
                    $push(
                        optional($b->manufacture_date)->toDateString() ?: '',
                        '',
                        'Production',
                        'batch',
                        ($skus[$b->sku_id] ?? 'SKU').' · '.$qty.' bales',
                        0,
                        0,
                        (string) ($b->code ?? $b->id),
                        '',
                        (string) ($b->status ?? '')
                    );
                });
        }

        usort($rows, function ($a, $b) {
            $c = strcmp($a['date'], $b['date']);
            if ($c !== 0) {
                return $c;
            }
            $c = strcmp($a['time'] ?? '', $b['time'] ?? '');
            if ($c !== 0) {
                return $c;
            }

            return strcmp($a['source'].$a['description'], $b['source'].$b['description']);
        });

        $counts = [];
        $dailyMap = [];
        foreach ($rows as $r) {
            $counts[$r['source']] = ($counts[$r['source']] ?? 0) + 1;
            $d = $r['date'];
            if (! isset($dailyMap[$d])) {
                $dailyMap[$d] = [
                    'date' => $d,
                    'lines' => 0,
                    'money_in' => 0.0,
                    'money_out' => 0.0,
                    'production_bales' => 0,
                    'sales_lines' => 0,
                ];
            }
            $dailyMap[$d]['lines']++;
            $dailyMap[$d]['money_in'] += $r['money_in'];
            $dailyMap[$d]['money_out'] += $r['money_out'];
            if ($r['source'] === 'Production') {
                if (preg_match('/(\d+)\s+bales/', $r['description'], $m)) {
                    $dailyMap[$d]['production_bales'] += (int) $m[1];
                }
            }
            if ($r['source'] === 'Sales') {
                $dailyMap[$d]['sales_lines']++;
            }
        }
        ksort($dailyMap);
        $daily = array_values(array_map(function ($d) {
            $d['money_in'] = round($d['money_in'], 2);
            $d['money_out'] = round($d['money_out'], 2);

            return $d;
        }, $dailyMap));

        return [
            'date_from' => $fromStr,
            'date_to' => $toStr,
            'as_of' => now('Africa/Nairobi')->toDateTimeString(),
            'ops_start' => self::OPS_START,
            'statement_as_of' => UtilityAccountStatement::AS_OF,
            'total_rows' => count($rows),
            'counts' => $counts,
            'rows' => $rows,
            'daily' => $daily,
        ];
    }

    public function export(?string $dateFrom = null, ?string $dateTo = null): StreamedResponse
    {
        $data = $this->collect($dateFrom, $dateTo);
        $book = new Spreadsheet();
        $headerFill = [
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']],
            'font' => ['bold' => true],
        ];
        $thin = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]];

        // --- Sheet: All by date ---
        $ws = $book->getActiveSheet();
        $ws->setTitle('All by date');
        $ws->setCellValue('A1', 'HOMA SPRINGS LIMITED / MARA WATER');
        $ws->setCellValue('A2', 'FULL TRANSACTION LOG');
        $ws->setCellValue('A3', 'Period: '.DisplayDate::day($data['date_from']).' to '.DisplayDate::day($data['date_to']));
        $ws->setCellValue('A4', 'Exported: '.$data['as_of'].' Africa/Nairobi · Paybill statement as of '.$data['statement_as_of']);
        $ws->setCellValue('A5', 'Rows: '.$data['total_rows'].' · Sources: '.implode(', ', array_map(
            fn ($k, $v) => "$k=$v",
            array_keys($data['counts']),
            array_values($data['counts'])
        )));
        foreach (['A1', 'A2', 'A3'] as $c) {
            $ws->getStyle($c)->getFont()->setBold(true);
        }

        $headers = ['Date', 'Time', 'Source', 'Kind', 'Description', 'Money in KES', 'Money out KES', 'Reference', 'Party', 'Notes'];
        $hr = 7;
        foreach ($headers as $i => $h) {
            $ws->setCellValue([$i + 1, $hr], $h);
            $ws->getStyle([$i + 1, $hr])->applyFromArray($headerFill + $thin);
        }
        $r = $hr + 1;
        foreach ($data['rows'] as $row) {
            $ws->setCellValue([1, $r], DisplayDate::day($row['date']));
            $ws->setCellValue([2, $r], $row['time']);
            $ws->setCellValue([3, $r], $row['source']);
            $ws->setCellValue([4, $r], $row['kind']);
            $ws->setCellValue([5, $r], $row['description']);
            $ws->setCellValue([6, $r], $row['money_in'] ?: null);
            $ws->setCellValue([7, $r], $row['money_out'] ?: null);
            $ws->setCellValue([8, $r], $row['reference']);
            $ws->setCellValue([9, $r], $row['party']);
            $ws->setCellValue([10, $r], $row['extra']);
            $r++;
        }
        foreach (range(1, 10) as $col) {
            $ws->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        // --- Sheet: Daily summary ---
        $daily = $book->createSheet();
        $daily->setTitle('Daily summary');
        $daily->setCellValue('A1', 'Day-by-day totals');
        $daily->getStyle('A1')->getFont()->setBold(true);
        $dh = ['Date', 'Lines', 'Money in', 'Money out', 'Net', 'Production bales', 'Sales lines'];
        foreach ($dh as $i => $h) {
            $daily->setCellValue([$i + 1, 3], $h);
            $daily->getStyle([$i + 1, 3])->applyFromArray($headerFill + $thin);
        }
        $dr = 4;
        foreach ($data['daily'] as $d) {
            $daily->setCellValue([1, $dr], DisplayDate::day($d['date']));
            $daily->setCellValue([2, $dr], $d['lines']);
            $daily->setCellValue([3, $dr], $d['money_in']);
            $daily->setCellValue([4, $dr], $d['money_out']);
            $daily->setCellValue([5, $dr], round($d['money_in'] - $d['money_out'], 2));
            $daily->setCellValue([6, $dr], $d['production_bales']);
            $daily->setCellValue([7, $dr], $d['sales_lines']);
            $dr++;
        }
        foreach (range(1, 7) as $col) {
            $daily->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        // --- One sheet per money source (for audits) ---
        $bySource = [];
        foreach ($data['rows'] as $row) {
            $bySource[$row['source']][] = $row;
        }
        foreach ($bySource as $source => $sourceRows) {
            $title = substr(preg_replace('/[^A-Za-z0-9 ]/', '', $source) ?: 'Source', 0, 28);
            $sheet = $book->createSheet();
            $sheet->setTitle($title);
            foreach ($headers as $i => $h) {
                $sheet->setCellValue([$i + 1, 1], $h);
                $sheet->getStyle([$i + 1, 1])->applyFromArray($headerFill + $thin);
            }
            $sr = 2;
            foreach ($sourceRows as $row) {
                $sheet->setCellValue([1, $sr], DisplayDate::day($row['date']));
                $sheet->setCellValue([2, $sr], $row['time']);
                $sheet->setCellValue([3, $sr], $row['source']);
                $sheet->setCellValue([4, $sr], $row['kind']);
                $sheet->setCellValue([5, $sr], $row['description']);
                $sheet->setCellValue([6, $sr], $row['money_in'] ?: null);
                $sheet->setCellValue([7, $sr], $row['money_out'] ?: null);
                $sheet->setCellValue([8, $sr], $row['reference']);
                $sheet->setCellValue([9, $sr], $row['party']);
                $sheet->setCellValue([10, $sr], $row['extra']);
                $sr++;
            }
            foreach (range(1, 10) as $col) {
                $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
            }
        }

        $book->setActiveSheetIndex(0);
        $filename = sprintf(
            'mara-transaction-log-%s-to-%s.xlsx',
            $data['date_from'],
            $data['date_to']
        );

        return response()->streamDownload(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
