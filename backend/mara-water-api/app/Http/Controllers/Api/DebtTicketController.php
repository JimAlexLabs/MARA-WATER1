<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Debt;
use App\Models\DebtTicket;
use App\Models\DebtTicketItem;
use App\Models\DebtTicketPayment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Sku;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Services\AuditLogger;
use App\Services\CopService;
use App\Services\MainWarehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DebtTicketController extends Controller
{
    public function index(Request $request)
    {
        $q = DebtTicket::with(['customer', 'items.sku', 'payments.recorder'])
            ->whereNull('deleted_at')
            ->where('status', '!=', DebtTicket::STATUS_ARCHIVED);

        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        if ($request->filled('customer_id')) {
            $q->where('customer_id', $request->customer_id);
        }

        $rows = $q->orderByDesc('taken_at')->orderByDesc('created_at')->get();
        $min = app(CopService::class)->minBalePrice();

        return response()->json([
            'success' => true,
            'data' => [
                'tickets' => $rows,
                'summary' => [
                    'open_count' => $rows->whereIn('status', ['open', 'partial'])->count(),
                    'open_balance' => round((float) $rows->whereIn('status', ['open', 'partial'])->sum('balance'), 2),
                    'cleared_count' => $rows->where('status', 'cleared')->count(),
                    'min_bale_price' => $min,
                ],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|uuid',
            'customer_name' => 'nullable|string|max:255',
            'taken_at' => 'required|date',
            'expected_pay_at' => 'nullable|date',
            'agreed_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
            'items_pending' => 'sometimes|boolean',
            'items' => 'nullable|array',
            'items.*.sku_id' => 'nullable|uuid',
            'items.*.qty_bales' => 'required_with:items|numeric|min:0',
            'items.*.unit_price' => 'required_with:items|numeric|min:0',
        ]);

        if (empty($data['customer_id']) && empty($data['customer_name'])) {
            return response()->json(['success' => false, 'message' => 'Customer required'], 422);
        }

        $min = app(CopService::class)->minBalePrice();
        $itemsPending = (bool) ($data['items_pending'] ?? empty($data['items']));

        $ticket = DB::transaction(function () use ($data, $min, $itemsPending) {
            $ticket = DebtTicket::create([
                'ticket_no' => $this->nextTicketNo(),
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? Customer::find($data['customer_id'] ?? null)?->name,
                'taken_at' => $data['taken_at'],
                'expected_pay_at' => $data['expected_pay_at'] ?? null,
                'agreed_amount' => round((float) $data['agreed_amount'], 2),
                'balance' => round((float) $data['agreed_amount'], 2),
                'status' => DebtTicket::STATUS_OPEN,
                'notes' => $data['notes'] ?? null,
                'items_pending' => $itemsPending,
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);

            foreach ($data['items'] ?? [] as $line) {
                $qty = (float) $line['qty_bales'];
                $price = (float) $line['unit_price'];
                DebtTicketItem::create([
                    'debt_ticket_id' => $ticket->id,
                    'sku_id' => $line['sku_id'] ?? null,
                    'qty_bales' => $qty,
                    'unit_price' => $price,
                    'line_amount' => round($qty * $price, 2),
                    'below_min_price' => $price > 0 && $price < $min,
                ]);
            }

            AuditLogger::log('create', 'debt_tickets', $ticket->id, $ticket->toArray());

            return $ticket->load(['customer', 'items.sku', 'payments']);
        });

        return response()->json(['success' => true, 'data' => $ticket], 201);
    }

    public function show(string $id)
    {
        $ticket = DebtTicket::with(['customer', 'items.sku', 'payments.recorder', 'clearedOrder'])->findOrFail($id);

        return response()->json(['success' => true, 'data' => $ticket]);
    }

    public function recordPayment(Request $request, string $id)
    {
        $data = $request->validate([
            'paid_at' => 'required|date',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string',
        ]);

        $ticket = DebtTicket::with('items.sku')->findOrFail($id);
        if (in_array($ticket->status, [DebtTicket::STATUS_CLEARED, DebtTicket::STATUS_ARCHIVED], true)) {
            return response()->json(['success' => false, 'message' => 'Ticket is already '.$ticket->status], 422);
        }

        $amount = round((float) $data['amount'], 2);
        if ($amount > (float) $ticket->balance + 0.001) {
            return response()->json(['success' => false, 'message' => 'Payment exceeds balance'], 422);
        }

        $result = DB::transaction(function () use ($ticket, $data, $amount) {
            $payment = DebtTicketPayment::create([
                'debt_ticket_id' => $ticket->id,
                'paid_at' => $data['paid_at'],
                'amount' => $amount,
                'recorded_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            $newBalance = round((float) $ticket->balance - $amount, 2);
            $ticket->balance = max(0, $newBalance);
            $ticket->updated_by = Auth::id();

            $order = null;
            if ($ticket->balance <= 0.001) {
                $ticket->balance = 0;
                $ticket->status = DebtTicket::STATUS_CLEARED;
                $order = $this->createClearedSale($ticket, $data['paid_at']);
                $ticket->cleared_order_id = $order->id;
            } else {
                $ticket->status = DebtTicket::STATUS_PARTIAL;
            }
            $ticket->save();

            AuditLogger::log('payment', 'debt_tickets', $ticket->id, [
                'payment_id' => $payment->id,
                'amount' => $amount,
                'balance' => $ticket->balance,
                'status' => $ticket->status,
                'cleared_order_id' => $order?->id,
            ]);

            return $ticket->fresh()->load(['customer', 'items.sku', 'payments.recorder', 'clearedOrder']);
        });

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function archive(Request $request, string $id)
    {
        $data = $request->validate(['reason' => 'nullable|string']);
        $ticket = DebtTicket::findOrFail($id);
        $ticket->update([
            'status' => DebtTicket::STATUS_ARCHIVED,
            'notes' => trim(($ticket->notes ? $ticket->notes."\n" : '').'Archived: '.($data['reason'] ?? '')),
            'updated_by' => Auth::id(),
        ]);
        AuditLogger::log('archive', 'debt_tickets', $ticket->id, ['reason' => $data['reason'] ?? null]);

        return response()->json(['success' => true, 'data' => $ticket]);
    }

    /**
     * Masara compensation: archive matching sales/debts, deduct stock,
     * post compensation stock move — not a sale.
     */
    public function recordCompensation(Request $request)
    {
        $data = $request->validate([
            'label' => 'nullable|string',
            'date' => 'required|date',
            'amount' => 'required|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.sku_id' => 'required|uuid',
            'items.*.qty_bales' => 'required|numeric|min:0.01',
            'archive_order_ids' => 'nullable|array',
            'archive_debt_ids' => 'nullable|array',
            'archive_ticket_ids' => 'nullable|array',
            'notes' => 'nullable|string',
        ]);

        $warehouseId = MainWarehouse::id();
        $moves = [];

        DB::transaction(function () use ($data, $warehouseId, &$moves) {
            foreach ($data['archive_order_ids'] ?? [] as $oid) {
                $order = Order::find($oid);
                if ($order) {
                    $order->update([
                        'sale_kind' => 'compensation_archived',
                        'archived_at' => now(),
                        'updated_by' => Auth::id(),
                    ]);
                    AuditLogger::log('archive_compensation', 'orders', $order->id, $order->toArray());
                }
            }
            foreach ($data['archive_debt_ids'] ?? [] as $did) {
                $debt = Debt::find($did);
                if ($debt) {
                    $debt->update([
                        'archived_at' => now(),
                        'archive_reason' => 'Masara compensation',
                        'balance' => 0,
                    ]);
                    AuditLogger::log('archive_compensation', 'debts', $debt->id, $debt->toArray());
                }
            }
            foreach ($data['archive_ticket_ids'] ?? [] as $tid) {
                $t = DebtTicket::find($tid);
                if ($t) {
                    $t->update(['status' => DebtTicket::STATUS_ARCHIVED, 'balance' => 0, 'updated_by' => Auth::id()]);
                }
            }

            foreach ($data['items'] as $line) {
                $skuId = $line['sku_id'];
                $qty = (float) $line['qty_bales'];
                $stock = StockItem::where('item_type', 'sku')
                    ->where('sku_id', $skuId)
                    ->where('warehouse_id', $warehouseId)
                    ->whereNull('deleted_at')
                    ->first();
                if ($stock) {
                    $stock->update([
                        'qty' => max(0, (float) $stock->qty - $qty),
                        'updated_by' => Auth::id(),
                    ]);
                }
                $move = StockMove::create([
                    'move_type' => 'compensation',
                    'item_type' => 'sku',
                    'sku_id' => $skuId,
                    'warehouse_from_id' => $warehouseId,
                    'warehouse_to_id' => null,
                    'qty' => $qty,
                    'uom' => 'bale',
                    'ref_entity' => 'compensation',
                    'ref_id' => substr($data['label'] ?? 'Masara', 0, 40),
                    'moved_by' => Auth::id(),
                    'created_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
                $moves[] = $move;
                AuditLogger::log('compensation', 'stock_moves', $move->id, [
                    'sku_id' => $skuId,
                    'qty_bales' => $qty,
                    'amount' => $data['amount'],
                    'date' => $data['date'],
                    'notes' => $data['notes'] ?? 'Masara compensation',
                ]);
            }
        });

        return response()->json(['success' => true, 'data' => ['moves' => $moves]]);
    }

    public function openBalanceSummary()
    {
        $balance = (float) DebtTicket::whereIn('status', ['open', 'partial'])
            ->whereNull('deleted_at')
            ->sum('balance');
        $legacy = (float) Debt::whereNull('deleted_at')
            ->whereNull('archived_at')
            ->where('balance', '>', 0)
            ->whereNull('debt_ticket_id')
            ->sum('balance');

        return response()->json([
            'success' => true,
            'data' => [
                'ticket_open_balance' => round($balance, 2),
                'legacy_open_balance' => round($legacy, 2),
                'combined_open_balance' => round($balance + $legacy, 2),
            ],
        ]);
    }

    private function createClearedSale(DebtTicket $ticket, string $paidAt): Order
    {
        $warehouseId = MainWarehouse::id();
        $order = Order::create([
            'order_no' => 'DBT-'.now()->format('Ymd').'-'.strtoupper(Str::random(4)),
            'customer_id' => $ticket->customer_id,
            'warehouse_id' => $warehouseId,
            'sales_officer_id' => Auth::id(),
            'status' => 'delivered',
            'order_date' => $paidAt,
            'total_amount' => $ticket->agreed_amount,
            'payment_method' => 'debt_clearance',
            'payment_status' => 'paid',
            'sale_channel' => 'debt_ticket',
            'sale_kind' => 'sale',
            'debt_ticket_id' => $ticket->id,
            'stock_posted' => false,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        $cop = app(CopService::class);
        foreach ($ticket->items as $item) {
            if (!$item->sku_id) {
                continue;
            }
            $c = $cop->copForSku($item->sku_id);
            $meta = $cop->lineProfit((float) $item->qty_bales, (float) $item->unit_price, $c);
            OrderItem::create([
                'order_id' => $order->id,
                'sku_id' => $item->sku_id,
                'qty' => (int) round((float) $item->qty_bales),
                'qty_returned' => 0,
                'unit_price' => $item->unit_price,
                'discount' => 0,
                'cop_per_bale' => $meta['cop_per_bale'],
                'gross_profit' => $meta['gross_profit'],
                'below_min_price' => $meta['below_min_price'],
                'created_by' => Auth::id(),
                'updated_by' => Auth::id(),
            ]);
        }

        AuditLogger::log('create_cleared_sale', 'orders', $order->id, [
            'debt_ticket_id' => $ticket->id,
            'paid_at' => $paidAt,
        ]);

        return $order;
    }

    private function nextTicketNo(): string
    {
        $n = DebtTicket::withTrashed()->count() + 1;

        return 'DT-'.now()->format('Ymd').'-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }
}
