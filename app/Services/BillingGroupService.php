<?php

namespace App\Services;

use App\Models\BillingGroup;
use App\Models\BillingGroupRateHistory;
use App\Models\BillingGroupUnit;
use App\Models\Unit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingGroupService
{
    public function __construct(private readonly AuditService $auditService) {}

    public function create(array $data, int $userId): BillingGroup
    {
        if (($data['is_active'] ?? true) && (float) $data['monthly_fee'] <= 0) {
            throw ValidationException::withMessages(['monthly_fee' => ['Tarif grup aktif harus lebih besar dari nol.']]);
        }
        $initialEffective = Carbon::parse($data['rate_effective_from'] ?? today()->addMonthNoOverflow()->startOfMonth());
        if ($initialEffective->day !== 1) {
            throw ValidationException::withMessages(['rate_effective_from' => ['Tanggal efektif tarif harus tanggal pertama periode bulan.']]);
        }

        return DB::transaction(function () use ($data, $userId) {
            $group = BillingGroup::query()->create([
                ...$data,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            BillingGroupRateHistory::query()->create([
                'billing_group_id' => $group->id,
                'old_fee' => null,
                'new_fee' => $group->monthly_fee,
                'effective_from' => $data['rate_effective_from'] ?? today()->addMonthNoOverflow()->startOfMonth()->toDateString(),
                'reason' => trim($data['rate_reason'] ?? 'Tarif awal saat grup dibuat.'),
                'changed_by' => $userId,
            ]);
            $this->auditService->log('billing_group_created', 'billing-groups', 'CREATE', $group, [], $group->toArray());

            return $group->refresh();
        });
    }

    public function update(BillingGroup $group, array $data, int $userId): BillingGroup
    {
        return DB::transaction(function () use ($group, $data, $userId) {
            $group = BillingGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            if (($data['is_active'] ?? $group->is_active) && (float) ($data['monthly_fee'] ?? $group->monthly_fee) <= 0) {
                throw ValidationException::withMessages(['monthly_fee' => ['Tarif grup aktif harus lebih besar dari nol.']]);
            }
            unset($data['monthly_fee'], $data['rate_effective_from'], $data['rate_reason']);
            $old = $group->only(['name', 'description', 'is_active']);
            $group->fill([...$data, 'updated_by' => $userId])->save();
            $this->auditService->log('billing_group_updated', 'billing-groups', 'UPDATE', $group, $old, $group->only(['name', 'description', 'is_active']));

            return $group->refresh();
        });
    }

    public function changeRate(BillingGroup $group, float $fee, string $effectiveFrom, string $reason, int $userId): BillingGroupRateHistory
    {
        return DB::transaction(function () use ($group, $fee, $effectiveFrom, $reason, $userId) {
            $group = BillingGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            $effective = Carbon::parse($effectiveFrom)->startOfDay();
            if ($effective->day !== 1) {
                throw ValidationException::withMessages(['effective_from' => ['Tanggal efektif tarif harus tanggal pertama periode bulan.']]);
            }
            $conflict = $group->rateHistories()->whereDate('effective_from', $effective->toDateString())->exists();
            if ($conflict) {
                throw ValidationException::withMessages(['effective_from' => ['Riwayat tarif sudah ada pada tanggal efektif tersebut.']]);
            }
            if ($group->is_active && $fee <= 0) {
                throw ValidationException::withMessages(['monthly_fee' => ['Tarif grup aktif harus lebih besar dari nol.']]);
            }

            $oldFee = (float) ($group->rateHistories()->whereDate('effective_from', '<', $effective)->orderByDesc('effective_from')->value('new_fee') ?? $group->monthly_fee);
            $history = BillingGroupRateHistory::query()->create([
                'billing_group_id' => $group->id,
                'old_fee' => $oldFee,
                'new_fee' => $fee,
                'effective_from' => $effective->toDateString(),
                'reason' => trim($reason),
                'changed_by' => $userId,
            ]);
            $latestFee = (float) $group->rateHistories()->orderByDesc('effective_from')->orderByDesc('id')->value('new_fee');
            $group->forceFill(['monthly_fee' => $latestFee, 'updated_by' => $userId])->save();
            $this->auditService->log('billing_group_rate_changed', 'billing-groups', 'RATE_CHANGED', $group, ['monthly_fee' => $oldFee], ['monthly_fee' => $fee, 'effective_from' => $effective->toDateString(), 'reason' => $reason]);

            return $history;
        });
    }

    /** @param array<int, string> $unitIds */
    public function assignUnits(BillingGroup $group, array $unitIds, string $effectiveFrom, int $userId): array
    {
        return DB::transaction(function () use ($group, $unitIds, $effectiveFrom, $userId) {
            $unitIds = array_values(array_unique($unitIds));
            $units = Unit::query()->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get();
            if ($units->count() !== count($unitIds)) {
                throw ValidationException::withMessages(['unit_ids' => ['Satu atau lebih unit tidak ditemukan.']]);
            }
            $group = BillingGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            if (! $group->is_active || $group->trashed()) {
                throw ValidationException::withMessages(['billing_group' => ['Grup tidak aktif dan tidak dapat menerima anggota baru.']]);
            }

            foreach ($unitIds as $unitId) {
                $this->assertNoMembershipOverlap($unitId, $effectiveFrom);
            }

            $memberships = [];
            foreach ($unitIds as $unitId) {
                $memberships[] = BillingGroupUnit::query()->create([
                    'billing_group_id' => $group->id,
                    'unit_id' => $unitId,
                    'effective_from' => $effectiveFrom,
                    'assigned_by' => $userId,
                ]);
            }
            $this->auditService->log('billing_group_units_assigned', 'billing-groups', 'ASSIGN_UNITS', $group, [], ['unit_ids' => $unitIds, 'effective_from' => $effectiveFrom]);

            return $memberships;
        });
    }

    public function removeUnit(BillingGroup $group, string $unitId, string $effectiveUntil, int $userId): BillingGroupUnit
    {
        return DB::transaction(function () use ($group, $unitId, $effectiveUntil, $userId) {
            Unit::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();
            $membership = BillingGroupUnit::query()->where('billing_group_id', $group->id)->where('unit_id', $unitId)->whereNull('effective_until')->lockForUpdate()->firstOrFail();
            if (Carbon::parse($effectiveUntil)->lt($membership->effective_from)) {
                throw ValidationException::withMessages(['effective_until' => ['Tanggal berakhir tidak boleh sebelum tanggal mulai keanggotaan.']]);
            }
            $membership->forceFill(['effective_until' => $effectiveUntil, 'removed_by' => $userId])->save();
            $this->auditService->log('billing_group_unit_removed', 'billing-groups', 'REMOVE_UNIT', $group, [], ['unit_id' => $unitId, 'effective_until' => $effectiveUntil]);

            return $membership->refresh();
        });
    }

    public function transferUnits(BillingGroup $from, BillingGroup $to, array $unitIds, string $effectiveFrom, int $userId): array
    {
        return DB::transaction(function () use ($from, $to, $unitIds, $effectiveFrom, $userId) {
            $unitIds = array_values(array_unique($unitIds));
            Unit::query()->whereIn('id', $unitIds)->orderBy('id')->lockForUpdate()->get();
            BillingGroup::query()->whereIn('id', [$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
            if ($from->is($to) || ! $to->is_active) {
                throw ValidationException::withMessages(['billing_group_id' => ['Pilih grup tujuan lain yang aktif.']]);
            }
            $newStart = Carbon::parse($effectiveFrom)->startOfDay();
            $closed = [];
            foreach ($unitIds as $unitId) {
                $current = BillingGroupUnit::query()->where('billing_group_id', $from->id)->where('unit_id', $unitId)
                    ->whereDate('effective_from', '<', $newStart)->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $newStart))
                    ->lockForUpdate()->first();
                if (! $current) {
                    throw ValidationException::withMessages(['unit_ids' => ["Unit {$unitId} tidak memiliki membership aktif pada grup asal untuk tanggal transfer."]]);
                }
                if (Carbon::parse($current->effective_from)->gte($newStart)) {
                    throw ValidationException::withMessages(['effective_from' => ['Tanggal transfer harus setelah tanggal mulai membership saat ini.']]);
                }
                $current->forceFill(['effective_until' => $newStart->copy()->subDay()->toDateString(), 'removed_by' => $userId])->save();
                $closed[] = $current;
            }
            foreach ($unitIds as $unitId) {
                $this->assertNoMembershipOverlap($unitId, $newStart->toDateString());
            }
            foreach ($unitIds as $unitId) {
                BillingGroupUnit::query()->create(['billing_group_id' => $to->id, 'unit_id' => $unitId, 'effective_from' => $newStart->toDateString(), 'assigned_by' => $userId]);
            }
            $this->auditService->log('billing_group_units_transferred', 'billing-groups', 'TRANSFER_UNITS', $to, ['from_group_id' => $from->id], ['to_group_id' => $to->id, 'unit_ids' => $unitIds, 'effective_from' => $newStart->toDateString()]);
            $this->auditService->log('billing_group_units_transferred', 'billing-groups', 'TRANSFER_UNITS', $from, ['to_group_id' => $to->id], ['from_group_id' => $from->id, 'unit_ids' => $unitIds, 'effective_from' => $newStart->toDateString()]);

            return $closed;
        });
    }

    public function deactivate(BillingGroup $group, int $userId): BillingGroup
    {
        return DB::transaction(function () use ($group, $userId) {
            $group = BillingGroup::query()->whereKey($group->id)->lockForUpdate()->firstOrFail();
            $group->forceFill(['is_active' => false, 'updated_by' => $userId])->save();
            $this->auditService->log('billing_group_deactivated', 'billing-groups', 'DEACTIVATE', $group, ['is_active' => true], ['is_active' => false]);

            return $group;
        });
    }

    private function assertNoMembershipOverlap(string $unitId, string $effectiveFrom, ?int $ignoreId = null): void
    {
        $overlap = BillingGroupUnit::query()->where('unit_id', $unitId)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveFrom))
            ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages(['unit_ids' => ["Unit {$unitId} sudah memiliki Billing Group pada tanggal efektif tersebut."]]);
        }
    }
}