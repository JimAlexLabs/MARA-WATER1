<?php

namespace App\Services\Books;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Works the imported Paybill lines: links customer payments to the sale
 * they paid for, and records what each withdrawal was used for.
 */
class PaybillDesk
{
    public const MATCH_TYPES = [
        'stk' => 'STK push on the app',
        'order' => 'Sale recorded on the app',
        'trip_sale' => 'Trip sale recorded on the app',
        'debt' => 'Payment of a customer debt',
        'unrecorded_sale' => 'Sale that was never keyed on the app',
        'other_income' => 'Not a sale (test or other income)',
    ];

    public const SPLIT_USES = [
        'director' => ['2300', 'Handed to the director for recorded expenses'],
        'im_float' => ['1000', 'Placed at I&M Bank (COGS float)'],
        'supplier' => ['2000', 'Paid a supplier we owed'],
        'salary' => ['2100', 'Paid wages or a salary already owed'],
        'loan_repayment' => ['2310', 'Repaid Derrick or Diana'],
        'expense' => [null, 'New expense not in petty cash or the fuel log'],
    ];

    /** Decisions already taken by the director, applied once the lines exist. */
    private const KNOWN_SPLITS = [
        'UL1TE716JP' => [['im_float', 51000, 'Placed at I&M for COGS on 1 Dec']],
        'UL3TE74HF2' => [['im_float', 25450, 'Placed at I&M for COGS on 3 Dec, still held'], ['director', 19550, 'Spent from I&M: NTSA, fuel, charges and inspection, already in the books']],
    ];

    public function applyKnownDecisions(): void
    {
        foreach (self::KNOWN_SPLITS as $receipt => $splits) {
            $line = DB::table('paybill_lines')->where('receipt', $receipt)->first();
            if (! $line || DB::table('paybill_withdrawal_splits')->where('paybill_line_id', $line->id)->exists()) {
                continue;
            }
            $this->saveSplits($line->id, array_map(fn ($s) => ['use' => $s[0], 'amount' => $s[1], 'note' => $s[2]], $splits), null);
        }
    }

    public function autoMatch(): int
    {
        $matched = 0;
        $open = DB::table('paybill_lines')->where('kind', 'customer')->whereNull('matched_type')->get(['id', 'receipt']);
        if ($open->isEmpty()) {
            return 0;
        }
        $receipts = $open->pluck('receipt')->all();
        $stk = DB::table('mpesa_payments')->whereIn('mpesa_receipt', $receipts)->where('status', 'success')->pluck('id', 'mpesa_receipt');
        $orders = DB::table('orders')->whereNull('deleted_at')->whereIn('payment_reference', $receipts)->pluck('id', 'payment_reference');
        $trips = DB::table('driver_trip_sales')->whereNull('deleted_at')->whereIn('mpesa_reference', $receipts)->pluck('id', 'mpesa_reference');
        foreach ($open as $line) {
            [$type, $id] = match (true) {
                isset($stk[$line->receipt]) => ['stk', $stk[$line->receipt]],
                isset($orders[$line->receipt]) => ['order', $orders[$line->receipt]],
                isset($trips[$line->receipt]) => ['trip_sale', $trips[$line->receipt]],
                default => [null, null],
            };
            if ($type) {
                DB::table('paybill_lines')->where('id', $line->id)->update([
                    'matched_type' => $type, 'matched_id' => $id, 'match_note' => 'Matched automatically on the receipt number', 'updated_at' => now(),
                ]);
                $matched++;
            }
        }

        return $matched;
    }

