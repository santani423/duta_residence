<?php

namespace Tests\Feature;

use App\Models\BillingGroup;
use App\Models\BillingGroupRateHistory;
use App\Models\BillingGroupUnit;
use App\Models\Billing;
use App\Models\Cluster;
use App\Models\ClusterRateSchedule;
use App\Models\Resident;
use App\Models\Unit;
use App\Models\User;
use App\Services\BillingGroupService;
use App\Services\BillingService;
use Database\Seeders\EstateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillingGroupServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EstateSeeder::class);
        $this->user = User::factory()->create(['is_active' => true]);
        $cluster = Cluster::query()->create(['id' => 'GX', 'name' => 'Group Test', 'monthly_rate' => 100000, 'is_active' => true]);
        $this->unit = Unit::factory()->create(['cluster_id' => $cluster->id, 'resident_id' => Resident::factory()->create()->id]);
    }

    public function test_create_records_initial_rate_history(): void
    {
        $group = app(BillingGroupService::class)->create([
            'code' => 'BG-SERVICE-01',
            'name' => 'Group Service',
            'monthly_fee' => 300000,
            'is_active' => true,
            'rate_effective_from' => '2026-12-01',
            'rate_reason' => 'Tarif awal',
        ], (int) $this->user->id);

        $history = BillingGroupRateHistory::query()->where('billing_group_id', $group->id)->firstOrFail();
        $this->assertNull($history->old_fee);
        $this->assertSame('300000.00', $history->new_fee);
        $this->assertSame('2026-12-01', $history->effective_from->toDateString());
        $this->assertSame('Tarif awal', $history->reason);
    }

    public function test_rate_change_keeps_effective_history_and_does_not_rewrite_old_history(): void
    {
        $group = app(BillingGroupService::class)->create([
            'code' => 'BG-SERVICE-02',
            'name' => 'Rate History Group',
            'monthly_fee' => 300000,
            'is_active' => true,
            'rate_effective_from' => '2026-11-01',
            'rate_reason' => 'Tarif awal',
        ], (int) $this->user->id);

        app(BillingGroupService::class)->changeRate($group, 400000, '2027-01-01', 'Penyesuaian tarif', (int) $this->user->id);

        $this->assertSame(2, BillingGroupRateHistory::query()->where('billing_group_id', $group->id)->count());
        $history = BillingGroupRateHistory::query()->where('billing_group_id', $group->id)->orderByDesc('id')->firstOrFail();
        $this->assertSame('300000.00', $history->old_fee);
        $this->assertSame('400000.00', $history->new_fee);
        $this->assertSame('2027-01-01', $history->effective_from->toDateString());
        $this->assertSame('Penyesuaian tarif', $history->reason);
        $this->assertSame('400000.00', $group->fresh()->monthly_fee);
    }

    public function test_overlapping_membership_is_rejected_and_old_membership_is_kept(): void
    {
        $service = app(BillingGroupService::class);
        $first = $service->create(['code' => 'BG-SERVICE-03', 'name' => 'First', 'monthly_fee' => 200000, 'is_active' => true], (int) $this->user->id);
        $second = $service->create(['code' => 'BG-SERVICE-04', 'name' => 'Second', 'monthly_fee' => 250000, 'is_active' => true], (int) $this->user->id);
        $service->assignUnits($first, [$this->unit->id], '2026-12-01', (int) $this->user->id);

        try {
            $service->assignUnits($second, [$this->unit->id], '2027-01-01', (int) $this->user->id);
            $this->fail('Expected membership overlap validation failure.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('unit_ids', $exception->errors());
        }

        $this->assertDatabaseCount('billing_group_units', 1);
        $membership = BillingGroupUnit::query()->firstOrFail();
        $this->assertSame($first->id, $membership->billing_group_id);
        $this->assertSame('2026-12-01', $membership->effective_from->toDateString());
        $this->assertNull($membership->effective_until);
    }

    public function test_removing_unit_closes_membership_without_deleting_it(): void
    {
        $service = app(BillingGroupService::class);
        $group = $service->create(['code' => 'BG-SERVICE-05', 'name' => 'Removal Group', 'monthly_fee' => 200000, 'is_active' => true], (int) $this->user->id);
        $service->assignUnits($group, [$this->unit->id], '2026-12-01', (int) $this->user->id);

        $service->removeUnit($group, $this->unit->id, '2027-01-31', (int) $this->user->id);

        $this->assertDatabaseCount('billing_group_units', 1);
        $membership = BillingGroupUnit::query()->firstOrFail();
        $this->assertSame($group->id, $membership->billing_group_id);
        $this->assertSame('2027-01-31', $membership->effective_until->toDateString());
        $this->assertSame($this->user->id, $membership->removed_by);
    }

    public function test_monthly_billing_keeps_the_group_rate_snapshot_when_the_group_rate_changes(): void
    {
        $period = now()->startOfMonth()->addMonthNoOverflow();
        ClusterRateSchedule::query()->create([
            'cluster_id' => $this->unit->cluster_id,
            'effective_date' => '2026-01-01',
            'rate' => 100000,
            'is_active' => true,
        ]);
        $groupService = app(BillingGroupService::class);
        $group = $groupService->create([
            'code' => 'BG-SERVICE-06',
            'name' => 'Snapshot Group',
            'monthly_fee' => 300000,
            'is_active' => true,
            'rate_effective_from' => $period->toDateString(),
            'rate_reason' => 'Tarif awal',
        ], (int) $this->user->id);
        $groupService->assignUnits($group, [$this->unit->id], $period->toDateString(), (int) $this->user->id);

        $billing = app(BillingService::class)->prepareMonthly($period->year, $period->month, (int) $this->user->id)->firstOrFail();
        $this->assertSame(300000.0, (float) $billing->amount);
        $this->assertSame($group->id, $billing->billing_group_id);
        $this->assertSame('billing_group', $billing->rate_source);
        $this->assertSame(100000.0, (float) $billing->base_fee);
        $this->assertSame(300000.0, (float) $billing->applied_fee);
        $this->assertSame($group->name, $billing->rate_snapshot['billing_group_name']);

        $groupService->changeRate($group, 400000, $period->copy()->addMonthNoOverflow()->toDateString(), 'Tarif periode berikutnya', (int) $this->user->id);
        $this->assertSame(300000.0, (float) $billing->fresh()->amount);
        $this->assertSame(300000.0, (float) $billing->fresh()->rate_snapshot['applied_fee']);
        $this->assertSame(1, Billing::query()->where('unit_id', $this->unit->id)->count());
    }

    public function test_backdated_billing_uses_and_snapshots_the_effective_group_rate(): void
    {
        $period = now()->startOfMonth()->subMonthNoOverflow();
        ClusterRateSchedule::query()->create([
            'cluster_id' => $this->unit->cluster_id,
            'effective_date' => $period->copy()->subMonthNoOverflow()->toDateString(),
            'rate' => 100000,
            'is_active' => true,
        ]);
        $groupService = app(BillingGroupService::class);
        $group = $groupService->create([
            'code' => 'BG-SERVICE-07',
            'name' => 'Backdated Snapshot Group',
            'monthly_fee' => 325000,
            'is_active' => true,
            'rate_effective_from' => $period->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(),
            'rate_reason' => 'Tarif awal',
        ], (int) $this->user->id);
        $groupService->assignUnits($group, [$this->unit->id], $period->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), (int) $this->user->id);

        $billing = app(BillingService::class)->prepareBack($this->unit, $period->year, $period->month, (int) $this->user->id);

        $this->assertSame(325000.0, (float) $billing->amount);
        $this->assertSame($group->id, $billing->billing_group_id);
        $this->assertSame('billing_group', $billing->rate_source);
        $this->assertSame(325000.0, (float) $billing->rate_snapshot['applied_fee']);
    }
}
