<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DebtTicketItem extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'debt_ticket_id',
        'sku_id',
        'qty_bales',
        'unit_price',
        'line_amount',
        'below_min_price',
    ];

    protected $casts = [
        'qty_bales' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'line_amount' => 'decimal:2',
        'below_min_price' => 'boolean',
    ];

    public function ticket()
    {
        return $this->belongsTo(DebtTicket::class, 'debt_ticket_id');
    }

    public function sku()
    {
        return $this->belongsTo(Sku::class);
    }
}
