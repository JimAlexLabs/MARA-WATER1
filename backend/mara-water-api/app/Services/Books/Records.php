<?php

namespace App\Services\Books;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where every kind of record lives, how many there are, and when each was
 * first and last keyed. A log that stopped being keyed shows up here.
 */
class Records
{
    /** [area, label, table, date column, where it is kept in v4.7] */
    private const MAP = [
        ['Stock', 'Fuel logs (litres, cost, odometer, receipt photo)', 'fuel_logs', 'date', 'Stock → Vehicles and fuel; feeds the fuel range forecast'],
        ['Stock', 'Trips (mileage out and in, loading)', 'driver_trips', 'trip_date', 'Stock → Vehicle load and return'],
        ['Stock', 'Water tests (QA)', 'water_tests', 'created_at', 'Stock → Production → QA'],
        ['Stock', 'Production batches', 'batches', 'created_at', 'Stock → Production'],
        ['Stock', 'Bales produced (packaging runs)', 'packaging_runs', 'run_start', 'Stock → Production'],
        ['Stock', 'Material deliveries (bottles, caps, labels, wrappers, seals)', 'material_batches', 'purchase_date', 'Stock → Lots'],
        ['Stock', 'Stock movements', 'stock_moves', 'created_at', 'Stock → Store'],
        ['Stock', 'Store counts', 'stock_counts', 'created_at', 'Stock → Counts'],
        ['Sell', 'Orders (outlet and office sales)', 'orders', 'order_date', 'Sell → Sales'],
        ['Sell', 'Trip sales', 'driver_trip_sales', 'created_at', 'Sell → Sales'],
        ['Sell', 'Debt tickets', 'debt_tickets', 'taken_at', 'Sell → Customers who owe'],
        ['Sell', 'Debt payments', 'debt_ticket_payments', 'paid_at', 'Sell → Customers who owe'],
        ['Sell', 'Customers', 'customers', 'created_at', 'Sell → Customers'],
        ['Sell', 'Price list items', 'price_list_items', 'created_at', 'Sell → Prices'],
        ['Sell', 'Competitor prices', 'competitor_prices', 'created_at', 'Plan → Market prices'],
        ['Books', 'Paybill statement lines (imported)', 'paybill_lines', 'completed_at', 'Books → Paybill'],
        ['Books', 'STK push payments', 'mpesa_payments', 'created_at', 'Books → Paybill'],
        ['Books', 'Petty cash, including tokens', 'petty_cash_entries', 'entry_date', 'Books → Expenses'],
        ['Books', 'Invoices', 'invoices', 'created_at', 'Books → Invoices'],
        ['Books', 'Director notes (expenses, payables)', 'director_ledger_entries', 'entry_date', 'Books → Director loan'],
        ['Books', 'Journal entries (v4.7 books)', 'books_journals', 'entry_date', 'Books → Entries'],
        ['People', 'Attendance', 'attendances', 'created_at', 'People → Attendance'],
        ['People', 'Payslips', 'payslips', 'created_at', 'People → Payroll'],
        ['People', 'Production wages', 'production_wage_entries', 'created_at', 'People → Payroll'],
        ['Today', 'Discrepancies', 'discrepancies', 'created_at', 'Today → Things to fix'],
        ['Today', 'Issues', 'issues', 'created_at', 'Today → Things to fix'],
        ['Log', 'Audit trail', 'audits', 'created_at', 'Log'],
    ];

    public function map(): array
    {
        $out = [];
        $today = now('Africa/Nairobi')->toDateString();
        foreach (self::MAP as [$area, $label, $table, $column, $home]) {
            $row = ['area' => $area, 'label' => $label, 'table' => $table, 'home' => $home, 'count' => 0, 'first' => null, 'last' => null, 'days_since' => null];
            try {
                if (! Schema::hasTable($table)) {
                    $out[] = $row + ['missing' => true];
                    continue;
                }
                $query = DB::table($table);
                if (Schema::hasColumn($table, 'deleted_at')) {
                    $query->whereNull('deleted_at');
                }
                $stats = $query->selectRaw("COUNT(*) n, MIN({$column}) f, MAX({$column}) l")->first();
                $row['count'] = (int) $stats->n;
                $row['first'] = $stats->f ? substr((string) $stats->f, 0, 10) : null;
                $row['last'] = $stats->l ? substr((string) $stats->l, 0, 10) : null;
                $row['days_since'] = $row['last'] ? (int) round((strtotime($today) - strtotime($row['last'])) / 86400) : null;
            } catch (\Throwable $e) {
                $row['error'] = $e->getMessage();
            }
            $out[] = $row;
        }

        return $out;
    }

    /** The latest rows behind one record count. Only the tables in the map can be opened. */
    public function rows(string $table, int $limit = 100): array
    {
        $entry = null;
        foreach (self::MAP as $row) {
            if ($row[2] === $table) {
                $entry = $row;
            }
        }
        if (! $entry || ! Schema::hasTable($table)) {
            throw new \InvalidArgumentException('Unknown record');
        }
        $hidden = ['password', 'remember_token', 'pending_sale_snapshot', 'diff_json', 'meta_json', 'user_agent', 'ip', 'photo_url', 'document_path', 'photo_path'];
        $query = DB::table($table);
        if (Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        $rows = $query->orderByDesc($entry[3])->limit($limit)->get()->map(function ($row) use ($hidden) {
            $out = [];
            foreach ((array) $row as $key => $value) {
                if (in_array($key, $hidden, true) || str_ends_with($key, '_id') || $key === 'id' || in_array($key, ['created_by', 'updated_by'], true)) {
                    continue;
                }
                $out[$key] = is_numeric($value) && ! is_string($value) ? $value + 0 : $value;
            }

            return $out;
        })->values();
        $columns = $rows->isEmpty() ? [] : array_slice(array_keys((array) $rows[0]), 0, 9);

        return ['label' => $entry[1], 'columns' => $columns, 'rows' => $rows->map(fn ($r) => array_intersect_key((array) $r, array_flip($columns)))->values()];
    }

    /** Days in the window with no production, no sales or no fuel keyed. */
    public function gaps(int $days = 14): array
    {
        $to = now('Africa/Nairobi')->toDateString();
        $from = date('Y-m-d', strtotime($to." -{$days} days"));
        $production = DB::table('packaging_runs')->whereNull('deleted_at')->whereBetween('run_start', [$from, $to.' 23:59:59'])
            ->selectRaw('DATE(run_start) d')->distinct()->pluck('d')->flip();
        $sales = array_flip(array_filter(array_keys(CarryOver::salesByDay()), fn ($d) => $d >= $from && $d <= $to));
        $out = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d.' +1 day'))) {
            $missing = [];
            if (! isset($production[$d])) {
                $missing[] = 'production';
            }
            if (! isset($sales[$d])) {
                $missing[] = 'sales';
            }
            if ($missing && date('N', strtotime($d)) < 7) {
                $out[] = ['date' => $d, 'missing' => $missing];
            }
        }

        return array_reverse($out);
    }
}
