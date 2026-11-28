<?php

namespace Tests\Feature;

use App\Models\BillingGroup;
use App\Models\BillingGroupUnit;
use App\Models\Cluster;
use App\Models\Unit;
use Database\Seeders\BillingGroupSeeder;
use Database\Seeders\EstateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingGroupSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_parser_matches_expected_group_counts_and_preserves_string_ids(): void
    {
        $groups = app(BillingGroupSeeder::class)->readSourceGroups(base_path('docs/pengelompokan_unit_berdasarkan_nominal_ipkl.md'));

        $this->assertSame([
            'BG-200' => 74,
            'BG-250' => 53,
            'BG-300' => 47,
            'BG-350' => 44,
            'BG-500' => 1,
        ], collect($groups)->map(fn (array $group) => count($group['unit_ids']))->all());
        $allIds = collect($groups)->flatMap(fn (array $group) => $group['unit_ids']);
        $this->assertCount(219, $allIds);
        $this->assertCount(219, $allIds->unique());
        $this->assertContains('00130', $groups['BG-350']['unit_ids']);
    }

    public function test_seed_reports_missing_ids_and_continues_with_available_units(): void
    {
        $this->seed(EstateSeeder::class);
        $groups = app(BillingGroupSeeder::class)->readSourceGroups(base_path('docs/pengelompokan_unit_berdasarkan_nominal_ipkl.md'));
        $validUnitId = $groups['BG-200']['unit_ids'][0];
        $clusterId = Cluster::query()->value('id');
        $unit = Unit::factory()->create([
            'id' => $validUnitId,
            'cluster_id' => $clusterId,
        ]);

        $this->artisan('db:seed', ['--class' => BillingGroupSeeder::class])
            ->expectsOutputToContain('ID sumber tidak ditemukan')
            ->assertExitCode(0);

        $this->assertSame(5, BillingGroup::query()->count());
        $this->assertSame(1, BillingGroupUnit::query()->count());
        $membership = BillingGroupUnit::query()->with('billingGroup')->firstOrFail();
        $this->assertSame($validUnitId, $membership->unit_id);
        $this->assertSame('BG-200', $membership->billingGroup->code);
        $this->assertSame($clusterId, $unit->fresh()->cluster_id);
    }

    public function test_seed_maps_all_units_idempotently_without_changing_cluster_relations(): void
    {
        $this->seed(EstateSeeder::class);
        $clusterId = Cluster::query()->value('id');
        $groups = app(BillingGroupSeeder::class)->readSourceGroups(base_path('docs/pengelompokan_unit_berdasarkan_nominal_ipkl.md'));
        $allIds = collect($groups)->flatMap(fn (array $group) => $group['unit_ids']);
        foreach ($allIds as $unitId) {
            Unit::factory()->create(['id' => $unitId, 'cluster_id' => $clusterId]);
        }
        $originalClusters = Unit::query()->whereIn('id', $allIds)->pluck('cluster_id', 'id')->all();

        $seeder = app(BillingGroupSeeder::class);
        $seeder->run();
        $seeder->run();

        $this->assertSame(5, BillingGroup::query()->count());
        $this->assertSame(219, BillingGroupUnit::query()->count());
        foreach ([
            'BG-200' => [200000, 74],
            'BG-250' => [250000, 53],
            'BG-300' => [300000, 47],
            'BG-350' => [350000, 44],
            'BG-500' => [500000, 1],
        ] as $code => [$fee, $expectedCount]) {
            $group = BillingGroup::query()->where('code', $code)->firstOrFail();
            $this->assertSame((float) $fee, (float) $group->monthly_fee);
            $this->assertSame($expectedCount, $group->units()->count());
            $this->assertSame($expectedCount, $group->memberships()->count());
        }

        $this->assertSame($originalClusters, Unit::query()->whereIn('id', $allIds)->pluck('cluster_id', 'id')->all());
        $this->assertSame(0, BillingGroupUnit::query()
            ->whereIn('unit_id', $allIds)
            ->whereHas('billingGroup', fn ($query) => $query->where('is_active', true))
            ->select('unit_id')->groupBy('unit_id')->havingRaw('COUNT(DISTINCT billing_group_id) > 1')->count());
    }
}