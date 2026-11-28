<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class BillingGroup extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'code', 'name', 'monthly_fee', 'description', 'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'monthly_fee' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function memberships()
    {
        return $this->hasMany(BillingGroupUnit::class);
    }

    public function units()
    {
        return $this->belongsToMany(Unit::class, 'billing_group_units')
            ->withPivot(['id', 'effective_from', 'effective_until', 'assigned_by', 'removed_by'])
            ->withTimestamps();
    }

    public function rateHistories()
    {
        return $this->hasMany(BillingGroupRateHistory::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}