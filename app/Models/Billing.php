<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Billing extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_UNPAID = '01';

    public const STATUS_PAID = '02';

    public const STATUS_PARTIAL = '03';

    public const STATUS_CANCELLED = '04';

    /** Columns whose change invalidates a pending payment scheme. */
    public const SCHEME_TRACKED_COLUMNS = [
        'amount', 'discount', 'principal_paid', 'penalty_paid', 'penalty_waived_amount', 'status_id',
    ];

    protected $fillable = [
        'unit_id', 'year', 'month', 'amount', 'billing_group_id', 'rate_source', 'base_fee', 'applied_fee', 'rate_snapshot', 'principal_paid', 'penalty', 'penalty_paid',
        'penalty_waived_amount', 'penalty_notified_tier', 'discount', 'discount_rule_id',
        'discount_set_by', 'discount_set_at', 'discount_reason', 'payment_scheme_id', 'penalty_fixed', 'status_id',
        'is_penalty_eligible', 'is_discount_eligible', 'billing_type', 'approved_by',
        'description',
        'approved_at', 'approval_notes', 'paid_at', 'receipt_number', 'loket_code',
        'processed_by', 'spt_print_count', 'created_by',
        'cancelled_at', 'cancelled_by', 'cancellation_reason',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'base_fee' => 'decimal:2',
        'applied_fee' => 'decimal:2',
        'rate_snapshot' => 'array',
        'principal_paid' => 'decimal:2',
        'penalty' => 'decimal:2',
        'penalty_paid' => 'decimal:2',
        'penalty_waived_amount' => 'decimal:2',
        'penalty_notified_tier' => 'integer',
        'discount' => 'decimal:2',
        'penalty_fixed' => 'decimal:2',
        'discount_set_at' => 'datetime',
        'is_penalty_eligible' => 'boolean',
        'is_discount_eligible' => 'boolean',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /**
     * Any change to what a payment scheme was calculated from (amounts, paid totals, discount,
     * waiver, status) makes a still-pending scheme outdated, so it is cancelled automatically.
     * Hooked on the model so every path (loket, gateway, reversal, adjustments) is covered.
     */
    protected static function booted(): void
    {
        static::updated(function (Billing $billing) {
            if ($billing->wasChanged(self::SCHEME_TRACKED_COLUMNS)) {
                app(\App\Services\PaymentSchemeService::class)->cancelPendingForBillings(
                    [$billing->id],
                    'Pembayaran atau perubahan kondisi terjadi pada tagihan terkait saat skema masih menunggu persetujuan.'
                );
            }
        });
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function billingGroup()
    {
        return $this->belongsTo(BillingGroup::class);
    }

    public function status()
    {
        return $this->belongsTo(BillingStatus::class, 'status_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function processor()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function discountRule()
    {
        return $this->belongsTo(DiscountRule::class);
    }

    public function discountSetter()
    {
        return $this->belongsTo(User::class, 'discount_set_by');
    }

    public function receipt()
    {
        return $this->belongsTo(Receipt::class, 'receipt_number', 'number');
    }

    public function paymentTransactions()
    {
        return $this->belongsToMany(PaymentTransaction::class);
    }

    public function allocations()
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function paymentScheme()
    {
        return $this->belongsTo(PaymentScheme::class);
    }

    public function penaltyWaivers()
    {
        return $this->hasMany(PenaltyWaiver::class);
    }

    public function isPaid(): bool
    {
        return $this->status_id === self::STATUS_PAID;
    }

    public function isCancelled(): bool
    {
        return $this->status_id === self::STATUS_CANCELLED;
    }

    public function isOutstanding(): bool
    {
        return in_array($this->status_id, [self::STATUS_UNPAID, self::STATUS_PARTIAL], true);
    }

    public function scopeUnpaid(Builder $query): Builder
    {
        return $query->where('status_id', self::STATUS_UNPAID);
    }

    /**
     * Filter berdasarkan ID unit tanpa peka huruf besar/kecil dan spasi di tepi, sehingga "ga012"
     * tetap menemukan unit "GA012" apa pun collation database-nya. ID dicocokkan ke tabel units
     * (kecil) lebih dulu agar query tagihan tetap memakai indeks unit_id.
     */
    public function scopeForUnitId(Builder $query, string $unitId): Builder
    {
        $unitId = trim($unitId);
        $resolved = Unit::query()->whereRaw('LOWER(id) = ?', [mb_strtolower($unitId)])->value('id');

        return $query->where('unit_id', $resolved ?? $unitId);
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status_id', [self::STATUS_UNPAID, self::STATUS_PARTIAL]);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->whereNotNull('approved_at');
    }
}
