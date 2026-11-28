<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingGroupRateHistory extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'billing_group_id', 'old_fee', 'new_fee', 'effective_from', 'reason', 'changed_by', 'created_at',
    ];

    protected $casts = [
        'old_fee' => 'decimal:2',
        'new_fee' => 'decimal:2',
        'effective_from' => 'date',
        'created_at' => 'datetime',
    ];

    public function billingGroup()
    {
        return $this->belongsTo(BillingGroup::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}