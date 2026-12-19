<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Books\CarryOver;
use App\Services\Books\Chart;
use App\Services\Books\Ledger;
use App\Services\Books\Lots;
use App\Services\Books\PaybillDesk;
use App\Services\Books\PaybillImporter;
use App\Services\Books\Records;
use App\Services\SalesRevenueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * v4.7 director books. Every read first brings the journals in line with the
 * records (at most once a minute), so an expense, sale or statement line
 * keyed anywhere shows here without a separate step.
 */
class BooksController extends Controller
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly CarryOver $carryOver,
        private readonly PaybillDesk $desk,
        private readonly Lots $lots,
        private readonly Records $records,
    ) {
    }

    private function fresh(bool $force = false): void
    {
        $this->desk->applyKnownDecisions();
        $this->desk->autoMatch();
        $this->carryOver->syncIfStale($force);
    }

    private function fail(\Throwable $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage()], $e instanceof InvalidArgumentException ? 422 : 500);
    }

    public function today(): JsonResponse
    {
        $this->fresh();
        $b = $this->ledger->balances();
        $pl = $this->ledger->profitOrLoss();
        $paybill = $this->desk->summary();
        $debtBook = round((float) \App\Models\Debt::query()->whereNull('deleted_at')->where('balance', '>', 0)->sum('balance'), 2);
        $tb = $this->ledger->trialBalance();
        $lots = $this->lots->report();
        $produced = array_sum($lots['produced']);
        $sold = array_sum($lots['sold']);
        $daily = $this->desk->daily(date('Y-m-d', strtotime('-13 days')));
        $cash = round((float) ($b['1010'] ?? 0), 2);
        $salesValue = round((float) $pl['revenue'], 2);
        $paybillIn = round((float) ($paybill['customers_in'] ?? 0), 2);
        $moneyGap = round($salesValue - $paybillIn - $debtBook - $cash, 2);
        $bankGap = $paybill['statement_balance'] === null ? null : round((float) $paybill['statement_balance'] - (float) ($b['1001'] ?? 0), 2);

        $checks = [
            [
                'name' => 'Books balance',
                'ok' => abs($tb['debit'] - $tb['credit']) < 0.01,
                'detail' => 'Debits KES '.number_format($tb['debit']).' and credits KES '.number_format($tb['credit']),
            ],
            [
                'name' => 'Paybill in the books equals the statement',
                'ok' => $paybill['statement_balance'] !== null && abs(($b['1001'] ?? 0) - $paybill['statement_balance']) < 0.01 && ! $paybill['breaks'],
                'detail' => $paybill['statement_balance'] === null
                    ? 'No statement imported yet'
                    : 'Books KES '.number_format($b['1001'] ?? 0).', statement KES '.number_format($paybill['statement_balance']).' on '.substr((string) $paybill['statement_to'], 0, 10)
                        .($paybill['breaks'] ? '; '.count($paybill['breaks']).' balance breaks' : ''),
            ],
            [
                'name' => 'Customers owe: books against the debt list',
                'ok' => abs(($b['1100'] ?? 0) - $debtBook) < 1,
                'detail' => 'Books KES '.number_format($b['1100'] ?? 0).', debt list KES '.number_format($debtBook)
                    .'. The gap is sales not paid to the Paybill or not keyed, or payments not linked to a sale.',
            ],
            [
                'name' => 'Bales: produced, sold and in the store',
                'ok' => null,
                'detail' => number_format($produced).' produced, '.number_format($sold).' sold, so '.number_format($produced - $sold).' should be in the store or on the vehicle. Confirm with a count.',
            ],
        ];

        return response()->json([
            'as_of' => now('Africa/Nairobi')->toDateTimeString(),
            'position' => [
                'paybill' => $b['1001'] ?? 0,
                'im_bank' => $b['1000'] ?? 0,
                'cash' => $b['1010'] ?? 0,
                'receivables' => $b['1100'] ?? 0,
                'debt_book' => $debtBook,
                'materials' => $b['1200'] ?? 0,
                'finished_bales' => $b['1210'] ?? 0,
                'equipment' => ($b['1510'] ?? 0) + ($b['1520'] ?? 0),
                'director_loan' => -($b['2300'] ?? 0),
                'shareholder_loans' => -($b['2310'] ?? 0),
                'wages_owed' => -($b['2100'] ?? 0),
                'suppliers_owed' => -($b['2000'] ?? 0),
                'result' => $pl['net'],
                'revenue' => $pl['revenue'],
                'gross' => $pl['gross'],
            ],
            'checks' => $checks,
            'todo' => [
                'payments_to_link' => $paybill['open_payments'],
                'payments_to_link_amount' => $paybill['open_payments_amount'],
                'withdrawals_to_explain' => $paybill['unexplained_withdrawals'],
                'statement_to' => $paybill['statement_to'],
                'lots_needing_counts' => array_values(array_filter(array_map(fn ($l) => $l['needs'] ? ['lot_no' => $l['lot_no'], 'needs' => $l['needs']] : null, $lots['lots']))),
                'days_not_keyed' => $this->records->gaps(14),
            ],
            'daily' => $daily,
            'lots' => array_map(fn ($l) => ['lot_no' => $l['lot_no'], 'received_on' => $l['received_on'], 'totals' => $l['totals']], $lots['lots']),
            'last_sync' => Cache::get('books_v47_last_sync'),
            'three' => [
                'produced' => $produced,
                'sold' => $sold,
                'in_store' => $produced - $sold,
                'counted' => false,
                'sales' => $salesValue,
                'paybill_in' => $paybillIn,
                'debts' => $debtBook,
                'cash' => $cash,
                'money_gap' => $moneyGap,
                'statement' => $paybill['statement_balance'],
                'books_paybill' => round((float) ($b['1001'] ?? 0), 2),
                'bank_gap' => $bankGap,
                'unmatched' => $paybill['open_payments_amount'],
                'unmatched_count' => $paybill['open_payments'],
            ],
        ]);
    }

    public function statements(Request $request): JsonResponse
    {
        $this->fresh();
        $from = $request->query('from') ?: null;
        $to = $request->query('to') ?: null;

        return response()->json([
            'profit_or_loss' => $this->ledger->profitOrLoss($from, $to),
            'financial_position' => $this->ledger->financialPosition($to),
            'cash_flow' => $this->ledger->cashFlow($from, $to),
            'trial_balance' => $this->ledger->trialBalance($to),
        ]);
    }

    public function accounts(): JsonResponse
    {
        $b = $this->ledger->balances();

        return response()->json([
            'accounts' => array_map(fn ($a) => $a + ['balance' => $b[$a['code']] ?? 0], Chart::ACCOUNTS),
            'spendable' => Chart::spendable(),
        ]);
    }

    public function ledger(Request $request, string $code): JsonResponse
    {
        if (! Chart::exists($code)) {
            return response()->json(['message' => 'Unknown account'], 404);
        }
        $this->fresh();

        return response()->json($this->ledger->ledgerFor($code, $request->query('from') ?: null, $request->query('to') ?: null));
    }

    public function journals(Request $request): JsonResponse
    {
        $this->fresh();

        return response()->json($this->ledger->journals(
            $request->only(['source', 'q', 'from', 'to']),
            max(1, (int) $request->query('page', 1)),
            min(200, max(10, (int) $request->query('per_page', 50))),
        ));
    }

    public function reverse(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:300']);
        try {
            $journal = DB::table('books_journals')->where('id', $id)->first();
            if ($journal && $journal->source_table && $journal->source_table !== 'reversal') {
                throw new InvalidArgumentException('This entry comes from a record ('.$journal->source_table.'). Correct or remove the record and the books follow on their own.');
            }
            $reversal = $this->ledger->reverse($id, $data['reason'], $request->user()?->id);
            AuditLogger::log('books.reverse', 'books_journals', $id, [], ['reversal' => $reversal, 'reason' => $data['reason']]);

            return response()->json(['reversal_id' => $reversal]);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    /** Adds an expense to petty cash, so the old pages and the books stay one record. */
    public function addExpense(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => 'required|date',
            'description' => 'required|string|min:2|max:300',
            'amount' => 'required|numeric|min:1',
            'mpesa_reference' => 'nullable|string|max:50',
            'account' => 'nullable|string|max:8',
            'paid_from' => 'nullable|in:director,paybill,im_bank,cash,supplier',
        ]);
        $account = $data['account'] ?: Chart::classify($data['description']);
        if (! Chart::exists($account)) {
            return response()->json(['message' => 'Unknown account'], 422);
        }
        $paidFrom = $data['paid_from'] ?? 'director';
        try {
            if ($paidFrom === 'director') {
                $legacyCode = match ($account) {
                    '5310' => '5460',
                    '1200', '5100' => '1200',
                    '5130' => '5000',
                    default => DB::table('chart_of_accounts')->where('code', $account)->exists() ? $account : '1010',
                };
                $accountId = DB::table('chart_of_accounts')->where('code', $legacyCode)->value('id')
                    ?? DB::table('chart_of_accounts')->where('code', '1010')->value('id');
                $id = (string) Str::uuid();
                DB::table('petty_cash_entries')->insert([
                    'id' => $id,
                    'entry_date' => $data['date'],
                    'mpesa_reference' => $data['mpesa_reference'] ?? null,
                    'account_id' => $accountId,
                    'description' => $data['description'],
                    'requestor_name' => $request->user()?->name,
                    'amount_in' => 0,
                    'amount_out' => $data['amount'],
                    'created_by' => $request->user()?->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                Cache::forget('books_v47_synced_at');
                $this->fresh(true);
                AuditLogger::log('books.expense', 'petty_cash_entries', $id, [], $data + ['account' => $account]);

                return response()->json(['petty_cash_id' => $id, 'account' => $account, 'account_name' => Chart::name($account)], 201);
            }
            $credit = ['paybill' => '1001', 'im_bank' => '1000', 'cash' => '1010', 'supplier' => '2000'][$paidFrom];
            $journal = $this->ledger->post($data['date'], $data['description'], 'expense', [
                ['account' => $account, 'debit' => $data['amount']],
                ['account' => $credit, 'credit' => $data['amount']],
            ], ['posted_by' => $request->user()?->id]);
            AuditLogger::log('books.expense', 'books_journals', $journal, [], $data + ['account' => $account]);

            return response()->json(['journal_id' => $journal, 'account' => $account, 'account_name' => Chart::name($account)], 201);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function classify(Request $request): JsonResponse
    {
        $code = Chart::classify((string) $request->query('text', ''));

        return response()->json(['account' => $code, 'name' => Chart::name($code)]);
    }

    /** A manual journal for corrections an accountant needs (count differences, reclassifications). */
    public function manualJournal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date' => 'required|date',
            'memo' => 'required|string|min:3|max:300',
            'lines' => 'required|array|min:2',
            'lines.*.account' => 'required|string',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
        ]);
        try {
            $id = $this->ledger->post($data['date'], $data['memo'], 'manual', $data['lines'], ['posted_by' => $request->user()?->id]);
            AuditLogger::log('books.manual', 'books_journals', $id, [], $data);

            return response()->json(['journal_id' => $id], 201);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function paybill(Request $request): JsonResponse
    {
        $this->fresh();

        return response()->json([
            'summary' => $this->desk->summary(),
            'lines' => $this->desk->lines($request->only(['kind', 'state', 'from', 'to', 'q'])),
        ]);
    }

    public function paybillDaily(Request $request): JsonResponse
    {
        return response()->json(['days' => $this->desk->daily($request->query('from') ?: null, $request->query('to') ?: null)]);
    }

    public function paybillImport(Request $request, PaybillImporter $importer): JsonResponse
    {
        $request->validate(['file' => 'required|file|max:10240']);
        try {
            $result = $importer->import($request->file('file'), $request->user()?->id);
            $this->desk->applyKnownDecisions();
            $result['auto_matched'] = $this->desk->autoMatch();
            Cache::forget('books_v47_synced_at');
            $result['books'] = $this->carryOver->syncIfStale(true);
            AuditLogger::log('books.paybill_import', 'paybill_imports', $result['import_id'], [], array_diff_key($result, ['balance_breaks' => 1]));

            return response()->json($result, 201);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function paybillCandidates(string $id): JsonResponse
    {
        try {
            return response()->json($this->desk->candidates($id));
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function paybillAssign(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'type' => 'nullable|string|max:30',
            'matched_id' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:300',
            'kind' => 'nullable|in:customer,loan',
        ]);
        try {
            if (! empty($data['kind'])) {
                $this->desk->reclassify($id, $data['kind']);
            } else {
                $this->desk->assign($id, $data['type'] ?? null, $data['matched_id'] ?? null, $data['note'] ?? null, $request->user()?->id);
            }
            Cache::forget('books_v47_synced_at');
            AuditLogger::log('books.paybill_link', 'paybill_lines', $id, [], $data);

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function paybillSplits(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'splits' => 'present|array',
            'splits.*.use' => 'required|string',
            'splits.*.amount' => 'required|numeric|min:0',
            'splits.*.account' => 'nullable|string|max:8',
            'splits.*.note' => 'nullable|string|max:300',
        ]);
        try {
            $this->desk->saveSplits($id, $data['splits'], $request->user()?->id);
            Cache::forget('books_v47_synced_at');
            AuditLogger::log('books.withdrawal_split', 'paybill_lines', $id, [], $data);

            return response()->json(['ok' => true]);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function lots(): JsonResponse
    {
        return response()->json($this->lots->report() + ['standard_costs' => CarryOver::settings()['standard_costs']]);
    }

    public function lotCreate(Request $request): JsonResponse
    {
        $data = $request->validate(['received_on' => 'required|date', 'supplier' => 'nullable|string|max:150', 'note' => 'nullable|string|max:500']);
        $id = $this->lots->createLot($data);
        AuditLogger::log('books.lot_create', 'stock_lots', $id, [], $data);

        return response()->json(['id' => $id], 201);
    }

    public function lotItem(Request $request, string $lotId, ?string $itemId = null): JsonResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:bottle,cap,label,baling,seal,transport,other',
            'size' => 'nullable|in:0.5,1,1.5,5,10,20',
            'description' => 'required|string|max:200',
            'qty' => 'nullable|numeric|min:0',
            'amount' => 'nullable|numeric|min:0',
            'units_per_bale' => 'nullable|numeric|min:1',
        ]);
        $this->lots->saveItem($lotId, $data, $itemId);
        AuditLogger::log('books.lot_item', 'stock_lot_items', $itemId ?? $lotId, [], $data);

        return response()->json(['ok' => true]);
    }

    public function records(): JsonResponse
    {
        return response()->json(['records' => $this->records->map(), 'gaps' => $this->records->gaps(30)]);
    }

    public function recordRows(string $table): JsonResponse
    {
        try {
            return response()->json($this->records->rows($table));
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }

    public function settings(): JsonResponse
    {
        return response()->json(CarryOver::settings() + ['computed_costs' => $this->lots->costPerBale()]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'standard_costs' => 'nullable|array',
            'standard_costs.*' => 'numeric|min:0',
            'cash_sales_to' => 'nullable|in:2300,1010,',
        ]);
        $current = Setting::allAsMap()['books_v47'] ?? [];
        $next = array_replace(is_array($current) ? $current : [], $data);
        Setting::putMany(['books_v47' => $next]);
        Cache::forget('books_v47_synced_at');
        AuditLogger::log('books.settings', 'settings', 'books_v47', ['before' => $current, 'after' => $next]);

        return response()->json(CarryOver::settings());
    }

    public function sync(): JsonResponse
    {
        try {
            $this->desk->applyKnownDecisions();
            $matched = $this->desk->autoMatch();

            return response()->json(($this->carryOver->syncIfStale(true) ?? []) + ['auto_matched' => $matched]);
        } catch (\Throwable $e) {
            return $this->fail($e);
        }
    }
}
