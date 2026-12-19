<?php

namespace App\Services\Books;

use App\Models\Setting;
use App\Services\SalesRevenueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Stock deliveries (lots): what each delivery of bottles, caps, labels,
 * baling paper and transport cost, how many bales it can make, what those
 * bales should earn, and how much has been produced and sold from it.
 * Production and sales are drawn from the oldest lot first.
 */
class Lots
{
    public const UNITS_PER_BALE = ['0.5' => 24, '1' => 12, '1.5' => 12, '5' => 4, '10' => 1, '20' => 1];

    /** Fallback unit costs (KES, VAT inclusive) when a lot does not carry its own. */
    private const CAP_UNIT = 0.8;
    private const LABEL_UNIT = ['0.5' => 0.696, '1' => 1.334, '1.5' => 1.334, '5' => 0, '10' => 0, '20' => 0];
    private const SHEET_UNIT = ['0.5' => 23, '1' => 24, '1.5' => 27, '5' => 32, '10' => 0, '20' => 0];
    private const LARGE_CONTAINER = ['5' => 36.48, '10' => 70.9, '20' => 145.42];

    public static function defaultStandardCosts(): array
    {
        if (! Schema::hasTable('stock_lots')) {
            return ['0.5' => 215, '1' => 169, '1.5' => 247, '5' => 178, '10' => 71, '20' => 145];
        }

        return array_map(fn ($row) => round($row['per_bale']), (new self())->costPerBale());
    }

