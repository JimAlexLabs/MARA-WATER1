<?php

namespace App\Services\Books;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Posting and reporting over books_journals / books_lines.
 * Lines are ['account' => code, 'debit' => x] or ['account' => code, 'credit' => x].
 */
class Ledger
{
    public function post(string $date, string $memo, string $source, array $lines, array $meta = []): string
    {
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            if (! Chart::exists((string) $line['account'])) {
                throw new InvalidArgumentException("Unknown account {$line['account']}");
            }
            $debit += round((float) ($line['debit'] ?? 0), 2);
            $credit += round((float) ($line['credit'] ?? 0), 2);
        }
        if (round($debit, 2) !== round($credit, 2) || $debit <= 0) {
            throw new InvalidArgumentException("Journal \"{$memo}\" does not balance: debit {$debit}, credit {$credit}");
        }

        $id = (string) Str::uuid();
        $now = now();
        DB::transaction(function () use ($id, $date, $memo, $source, $lines, $meta, $now) {
            DB::table('books_journals')->insert([
                'id' => $id,
                'entry_date' => $date,
                'memo' => Str::limit($memo, 297),
                'source' => $source,
                'source_table' => $meta['source_table'] ?? null,
                'source_id' => $meta['source_id'] ?? null,
                'fingerprint' => $meta['fingerprint'] ?? null,
                'reverses_id' => $meta['reverses_id'] ?? null,
                'reason' => $meta['reason'] ?? null,
                'posted_by' => $meta['posted_by'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('books_lines')->insert(array_map(fn ($line) => [
                'journal_id' => $id,
                'account_code' => (string) $line['account'],
                'debit' => round((float) ($line['debit'] ?? 0), 2),
                'credit' => round((float) ($line['credit'] ?? 0), 2),
                'memo' => isset($line['memo']) ? Str::limit((string) $line['memo'], 197) : null,
            ], $lines));
        });

        return $id;
    }

    public function reverse(string $journalId, string $reason, ?string $userId = null, ?string $date = null): string
    {
        $journal = DB::table('books_journals')->where('id', $journalId)->first();
        if (! $journal) {
            throw new InvalidArgumentException('Entry not found');
        }
        if ($journal->reversed_by_id) {
            throw new InvalidArgumentException('This entry has already been reversed');
        }
        if ($journal->reverses_id) {
            throw new InvalidArgumentException('A reversal cannot itself be reversed; post a new entry instead');
        }
        $lines = DB::table('books_lines')->where('journal_id', $journalId)->get();
        $reversal = $this->post(
            $date ?? now('Africa/Nairobi')->toDateString(),
            'Reversal: '.$journal->memo,
            'reversal',
            $lines->map(fn ($l) => ['account' => $l->account_code, 'debit' => (float) $l->credit, 'credit' => (float) $l->debit])->all(),
            ['reverses_id' => $journalId, 'reason' => $reason, 'posted_by' => $userId,
                'source_table' => $journal->source_table ? 'reversal' : null,
                'source_id' => $journal->source_table ? $journalId : null],
        );
        DB::table('books_journals')->where('id', $journalId)->update(['reversed_by_id' => $reversal, 'updated_at' => now()]);

        return $reversal;
    }

    /** Debit-positive balance per account code, optionally up to a date. */
    public function balances(?string $to = null, ?string $from = null): array
    {
        $query = DB::table('books_lines')
            ->join('books_journals', 'books_journals.id', '=', 'books_lines.journal_id')
            ->selectRaw('account_code, SUM(debit) d, SUM(credit) c')
            ->groupBy('account_code');
        if ($to) {
            $query->where('books_journals.entry_date', '<=', $to);
        }
        if ($from) {
            $query->where('books_journals.entry_date', '>=', $from);
        }
        $out = [];
        foreach (Chart::ACCOUNTS as $account) {
            $out[$account['code']] = 0.0;
        }
        foreach ($query->get() as $row) {
            $out[$row->account_code] = round((float) $row->d - (float) $row->c, 2);
        }

        return $out;
    }

    public function trialBalance(?string $to = null): array
    {
        $b = $this->balances($to);
        $rows = [];
        foreach (Chart::ACCOUNTS as $a) {
            $v = $b[$a['code']] ?? 0;
            if (abs($v) < 0.005) {
                continue;
            }
            $rows[] = ['code' => $a['code'], 'name' => $a['name'], 'debit' => $v > 0 ? $v : 0, 'credit' => $v < 0 ? -$v : 0];
        }

        return [
            'rows' => $rows,
            'debit' => round(array_sum(array_column($rows, 'debit')), 2),
            'credit' => round(array_sum(array_column($rows, 'credit')), 2),
        ];
    }

    private function sumType(array $b, string $type): float
    {
        $sum = 0.0;
        foreach (Chart::ACCOUNTS as $a) {
            if ($a['type'] === $type) {
                $sum += $b[$a['code']] ?? 0;
            }
        }

        return round($sum, 2);
    }

    private function groups(array $b, string $type, int $sign): array
    {
        $groups = [];
        foreach (Chart::ACCOUNTS as $a) {
            $v = $b[$a['code']] ?? 0;
            if ($a['type'] !== $type || abs($v) < 0.005) {
                continue;
            }
            $groups[$a['group']][] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => round($sign * $v, 2)];
        }
        $out = [];
        foreach ($groups as $name => $lines) {
            $out[] = ['group' => $name, 'lines' => $lines, 'total' => round(array_sum(array_column($lines, 'amount')), 2)];
        }

        return $out;
    }

    public function profitOrLoss(?string $from = null, ?string $to = null): array
    {
        $b = $this->balances($to, $from);
        $revenue = -$this->sumType($b, 'income');
        $cos = $this->sumType($b, 'cos');
        $expenses = $this->sumType($b, 'expense');

        return [
            'from' => $from,
            'to' => $to,
            'revenue' => $revenue,
            'revenue_lines' => $this->groups($b, 'income', -1),
            'cost_of_sales' => $cos,
            'cost_lines' => $this->groups($b, 'cos', 1),
            'gross' => round($revenue - $cos, 2),
            'expenses' => $expenses,
            'expense_groups' => $this->groups($b, 'expense', 1),
            'net' => round($revenue - $cos - $expenses, 2),
        ];
    }

    public function financialPosition(?string $to = null): array
    {
        $b = $this->balances($to);
        $pl = $this->profitOrLoss(null, $to);
        $assets = $this->sumType($b, 'asset');
        $liabilities = -$this->sumType($b, 'liability');
        $capital = -($b['3000'] ?? 0);
        $retained = -($b['3100'] ?? 0);
        $equity = round($capital + $retained + $pl['net'], 2);

        return [
            'to' => $to,
            'assets' => $this->groups($b, 'asset', 1),
            'total_assets' => $assets,
            'liabilities' => $this->groups($b, 'liability', -1),
            'total_liabilities' => $liabilities,
            'capital' => $capital,
            'retained' => $retained,
            'profit' => $pl['net'],
            'equity' => $equity,
            'balanced' => abs($assets - $liabilities - $equity) < 0.01,
            'director_loan' => round(-($b['2300'] ?? 0), 2),
            'shareholder_loans' => round(-($b['2310'] ?? 0), 2),
        ];
    }

    /** Direct method: each journal's net movement on cash accounts, grouped by source. */
    public function cashFlow(?string $from = null, ?string $to = null): array
    {
        $labels = [
            'paybill-customer' => ['Operating', 'Receipts from customers'],
            'paybill-loan' => ['Financing', 'Loans received from Derrick and Diana'],
            'paybill-withdrawal' => ['Operating', 'Paybill withdrawals handed to the director for operations'],
            'withdrawal-split' => ['Operating', 'Withdrawals placed at I&M or paid out directly'],
            'expense' => ['Operating', 'Paid to suppliers and staff'],
            'payroll' => ['Operating', 'Paid to suppliers and staff'],
            'reversal' => ['Operating', 'Corrections'],
        ];
        $rows = DB::table('books_lines')
            ->join('books_journals', 'books_journals.id', '=', 'books_lines.journal_id')
            ->whereIn('books_lines.account_code', Chart::CASH)
            ->when($from, fn ($q) => $q->where('books_journals.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('books_journals.entry_date', '<=', $to))
            ->selectRaw('books_journals.source, SUM(debit - credit) net')
            ->groupBy('books_journals.source')
            ->get();
        $sections = [];
        foreach ($rows as $row) {
            [$section, $label] = $labels[$row->source] ?? ['Operating', 'Other cash movements'];
            $sections[$section][$label] = round(($sections[$section][$label] ?? 0) + (float) $row->net, 2);
        }
        $opening = $from ? array_sum(array_intersect_key($this->balances(date('Y-m-d', strtotime($from.' -1 day'))), array_flip(Chart::CASH))) : 0.0;
        $closingBalances = $this->balances($to);
        $out = [];
        foreach (['Operating', 'Investing', 'Financing'] as $section) {
            $lines = [];
            foreach ($sections[$section] ?? [] as $label => $amount) {
                if (abs($amount) >= 0.005) {
                    $lines[] = ['label' => $label, 'amount' => $amount];
                }
            }
            $out[] = ['section' => $section, 'lines' => $lines, 'total' => round(array_sum(array_column($lines, 'amount')), 2)];
        }

        return [
            'sections' => $out,
            'opening' => round($opening, 2),
            'closing' => round(array_sum(array_intersect_key($closingBalances, array_flip(Chart::CASH))), 2),
            'by_account' => array_map(fn ($code) => ['code' => $code, 'name' => Chart::name($code), 'balance' => $closingBalances[$code] ?? 0], Chart::CASH),
        ];
    }

    public function ledgerFor(string $code, ?string $from = null, ?string $to = null): array
    {
        $opening = 0.0;
        if ($from) {
            $opening = $this->balances(date('Y-m-d', strtotime($from.' -1 day')))[$code] ?? 0.0;
        }
        $rows = DB::table('books_lines')
            ->join('books_journals', 'books_journals.id', '=', 'books_lines.journal_id')
            ->where('books_lines.account_code', $code)
            ->when($from, fn ($q) => $q->where('books_journals.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('books_journals.entry_date', '<=', $to))
            ->orderBy('books_journals.entry_date')
            ->orderBy('books_journals.created_at')
            ->orderBy('books_lines.id')
            ->get(['books_journals.id as journal_id', 'books_journals.entry_date', 'books_journals.memo', 'books_journals.source',
                'books_journals.reversed_by_id', 'books_journals.reverses_id', 'books_lines.debit', 'books_lines.credit']);
        $running = $opening;
        $out = [];
        foreach ($rows as $row) {
            $running = round($running + (float) $row->debit - (float) $row->credit, 2);
            $out[] = [
                'journal_id' => $row->journal_id,
                'date' => $row->entry_date,
                'memo' => $row->memo,
                'source' => $row->source,
                'debit' => (float) $row->debit,
                'credit' => (float) $row->credit,
                'balance' => $running,
                'reversed' => (bool) $row->reversed_by_id,
                'is_reversal' => (bool) $row->reverses_id,
            ];
        }
        $type = Chart::type($code);

        return [
            'code' => $code,
            'name' => Chart::name($code),
            'type' => $type,
            'normal_credit' => in_array($type, ['liability', 'equity', 'income'], true),
            'opening' => round($opening, 2),
            'rows' => $out,
            'closing' => $running,
        ];
    }

    public function journals(array $filters, int $page = 1, int $perPage = 50): array
    {
        $query = DB::table('books_journals')
            ->when($filters['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($filters['q'] ?? null, fn ($q, $s) => $q->where('memo', 'like', '%'.$s.'%'))
            ->when($filters['from'] ?? null, fn ($q, $s) => $q->where('entry_date', '>=', $s))
            ->when($filters['to'] ?? null, fn ($q, $s) => $q->where('entry_date', '<=', $s));
        $total = (clone $query)->count();
        $journals = $query->orderByDesc('entry_date')->orderByDesc('created_at')
            ->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $lines = DB::table('books_lines')->whereIn('journal_id', $journals->pluck('id'))->get()->groupBy('journal_id');

        return [
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'rows' => $journals->map(fn ($j) => [
                'id' => $j->id,
                'date' => $j->entry_date,
                'memo' => $j->memo,
                'source' => $j->source,
                'source_table' => $j->source_table,
                'reason' => $j->reason,
                'reversed' => (bool) $j->reversed_by_id,
                'is_reversal' => (bool) $j->reverses_id,
                'posted_at' => $j->created_at,
                'lines' => ($lines[$j->id] ?? collect())->map(fn ($l) => [
                    'account' => $l->account_code,
                    'name' => Chart::name($l->account_code),
                    'debit' => (float) $l->debit,
                    'credit' => (float) $l->credit,
                ])->values(),
            ])->values(),
        ];
    }
}
