<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\DebtTicket;
use App\Models\DebtTicketItem;
use App\Models\Sku;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed Round 7 known debt tickets. Amount-only tickets are items_pending.
 * Idempotent by ticket notes marker.
 */
class SeedRound7DebtTickets extends Command
{
    protected $signature = 'round7:seed-debt-tickets {--force : recreate markers}';

    protected $description = 'Seed Round 7 debt tickets (Ardalliance, Tom Rodi, amount-only CONFIRM rows)';

    public function handle(): int
    {
        $prem05 = Sku::where('code', 'PREM-0.5L')->first();
        $prem1 = Sku::where('code', 'PREM-1L')->first();
        $prem15 = Sku::where('code', 'PREM-1.5L')->first();

        $specs = [
            [
                'marker' => 'R7:Ardalliance',
                'name' => 'Ardalliance',
                'taken' => '2026-11-27',
                'due' => '2026-12-11',
                'amount' => 44400,
                'items' => $prem05 && $prem1 ? [
                    ['sku' => $prem05, 'qty' => 60, 'price' => 370],
                    ['sku' => $prem1, 'qty' => 60, 'price' => 370],
                ] : [],
                'pending' => false,
            ],
            [
                'marker' => 'R7:TomRodi',
                'name' => 'Tom Rodi',
                'taken' => '2026-11-29',
                'due' => '2026-12-05',
                'amount' => 14350,
                'items' => $prem05 && $prem1 ? [
                    ['sku' => $prem05, 'qty' => 10, 'price' => 350],
                    ['sku' => $prem1, 'qty' => 31, 'price' => 350],
                ] : [],
                'pending' => false,
            ],
            // Amount-only — SKU CONFIRM pending
            ['marker' => 'R7:Augustin', 'name' => 'Augustin', 'taken' => '2026-11-27', 'due' => null, 'amount' => 360, 'items' => [], 'pending' => true],
            ['marker' => 'R7:MigoriKenHosp', 'name' => 'Migori Ken Hosp', 'taken' => '2026-11-27', 'due' => null, 'amount' => 1800, 'items' => [], 'pending' => true],
            ['marker' => 'R7:ORIA', 'name' => 'ORIA', 'taken' => '2026-11-20', 'due' => null, 'amount' => 3700, 'items' => [], 'pending' => true],
            ['marker' => 'R7:TechHub', 'name' => 'Tech Hub', 'taken' => '2026-11-16', 'due' => null, 'amount' => 1100, 'items' => [], 'pending' => true],
            ['marker' => 'R7:DicksonMartin', 'name' => 'Dickson Martin', 'taken' => '2026-11-13', 'due' => null, 'amount' => 3650, 'items' => [], 'pending' => true],
            ['marker' => 'R7:MaxOtengo', 'name' => 'Max Otengo', 'taken' => '2026-11-06', 'due' => null, 'amount' => 9000, 'items' => [], 'pending' => true],
            ['marker' => 'R7:MupaKaluma', 'name' => 'Mupa Kaluma', 'taken' => '2026-11-06', 'due' => null, 'amount' => 21600, 'items' => [], 'pending' => true],
            ['marker' => 'R7:MumOgango', 'name' => 'Mum Ogango', 'taken' => '2026-10-27', 'due' => null, 'amount' => 15600, 'items' => [], 'pending' => true],
        ];

        $created = 0;
        foreach ($specs as $spec) {
            $exists = DebtTicket::withTrashed()->where('notes', 'like', '%'.$spec['marker'].'%')->exists();
            if ($exists && !$this->option('force')) {
                $this->line('skip '.$spec['marker']);
                continue;
            }
            if ($exists && $this->option('force')) {
                DebtTicket::withTrashed()->where('notes', 'like', '%'.$spec['marker'].'%')->each(function ($t) {
                    $t->items()->forceDelete();
                    $t->payments()->forceDelete();
                    $t->forceDelete();
                });
            }

            DB::transaction(function () use ($spec, &$created) {
                $customer = Customer::where('name', 'like', '%'.$spec['name'].'%')->first();
                $n = DebtTicket::withTrashed()->count() + 1;
                $ticket = DebtTicket::create([
                    'ticket_no' => 'DT-R7-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                    'customer_id' => $customer?->id,
                    'customer_name' => $spec['name'],
                    'taken_at' => $spec['taken'],
                    'expected_pay_at' => $spec['due'],
                    'agreed_amount' => $spec['amount'],
                    'balance' => $spec['amount'],
                    'status' => 'open',
                    'items_pending' => $spec['pending'] || empty($spec['items']),
                    'notes' => $spec['marker'].($spec['pending'] ? ' — SKU/price CONFIRM pending' : ''),
                ]);
                foreach ($spec['items'] as $line) {
                    DebtTicketItem::create([
                        'debt_ticket_id' => $ticket->id,
                        'sku_id' => $line['sku']->id,
                        'qty_bales' => $line['qty'],
                        'unit_price' => $line['price'],
                        'line_amount' => $line['qty'] * $line['price'],
                        'below_min_price' => $line['price'] < 350,
                    ]);
                }
                AuditLogger::log('seed', 'debt_tickets', $ticket->id, ['marker' => $spec['marker']]);
                $created++;
            });
            $this->info('created '.$spec['marker']);
        }

        $this->info("Done. Created {$created} tickets.");

        return self::SUCCESS;
    }
}