    public function ensureSeeded(): void
    {
        if (DB::table('stock_lots')->exists()) {
            return;
        }
        $petty = fn (string $date, string $like) => DB::table('petty_cash_entries')->whereNull('deleted_at')
            ->where('entry_date', $date)->where('description', 'like', $like)->value('id');

        $lots = [
            [1, '2026-10-10', 'Intripet Industries Limited, SO-000930', 'Opening delivery. Labels from NEOPACK (SO/13235) received 1 Nov.', [
                ['bottle', '0.5', '0.5L PET bottles', 23800, 123760, 24, null],
                ['bottle', '1', '1L PET bottles', 2640, 22968, 12, null],
                ['bottle', '1.5', '1.5L PET bottles', 5712, 69686.40, 12, null],
                ['cap', null, '28mm caps', 32152, 25721.60, null, null],
                ['transport', null, 'Transport, Nairobi to Rongo', null, 45000, null, null],
                ['label', '0.5', '0.5L labels, NEOPACK', 50000, 34800, null, null],
                ['label', '1.5', '1.5L labels, NEOPACK', 30000, 40020, null, null],
            ]],
            [2, '2026-11-26', 'PET bottle supplier', '1.5L restock. 6,048 bottles at KES 13 confirmed by the director.', [
                ['bottle', '1.5', '1.5L PET bottles', 6048, 78624, 12, $petty('2026-11-26', '%1.5L PET BOTTLES%')],
                ['transport', null, '1.5L bottles transport (27 Nov)', null, 18800, null, $petty('2026-11-27', '%TRANSPORT%')],
                ['transport', null, '1.5L bottles transport (30 Nov)', null, 18000, null, $petty('2026-11-30', '%PET BOTTLES TRANSPORT%')],
                ['cap', null, 'Top caps (quantity to confirm)', null, 30000, null, $petty('2026-11-28', '%TOP CAPS%')],
                ['transport', null, 'Top caps transport', null, 500, null, $petty('2026-11-29', '%TOP CAPS TRANSPORT%')],
                ['baling', '1.5', '1.5L baling paper, 1 bag (500 sheets)', 500, 14000, null, $petty('2026-11-30', '%BAILING PAPERS')],
                ['transport', null, 'Baling paper transport', null, 500, null, $petty('2026-11-30', '%BAILING PAPERS TRANSPORT%')],
            ]],
            [3, '2026-12-10', 'PET bottle supplier', '0.5L, 1L and 1.5L bottles. Counts per size to be entered.', [
                ['bottle', null, '0.5L, 1L and 1.5L PET bottles (counts to enter)', null, 80580, null, $petty('2026-12-10', '%PET BOTTLES')],
                ['transport', null, 'Bottles transport', null, 14000, null, $petty('2026-12-10', '%PET BOTTLES TRANSPORT%')],
                ['baling', null, 'Baling papers (wrappers), 13 Dec', null, 26000, null, $petty('2026-12-13', '%BAILING%')],
                ['transport', null, 'Baling paper parcel transport', null, 800, null, $petty('2026-12-14', '%BAILING PAPER PARCEL%')],
            ]],
        ];
        $now = now();
        DB::transaction(function () use ($lots, $now) {
            foreach ($lots as [$no, $date, $supplier, $note, $items]) {
                $lotId = (string) Str::uuid();
                DB::table('stock_lots')->insert(['id' => $lotId, 'lot_no' => $no, 'received_on' => $date, 'supplier' => $supplier, 'note' => $note, 'created_at' => $now, 'updated_at' => $now]);
                foreach ($items as [$kind, $size, $description, $qty, $amount, $upb, $ref]) {
                    DB::table('stock_lot_items')->insert([
                        'id' => (string) Str::uuid(), 'lot_id' => $lotId, 'kind' => $kind, 'size' => $size, 'description' => $description,
                        'qty' => $qty, 'amount' => $amount, 'units_per_bale' => $upb, 'source_ref' => $ref, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    private function lotsWithItems(): array
    {
        $items = DB::table('stock_lot_items')->orderBy('created_at')->get()->groupBy('lot_id');

        return DB::table('stock_lots')->orderBy('received_on')->orderBy('lot_no')->get()
            ->map(fn ($lot) => ['lot' => $lot, 'items' => ($items[$lot->id] ?? collect())->values()->all()])
            ->all();
    }

    private static function upb(object $item): float
    {
        return (float) ($item->units_per_bale ?: (self::UNITS_PER_BALE[$item->size] ?? 1));
    }

    /** Cost of one bale per size, from the lots with known bottle counts. */
    public function costPerBale(): array
    {
        $totals = [];
        foreach ($this->lotsWithItems() as $entry) {
            $items = $entry['items'];
            $bottles = array_filter($items, fn ($i) => $i->kind === 'bottle' && $i->size && (float) $i->qty > 0);
            $bottleCount = array_sum(array_map(fn ($i) => (float) $i->qty, $bottles));
            if ($bottleCount <= 0) {
                continue;
            }
            $transport = array_sum(array_map(fn ($i) => (float) $i->amount, array_filter($items, fn ($i) => $i->kind === 'transport')));
            $caps = array_filter($items, fn ($i) => $i->kind === 'cap' && (float) $i->qty > 0);
            $capUnit = $caps ? array_sum(array_map(fn ($i) => (float) $i->amount, $caps)) / array_sum(array_map(fn ($i) => (float) $i->qty, $caps)) : self::CAP_UNIT;
            foreach ($bottles as $b) {
                $size = $b->size;
                $qty = (float) $b->qty;
                $perBottle = ((float) $b->amount + $transport * $qty / $bottleCount) / $qty;
                $totals[$size]['bottles'] = ($totals[$size]['bottles'] ?? 0) + $qty;
                $totals[$size]['bottle_cost'] = ($totals[$size]['bottle_cost'] ?? 0) + $perBottle * $qty;
                $totals[$size]['cap_cost'] = ($totals[$size]['cap_cost'] ?? 0) + $capUnit * $qty;
            }
        }
        $out = [];
        foreach (self::UNITS_PER_BALE as $size => $upb) {
            if (isset(self::LARGE_CONTAINER[$size])) {
                $per = $upb * self::LARGE_CONTAINER[$size] + self::SHEET_UNIT[$size];
                $out[$size] = ['per_bale' => round($per, 2), 'bottle' => self::LARGE_CONTAINER[$size], 'cap' => 0, 'label' => 0, 'sheet' => self::SHEET_UNIT[$size], 'basis' => 'Planning sheet container price'];
                continue;
            }
            $t = $totals[$size] ?? null;
            $bottle = $t ? $t['bottle_cost'] / $t['bottles'] : 0;
            $cap = $t ? $t['cap_cost'] / $t['bottles'] : self::CAP_UNIT;
            $label = self::LABEL_UNIT[$size];
            $sheet = self::SHEET_UNIT[$size];
            $out[$size] = [
                'per_bale' => round($upb * ($bottle + $cap + $label) + $sheet, 2),
                'bottle' => round($bottle, 3),
                'cap' => round($cap, 3),
                'label' => $label,
                'sheet' => $sheet,
                'basis' => $t ? 'Weighted over lots with bottle counts, transport spread per bottle' : 'No lot with this size yet',
            ];
        }

        return $out;
    }

    public function report(): array
    {
        $this->ensureSeeded();
        $produced = $this->producedBySize();
        $sold = $this->soldBySize();
        $prices = [];
        foreach (array_keys(self::UNITS_PER_BALE) as $size) {
            $prices[$size] = SalesRevenueService::floorPriceForSize((float) $size);
        }
        $lots = [];
        $leftProduced = $produced;
        $leftSold = $sold;
        foreach ($this->lotsWithItems() as $entry) {
            $lot = $entry['lot'];
            $lines = [];
            $totals = ['cost' => 0.0, 'bales_possible' => 0.0, 'revenue_expected' => 0.0, 'bales_produced' => 0.0, 'bales_sold' => 0.0, 'revenue_from_sold' => 0.0];
            $materials = ['caps' => 0, 'labels' => 0, 'sheets' => 0, 'seals' => 0];
            foreach ($entry['items'] as $item) {
                $totals['cost'] += (float) $item->amount;
                $row = [
                    'id' => $item->id, 'kind' => $item->kind, 'size' => $item->size, 'description' => $item->description,
                    'qty' => $item->qty !== null ? (float) $item->qty : null, 'amount' => (float) $item->amount,
                    'units_per_bale' => $item->units_per_bale !== null ? (float) $item->units_per_bale : null, 'source_ref' => $item->source_ref,
                ];
                if ($item->kind === 'bottle' && $item->size && (float) $item->qty > 0) {
                    $upb = self::upb($item);
                    $possible = floor((float) $item->qty / $upb);
                    $made = min($possible, $leftProduced[$item->size] ?? 0);
                    $leftProduced[$item->size] = ($leftProduced[$item->size] ?? 0) - $made;
                    $soldHere = min($made, $leftSold[$item->size] ?? 0);
                    $leftSold[$item->size] = ($leftSold[$item->size] ?? 0) - $soldHere;
                    $price = $prices[$item->size] ?? 0;
                    $row += [
                        'bales_possible' => $possible,
                        'price' => $price,
                        'revenue_expected' => $possible * $price,
                        'bales_produced' => $made,
                        'bales_sold' => $soldHere,
                        'bales_in_store' => $made - $soldHere,
                        'bottles_left' => max(0, (float) $item->qty - $made * $upb),
                        'revenue_still_to_come' => ($possible - $soldHere) * $price,
                    ];
                    $totals['bales_possible'] += $possible;
                    $totals['revenue_expected'] += $possible * $price;
                    $totals['bales_produced'] += $made;
                    $totals['bales_sold'] += $soldHere;
                    $totals['revenue_from_sold'] += $soldHere * $price;
                    $materials['caps'] += $made * $upb;
                    $materials['labels'] += $made * $upb;
                    $materials['seals'] += $made * $upb;
                    $materials['sheets'] += $made;
                }
                $lines[] = $row;
            }
            $missing = array_values(array_filter($lines, fn ($l) => in_array($l['kind'], ['bottle', 'cap', 'baling'], true) && ($l['qty'] === null || ($l['kind'] === 'bottle' && ! $l['size']))));
            $lots[] = [
                'id' => $lot->id,
                'lot_no' => (int) $lot->lot_no,
                'received_on' => $lot->received_on,
                'supplier' => $lot->supplier,
                'note' => $lot->note,
                'items' => $lines,
                'totals' => array_map(fn ($v) => round($v, 2), $totals) + ['expected_margin' => round($totals['revenue_expected'] - $totals['cost'], 2)],
                'materials_used' => $materials,
                'needs' => array_map(fn ($l) => $l['description'], $missing),
            ];
        }

        return [
            'lots' => $lots,
            'produced' => $produced,
            'sold' => $sold,
            'not_covered_by_lots' => array_filter(array_map(fn ($v) => round($v, 2), $leftProduced), fn ($v) => $v > 0),
            'cost_per_bale' => $this->costPerBale(),
            'prices' => $prices,
        ];
    }

    public function producedBySize(): array
    {
        $out = [];
        $rows = DB::table('packaging_runs as p')->join('skus as sk', 'sk.id', '=', 'p.sku_id')
            ->whereNull('p.deleted_at')->whereRaw(SalesRevenueService::bottledSkuSql('sk'))
            ->groupBy('sk.size_liters')->selectRaw('sk.size_liters s, SUM(p.good_qty) q')->get();
        foreach ($rows as $row) {
            $size = CarryOver::sizeKey((float) $row->s);
            if ($size) {
                $out[$size] = ($out[$size] ?? 0) + (float) $row->q;
            }
        }

        return $out;
    }

    public function soldBySize(): array
    {
        $out = [];
        foreach (CarryOver::salesByDay() as $sizes) {
            foreach ($sizes as $size => $row) {
                $out[$size] = ($out[$size] ?? 0) + $row['bales'];
            }
        }

        return $out;
    }

    public function saveItem(string $lotId, array $data, ?string $itemId = null): void
    {
        $values = [
            'kind' => $data['kind'],
            'size' => $data['size'] ?: null,
            'description' => $data['description'],
            'qty' => isset($data['qty']) && $data['qty'] !== '' ? (float) $data['qty'] : null,
            'amount' => (float) ($data['amount'] ?? 0),
            'units_per_bale' => isset($data['units_per_bale']) && $data['units_per_bale'] !== '' ? (float) $data['units_per_bale'] : null,
            'updated_at' => now(),
        ];
        if ($itemId) {
            DB::table('stock_lot_items')->where('id', $itemId)->where('lot_id', $lotId)->update($values);
        } else {
            DB::table('stock_lot_items')->insert($values + ['id' => (string) Str::uuid(), 'lot_id' => $lotId, 'created_at' => now()]);
        }
    }

    public function createLot(array $data): string
    {
        $id = (string) Str::uuid();
        DB::table('stock_lots')->insert([
            'id' => $id,
            'lot_no' => (int) DB::table('stock_lots')->max('lot_no') + 1,
            'received_on' => $data['received_on'],
            'supplier' => $data['supplier'] ?? null,
            'note' => $data['note'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    public static function savedStandardCosts(): ?array
    {
        $saved = Setting::allAsMap()['books_v47']['standard_costs'] ?? null;

        return is_array($saved) ? $saved : null;
    }
}
