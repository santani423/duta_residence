<?php

namespace Tests\Feature;

use App\Models\Cluster;
use App\Models\Resident;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\EstateSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingGroupApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EstateSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->user = User::factory()->create(['is_active' => true]);
        $this->user->givePermissionTo([
            'billing-groups.view', 'billing-groups.create', 'billing-groups.update',
            'billing-groups.delete', 'billing-groups.manage-members',
            'billing-groups.change-rate', 'billing-groups.view-history',
        ]);
        $this->withToken($this->apiTokenFor($this->user));

        $cluster = Cluster::query()->create(['id' => 'GA', 'name' => 'Group API', 'monthly_rate' => 180000, 'is_active' => true]);
        $this->unit = Unit::factory()->create([
            'cluster_id' => $cluster->id,
            'resident_id' => Resident::factory()->create()->id,
        ]);
    }

    public function test_group_crud_membership_rate_history_and_summary_endpoints(): void
    {
        $created = $this->postJson('/api/v1/billing-groups', [
            'code' => 'BG-API-01',
            'name' => 'API Test Group',
            'monthly_fee' => 350000,
            'description' => 'Testing group endpoints',
            'is_active' => true,
            'rate_effective_from' => '2026-12-01',
            'rate_reason' => 'Tarif awal',
        ])->assertCreated()->assertJsonPath('data.code', 'BG-API-01');
        $groupId = $created->json('data.id');

        $this->postJson("/api/v1/billing-groups/{$groupId}/units", [
            'unit_ids' => [$this->unit->id],
            'effective_from' => '2026-12-01',
        ])->assertCreated()->assertJsonPath('data.0.unit_id', $this->unit->id);

        $this->getJson('/api/v1/billing-groups?per_page=10')
            ->assertOk()
            ->assertJsonPath('data.0.active_members_count', 0)
            ->assertJsonPath('meta.summary.total_groups', 1);

        $this->putJson("/api/v1/billing-groups/{$groupId}/rate", [
            'monthly_fee' => 400000,
            'effective_from' => '2027-01-01',
            'reason' => 'Penyesuaian tarif',
        ])->assertCreated()->assertJsonPath('data.new_fee', '400000.00');

        $this->getJson("/api/v1/billing-groups/{$groupId}/rate-histories")
            ->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/billing-groups/{$groupId}")
            ->assertOk()->assertJsonPath('data.effective_monthly_fee', 350000);
    }

    public function test_permissions_are_enforced_on_billing_group_api(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->withToken($this->apiTokenFor($user));

        $this->getJson('/api/v1/billing-groups')->assertForbidden();
        $this->postJson('/api/v1/billing-groups', [])->assertForbidden();
    }
}
