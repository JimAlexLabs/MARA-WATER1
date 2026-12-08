<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\DirectorLedgerEntry;
use App\Models\FuelLog;
use App\Models\PettyCashEntry;
use App\Models\SupplyOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Director financial position. The utility-account statement is the
 * AfriGig pull through 06/12/2026 (balance KES 31,510). Sales, debts,
 * tokens, fuel, petty cash, salaries, top-seal purchases and supply orders
 * are read live so Planning → Accounts moves whenever those books move.
 *
 * Admin money rule: recorded ops spend beyond paybill withdrawals is admin
 * money owed; if withdrawals exceed recorded spend, that surplus slashes
 * admin debt.
 */
class AccountsPositionService
{
    public function __construct(
        private readonly OperationsModelService $model,
        private readonly SalesRevenueService $salesRevenue,
    ) {
    }

    public function build(): array
    {
        $rows = UtilityAccountStatement::rows();
        $paidIn = round(array_sum(array_column($rows, 'paid_in')), 2);
        $withdrawn = round(array_sum(array_column($rows, 'withdrawn')), 2);
        $balance = round((float) ($rows[0]['balance'] ?? 0), 2);

        $financeLines = [];
        $collections = 0.0;
        $deductions = [];
        foreach ($rows as $row) {
            $kind = $this->kind($row);
            $row['kind'] = $kind;
            if ($kind === 'finance') {
                $financeLines[] = $row;
            } elseif ($kind === 'deduction') {
                $deductions[] = $row;
            } else {
                $collections += (float) $row['paid_in'];
            }
        }
        $financeTotal = round(array_sum(array_column($financeLines, 'paid_in')), 2);
        $collections = round($collections, 2);

        $bills = $this->bills();
        $purchases = $this->purchases($bills['purchase_cash']);
        $purchasesPaid = round(array_sum(array_column($purchases['lines'], 'paid')), 2);
        $purchasesOwed = round(array_sum(array_column($purchases['lines'], 'still_owed')), 2);

        $afterBills = round($withdrawn - $bills['total'], 2);
        $paidOutside = round(max(0, $purchasesPaid - max(0, $afterBills)), 2);
        $unrecordedSweep = round(max(0, $afterBills - $purchasesPaid), 2);

        $cashSales = $this->cashSales();
        $cashLeft = round($cashSales['total'] - $paidOutside, 2);
        $shouldHold = round($balance + $cashLeft, 2);

        $debts = Debt::query()
            ->with('customer:id,name')
            ->whereNull('deleted_at')
            ->where('balance', '>', 0)
            ->orderByDesc('balance')
            ->get()
            ->map(fn (Debt $debt) => [
                'customer' => $debt->customer->name ?? 'Customer',
                'balance' => round((float) $debt->balance, 2),
                'due' => optional($debt->expected_repayment_date)->toDateString(),
            ])
            ->values()
            ->all();
        $debtTotal = round(array_sum(array_column($debts, 'balance')), 2);

        $assumptions = $this->model->effective();
        $loan = round((float) ($assumptions['loan']['principal'] ?? 0), 2);
        $pending = round((float) ($assumptions['capital']['derrick_pending'] ?? 0), 2);
        $borrowing = $this->borrowing($financeLines, $bills, $purchases['lines'], $collections, $balance);
        $notes = $this->notes();
        $sales = $this->salesSplit($collections, $balance, $debtTotal);
        $ops = $this->operations($borrowing, $bills, $notes, $sales);

        $movements = [];
        foreach ($rows as $row) {
            $movements[] = [
                'date' => $row['date'],
                'time' => $row['time'],
                'receipt' => $row['receipt'],
                'party' => $row['party'],
                'account' => $row['account'],
                'paid_in' => round((float) $row['paid_in'], 2),
                'withdrawn' => round((float) $row['withdrawn'], 2),
                'balance' => round((float) $row['balance'], 2),
                'kind' => $this->kind($row),
            ];
        }

        return [
            'as_of' => UtilityAccountStatement::AS_OF,
            'account' => [
                'holder' => UtilityAccountStatement::HOLDER,
                'short_code' => UtilityAccountStatement::SHORT_CODE,
                'balance' => $balance,
                'paid_in' => $paidIn,
                'withdrawn' => $withdrawn,
            ],
            'money_in' => [
                'collections' => $collections,
                'finance_on_statement' => $financeTotal,
                'finance_lines' => array_map(fn ($row) => [
                    'date' => $row['date'],
                    'party' => $row['party'],
                    'account' => $row['account'],
                    'amount' => round((float) $row['paid_in'], 2),
                ], $financeLines),
            ],
            'deductions' => [
                'total' => $withdrawn,
                'lines' => array_map(fn ($row) => [
                    'date' => $row['date'],
                    'amount' => round((float) $row['withdrawn'], 2),
                    'balance_after' => round((float) $row['balance'], 2),
                ], $deductions),
            ],
            'bills' => [
                'tokens' => $bills['tokens'],
                'fuel' => $bills['fuel'],
                'salaries' => $bills['salaries'],
                'top_seals' => $bills['top_seals'],
                'petty' => $bills['petty'],
                'supply_orders' => $bills['supply_orders'],
                'total' => $bills['total'],
                'lines' => $bills['lines'],
                'duplicates_left_out' => $bills['duplicates'],
                'live_as_of' => now('Africa/Nairobi')->toDateTimeString(),
            ],
            'after_bills' => $afterBills,
            'purchases' => $purchases['lines'],
            'purchases_paid' => $purchasesPaid,
            'purchases_still_owed' => $purchasesOwed,
            'paid_outside_account' => $paidOutside,
            'unrecorded_sweep' => $unrecordedSweep,
            'cash_sales' => $cashSales,
            'should_be_holding' => $shouldHold,
            'debts' => $debts,
            'debts_total' => $debtTotal,
            'borrowing' => $borrowing,
            'sales' => $sales,
            'ops' => $ops,
            'ledger' => $this->ledger($borrowing, $bills, $ops, $cashSales, $debtTotal, $notes, $collections, $balance, $sales),
            'finance_to_repay' => [
                'on_statement' => $financeTotal,
                'outside_loan' => $loan,
                'outside_loan_due' => (string) ($assumptions['loan']['due'] ?? ''),
                'outside_loan_rate' => (float) ($assumptions['loan']['rate'] ?? 0),
                'outside_deficit' => $borrowing['outside_deficit'],
                'admin_owed' => $ops['admin_owed'],
                'total_to_repay' => round($financeTotal + (float) $ops['to_pay_out'], 2),
                'promised_not_taken' => $pending,
            ],
            'movements' => $movements,
        ];
    }

