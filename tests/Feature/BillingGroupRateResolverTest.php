<?php

namespace Tests\Feature;

use App\Models\BillingGroup;
use App\Models\BillingGroupRateHistory;
use App\Models\BillingGroupUnit;
use App\Models\Cluster;
use App\Models\ClusterRateSchedule;
use App\Models\Resident;
use App\Models\Unit;
use App\Services\BillingRateResolver;
use Carbon\Carbon;
use Database\Seeders\EstateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingGroupRateResolverTest extends TestCase
{
    use RefreshDatabase;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EstateSeeder::class);

        $cluster = Cluster::query()->create([
            'id' => 'BG',
            'name' => 'Billing Group Test',
            'monthly_rate' => 250000,
            'is_active' => true,
        ]);
        ClusterRateSchedule::query()->create([
            'cluster_id' => $cluster->id,
            'effective_date' => '2026-01-01',
            'rate' => 250000,
            'is_active' => true,
        ]);
        $this->unit = Unit::factory()->create([
            'cluster_id' => $cluster->id,
            'resident_id' => Resident::factory()->create()->id,
        ]);
    }

    public function test_unit_without_membership_uses_the_effective_cluster_rate(): void
    {
        $resolved = app(BillingRateResolver::class)->resolve($this->unit, Carbon::parse('2026-02-01'));

        $this->assertSame('cluster', $resolved['rate_source']);
        $this->assertNull($resolved['billing_group_id']);
        $this->assertSame(250000.0, $resolved['applied_fee']);
        $this->assertSame('BG', $resolved['rate_snapshot']['cluster_id']);
    }

    public function test_full_month_membership_uses_the_group_rate_for_its_effective_period(): void
    {
        $group = BillingGroup::query()->create([
            'code' => 'BG-RATE-01',
            'name' => 'Tarif Khusus',
            'monthly_fee' => 350000,
            'is_active' => true,
        ]);
        $history = BillingGroupRateHistory::query()->create([
            'billing_group_id' => $group->id,
            'old_fee' => null,
            'new_fee' => 350000,
            'effective_from' => '2026-02-01',
            'reason' => 'Tarif awal',
        ]);
        $membership = BillingGroupUnit::query()->create([
            'billing_group_id' => $group->id,
            'unit_id' => $this->unit->id,
            'effective_from' => '2026-02-01',
        ]);

        $resolver = app(BillingRateResolver::class);
        $february = $resolver->resolve($this->unit, Carbon::parse('2026-02-01'));
        $january = $resolver->resolve($this->unit, Carbon::parse('2026-01-01'));

        $this->assertSame('billing_group', $february['rate_source']);
        $this->assertSame($group->id, $february['billing_group_id']);
        $this->assertSame(350000.0, $february['applied_fee']);
        $this->assertSame($membership->id, $february['rate_snapshot']['membership_id']);
        $this->assertSame($history->id, $february['rate_snapshot']['rate_history_id']);
        $this->assertSame('cluster', $january['rate_source']);
        $this->assertSame(250000.0, $january['applied_fee']);
    }

    public function test_partial_period_membership_falls_back_to_cluster_rate(): void
    {
        $group = BillingGroup::query()->create([
            'code' => 'BG-RATE-02',
            'name' => 'Tarif Parsial',
            'monthly_fee' => 350000,
            'is_active' => true,
        ]);
        BillingGroupRateHistory::query()->create([
            'billing_group_id' => $group->id,
            'new_fee' => 350000,
            'effective_from' => '2026-02-01',
            'reason' => 'Tarif awal',
        ]);
        BillingGroupUnit::query()->create([
            'billing_group_id' => $group->id,
            'unit_id' => $this->unit->id,
            'effective_from' => '2026-02-15',
            'effective_until' => '2026-02-28',
        ]);

        $resolved = app(BillingRateResolver::class)->resolve($this->unit, Carbon::parse('2026-02-01'));

        $this->assertSame('cluster', $resolved['rate_source']);
        $this->assertSame(250000.0, $resolved['applied_fee']);
    }

    public function test_inactive_group_does_not_override_cluster_rate(): void
    {
        $group = BillingGroup::query()->create([
            'code' => 'BG-RATE-03',
            'name' => 'Grup Nonaktif',
            'monthly_fee' => 350000,
            'is_active' => false,
        ]);
        BillingGroupRateHistory::query()->create([
            'billing_group_id' => $group->id,
            'new_fee' => 350000,
            'effective_from' => '2026-02-01',
            'reason' => 'Tarif awal',
        ]);
        BillingGroupUnit::query()->create([
            'billing_group_id' => $group->id,
            'unit_id' => $this->unit->id,
            'effective_from' => '2026-02-01',
        ]);

        $resolved = app(BillingRateResolver::class)->resolve($this->unit, Carbon::parse('2026-02-01'));

        $this->assertSame('cluster', $resolved['rate_source']);
        $this->assertSame(250000.0, $resolved['applied_fee']);
    }
}
