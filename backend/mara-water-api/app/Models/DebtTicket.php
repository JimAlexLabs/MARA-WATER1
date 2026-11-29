<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DebtTicket extends Model
{
    use HasUuids, SoftDeletes;

    public const STATUS_OPEN = 'open';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_CLEARED = 'cleared';
    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'ticket_no',
        'customer_id',
        'customer_name',
        'taken_at',
        'expected_pay_at',
        'agreed_amount',
        'balance',
        'status',
        'notes',
        'items_pending',
        'legacy_debt_id',
        'cleared_order_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'taken_at' => 'date',
        'expected_pay_at' => 'date',
        'agreed_amount' => 'decimal:2',
        'balance' => 'decimal:2',
        'items_pending' => 'boolean',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(DebtTicketItem::class);
    }

    public function payments()
    {
        return $this->hasMany(DebtTicketPayment::class)->orderBy('paid_at')->orderBy('created_at');
    }

    public function clearedOrder()
    {
        return $this->belongsTo(Order::class, 'cleared_order_id');
    }
}
