<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class SkuProductionCost extends Model
{
    use HasUuids;

    protected $fillable = [
        'sku_id',
        'cop_per_bale',
        'breakdown_json',
        'effective_from',
    ];

    protected $casts = [
        'cop_per_bale' => 'decimal:4',
        'breakdown_json' => 'array',
        'effective_from' => 'datetime',
    ];

    public function sku()
    {
        return $this->belongsTo(Sku::class);
    }
}
