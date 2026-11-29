<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class DebtTicketPayment extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'debt_ticket_id',
        'paid_at',
        'amount',
        'recorded_by',
        'notes',
    ];

    protected $casts = [
        'paid_at' => 'date',
        'amount' => 'decimal:2',
    ];

    public function ticket()
    {
        return $this->belongsTo(DebtTicket::class, 'debt_ticket_id');
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