    public function lines(array $filters): array
    {
        $query = DB::table('paybill_lines')
            ->when($filters['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when(($filters['state'] ?? null) === 'open', fn ($q) => $q->where(function ($w) {
                $w->where(fn ($c) => $c->where('kind', 'customer')->whereNull('matched_type'))
                    ->orWhere(fn ($c) => $c->where('kind', 'withdrawal')->whereNotExists(fn ($s) => $s->from('paybill_withdrawal_splits')
                        ->whereColumn('paybill_withdrawal_splits.paybill_line_id', 'paybill_lines.id')->whereNull('cancelled_at')));
            }))
            ->when($filters['from'] ?? null, fn ($q, $d) => $q->where('completed_at', '>=', $d.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $d) => $q->where('completed_at', '<=', $d.' 23:59:59'))
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('receipt', 'like', "%{$s}%")
                ->orWhere('other_party', 'like', "%{$s}%")->orWhere('account_text', 'like', "%{$s}%")))
            ->orderByDesc('completed_at');
        $rows = $query->limit(1000)->get();
        $splits = DB::table('paybill_withdrawal_splits')->whereIn('paybill_line_id', $rows->pluck('id'))->whereNull('cancelled_at')
            ->get()->groupBy('paybill_line_id');

        return $rows->map(fn ($r) => [
            'id' => $r->id,
            'receipt' => $r->receipt,
            'at' => $r->completed_at,
            'kind' => $r->kind,
            'payer' => $r->payer_name,
            'account_text' => $r->account_text,
            'reason_type' => $r->reason_type,
            'paid_in' => (float) $r->paid_in,
            'withdrawn' => (float) $r->withdrawn,
            'balance' => $r->balance !== null ? (float) $r->balance : null,
            'matched_type' => $r->matched_type,
            'matched_label' => $r->matched_type ? (self::MATCH_TYPES[$r->matched_type] ?? $r->matched_type) : null,
            'matched_id' => $r->matched_id,
            'match_note' => $r->match_note,
            'splits' => ($splits[$r->id] ?? collect())->map(fn ($s) => [
                'id' => $s->id, 'use' => $s->use, 'account' => $s->account_code, 'account_name' => Chart::name($s->account_code),
                'amount' => (float) $s->amount, 'note' => $s->note,
            ])->values(),
        ])->values()->all();
    }

    /** Sales and debts a payment could belong to: same amount within two days, or an open debt. */
    public function candidates(string $lineId): array
    {
        $line = DB::table('paybill_lines')->where('id', $lineId)->first();
        if (! $line) {
            throw new InvalidArgumentException('Payment not found');
        }
        $day = substr((string) $line->completed_at, 0, 10);
        $from = date('Y-m-d', strtotime($day.' -3 days'));
        $to = date('Y-m-d', strtotime($day.' +1 day'));
        $amount = (float) $line->paid_in;
        $taken = DB::table('paybill_lines')->whereIn('matched_type', ['order', 'trip_sale'])->pluck('matched_id')->flip();

        $orders = DB::table('orders as o')->leftJoin('customers as c', 'c.id', '=', 'o.customer_id')
            ->whereNull('o.deleted_at')->whereBetween('o.order_date', [$from, $to])
            ->orderByRaw('ABS(o.total_amount - ?)', [$amount])->limit(15)
            ->get(['o.id', 'o.order_no', 'o.order_date', 'o.total_amount', 'o.payment_method', 'o.payment_status', 'c.name']);
        $trips = DB::table('driver_trip_sales as s')->join('driver_trips as t', 't.id', '=', 's.driver_trip_id')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->whereNull('s.deleted_at')->whereNull('s.source_order_id')->whereBetween('t.trip_date', [$from, $to])
            ->orderByRaw('ABS(s.amount - ?)', [$amount])->limit(15)
            ->get(['s.id', 't.trip_date', 's.amount', 's.payment_method', 'c.name']);
        $debts = DB::table('debt_tickets')->whereNull('deleted_at')->whereIn('status', ['open', 'partial'])
            ->orderByRaw('ABS(balance - ?)', [$amount])->limit(10)
            ->get(['id', 'ticket_no', 'customer_name', 'balance', 'taken_at']);

        return [
            'line' => ['id' => $line->id, 'receipt' => $line->receipt, 'amount' => $amount, 'payer' => $line->payer_name, 'account_text' => $line->account_text, 'day' => $day],
            'orders' => $orders->map(fn ($o) => [
                'type' => 'order', 'id' => $o->id, 'label' => trim(($o->order_no ?: 'Order').' · '.($o->name ?: 'Customer')),
                'date' => $o->order_date, 'amount' => (float) $o->total_amount, 'method' => $o->payment_method,
                'exact' => abs((float) $o->total_amount - $amount) < 0.5, 'taken' => isset($taken[$o->id]),
            ])->values(),
            'trip_sales' => $trips->map(fn ($s) => [
                'type' => 'trip_sale', 'id' => $s->id, 'label' => 'Trip sale · '.($s->name ?: 'Customer'),
                'date' => $s->trip_date, 'amount' => (float) $s->amount, 'method' => $s->payment_method,
                'exact' => abs((float) $s->amount - $amount) < 0.5, 'taken' => isset($taken[$s->id]),
            ])->values(),
            'debts' => $debts->map(fn ($d) => [
                'type' => 'debt', 'id' => $d->id, 'label' => trim(($d->ticket_no ?: 'Debt').' · '.($d->customer_name ?: 'Customer')),
                'date' => $d->taken_at, 'amount' => (float) $d->balance, 'exact' => abs((float) $d->balance - $amount) < 0.5, 'taken' => false,
            ])->values(),
        ];
    }

    public function assign(string $lineId, ?string $type, ?string $matchedId, ?string $note, ?string $userId): void
    {
        $line = DB::table('paybill_lines')->where('id', $lineId)->first();
        if (! $line || $line->kind !== 'customer') {
            throw new InvalidArgumentException('Only customer payments can be linked to a sale');
        }
        if ($type !== null && ! isset(self::MATCH_TYPES[$type])) {
            throw new InvalidArgumentException('Unknown link type');
        }
        if (in_array($type, ['order', 'trip_sale', 'debt'], true) && ! $matchedId) {
            throw new InvalidArgumentException('Pick the sale or debt this payment belongs to');
        }
        DB::table('paybill_lines')->where('id', $lineId)->update([
            'matched_type' => $type,
            'matched_id' => $type ? $matchedId : null,
            'match_note' => $type ? ($note ? Str::limit($note, 297) : null) : null,
            'matched_by' => $userId,
            'updated_at' => now(),
        ]);
    }

    public function reclassify(string $lineId, string $kind): void
    {
        if (! in_array($kind, ['customer', 'loan'], true)) {
            throw new InvalidArgumentException('A payment in is either a customer payment or a loan');
        }
        DB::table('paybill_lines')->where('id', $lineId)->where('paid_in', '>', 0)->update(['kind' => $kind, 'matched_type' => null, 'matched_id' => null, 'updated_at' => now()]);
    }

    /** Replaces the active splits of a withdrawal. Old splits are kept, marked cancelled. */
    public function saveSplits(string $lineId, array $splits, ?string $userId): void
    {
        $line = DB::table('paybill_lines')->where('id', $lineId)->first();
        if (! $line || $line->kind !== 'withdrawal') {
            throw new InvalidArgumentException('Only withdrawals can be split');
        }
        $total = 0.0;
        $rows = [];
        foreach ($splits as $split) {
            $use = (string) ($split['use'] ?? '');
            if (! isset(self::SPLIT_USES[$use])) {
                throw new InvalidArgumentException("Unknown use {$use}");
            }
            $account = self::SPLIT_USES[$use][0] ?? (string) ($split['account'] ?? '');
            if (! Chart::exists($account)) {
                throw new InvalidArgumentException('Pick the expense account for each new expense');
            }
            $amount = round((float) ($split['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $total += $amount;
            $rows[] = [
                'id' => (string) Str::uuid(), 'paybill_line_id' => $lineId, 'use' => $use, 'account_code' => $account,
                'amount' => $amount, 'note' => isset($split['note']) ? Str::limit((string) $split['note'], 297) : null,
                'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        if (round($total, 2) > round((float) $line->withdrawn, 2)) {
            throw new InvalidArgumentException('The parts add up to more than the withdrawal of KES '.number_format((float) $line->withdrawn));
        }
        DB::transaction(function () use ($lineId, $rows) {
            DB::table('paybill_withdrawal_splits')->where('paybill_line_id', $lineId)->whereNull('cancelled_at')->update(['cancelled_at' => now()]);
            if ($rows) {
                DB::table('paybill_withdrawal_splits')->insert($rows);
            }
        });
    }

    /** Money in against bales recorded sold, per day. */
    public function daily(?string $from = null, ?string $to = null): array
    {
        $to ??= now('Africa/Nairobi')->toDateString();
        $from ??= date('Y-m-d', strtotime($to.' -29 days'));
        $paid = DB::table('paybill_lines')->where('kind', 'customer')
            ->whereBetween('completed_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('DATE(completed_at) d, SUM(paid_in) amount, COUNT(*) n, SUM(CASE WHEN matched_type IS NULL THEN 1 ELSE 0 END) open_n')
            ->groupBy('d')->get()->keyBy('d');
        $sales = CarryOver::salesByDay();
        $days = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            $bales = 0.0;
            $value = 0.0;
            $cash = 0.0;
            $debt = 0.0;
            foreach ($sales[$d] ?? [] as $row) {
                $bales += $row['bales'];
                $value += $row['bales'] * $row['price'];
                $cash += $row['cash'] ?? 0;
                $debt += $row['debt'] ?? 0;
            }
            $in = (float) ($paid[$d]->amount ?? 0);
            $expectedOnPaybill = round($value - $cash - $debt, 2);
            $days[] = [
                'date' => $d,
                'bales_sold' => $bales,
                'sales_value' => round($value, 2),
                'cash_sales' => round($cash, 2),
                'debt_sales' => round($debt, 2),
                'expected_on_paybill' => $expectedOnPaybill,
                'paybill_in' => round($in, 2),
                'payments' => (int) ($paid[$d]->n ?? 0),
                'payments_unlinked' => (int) ($paid[$d]->open_n ?? 0),
                'difference' => round($in - $expectedOnPaybill, 2),
            ];
        }

        return array_reverse($days);
    }

    public function summary(): array
    {
        $last = DB::table('paybill_lines')->orderByDesc('completed_at')->first();
        $lines = DB::table('paybill_lines')->orderBy('completed_at')->get(['receipt', 'paid_in', 'withdrawn', 'balance']);
        $breaks = [];
        for ($i = 1; $i < count($lines); $i++) {
            $expected = round((float) $lines[$i - 1]->balance + (float) $lines[$i]->paid_in - (float) $lines[$i]->withdrawn, 2);
            if ($lines[$i]->balance !== null && abs($expected - (float) $lines[$i]->balance) > 0.009) {
                $breaks[] = ['receipt' => $lines[$i]->receipt, 'expected' => $expected, 'statement' => (float) $lines[$i]->balance];
            }
        }
        $byKind = DB::table('paybill_lines')->groupBy('kind')->selectRaw('kind, COUNT(*) n, SUM(paid_in) paid_in, SUM(withdrawn) withdrawn')->get()->keyBy('kind');

        return [
            'statement_to' => $last?->completed_at,
            'statement_balance' => $last ? (float) $last->balance : null,
            'lines' => count($lines),
            'breaks' => $breaks,
            'customers_in' => round((float) ($byKind['customer']->paid_in ?? 0), 2),
            'loans_in' => round((float) ($byKind['loan']->paid_in ?? 0), 2),
            'withdrawn' => round((float) ($byKind['withdrawal']->withdrawn ?? 0), 2),
            'open_payments' => DB::table('paybill_lines')->where('kind', 'customer')->whereNull('matched_type')->count(),
            'open_payments_amount' => round((float) DB::table('paybill_lines')->where('kind', 'customer')->whereNull('matched_type')->sum('paid_in'), 2),
            'unexplained_withdrawals' => DB::table('paybill_lines')->where('kind', 'withdrawal')->whereNotExists(fn ($s) => $s->from('paybill_withdrawal_splits')
                ->whereColumn('paybill_withdrawal_splits.paybill_line_id', 'paybill_lines.id')->whereNull('cancelled_at'))->count(),
            'imports' => DB::table('paybill_imports')->orderByDesc('created_at')->limit(10)->get(),
            'match_types' => self::MATCH_TYPES,
            'split_uses' => array_map(fn ($u) => ['account' => $u[0], 'label' => $u[1]], self::SPLIT_USES),
        ];
    }
}
