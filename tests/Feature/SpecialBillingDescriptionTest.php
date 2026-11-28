<?php

namespace Tests\Feature;

use App\Models\Billing;
use App\Models\Unit;
use App\Models\User;
use App\Services\BillingService;
use Database\Seeders\EstateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SpecialBillingDescriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EstateSeeder::class);
    }

    private function authorizedUser(): User
    {
        Permission::findOrCreate('billings.prepare-special');
        Permission::findOrCreate('billings.view');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo(['billings.prepare-special', 'billings.view']);

        return $user;
    }

    private function authenticateAuthorizedUser(): void
    {
        $this->withToken($this->apiTokenFor($this->authorizedUser()));
    }

    public function test_special_billing_requires_and_persists_a_description(): void
    {
        $unit = Unit::factory()->create();
        $this->authenticateAuthorizedUser();
        $payload = [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 11,
            'amount' => 500000,
        ];

        $this->postJson('/api/v1/billings/prepare-special', $payload + ['description' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->postJson('/api/v1/billings/prepare-special', $payload + ['description' => 'Iuran kebersihan tambahan'])
            ->assertCreated()
            ->assertJsonPath('data.description', 'Iuran kebersihan tambahan')
            ->assertJsonPath('data.billing_type', 'special');

        $this->getJson('/api/v1/billings?unit_id='.$unit->id)
            ->assertOk()
            ->assertJsonPath('data.0.description', 'Iuran kebersihan tambahan');

        $this->assertDatabaseHas('billings', [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 11,
            'billing_type' => 'special',
            'description' => 'Iuran kebersihan tambahan',
        ]);
    }

    public function test_billing_list_can_be_filtered_by_approval_status(): void
    {
        $unit = Unit::factory()->create();
        $pending = Billing::factory()->create([
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 1,
            'status_id' => Billing::STATUS_UNPAID,
            'approved_at' => null,
        ]);
        $approved = Billing::factory()->create([
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'status_id' => Billing::STATUS_UNPAID,
            'approved_at' => now(),
        ]);
        $this->authenticateAuthorizedUser();

        $this->getJson('/api/v1/billings?approval_status=pending&per_page=50')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $pending->id);

        $this->getJson('/api/v1/billings?approval_status=approved&per_page=50')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $approved->id);
    }

    public function test_special_billings_can_coexist_with_regular_and_other_distinct_special_billings(): void
    {
        $unit = Unit::factory()->create();
        $regular = Billing::factory()->create([
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'billing_type' => 'regular',
        ]);
        $this->authenticateAuthorizedUser();

        $this->postJson('/api/v1/billings/prepare-special', [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'amount' => 1000,
            'description' => 'Biaya kebersihan tambahan',
        ])->assertCreated()->assertJsonPath('data.billing_type', 'special');

        $this->postJson('/api/v1/billings/prepare-special', [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'amount' => 2000,
            'description' => 'Biaya keamanan tambahan',
        ])->assertCreated();

        $this->postJson('/api/v1/billings/prepare-special', [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'amount' => 1000,
            'description' => 'Biaya kebersihan tambahan',
        ])->assertUnprocessable()->assertJsonValidationErrors('description');

        $this->assertDatabaseHas('billings', ['id' => $regular->id]);
        $this->assertDatabaseCount('billings', 3);
    }

    public function test_monthly_generation_still_creates_regular_billing_when_special_billing_exists(): void
    {
        $unit = Unit::factory()->create();
        $user = $this->authorizedUser();
        $service = app(BillingService::class);

        $service->prepareSpecial($unit, 2026, 2, 1000, 'Biaya tambahan', $user->id);
        $service->prepareMonthly(2026, 2, $user->id);

        $this->assertDatabaseHas('billings', [
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => 2,
            'billing_type' => 'regular',
        ]);
        $this->assertDatabaseCount('billings', 2);
    }

    public function test_special_billing_description_can_be_updated_and_returned(): void
    {
        $billing = Billing::factory()->create([
            'unit_id' => Unit::factory()->create()->id,
            'billing_type' => 'special',
            'description' => 'Keterangan lama',
        ]);
        $this->authenticateAuthorizedUser();

        $this->putJson("/api/v1/billings/{$billing->id}/special-description", [
            'description' => '   ',
        ])->assertUnprocessable()->assertJsonValidationErrors('description');

        $this->putJson("/api/v1/billings/{$billing->id}/special-description", [
            'description' => 'Keterangan diperbarui',
        ])->assertOk()->assertJsonPath('data.description', 'Keterangan diperbarui');

        $this->assertDatabaseHas('billings', [
            'id' => $billing->id,
            'description' => 'Keterangan diperbarui',
        ]);
    }

    public function test_description_update_does_not_apply_to_non_special_billings(): void
    {
        $billing = Billing::factory()->create([
            'unit_id' => Unit::factory()->create()->id,
            'billing_type' => 'regular',
        ]);
        $this->authenticateAuthorizedUser();

        $this->putJson("/api/v1/billings/{$billing->id}/special-description", [
            'description' => 'Tidak boleh diterapkan',
        ])->assertNotFound();

        $this->assertDatabaseHas('billings', [
            'id' => $billing->id,
            'description' => null,
        ]);
    }
}