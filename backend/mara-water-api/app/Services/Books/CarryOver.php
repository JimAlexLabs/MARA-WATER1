<?php

namespace App\Services\Books;

use App\Models\Setting;
use App\Services\SalesRevenueService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Builds the journals every existing record implies and brings the books in
 * line with them. Each journal carries (source_table, source_id) and a
 * fingerprint of its lines:
 *  - record with no journal yet          → post it
 *  - record changed since it was posted  → reverse the old journal, post the new one
 *  - record removed (soft-deleted)       → reverse its journal
 * Nothing is ever deleted, so the books keep the full history of changes.
 */
class CarryOver
{
    public function __construct(private readonly Ledger $ledger)
    {
    }

    /** Runs at most once a minute unless forced. */
    public function syncIfStale(bool $force = false): ?array
    {
        if (! $force && Cache::get('books_v47_synced_at')) {
            return null;
        }
        $lock = Cache::lock('books_v47_sync', 120);
        if (! $lock->get()) {
            return null;
        }
        try {
            $report = $this->sync();
            Cache::put('books_v47_synced_at', now()->toDateTimeString(), 60);
            Cache::forever('books_v47_last_sync', $report);

            return $report;
        } finally {
            $lock->release();
        }
    }

    public function sync(): array
    {
        $desired = $this->desired();
        $existing = DB::table('books_journals')
            ->whereNotNull('source_table')
            ->where('source_table', '!=', 'reversal')
            ->whereNull('reversed_by_id')
            ->whereNull('reverses_id')
            ->get(['id', 'entry_date', 'source_table', 'source_id', 'fingerprint'])
            ->keyBy(fn ($j) => $j->source_table.':'.$j->source_id);

        $posted = 0;
        $restated = 0;
        $removed = 0;
        foreach ($desired as $key => $j) {
            $fingerprint = sha1(json_encode([$j['date'], $j['memo'], $j['lines']]));
            $old = $existing[$key] ?? null;
            if ($old && $old->fingerprint === $fingerprint) {
                continue;
            }
            if ($old) {
                $this->ledger->reverse($old->id, 'The record it came from was changed', null, (string) $old->entry_date);
                $restated++;
            } else {
                $posted++;
            }
            [$table, $id] = explode(':', $key, 2);
            $this->ledger->post($j['date'], $j['memo'], $j['source'], $j['lines'], [
                'source_table' => $table,
                'source_id' => $id,
                'fingerprint' => $fingerprint,
            ]);
        }
        foreach ($existing as $key => $old) {
            if (! isset($desired[$key])) {
                $this->ledger->reverse($old->id, 'The record it came from was removed', null, (string) $old->entry_date);
                $removed++;
            }
        }

        return [
            'at' => now('Africa/Nairobi')->toDateTimeString(),
            'records' => count($desired),
            'posted' => $posted,
            'restated' => $restated,
            'reversed' => $removed,
        ];
    }

    /** @return array<string, array{date:string,memo:string,source:string,lines:array}> */
    public function desired(): array
    {
        $out = [];
        $settings = self::settings();
        $this->paybill($out);
        $this->splits($out);
        $this->sales($out, $settings);
        $this->production($out, $settings);
        $this->petty($out);
        $this->fuel($out);
        $this->spendItems($out);
        $this->directorNotes($out);
        $this->payroll($out);
        ksort($out);

        return $out;
    }

    public static function settings(): array
    {
        $saved = Setting::allAsMap()['books_v47'] ?? [];
        $saved = is_array($saved) ? $saved : [];
        // Standard costs are frozen once, so editing a lot does not silently restate every past bale.
        if (empty($saved['standard_costs'])) {
            (new Lots())->ensureSeeded();
            $saved['standard_costs'] = Lots::defaultStandardCosts();
            Setting::putMany(['books_v47' => $saved]);
        }

        return array_replace_recursive([
            'standard_costs' => [],
            'loan_rules' => PaybillImporter::DEFAULT_LOAN_RULES,
            'cash_sales_to' => '',
        ], $saved);
    }

