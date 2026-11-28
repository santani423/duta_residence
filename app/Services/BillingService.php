<?php

namespace App\Services;

use App\Models\Billing;
use App\Models\Unit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingService
{
    public function __construct(
        private readonly ClusterRateScheduleService $rateScheduleService,
        private readonly DiscountService $discountService,
        private readonly BillingRateResolver $billingRateResolver,
    ) {}

    public function prepareMonthly(int $year, int $month, int $userId): Collection
    {
        return DB::transaction(function () use ($year, $month, $userId) {
            $units = Unit::query()
                ->with(['cluster', 'discountRule'])
                ->where('status_id', 'AK')
                ->get();

            // Resolve existing periods and effective rates in batches to avoid per-unit queries.
            $existingBillings = Billing::query()
                ->whereIn('unit_id', $units->pluck('id'))
                ->where('year', $year)
                ->where('month', $month)
                ->where('billing_type', '!=', 'special')
                ->get()
                ->keyBy('unit_id');

            $rates = $this->billingRateResolver->resolveMany($units, Carbon::create($year, $month, 1));

            return $units->map(function (Unit $unit) use ($existingBillings, $rates, $year, $month, $userId) {
                if ($existing = $existingBillings->get($unit->id)) {
                    return $existing;
                }

                $resolved = $rates[$unit->id];
                $rate = $resolved['applied_fee'];
                $discount = $this->discountService->calculateForNewBilling($unit, $rate);

                return Billing::query()->create([
                    'unit_id' => $unit->id,
                    'year' => $year,
                    'month' => $month,
                    'amount' => $rate,
                    'billing_group_id' => $resolved['billing_group_id'],
                    'rate_source' => $resolved['rate_source'],
                    'base_fee' => $resolved['cluster_fee'],
                    'applied_fee' => $rate,
                    'rate_snapshot' => $resolved['rate_snapshot'],
                    'discount' => $discount['amount'],
                    'discount_rule_id' => $discount['rule']?->id,
                    'status_id' => '01',
                    'is_penalty_eligible' => $unit->is_penalty_eligible,
                    'is_discount_eligible' => $unit->is_discount_eligible,
                    'billing_type' => 'regular',
                    'created_by' => $userId,
                ]);
            });
        });
    }

    public function prepareSpecial(Unit $unit, int $year, int $month, float $amount, string $description, int $userId): Billing
    {
        return DB::transaction(function () use ($unit, $year, $month, $amount, $description, $userId) {
            $unit = Unit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            $description = trim($description);

            $duplicateExists = Billing::withTrashed()
                ->where('unit_id', $unit->id)
                ->where('year', $year)
                ->where('month', $month)
                ->where('billing_type', 'special')
                ->where('amount', $amount)
                ->where('description', $description)
                ->exists();

            if ($duplicateExists) {
                throw ValidationException::withMessages([
                    'description' => ['Tagihan khusus yang identik sudah tersedia.'],
                ]);
            }

            $discount = $this->discountService->calculateForNewBilling($unit, $amount);

            return Billing::query()->create([
                'unit_id' => $unit->id,
                'year' => $year,
                'month' => $month,
                'amount' => $amount,
                'discount' => $discount['amount'],
                'discount_rule_id' => $discount['rule']?->id,
                'status_id' => '01',
                'billing_type' => 'special',
                'description' => $description,
                'is_penalty_eligible' => $unit->is_penalty_eligible,
                'is_discount_eligible' => $unit->is_discount_eligible,
                'created_by' => $userId,
            ]);
        });
    }

    /**
     * Create a backdated ("Tagihan Mundur") billing. The amount is never taken from caller
     * input - it is always resolved server-side from the IPL rate configured for the period
     * before $month (walking further back if needed), per ClusterRateScheduleService.
     */
    /**
     * First month a back-dated billing may cover for this unit: the month right after the last
     * period the unit has been billed for (cancelled billings don't count). A unit with no billing
     * yet starts from next month, since the current month is covered by regular monthly billing.
     */
    public function backStartPeriod(Unit $unit): Carbon
    {
        $last = Billing::query()
            ->where('unit_id', $unit->id)
            ->where('status_id', '!=', Billing::STATUS_CANCELLED)
            ->orderByDesc('year')->orderByDesc('month')
            ->first(['year', 'month']);

        return $last
            ? Carbon::create($last->year, $last->month, 1)->startOfDay()->addMonthNoOverflow()
            : now()->startOfMonth()->addMonthNoOverflow();
    }

    public function lastBilledPeriod(Unit $unit): ?Carbon
    {
        $start = $this->backStartPeriod($unit);
        $hasBilling = Billing::query()->where('unit_id', $unit->id)->where('status_id', '!=', Billing::STATUS_CANCELLED)->exists();

        return $hasBilling ? $start->copy()->subMonthNoOverflow() : null;
    }

    public function prepareBack(Unit $unit, int $year, int $month, int $userId): Billing
    {
        $resolved = $this->billingRateResolver->resolveBackdated($unit, Carbon::create($year, $month, 1));
        $discount = $this->discountService->calculateForNewBilling($unit, $resolved['applied_fee']);

        return Billing::query()->create([
            'unit_id' => $unit->id,
            'year' => $year,
            'month' => $month,
            'amount' => $resolved['applied_fee'],
            'billing_group_id' => $resolved['billing_group_id'],
            'rate_source' => $resolved['rate_source'],
            'base_fee' => $resolved['cluster_fee'],
            'applied_fee' => $resolved['applied_fee'],
            'rate_snapshot' => $resolved['rate_snapshot'],
            'discount' => $discount['amount'],
            'discount_rule_id' => $discount['rule']?->id,
            'status_id' => '01',
            'billing_type' => 'back',
            'is_penalty_eligible' => $unit->is_penalty_eligible,
            'is_discount_eligible' => $unit->is_discount_eligible,
            'created_by' => $userId,
        ]);
    }

    public function approve(Billing $billing, int $userId, ?string $notes = null): Billing
    {
        return DB::transaction(function () use ($billing, $userId, $notes) {
            $lockedBilling = Billing::query()
                ->whereKey($billing->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertCanApprove($lockedBilling);

            return $this->approveLocked($lockedBilling, $userId, $notes);
        });
    }

    /** @param array<int, int|string> $billingIds
     *  @return Collection<int, Billing>
     */
    public function approveBatch(array $billingIds, int $userId, ?string $notes = null): Collection
    {
        return DB::transaction(function () use ($billingIds, $userId, $notes) {
            $uniqueIds = array_values(array_unique(array_map('intval', $billingIds)));
            $billings = Billing::query()
                ->whereIn('id', $uniqueIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if (count($uniqueIds) !== count($billingIds) || $billings->count() !== count($uniqueIds)) {
                throw ValidationException::withMessages([
                    'billing_ids' => ['Tagihan tidak ditemukan atau ID tagihan duplikat.'],
                ]);
            }

            foreach ($billings as $billing) {
                $this->assertCanApprove($billing);
            }

            return $billings->map(fn (Billing $billing) => $this->approveLocked($billing, $userId, $notes));
        });
    }

    private function assertCanApprove(Billing $billing): void
    {
        if ($billing->status_id === Billing::STATUS_PAID) {
            throw ValidationException::withMessages([
                'billing' => ["Tagihan {$billing->id} sudah lunas dan tidak dapat disetujui."],
            ]);
        }

        if ($billing->status_id === Billing::STATUS_CANCELLED) {
            throw ValidationException::withMessages([
                'billing' => ["Tagihan {$billing->id} sudah dibatalkan dan tidak dapat disetujui."],
            ]);
        }

        if ($billing->approved_at !== null) {
            throw ValidationException::withMessages([
                'billing' => ["Tagihan {$billing->id} sudah disetujui sebelumnya."],
            ]);
        }
    }

    private function approveLocked(Billing $billing, int $userId, ?string $notes): Billing
    {
        $billing->forceFill([
            'approved_by' => $userId,
            'approved_at' => now(),
            'approval_notes' => $notes,
        ])->save();

        return $billing->refresh();
    }
}
