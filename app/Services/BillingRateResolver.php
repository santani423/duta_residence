<?php

namespace App\Services;

use App\Models\BillingGroup;
use App\Models\BillingGroupUnit;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BillingRateResolver
{
    public function __construct(private readonly ClusterRateScheduleService $clusterRates) {}

    /** @return array<string, mixed> */
    public function resolve(Unit $unit, Carbon $billingPeriod): array
    {
        $unit->loadMissing('cluster');
        $period = $billingPeriod->copy()->startOfMonth();
        $clusterFee = $this->clusterRates->rateForPeriod($unit->cluster, $period->year, $period->month);
        $membership = $this->membershipFor($unit, $period);

        return $this->resolved($unit, $period, $clusterFee, $membership);
    }

    public function resolveBackdated(Unit $unit, Carbon $billingPeriod): array
    {
        $unit->loadMissing('cluster');
        $period = $billingPeriod->copy()->startOfMonth();
        $membership = $this->membershipFor($unit, $period);
        $history = $membership?->billingGroup?->rateHistories->first();

        if ($membership?->billingGroup && $history) {
            $clusterFee = $this->clusterRates->rateForPeriod($unit->cluster, $period->year, $period->month);

            return $this->resolved($unit, $period, $clusterFee, $membership);
        }

        $clusterRate = $this->clusterRates->resolveRateForBackdatedPeriod($unit->cluster, $period->year, $period->month);

        return $this->resolved($unit, $period, $clusterRate['rate'], null);
    }

    private function membershipFor(Unit $unit, Carbon $period): ?BillingGroupUnit
    {
        return BillingGroupUnit::query()
            ->with(['billingGroup.rateHistories' => fn ($query) => $query->whereDate('effective_from', '<=', $period)->orderByDesc('effective_from')->orderByDesc('id')])
            ->where('unit_id', $unit->id)
            ->whereDate('effective_from', '<=', $period)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $period->copy()->endOfMonth()))
            ->whereHas('billingGroup', fn ($query) => $query->where('is_active', true))
            ->orderByDesc('effective_from')
            ->first();
    }

    /**
     * @param Collection<int, Unit> $units
     * @return array<string, array<string, mixed>> unit ID => resolved snapshot
     */
    public function resolveMany(Collection $units, Carbon $billingPeriod): array
    {
        $period = $billingPeriod->copy()->startOfMonth();
        $clusterFees = $this->clusterRates->ratesForClusters($units->pluck('cluster')->filter()->unique('id'), $period->year, $period->month);
        $memberships = BillingGroupUnit::query()
            ->with(['billingGroup.rateHistories' => fn ($query) => $query->whereDate('effective_from', '<=', $period)->orderByDesc('effective_from')->orderByDesc('id')])
            ->whereIn('unit_id', $units->pluck('id'))
            ->whereDate('effective_from', '<=', $period)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $period->copy()->endOfMonth()))
            ->whereHas('billingGroup', fn ($query) => $query->where('is_active', true))
            ->orderByDesc('effective_from')
            ->get()
            ->filter(fn (BillingGroupUnit $membership) => $membership->billingGroup?->rateHistories->isNotEmpty())
            ->unique('unit_id')
            ->keyBy('unit_id');

        return $units->mapWithKeys(fn (Unit $unit) => [
            $unit->id => $this->resolved($unit, $period, (float) ($clusterFees[$unit->cluster_id] ?? $unit->cluster?->monthly_rate ?? 0), $memberships->get($unit->id)),
        ])->all();
    }

    private function resolved(Unit $unit, Carbon $period, float $clusterFee, ?BillingGroupUnit $membership): array
    {
        $group = $membership?->billingGroup;
        $history = $group?->rateHistories->first();
        if (! $history) {
            $group = null;
        }
        $appliedFee = $group ? (float) $history->new_fee : $clusterFee;

        if (! $group || $appliedFee <= 0) {
            $group = null;
            $appliedFee = $clusterFee;
        }

        return [
            'rate_source' => $group ? 'billing_group' : 'cluster',
            'billing_group_id' => $group?->id,
            'billing_group_code' => $group?->code,
            'billing_group_name' => $group?->name,
            'membership_effective_from' => $group ? $membership?->effective_from?->toDateString() : null,
            'cluster_id' => $unit->cluster_id,
            'cluster_name' => $unit->cluster?->name,
            'cluster_fee' => $clusterFee,
            'applied_fee' => $appliedFee,
            'billing_period' => $period->format('Y-m'),
            'rate_snapshot' => [
                'rate_source' => $group ? 'billing_group' : 'cluster',
                'billing_group_id' => $group?->id,
                'billing_group_code' => $group?->code,
                'billing_group_name' => $group?->name,
                'cluster_id' => $unit->cluster_id,
                'cluster_name' => $unit->cluster?->name,
                'cluster_fee' => $clusterFee,
                'applied_fee' => $appliedFee,
                'billing_period' => $period->format('Y-m'),
                'membership_id' => $membership?->id,
                'rate_history_id' => $group ? $history?->id : null,
            ],
        ];
    }
}