<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BillingGroupUnit extends Model
{
    protected $fillable = [
        'billing_group_id', 'unit_id', 'effective_from', 'effective_until', 'assigned_by', 'removed_by',
    ];

    protected $casts = [
        'effective_from' => 'date',
        'effective_until' => 'date',
    ];

    public function billingGroup()
    {
        return $this->belongsTo(BillingGroup::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function removedBy()
    {
        return $this->belongsTo(User::class, 'removed_by');
    }
}