    private static function line(string $account, float $debit = 0, float $credit = 0): array
    {
        return ['account' => $account, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
    }

    private function add(array &$out, string $key, string $date, string $memo, string $source, string $debit, string $credit, float $amount): void
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return;
        }
        $out[$key] = [
            'date' => $date,
            'memo' => $memo,
            'source' => $source,
            'lines' => [self::line($debit, $amount), self::line($credit, 0, $amount)],
        ];
    }

    private function paybill(array &$out): void
    {
        if (! Schema::hasTable('paybill_lines')) {
            return;
        }
        $opening = DB::table('paybill_imports')->orderBy('first_at')->value('opening_balance');
        $firstDay = substr((string) DB::table('paybill_lines')->min('completed_at'), 0, 10);
        if ($opening !== null && (float) $opening > 0 && $firstDay !== '') {
            $this->add($out, 'paybill_opening:1', $firstDay, 'Balance already on the Paybill when the statement starts', 'paybill-opening', '1001', '2400', (float) $opening);
        }
        foreach (DB::table('paybill_lines')->whereIn('kind', ['customer', 'loan', 'withdrawal'])->orderBy('completed_at')->get() as $line) {
            $date = substr((string) $line->completed_at, 0, 10);
            $who = trim($line->payer_name ?: $line->other_party ?: 'payer');
            $acc = $line->account_text ? ' ('.$line->account_text.')' : '';
            if ($line->kind === 'withdrawal') {
                $this->add($out, 'paybill_lines:'.$line->id, $date, "Paybill withdrawal {$line->receipt} to the settlement account, handed to the director", 'paybill-withdrawal', '2300', '1001', (float) $line->withdrawn);
                continue;
            }
            if ($line->kind === 'loan') {
                $this->add($out, 'paybill_lines:'.$line->id, $date, "Loan paid in by {$who}{$acc}, {$line->receipt}", 'paybill-loan', '1001', '2310', (float) $line->paid_in);
                continue;
            }
            $credit = $line->matched_type === 'other_income' ? '4100' : '1100';
            $this->add($out, 'paybill_lines:'.$line->id, $date, "Paybill from {$who}{$acc}, {$line->receipt}", 'paybill-customer', '1001', $credit, (float) $line->paid_in);
            if ($line->matched_type === 'unrecorded_sale') {
                $this->add($out, 'paybill_sale:'.$line->id, $date, "Sale not keyed on the app, paid by {$who}, {$line->receipt}".($line->match_note ? ': '.$line->match_note : ''), 'sale', '1100', '4000', (float) $line->paid_in);
            }
        }
    }

    private function splits(array &$out): void
    {
        if (! Schema::hasTable('paybill_withdrawal_splits')) {
            return;
        }
        $rows = DB::table('paybill_withdrawal_splits as s')
            ->join('paybill_lines as l', 'l.id', '=', 's.paybill_line_id')
            ->whereNull('s.cancelled_at')
            ->where('s.use', '!=', 'director')
            ->get(['s.*', 'l.receipt', 'l.completed_at']);
        foreach ($rows as $s) {
            $this->add($out, 'paybill_withdrawal_splits:'.$s->id, substr((string) $s->completed_at, 0, 10),
                "Withdrawal {$s->receipt} used for: ".Chart::name($s->account_code).($s->note ? ' — '.$s->note : ''),
                'withdrawal-split', $s->account_code, '2300', (float) $s->amount);
        }
    }

    public static function sizeKey(float $size): ?string
    {
        // PHP turns 0.5 and 1.5 into integer array keys, so the sizes are a list.
        foreach ([['0.5', 0.5], ['1', 1.0], ['1.5', 1.5], ['5', 5.0], ['10', 10.0], ['20', 20.0]] as [$key, $match]) {
            if (abs($size - $match) < 0.11) {
                return $key;
            }
        }

        return null;
    }

    /** Bottled bales sold per day and size, the same rows every dashboard counts. */
    public static function salesByDay(): array
    {
        $bottled = SalesRevenueService::bottledSkuSql('sk');
        $orders = DB::select("
            SELECT o.order_date d, sk.size_liters s, o.payment_method m, o.payment_status ps,
                   SUM(oi.qty - COALESCE(oi.qty_returned, 0)) bales
            FROM order_items oi
            JOIN orders o ON o.id = oi.order_id
            JOIN skus sk ON sk.id = oi.sku_id
            WHERE oi.deleted_at IS NULL AND o.deleted_at IS NULL AND {$bottled}
            GROUP BY o.order_date, sk.size_liters, o.payment_method, o.payment_status");
        $trips = DB::select("
            SELECT dt.trip_date d, sk.size_liters s, ts.payment_method m, ts.payment_status ps, SUM(ti.qty_bales) bales
            FROM driver_trip_sale_items ti
            JOIN driver_trip_sales ts ON ts.id = ti.driver_trip_sale_id
            JOIN driver_trips dt ON dt.id = ts.driver_trip_id
            JOIN skus sk ON sk.id = ti.sku_id
            WHERE ts.deleted_at IS NULL AND ts.source_order_id IS NULL AND {$bottled}
            GROUP BY dt.trip_date, sk.size_liters, ts.payment_method, ts.payment_status");
        $days = [];
        foreach (array_merge($orders, $trips) as $row) {
            $size = self::sizeKey((float) $row->s);
            $bales = (float) $row->bales;
            if (! $size || abs($bales) < 0.0001 || ! $row->d) {
                continue;
            }
            $price = SalesRevenueService::floorPriceForSize((float) $row->s);
            $date = substr((string) $row->d, 0, 10);
            $days[$date][$size]['bales'] = ($days[$date][$size]['bales'] ?? 0) + $bales;
            $days[$date][$size]['price'] = $price;
            $method = strtolower((string) $row->m);
            $paid = $row->ps === null || $row->ps === 'paid';
            $bucket = $method === 'cash' && $paid ? 'cash' : (in_array($method, ['credit', 'debt'], true) || ! $paid ? 'debt' : 'mpesa');
            $days[$date][$size][$bucket] = ($days[$date][$size][$bucket] ?? 0) + $bales * $price;
        }
        ksort($days);

        return $days;
    }

    private function sales(array &$out, array $settings): void
    {
        $costs = $settings['standard_costs'];
        foreach (self::salesByDay() as $date => $sizes) {
            $cash = 0.0;
            foreach ($sizes as $size => $row) {
                $value = round($row['bales'] * $row['price'], 2);
                $this->add($out, "sales_day:{$date}|{$size}", $date, "{$size}L: {$row['bales']} bales sold at {$row['price']}", 'sale', '1100', '4000', $value);
                $cost = (float) ($costs[$size] ?? 0);
                $this->add($out, "cogs_day:{$date}|{$size}", $date, "Cost of {$row['bales']} × {$size}L bales sold at {$cost} a bale", 'cost-of-sales', '5100', '1210', $row['bales'] * $cost);
                $cash += $row['cash'] ?? 0;
            }
            if (($settings['cash_sales_to'] ?? '') !== '') {
                $memo = $settings['cash_sales_to'] === '1010' ? 'Cash taken from sales, kept on hand' : 'Cash taken from sales, held and used by the director';
                $this->add($out, "cash_sales_day:{$date}", $date, $memo, 'cash-sales', (string) $settings['cash_sales_to'], '1100', $cash);
            }
        }
    }

    private function production(array &$out, array $settings): void
    {
        $costs = $settings['standard_costs'];
        $runs = DB::table('packaging_runs as p')
            ->join('skus as sk', 'sk.id', '=', 'p.sku_id')
            ->whereNull('p.deleted_at')
            ->whereRaw(SalesRevenueService::bottledSkuSql('sk'))
            ->where('p.good_qty', '>', 0)
            ->get(['p.id', 'p.run_start', 'p.good_qty', 'sk.size_liters', 'sk.code']);
        foreach ($runs as $run) {
            $size = self::sizeKey((float) $run->size_liters);
            $cost = (float) ($costs[$size] ?? 0);
            $this->add($out, 'packaging_runs:'.$run->id, substr((string) $run->run_start, 0, 10),
                "Produced {$run->good_qty} × {$run->code} bales at {$cost} a bale", 'production', '1210', '1200', $run->good_qty * $cost);
        }
    }

    private function petty(array &$out): void
    {
        $payable = DB::table('director_ledger_entries')->whereNull('deleted_at')->where('kind', 'payable')
            ->where('title', 'like', '%sales%')->orderBy('entry_date')->first(['entry_date', 'amount']);
        $payableLeft = $payable ? (float) $payable->amount : 0.0;

        $entries = DB::table('petty_cash_entries as p')
            ->leftJoin('chart_of_accounts as c', 'c.id', '=', 'p.account_id')
            ->whereNull('p.deleted_at')
            ->where('p.amount_out', '>', 0)
            ->orderBy('p.entry_date')->orderBy('p.created_at')
            ->get(['p.id', 'p.entry_date', 'p.description', 'p.amount_out', 'c.code', 'c.description as account']);
        foreach ($entries as $e) {
            $text = (string) $e->description;
            $isFuel = $e->code === '5200' || preg_match('/\bfuel\b/i', $text) || stripos((string) $e->account, 'fuel') !== false;
            if ($isFuel) {
                continue; // fuel is posted from the fuel log
            }
            $account = $e->code === '5460' ? '5310' : Chart::classify($text);
            $amount = (float) $e->amount_out;
            $memo = $text;
            if ($payable && $payableLeft > 0 && preg_match('/sales ?person/i', $text) && $e->entry_date > $payable->entry_date) {
                $account = '2100';
                $payableLeft -= $amount;
                $memo = $text.' (pays the salary still owed)';
            }
            $this->add($out, 'petty_cash_entries:'.$e->id, (string) $e->entry_date, $memo, 'expense', $account, '2300', $amount);
        }
    }

    private function fuel(array &$out): void
    {
        foreach (DB::table('fuel_logs')->whereNull('deleted_at')->get(['id', 'date', 'liters', 'cost']) as $f) {
            $this->add($out, 'fuel_logs:'.$f->id, substr((string) $f->date, 0, 10),
                'Fuel, '.round((float) $f->liters, 2).' litres', 'expense', '5200', '2300', (float) $f->cost);
        }
    }

    /** Opening purchases kept on the planning sheet: bottles, caps, labels and their transport. */
    private function spendItems(array &$out): void
    {
        $model = Setting::allAsMap()['operations_model'] ?? [];
        foreach (($model['spend_items'] ?? []) as $item) {
            $label = (string) ($item['label'] ?? '');
            $low = strtolower($label);
            if (! preg_match('/bottle|label|transport/', $low)) {
                continue; // Shadey, wiring and restart fuel are in petty cash and the fuel log
            }
            $date = preg_match('/(\d{1,2})-([A-Za-z]{3})-(\d{2})/', $label, $m)
                ? date('Y-m-d', strtotime("{$m[1]} {$m[2]} 20{$m[3]}"))
                : '2026-10-10';
            $this->add($out, 'spend_items:'.substr(sha1($label), 0, 16), $date, trim(preg_replace('/\s+/', ' ', $label)), 'expense', '1200', '2300', (float) ($item['paid'] ?? 0));
        }
    }

    private function directorNotes(array &$out): void
    {
        if (! Schema::hasTable('director_ledger_entries')) {
            return;
        }
        foreach (DB::table('director_ledger_entries')->whereNull('deleted_at')->get() as $n) {
            $date = substr((string) $n->entry_date, 0, 10);
            if ($n->kind === 'expense') {
                $this->add($out, 'director_ledger_entries:'.$n->id, $date, (string) $n->title, 'expense', Chart::classify((string) $n->title), '2300', (float) $n->amount);
            } elseif ($n->kind === 'payable') {
                $this->add($out, 'director_ledger_entries:'.$n->id, $date, (string) $n->title, 'accrual', Chart::classify((string) $n->title), '2100', (float) $n->amount);
            }
        }
    }

    /** Finalized payroll: gross to wages, deductions due to KRA and the funds, net owed to staff. */
    private function payroll(array &$out): void
    {
        if (! Schema::hasTable('payslips') || ! Schema::hasTable('payroll_runs')) {
            return;
        }
        $rows = DB::table('payslips')
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
            ->whereNull('payslips.deleted_at')
            ->whereNull('payroll_runs.deleted_at')
            ->where('payroll_runs.status', 'finalized')
            ->get(['payslips.*', 'payroll_runs.month', 'payroll_runs.finalized_at']);
        foreach ($rows as $p) {
            $net = round((float) ($p->net_salary ?? 0), 2);
            $gross = round((float) ($p->gross_pay ?? $net), 2);
            if ($gross <= 0) {
                continue;
            }
            $deductions = round(max(0, $gross - $net), 2);
            $lines = [self::line('5000', $gross), self::line('2100', 0, $net)];
            if ($deductions > 0) {
                $lines[] = self::line('2150', 0, $deductions);
            }
            $out['payslips:'.$p->id] = [
                'date' => substr((string) ($p->finalized_at ?: $p->month), 0, 10),
                'memo' => 'Payroll '.substr((string) $p->month, 0, 7),
                'source' => 'payroll',
                'lines' => $lines,
            ];
        }
    }
}