    /**
     * Derrick's 250,000 and 65,000 paid bottles, caps and transport.
     * The balance of that, plus Diana's 40,000 and Derrick's further 50,000,
     * paid labels, label transport and the company phones.
     * Every later deduction funded operations and the other purchases.
     * The outside deficit is the part of that later spend the customer
     * paybills did not cover.
     *
     * @param  list<array<string,mixed>>  $financeLines
     * @param  array<string,mixed>  $bills
     * @param  list<array<string,mixed>>  $purchaseLines
     * @return array<string,mixed>
     */
    private function borrowing(array $financeLines, array $bills, array $purchaseLines, float $collections, float $balance): array
    {
        $derrickFirst = 0.0;
        $derrickTopUp = 0.0;
        $diana = 0.0;
        foreach ($financeLines as $line) {
            $amount = (float) $line['paid_in'];
            $party = strtolower((string) $line['party']);
            if (str_contains($party, 'langat')) {
                if ($amount >= 60000) {
                    $derrickFirst += $amount;
                } else {
                    $derrickTopUp += $amount;
                }
                continue;
            }
            $diana += $amount;
        }

        $paid = function (callable $match) use ($purchaseLines): float {
            $sum = 0.0;
            foreach ($purchaseLines as $line) {
                if ($match(strtolower((string) $line['label']))) {
                    $sum += (float) $line['paid'];
                }
            }

            return round($sum, 2);
        };
        $bottles = $paid(fn ($label) => str_contains($label, 'bottle') && ! str_contains($label, 'transport'));
        $transport = $paid(fn ($label) => str_contains($label, 'transport'));
        $labels = $paid(fn ($label) => str_contains($label, 'label'));
        $restartFuel = $paid(fn ($label) => str_contains($label, 'fuel'));
        // Top-seal / top-cap cash already sits in bills()->top_seals (petty). Do not
        // count the same money again when a matching supply-order purchase line exists.
        $sealPurchases = $paid(fn ($label) => str_contains($label, 'seal') || str_contains($label, 'top cap') || str_contains($label, 'topcap'));
        $startupPurchases = round($bottles + $transport + $labels, 2);
        $otherPurchases = round(array_sum(array_column($purchaseLines, 'paid')) - $startupPurchases - $restartFuel - $sealPurchases, 2);

        $phones = 0.0;
        foreach ($bills['lines'] as $line) {
            $description = strtolower((string) ($line['description'] ?? ''));
            if (str_contains($description, 'phone') && ! str_contains($description, 'internet') && ! str_contains($description, 'minute')) {
                $phones += (float) $line['amount'];
            }
        }
        $phones = round($phones, 2);

        $pot1 = round($derrickFirst, 2);
        $pot1Balance = round($pot1 - $bottles - $transport, 2);
        $pot2 = round($pot1Balance + $diana + $derrickTopUp, 2);
        $labelTransport = round($pot2 - $labels - $phones, 2);

        $laterOperations = round((float) $bills['total'] - $phones, 2);
        $laterSpend = round($laterOperations + $otherPurchases, 2);
        $customerUsed = round(max(0, $collections - min($balance, $collections)), 2);
        $outside = round($laterSpend - $customerUsed + max(0, -$labelTransport), 2);

        return [
            'in_account' => round($pot1 + $diana + $derrickTopUp, 2),
            'pot1_in' => $pot1,
            'bottles' => $bottles,
            'transport' => $transport,
            'pot1_balance' => $pot1Balance,
            'diana' => round($diana, 2),
            'derrick_topup' => round($derrickTopUp, 2),
            'pot2_in' => $pot2,
            'labels' => $labels,
            'phones' => $phones,
            'capital_extra' => max(0, $labelTransport),
            'label_transport' => max(0, $labelTransport),
            'later_operations' => $laterOperations,
            'other_purchases' => $otherPurchases,
            'later_spend' => $laterSpend,
            'customer_money_used' => $customerUsed,
            'outside_deficit' => max(0, $outside),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function notes(): array
    {
        if (! Schema::hasTable('director_ledger_entries')) {
            return [];
        }

        return DirectorLedgerEntry::query()
            ->whereNull('deleted_at')
            ->orderBy('entry_date')
            ->orderBy('created_at')
            ->get()
            ->map(fn (DirectorLedgerEntry $row) => [
                'id' => $row->id,
                'date' => optional($row->entry_date)->toDateString(),
                'kind' => $row->kind,
                'title' => $row->title,
                'explanation' => $row->explanation,
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();
    }

    /**
     * @param  array<string,mixed>  $borrowing
     * @param  array<string,mixed>  $bills
     * @param  list<array<string,mixed>>  $notes
     * @return array<string,mixed>
     */
    /**
     * Bottled bales × floor price, split against the utility account.
     * Dashboard revenue is total sales minus open debts.
     *
     * @return array<string,mixed>
     */
    private function salesSplit(float $collections, float $balance, float $debtTotal): array
    {
        $volume = $this->salesRevenue->collectedVolumeRevenue($debtTotal);
        $stillInAccount = round(min($balance, $collections), 2);
        $used = round(max(0, $collections - $stillInAccount), 2);
        $notThroughPaybill = round(max(0, $volume['total_sales'] - $collections), 2);
        $cashOutside = round(max(0, $notThroughPaybill - $debtTotal), 2);

        return [
            'total_sales' => $volume['total_sales'],
            'bales' => $volume['bales'],
            'lines' => $volume['lines'],
            'hit_paybill' => $collections,
            'still_in_account' => $stillInAccount,
            'paybills_used' => $used,
            'did_not_hit_paybill' => $notThroughPaybill,
            'debts' => $debtTotal,
            'cash_outside_account' => $cashOutside,
            'revenue' => $volume['revenue'],
            'note' => 'Bottled / PET bales at size floors (360 / 360 / 370 / 400 for 5L, 4 pcs/bale); hard minimum KES 350. REFILL jerricans left out. Total sales is the figure every dashboard shows.',
        ];
    }

    private function operations(array $borrowing, array $bills, array $notes, array $sales): array
    {
        $added = 0.0;
        $withdrawals = 0.0;
        $loans = 0.0;
        $payables = 0.0;
        foreach ($notes as $note) {
            $amount = (float) $note['amount'];
            if ($note['kind'] === 'expense') {
                $added += $amount;
            } elseif ($note['kind'] === 'withdrawal') {
                $withdrawals += $amount;
            } elseif ($note['kind'] === 'outside_loan') {
                $loans += $amount;
            } elseif ($note['kind'] === 'payable') {
                $payables += $amount;
            }
        }

        $book = round((float) $borrowing['later_operations'] + (float) $borrowing['other_purchases'], 2);
        $expenses = round($book + $added, 2);
        $withdrawnGross = round((float) $borrowing['capital_extra'] + (float) $borrowing['customer_money_used'] + $withdrawals, 2);
        // I&M COGS float still parked is not ops spend yet — only the used slice hits expenses.
        $imParked = (float) UtilityAccountStatement::IM_COGS_PARKED;
        $imUsed = (float) UtilityAccountStatement::IM_COGS_USED;
        $imTransfer = (float) UtilityAccountStatement::IM_COGS_TRANSFER;
        $withdrawn = round(max(0, $withdrawnGross - $imParked), 2);
        $cashOutside = (float) $sales['cash_outside_account'];
        // Withdrawals vs recorded spend:
        //  - spend above withdrawals → admin money (owed), after cash-outside / loans
        //  - withdrawals above spend → slash admin debt (surplus settlement cover)
        $gap = round($expenses - $withdrawn, 2); // +admin funded, −over-withdrawn
        $shortfall = round(max(0, $gap), 2);
        $surplusWithdrawn = round(max(0, -$gap), 2);
        $adminOwedBeforeSlash = round(max(0, $shortfall - $cashOutside - $loans), 2);
        $adminDebtSlashed = round(min($surplusWithdrawn, $adminOwedBeforeSlash + $payables), 2);
        // If there was no prior admin owed in the formula, surplus still reports as slash capacity (0 owed).
        $adminOwed = round(max(0, $adminOwedBeforeSlash - $surplusWithdrawn), 2);

        return [
            'capital_extra' => (float) $borrowing['capital_extra'],
            'customer_paybills_used' => (float) $borrowing['customer_money_used'],
            'noted_withdrawals' => round($withdrawals, 2),
            'withdrawn_for_operations' => $withdrawn,
            'withdrawn_gross_before_im_park' => $withdrawnGross,
            'book_expenses' => $book,
            'added_expenses' => round($added, 2),
            'expenses' => $expenses,
            'difference' => round($withdrawn - $expenses, 2),
            'shortfall' => $shortfall,
            'surplus_withdrawn' => $surplusWithdrawn,
            'admin_debt_slashed' => $adminDebtSlashed,
            'cash_outside_used_against_shortfall' => round(min($cashOutside, $shortfall), 2),
            'admin_owed' => $adminOwed,
            'outside_borrowed' => round($loans, 2),
            'still_to_pay' => round($payables, 2),
            'to_pay_out' => round($loans + $payables + $adminOwed, 2),
            'in_account' => (float) UtilityAccountStatement::CLOSING_BALANCE,
            'settlements_after_clear' => (float) UtilityAccountStatement::SETTLEMENTS_AFTER_CLEAR,
            'capital_sweep_10_oct' => (float) UtilityAccountStatement::CAPITAL_SWEEP_10_OCT,
            'im_cogs' => [
                'transferred_to_im' => $imTransfer,
                'used_from_im' => $imUsed,
                'still_parked_at_im' => $imParked,
                'note' => 'Paybill settlements of KES 51,000 (1 Dec) + KES 45,000 (3 Dec) went to I&M for COGS. About KES 19,550 of that float is already spent (NTSA, fuel, charges, inspection); the rest stays at I&M.',
            ],
        ];
    }

    /**
     * @param  array<string,mixed>  $borrowing
     * @param  array<string,mixed>  $bills
     * @param  array<string,mixed>  $ops
     * @param  array<string,mixed>  $cashSales
     * @param  list<array<string,mixed>>  $notes
     * @return list<array<string,mixed>>
     */
    private function ledger(array $borrowing, array $bills, array $ops, array $cashSales, float $debtTotal, array $notes, float $collections, float $balance, array $sales): array
    {
        $rows = [];
        $add = function (string $date, string $section, string $title, float $amount, string $why, string $source, ?string $id = null) use (&$rows) {
            $rows[] = [
                'id' => $id,
                'date' => $date,
                'section' => $section,
                'title' => $title,
                'amount' => round($amount, 2),
                'explanation' => $why,
                'source' => $source,
            ];
        };

        $add('2026-10-10', 'Capital', 'Derrick, first money in', (float) $borrowing['pot1_in'], 'Paid the bottles and caps and the transport from Nairobi to Rongo. This stays owed to Derrick. It is not an operating expense.', 'Statement');
        $add('2026-10-10', 'Capital', 'Bottles and caps, Intripet', (float) $borrowing['bottles'], 'Paid from Derrick’s first money.', 'Purchase account');
        $add('2026-10-10', 'Capital', 'Transport, Nairobi to Rongo', (float) $borrowing['transport'], 'Paid from Derrick’s first money.', 'Purchase account');
        $add('2026-10-10', 'Capital', 'Balance carried into the next pot', (float) $borrowing['pot1_balance'], 'What was left after bottles, caps and transport.', 'Computed');
        $add('2026-10-19', 'Capital', 'Diana', (float) $borrowing['diana'], 'Added to the balance, with Derrick’s further 50,000, for labels and the company phone.', 'Statement');
        $add('2026-10-19', 'Capital', 'Derrick, further money in', (float) $borrowing['derrick_topup'], 'Added to Diana’s money and the balance carried forward.', 'Statement');
        $add('2026-10-22', 'Capital', 'Labels, NEOPACK', (float) $borrowing['labels'], 'Paid from that second pot.', 'Purchase account');
        $add('2026-11-04', 'Capital', 'Company phone', (float) $borrowing['phones'], 'The handset was paid from the second pot, so it is left out of operating petty cash.', 'Petty cash');
        $add('2026-10-19', 'Account', 'Extra from the capital pot, used for operations', (float) $borrowing['capital_extra'], 'Left over after labels and the phone. It was still in the account and is added to the operational withdrawal.', 'Computed');

        foreach ($sales['lines'] as $line) {
            $add('', 'Sales', $line['name'].' — '.$line['bales'].' bales × '.$line['price'], (float) $line['amount'], 'Bottled sales only, at the floor price. Refills and Premium Custom are not in this line.', 'Bales × price');
        }
        $add('', 'Sales', 'Total sales, bales × price', (float) $sales['total_sales'], 'Bottled / PET 0.5L–20L. This is the sales figure used on the accounts.', 'Computed');
        $add('', 'Sales', 'Dashboard revenue, after debts', (float) $sales['revenue'], 'Total sales minus open debt sales. This is the revenue figure that should match the dashboards.', 'Computed');
        $add('', 'Sales', 'Hit the paybill', (float) $sales['hit_paybill'], 'Customer money paid into the utility account. Derrick and Diana capital is not in this figure.', 'Statement');
        $add('', 'Sales', 'Did not hit the paybill', (float) $sales['did_not_hit_paybill'], 'Total sales minus what hit the paybill.', 'Computed');
        $add('', 'Sales', 'Of which, still debt', (float) $sales['debts'], 'Debt sales still to collect. Not cash.', 'Debt book');
        $add('', 'Sales', 'Of which, cash outside the account', (float) $sales['cash_outside_account'], 'Sales that did not hit the paybill, after debts. This is the cash that never passed through the account.', 'Computed');
        $add('', 'Account', 'Still in the utility account', $balance, 'Closing balance on the statement (KES 11,750 after Kenhariet on 29 Nov).', 'Statement');
        $add('', 'Account', 'Customer paybills already used', (float) $ops['customer_paybills_used'], 'Paybills received, minus what is still in the account.', 'Computed');
        $add('', 'Account', 'Organization settlements after 10 Oct clear', (float) $ops['settlements_after_clear'], 'Utility→Organization settlements after the 10 Oct clear, through the latest statement pull.', 'Statement');
        if (! empty($ops['im_cogs'])) {
            $im = $ops['im_cogs'];
            $add('2026-12-01', 'I&M COGS', 'Transferred to I&M for COGS', (float) $im['transferred_to_im'], 'KES 51,000 (1 Dec) + KES 45,000 (3 Dec) from paybill settlements. Parked at I&M for cost of goods.', 'Statement');
            $add('', 'I&M COGS', 'Already used from I&M float', (float) $im['used_from_im'], 'NTSA 4,050 + fuel 7,000 (4 Dec) + charges 500 + inspection 3,000 + fuel 5,000 (5 Dec) ≈ 19,550 of the ~95k.', 'Books');
            $add('', 'I&M COGS', 'Still parked at I&M', (float) $im['still_parked_at_im'], 'Not yet spent — excluded from withdrawn-for-operations until used.', 'Computed');
        }
        $add('', 'Summary', 'Withdrawn from the account for operations', (float) $ops['withdrawn_for_operations'], 'The extra from the capital pot, plus the customer paybills already used, plus any withdrawal an admin has noted.', 'Computed');
        $add('', 'Summary', 'Operating expenses', (float) $ops['expenses'], 'Live fuel log, tokens, salaries, top seals, remaining petty (phone left out), Shadey, wiring, supply-order ops purchases, and any expense an admin has added. Refreshes whenever those books change.', 'Computed');
        $add('', 'Summary', 'Salaries (live)', (float) $bills['salaries'], 'Base-salary petty lines (CoA 5000) plus finalized payroll nets. Advances noted as payables stay under Still to pay.', 'Petty cash / Payroll');
        $add('', 'Summary', 'Top seals / top caps (live)', (float) $bills['top_seals'], 'Top-cap and seal purchases from the cash book. Matching supply orders are listed under purchases without double-counting cash.', 'Petty cash / Supply');
        $add('', 'Summary', 'Ops shortfall', (float) $ops['shortfall'], 'Recorded expenses above paybill withdrawals. That gap is admin money unless covered by cash outside the account or outside loans.', 'Computed');
        $add('', 'Summary', 'Surplus withdrawn vs recorded spend', (float) $ops['surplus_withdrawn'], 'Withdrawals above recorded expenses. Slashes admin debt.', 'Computed');
        $add('', 'Summary', 'Admin debt slashed by surplus withdrawals', (float) $ops['admin_debt_slashed'], 'How much admin owed was cut because settlements covered more than the books recorded.', 'Computed');
        $add('', 'Summary', 'Cash outside used against that shortfall', (float) $ops['cash_outside_used_against_shortfall'], 'Cash sales that never hit the account, applied against the shortfall.', 'Computed');
        $add('', 'Summary', 'Admin / director owed for surplus expenses', (float) $ops['admin_owed'], 'Expenses outside withdrawals (after cash-outside and loans), net of any slash from surplus settlements. Separate from Diana/Derrick capital and customer debts.', 'Computed');
        $add('', 'Summary', 'To pay out, excluding Diana, Derrick and customer debts', (float) $ops['to_pay_out'], 'Admin owed, plus outside loans noted by admin, plus amounts still to pay such as the rest of a salary.', 'Computed');

        foreach (FuelLog::query()->whereNull('deleted_at')->orderBy('date')->get() as $fuel) {
            $add((string) optional($fuel->date)->toDateString(), 'Expense', 'Fuel', (float) $fuel->cost, 'Diesel from the fuel log. '.round((float) $fuel->liters, 2).' litres. Petty-cash fuel lines are not added again, and the old restart-fuel figure is not added on top.', 'Fuel log');
        }

        foreach ($bills['lines'] as $line) {
            $description = (string) ($line['description'] ?? '');
            $low = strtolower($description);
            $bucket = (string) ($line['bucket'] ?? '');
            if ($bucket === 'Tokens') {
                $add((string) $line['date'], 'Expense', $description, (float) $line['amount'], 'Daily tokens. Counted once, from the tokens log.', 'Tokens');
                continue;
            }
            if ($bucket === 'Salaries') {
                $add((string) $line['date'], 'Expense', $description, (float) $line['amount'], (string) ($line['explanation'] ?? 'Salary / wages from the live cash book or finalized payroll.'), (string) ($line['source'] ?? 'Salaries'));
                continue;
            }
            if ($bucket === 'Top seals') {
                $add((string) $line['date'], 'Expense', $description, (float) $line['amount'], 'Top-cap / seal purchase from the cash book.', 'Top seals');
                continue;
            }
            if ($bucket === 'Supply order') {
                $add((string) $line['date'], 'Expense', $description, (float) $line['amount'], (string) ($line['explanation'] ?? 'Live supply order.'), 'Supply order');
                continue;
            }
            if (str_contains($low, 'phone') && ! str_contains($low, 'internet') && ! str_contains($low, 'minute')) {
                continue;
            }
            $add((string) $line['date'], 'Expense', $description, (float) $line['amount'], $this->explainPetty($low), 'Petty cash');
        }

        $add('2026-10-08', 'Expense', 'Shadey Plumbing, first payment', 0, 'placeholder', 'Petty cash');
        $add('2026-10-23', 'Expense', 'Shadey Plumbing, second payment', 0, 'placeholder', 'Petty cash');
        $add('2026-10-23', 'Expense', 'Wiring cable', 0, 'placeholder', 'Petty cash');

        foreach ($notes as $note) {
            $section = match ($note['kind']) {
                'withdrawal' => 'Withdrawal',
                'outside_loan' => 'Outside loan',
                'payable' => 'Still to pay',
                default => 'Expense',
            };
            $add((string) $note['date'], $section, (string) $note['title'], (float) $note['amount'], (string) $note['explanation'], 'Added by admin', (string) $note['id']);
        }

        return $this->fillPurchaseAmounts($rows, $bills);
    }

    /** @param list<array<string,mixed>> $rows */
    private function fillPurchaseAmounts(array $rows, array $bills): array
    {
        $shadey1 = (float) ($bills['purchase_cash']['shadey_1'] ?? 0);
        $shadey2 = (float) ($bills['purchase_cash']['shadey_2'] ?? 0);
        $wiring = (float) ($bills['purchase_cash']['wiring'] ?? 0);
        foreach ($rows as &$row) {
            if ($row['title'] === 'Shadey Plumbing, first payment') {
                $row['amount'] = $shadey1;
                $row['explanation'] = 'First Shadey payment for the Rongo plant. Counted as an operating purchase, not as Diana or Derrick capital.';
            } elseif ($row['title'] === 'Shadey Plumbing, second payment') {
                $row['amount'] = $shadey2;
                $row['explanation'] = 'Second Shadey payment. Both payments are in the operating expenses.';
            } elseif ($row['title'] === 'Wiring cable') {
                $row['amount'] = $wiring;
                $row['explanation'] = 'Extra wiring, 1.25mm flex, 20 metres, bought at the cash-book amount.';
            }
        }

        return array_values(array_filter($rows, fn ($row) => abs((float) $row['amount']) > 0));
    }

    private function explainPetty(string $description): string
    {
        if (str_contains($description, 'print') && str_contains($description, 'custom')) {
            return 'Printing of Premium Custom and advertisement stickers, as entered in petty cash.';
        }
        if (str_contains($description, 'charger') || str_contains($description, 'barcode') || str_contains($description, 'recorder')) {
            return 'Barcode recorder charger.';
        }
        if (str_contains($description, 'salar') || str_contains($description, 'wage') || str_contains($description, 'production')) {
            return 'Salaries / wages from the live cash book.';
        }
        if (str_contains($description, 'top cap') || str_contains($description, 'topseal') || str_contains($description, 'seal')) {
            return 'Top-cap / seal purchase from the live cash book.';
        }
        if (str_contains($description, 'parcel')) {
            return 'Parcel fee.';
        }
        if (str_contains($description, 'parking') || str_contains($description, 'toll')) {
            return 'Parking. Country tolls are added as their own line when the amount is recorded.';
        }
        if (str_contains($description, 'internet') || str_contains($description, 'minute')) {
            return 'Phone airtime and minutes. The handset itself is in the capital pot, not here.';
        }
        if (str_contains($description, 'price')) {
            return 'Printing the price lists.';
        }

        return 'Petty cash. The phone handset, fuel, tokens, Shadey and wiring are kept out of this line so they are not counted twice.';
    }

    /** @param array<string,mixed> $row */
    private function kind(array $row): string
    {
        if ((float) $row['withdrawn'] > 0) {
            return 'deduction';
        }
        $party = strtolower((string) $row['party']);
        $account = strtolower((string) $row['account']);
        if (str_contains($party, 'langat') && (float) $row['paid_in'] > 0) {
            return 'finance';
        }
        if (str_contains($party, 'wenwa') && str_contains($account, 'water') && (float) $row['paid_in'] >= 10000) {
            return 'finance';
        }

        return 'collection';
    }

    /** @return array<string,mixed> */
    private function bills(): array
    {
        $tokens = 0.0;
        $salaries = 0.0;
        $topSeals = 0.0;
        $petty = 0.0;
        $supplyOrders = 0.0;
        $lines = [];
        $duplicates = [];
        $purchaseCash = ['shadey_1' => 0.0, 'shadey_2' => 0.0, 'wiring' => 0.0];

        $entries = PettyCashEntry::query()
            ->with('account')
            ->whereNull('deleted_at')
            ->orderBy('entry_date')
            ->orderBy('created_at')
            ->get();

        foreach ($entries as $entry) {
            $out = round((float) $entry->amount_out, 2);
            if ($out <= 0) {
                continue;
            }
            $code = (string) ($entry->account->code ?? '');
            $accountName = strtolower((string) ($entry->account->description ?? ''));
            $description = (string) $entry->description;
            $desc = strtolower($description);
            $date = optional($entry->entry_date)->toDateString();
            $row = ['date' => $date, 'description' => $description, 'amount' => $out];

            $isToken = $code === '5460' || str_contains($desc, 'token');
            $isFuel = $code === '5200' || str_contains($accountName, 'fuel') || str_contains($desc, 'fuel');
            $isShadey = str_contains($desc, 'shadey');
            $isService = $desc === 'service payments' || (str_contains($desc, 'shadey') && str_contains($desc, '27/26'));
            $isWiring = str_contains($desc, 'wiring');
            $isSalary = in_array($code, ['5000', '5010', '5020'], true)
                || str_contains($desc, 'salar')
                || str_contains($desc, 'wage')
                || str_contains($desc, 'production ladies')
                || str_contains($desc, 'production lady');
            $isTopSeal = str_contains($desc, 'top cap')
                || str_contains($desc, 'topcap')
                || str_contains($desc, 'top seal')
                || str_contains($desc, 'topseal')
                || (str_contains($desc, 'seal') && ! str_contains($desc, 'windscreen'));

            if ($isToken) {
                $tokens += $out;
                $lines[] = $row + ['bucket' => 'Tokens'];
                continue;
            }
            if ($isFuel) {
                $duplicates[] = $row + ['reason' => 'Fuel is taken from the fuel log, so this petty line is not added again'];
                continue;
            }
            if ($isShadey) {
                $purchaseCash['shadey_1'] += $out;
                $duplicates[] = $row + ['reason' => 'Shadey payment, counted on the purchase account'];
                continue;
            }
            if ($isService) {
                $purchaseCash['shadey_2'] += $out;
                $duplicates[] = $row + ['reason' => 'Second Shadey payment, counted on the purchase account'];
                continue;
            }
            if ($isWiring) {
                $purchaseCash['wiring'] += $out;
                $duplicates[] = $row + ['reason' => 'Wiring, counted on the purchase account'];
                continue;
            }
            if ($isSalary) {
                $salaries += $out;
                $lines[] = $row + ['bucket' => 'Salaries', 'source' => 'Petty cash', 'explanation' => 'Salary / wages from the live cash book.'];
                continue;
            }
            if ($isTopSeal) {
                $topSeals += $out;
                $lines[] = $row + ['bucket' => 'Top seals'];
                continue;
            }

            $petty += $out;
            $lines[] = $row + ['bucket' => 'Petty cash'];
        }

        // Finalized payroll nets — live when HR runs payroll. Advances already in
        // petty (or director notes) stay as recorded; nets add when a run is finalized.
        if (Schema::hasTable('payslips') && Schema::hasTable('payroll_runs')) {
            $payrollRows = DB::table('payslips')
                ->join('payroll_runs', 'payroll_runs.id', '=', 'payslips.payroll_run_id')
                ->whereNull('payslips.deleted_at')
                ->whereNull('payroll_runs.deleted_at')
                ->where('payroll_runs.status', 'finalized')
                ->select([
                    'payslips.net_salary',
                    'payslips.created_at',
                    'payroll_runs.month',
                    'payroll_runs.finalized_at',
                ])
                ->get();
            foreach ($payrollRows as $pay) {
                $net = round((float) $pay->net_salary, 2);
                if ($net <= 0) {
                    continue;
                }
                $salaries += $net;
                $month = $pay->month ? substr((string) $pay->month, 0, 7) : 'payroll';
                $date = $pay->finalized_at
                    ? substr((string) $pay->finalized_at, 0, 10)
                    : ($pay->month ? substr((string) $pay->month, 0, 10) : null);
                $lines[] = [
                    'date' => $date,
                    'description' => 'Payroll net — '.$month,
                    'amount' => $net,
                    'bucket' => 'Salaries',
                    'source' => 'Payroll',
                    'explanation' => 'Finalized payroll net salary.',
                ];
            }
        }

        // Non-capital supply orders (e.g. seals already cashed in petty are listed
        // under purchases for the PO trail; cash itself stays in top_seals / petty).
        if (Schema::hasTable('supply_orders')) {
            $orders = SupplyOrder::query()
                ->whereNull('deleted_at')
                ->whereNotIn('status', ['cancelled'])
                ->orderBy('order_date')
                ->get();
            foreach ($orders as $order) {
                $kind = strtolower((string) $order->kind);
                if (in_array($kind, ['bottle_trip', 'labels'], true)) {
                    continue; // capital / spend_items trail
                }
                $cost = round((float) $order->total_cost, 2);
                if ($cost <= 0) {
                    continue;
                }
                // Seals: cash usually hits petty as TOP CAPS — do not add again to bills total.
                if (in_array($kind, ['seals', 'seal', 'topseal'], true)) {
                    continue;
                }
                $supplyOrders += $cost;
                $label = trim(($order->supplier ?: 'Supply').' · '.$kind.($order->reference_no ? ' · '.$order->reference_no : ''));
                $lines[] = [
                    'date' => optional($order->order_date)->toDateString(),
                    'description' => $label,
                    'amount' => $cost,
                    'bucket' => 'Supply order',
                    'explanation' => 'Live supply order ('.$order->status.').',
                ];
            }
        }

        $fuel = round((float) FuelLog::query()->whereNull('deleted_at')->sum('cost'), 2);
        $tokens = round($tokens, 2);
        $salaries = round($salaries, 2);
        $topSeals = round($topSeals, 2);
        $petty = round($petty, 2);
        $supplyOrders = round($supplyOrders, 2);

        return [
            'tokens' => $tokens,
            'fuel' => $fuel,
            'salaries' => $salaries,
            'top_seals' => $topSeals,
            'petty' => $petty,
            'supply_orders' => $supplyOrders,
            'total' => round($tokens + $fuel + $salaries + $topSeals + $petty + $supplyOrders, 2),
            'lines' => $lines,
            'duplicates' => $duplicates,
            'purchase_cash' => $purchaseCash,
        ];
    }

    /**
     * @param  array{shadey_1:float,shadey_2:float,wiring:float}  $cash
     * @return array{lines:list<array<string,mixed>>}
     */
    private function purchases(array $cash): array
    {
        $items = $this->model->effective()['spend_items'] ?? [];
        $lines = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $label = (string) ($item['label'] ?? '');
            $full = round((float) ($item['full'] ?? 0), 2);
            $paid = round((float) ($item['paid'] ?? 0), 2);
            $note = (string) ($item['note'] ?? '');
            $low = strtolower($label);

            if (str_contains($low, 'spc-2026-1042') && $cash['shadey_1'] > 0) {
                $paid = round($cash['shadey_1'], 2);
                $note = 'First Shadey payment, entered in petty cash on 8 Oct. The planning sheet had been holding KES 6,000 as retainage; the cash book paid the invoice in full.';
            } elseif ((str_contains($low, '27/26') || str_contains($low, 'technical services')) && $cash['shadey_2'] > 0) {
                $paid = round($cash['shadey_2'], 2);
                $note = 'Second Shadey payment, entered in petty cash on 23 Oct. The planning sheet had been holding KES 3,000 as retainage; the cash book paid the invoice in full.';
            } elseif (str_contains($low, 'wiring') && $cash['wiring'] > 0) {
                $paid = round($cash['wiring'], 2);
                $note = 'Cash book paid KES '.number_format($paid, 0).'. The planning sheet had KES '.number_format($full, 0).'.';
            }

            $lines[] = [
                'label' => $label,
                'full' => $full,
                'paid' => $paid,
                'still_owed' => round(max(0, $full - $paid), 2),
                'note' => $note,
                'source' => 'planning',
            ];
        }

        if (Schema::hasTable('supply_orders')) {
            $knownRefs = [];
            foreach ($lines as $line) {
                if (preg_match('/SO[\/\-]?[0-9]+/i', (string) $line['label'], $m)) {
                    $knownRefs[strtoupper($m[0])] = true;
                }
            }
            foreach (SupplyOrder::query()->whereNull('deleted_at')->whereNotIn('status', ['cancelled'])->orderBy('order_date')->get() as $order) {
                $ref = strtoupper((string) ($order->reference_no ?? ''));
                if ($ref !== '' && isset($knownRefs[$ref])) {
                    continue;
                }
                $full = round((float) $order->total_cost, 2);
                if ($full <= 0) {
                    continue;
                }
                $kind = strtolower((string) $order->kind);
                $paid = in_array($order->status, ['received', 'closed', 'completed'], true) ? $full : 0.0;
                // Seal cash is already in bills top_seals when paid via petty — keep PO trail,
                // but paid amount here is only for purchase visibility / still_owed.
                if (in_array($kind, ['seals', 'seal', 'topseal'], true)) {
                    $paid = $full; // show as paid when ordered; borrowing() strips seal paid from other_purchases
                }
                $label = trim(
                    ucfirst($kind).' — '.($order->supplier ?: 'Supplier')
                    .($order->reference_no ? ', '.$order->reference_no : '')
                    .', '.(optional($order->order_date)->format('d-M-y') ?: '')
                );
                $lines[] = [
                    'label' => $label,
                    'full' => $full,
                    'paid' => $paid,
                    'still_owed' => round(max(0, $full - $paid), 2),
                    'note' => 'Live supply order ('.$order->status.'). Auto-updates when the order is placed or received.',
                    'source' => 'supply_order',
                ];
            }
        }

        return ['lines' => $lines];
    }

    /** @return array{orders:float,trips:float,total:float,mpesa_already_on_statement:float} */
    private function cashSales(): array
    {
        $orders = round((float) DB::table('orders')
            ->whereNull('deleted_at')
            ->where('payment_method', 'cash')
            ->where(function ($q) {
                $q->whereNull('payment_status')->orWhere('payment_status', 'paid');
            })
            ->sum('total_amount'), 2);

        $trips = round((float) DB::table('driver_trip_sales')
            ->whereNull('deleted_at')
            ->whereNull('source_order_id')
            ->where('payment_method', 'cash')
            ->where(function ($q) {
                $q->whereNull('payment_status')->orWhere('payment_status', 'paid');
            })
            ->sum('amount'), 2);

        $mpesa = round((float) DB::table('orders')
            ->whereNull('deleted_at')
            ->where('payment_method', 'mpesa')
            ->where('payment_status', 'paid')
            ->sum('total_amount'), 2)
            + round((float) DB::table('driver_trip_sales')
                ->whereNull('deleted_at')
                ->whereNull('source_order_id')
                ->where('payment_method', 'mpesa')
                ->where(function ($q) {
                    $q->whereNull('payment_status')->orWhere('payment_status', 'paid');
                })
                ->sum('amount'), 2);

        return [
            'orders' => $orders,
            'trips' => $trips,
            'total' => round($orders + $trips, 2),
            'mpesa_already_on_statement' => round($mpesa, 2),
        ];
    }
}
