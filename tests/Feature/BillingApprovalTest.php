<?php

namespace Tests\Feature;

use App\Models\Billing;
use App\Models\Unit;
use App\Models\User;
use Database\Seeders\EstateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BillingApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EstateSeeder::class);
    }

    private function authenticateBillingApprover(): User
    {
        Permission::findOrCreate('billings.approve');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo('billings.approve');
        $this->withToken($this->apiTokenFor($user));

        return $user;
    }

    public function test_single_approval_rejects_paid_cancelled_and_already_approved_billings(): void
    {
        $unit = Unit::factory()->create();
        $alreadyApprovedAt = now()->subDay();
        $billings = collect([
            Billing::factory()->create([
                'unit_id' => $unit->id, 'year' => 2026, 'month' => 3,
                'status_id' => Billing::STATUS_PAID, 'approved_at' => null,
            ]),
            Billing::factory()->create([
                'unit_id' => $unit->id, 'year' => 2026, 'month' => 4,
                'status_id' => Billing::STATUS_CANCELLED, 'approved_at' => null,
            ]),
            Billing::factory()->create([
                'unit_id' => $unit->id, 'year' => 2026, 'month' => 5,
                'status_id' => Billing::STATUS_UNPAID, 'approved_at' => $alreadyApprovedAt,
            ]),
        ]);
        $this->authenticateBillingApprover();

        foreach ($billings as $billing) {
            $this->postJson("/api/v1/billings/{$billing->id}/approve", [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('billing');
        }

        $this->assertNull($billings[0]->fresh()->approved_at);
        $this->assertNull($billings[1]->fresh()->approved_at);
        $this->assertSame($alreadyApprovedAt->toDateTimeString(), $billings[2]->fresh()->approved_at->toDateTimeString());
    }

    public function test_batch_approval_is_atomic_when_one_billing_is_not_approvable(): void
    {
        $unit = Unit::factory()->create();
        $this->authenticateBillingApprover();

        $invalidCases = [
            [6, Billing::STATUS_PAID, null],
            [7, Billing::STATUS_CANCELLED, null],
            [8, Billing::STATUS_UNPAID, now()->subDay()],
        ];

        foreach ($invalidCases as [$month, $statusId, $approvedAt]) {
            $pending = Billing::factory()->create([
                'unit_id' => $unit->id, 'year' => 2026, 'month' => $month + 3,
                'status_id' => Billing::STATUS_UNPAID, 'approved_at' => null,
            ]);
            $invalid = Billing::factory()->create([
                'unit_id' => $unit->id, 'year' => 2026, 'month' => $month,
                'status_id' => $statusId, 'approved_at' => $approvedAt,
            ]);

            $this->postJson('/api/v1/billings/approve-batch', [
                'billing_ids' => [$pending->id, $invalid->id],
            ])->assertUnprocessable()->assertJsonValidationErrors('billing');

            $this->assertNull($pending->fresh()->approved_at);
            $this->assertEquals($approvedAt?->toDateTimeString(), $invalid->fresh()->approved_at?->toDateTimeString());
        }
    }

    public function test_batch_approval_approves_all_pending_billings_together(): void
    {
        $unit = Unit::factory()->create();
        $billings = collect([6, 7])->map(fn (int $month) => Billing::factory()->create([
            'unit_id' => $unit->id,
            'year' => 2026,
            'month' => $month,
            'status_id' => Billing::STATUS_UNPAID,
            'approved_at' => null,
        ]));
        $user = $this->authenticateBillingApprover();

        $this->postJson('/api/v1/billings/approve-batch', [
            'billing_ids' => $billings->pluck('id')->all(),
            'approval_notes' => 'Data tagihan sudah diperiksa.',
        ])->assertOk()->assertJsonCount(2, 'data');

        foreach ($billings as $billing) {
            $this->assertDatabaseHas('billings', [
                'id' => $billing->id,
                'approved_by' => $user->id,
                'approval_notes' => 'Data tagihan sudah diperiksa.',
            ]);
            $this->assertNotNull($billing->fresh()->approved_at);
        }
    }
}