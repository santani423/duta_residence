<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AuditLog;
use App\Models\BillingGroup;
use App\Models\BillingGroupUnit;
use App\Models\Unit;
use App\Services\BillingGroupService;
use App\Services\BillingRateResolver;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BillingGroupController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = BillingGroup::query()->withCount(['memberships as active_members_count' => fn ($membership) => $membership
            ->whereDate('effective_from', '<=', today())
            ->where(fn ($date) => $date->whereNull('effective_until')->orWhereDate('effective_until', '>=', today()))])
            ->when($request->filled('status'), fn ($builder) => $builder->where('is_active', $request->input('status') === 'active'))
            ->when($request->filled('search'), fn ($builder) => $builder->where(fn ($search) => $search->where('code', 'like', '%'.$request->input('search').'%')->orWhere('name', 'like', '%'.$request->input('search').'%')))
            ->orderBy('name');

        $page = $query->paginate(min(max((int) $request->input('per_page', 15), 1), 100));
        $effectiveFees = $this->effectiveFees($page->getCollection()->pluck('id'));
        $page->setCollection($page->getCollection()->map(function (BillingGroup $group) {
            return $group;
        })->map(function (BillingGroup $group) use ($effectiveFees) {
            $group->setAttribute('effective_monthly_fee', $effectiveFees[$group->id] ?? (float) $group->monthly_fee);
            $group->setAttribute('active_monthly_total', $group->is_active ? $group->active_members_count * (float) $group->effective_monthly_fee : 0);

            return $group;
        }));

        return $this->paginated($page, 'Data Billing Group berhasil ditemukan.', [
            'summary' => $this->summaryData(),
        ]);
    }

    public function summary()
    {
        return $this->success($this->summaryData());
    }

    public function store(Request $request, BillingGroupService $service)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'alpha_dash', Rule::unique('billing_groups', 'code')],
            'name' => ['required', 'string', 'max:120'],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'rate_effective_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.today()->startOfMonth()->toDateString()],
            'rate_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $group = $service->create($data, (int) $request->user()->id);

        return $this->success($group->load('rateHistories'), 'Billing Group berhasil dibuat.', 201);
    }

    public function show(BillingGroup $billingGroup)
    {
        $billingGroup->loadCount(['memberships as active_members_count' => fn ($query) => $query
            ->whereDate('effective_from', '<=', today())
            ->where(fn ($date) => $date->whereNull('effective_until')->orWhereDate('effective_until', '>=', today()))])
            ->load(['rateHistories.changedBy', 'creator', 'updater']);
        $billingGroup->setAttribute('effective_monthly_fee', $this->effectiveFees(collect([$billingGroup->id]))[$billingGroup->id] ?? (float) $billingGroup->monthly_fee);

        return $this->success($billingGroup);
    }

    public function update(Request $request, BillingGroup $billingGroup, BillingGroupService $service)
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30', 'alpha_dash', Rule::unique('billing_groups', 'code')->ignore($billingGroup->id)],
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'monthly_fee' => ['sometimes', 'required', 'numeric', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'rate_effective_from' => ['nullable', 'date_format:Y-m-d'],
            'rate_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        if (array_key_exists('monthly_fee', $data) && (float) $data['monthly_fee'] !== (float) $billingGroup->monthly_fee) {
            abort(422, 'Gunakan endpoint perubahan tarif agar histori tarif tercatat.');
        }
        $group = $service->update($billingGroup, $data, (int) $request->user()->id);

        return $this->success($group, 'Billing Group berhasil diperbarui.');
    }

    public function destroy(Request $request, BillingGroup $billingGroup, BillingGroupService $service)
    {
        $group = $service->deactivate($billingGroup, (int) $request->user()->id);

        return $this->success($group, 'Billing Group dinonaktifkan. Histori tetap tersimpan.');
    }

    public function members(Request $request, BillingGroup $billingGroup)
    {
        $query = BillingGroupUnit::query()->with(['unit.cluster', 'unit.resident', 'unit.tenantResident'])
            ->where('billing_group_id', $billingGroup->id)
            ->when($request->boolean('current_only'), fn ($builder) => $builder->whereNull('effective_until'))
            ->orderByDesc('effective_from');

        return $this->paginated($query->paginate(min(max((int) $request->input('per_page', 20), 1), 100)));
    }

    public function assignUnits(Request $request, BillingGroup $billingGroup, BillingGroupService $service)
    {
        $data = $request->validate([
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'string', 'distinct', 'exists:units,id'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->startOfMonth()->toDateString()],
        ]);
        $memberships = $service->assignUnits($billingGroup, $data['unit_ids'], $data['effective_from'], (int) $request->user()->id);

        return $this->success($memberships, 'Unit berhasil ditambahkan ke Billing Group.', 201);
    }

    public function removeUnit(Request $request, BillingGroup $billingGroup, string $unitId, BillingGroupService $service)
    {
        $data = $request->validate([
            'effective_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->startOfMonth()->toDateString()],
        ]);
        $membership = $service->removeUnit($billingGroup, $unitId, $data['effective_until'], (int) $request->user()->id);

        return $this->success($membership, 'Keanggotaan unit diakhiri dan histori dipertahankan.');
    }

    public function transferUnits(Request $request, BillingGroup $billingGroup, BillingGroupService $service)
    {
        $data = $request->validate([
            'to_billing_group_id' => ['required', 'integer', 'exists:billing_groups,id'],
            'unit_ids' => ['required', 'array', 'min:1', 'max:500'],
            'unit_ids.*' => ['required', 'string', 'distinct', 'exists:units,id'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->startOfMonth()->toDateString()],
        ]);
        $to = BillingGroup::query()->findOrFail($data['to_billing_group_id']);
        $closed = $service->transferUnits($billingGroup, $to, $data['unit_ids'], $data['effective_from'], (int) $request->user()->id);

        return $this->success($closed, 'Unit berhasil dipindahkan ke Billing Group tujuan.');
    }

    public function changeRate(Request $request, BillingGroup $billingGroup, BillingGroupService $service)
    {
        $data = $request->validate([
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->startOfMonth()->toDateString()],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $history = $service->changeRate($billingGroup, (float) $data['monthly_fee'], $data['effective_from'], $data['reason'], (int) $request->user()->id);

        return $this->success($history->load('changedBy'), 'Tarif baru dijadwalkan. Tagihan yang sudah dibuat tidak berubah.', 201);
    }

    public function rateHistories(BillingGroup $billingGroup)
    {
        return $this->success($billingGroup->rateHistories()->with('changedBy')->get());
    }

    public function activities(BillingGroup $billingGroup)
    {
        $activities = AuditLog::query()->where('module', 'billing-groups')
            ->where('entity_type', BillingGroup::class)
            ->where('entity_id', $billingGroup->id)
            ->latest('created_at')->paginate(30);

        return $this->paginated($activities);
    }

    public function availableUnits(Request $request, BillingRateResolver $resolver)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'cluster_id' => ['nullable', 'string', 'exists:clusters,id'],
            'block' => ['nullable', 'string', 'max:20'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $effective = $data['effective_from'];
        $query = Unit::query()->with(['cluster', 'resident', 'tenantResident'])
            ->where('status_id', 'AK')
            ->whereDoesntHave('billingGroupMemberships', fn ($membership) => $membership->where(fn ($date) => $date->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effective)))
            ->when($request->filled('cluster_id'), fn ($builder) => $builder->where('cluster_id', $data['cluster_id']))
            ->when($request->filled('block'), fn ($builder) => $builder->where('block', 'like', '%'.$data['block'].'%'))
            ->when($request->filled('search'), fn ($builder) => $builder->where(fn ($search) => $search->where('id', 'like', '%'.$data['search'].'%')->orWhere('block', 'like', '%'.$data['search'].'%')->orWhereHas('resident', fn ($owner) => $owner->where('name', 'like', '%'.$data['search'].'%'))->orWhereHas('tenantResident', fn ($owner) => $owner->where('name', 'like', '%'.$data['search'].'%'))))
            ->orderBy('cluster_id')->orderBy('block')->orderBy('lot_number');
        $page = $query->paginate((int) ($data['per_page'] ?? 20));
        $period = \Illuminate\Support\Carbon::parse($effective)->startOfMonth();
        $resolved = $resolver->resolveMany(collect($page->items()), $period);
        $page->setCollection(collect($page->items())->map(fn (Unit $unit) => [
            'id' => $unit->id,
            'cluster_id' => $unit->cluster_id,
            'cluster_name' => $unit->cluster?->name,
            'block' => $unit->block,
            'lot_number' => $unit->lot_number,
            'owner_name' => $unit->tenantResident?->name ?? $unit->resident?->name,
            'cluster_fee' => $resolved[$unit->id]['cluster_fee'],
            'applied_fee' => $resolved[$unit->id]['applied_fee'],
            'rate_source' => $resolved[$unit->id]['rate_source'],
        ]));

        return $this->paginated($page);
    }

    private function summaryData(): array
    {
        $groups = BillingGroup::query()->withCount(['memberships as active_members_count' => fn ($membership) => $membership
            ->whereDate('effective_from', '<=', today())
            ->where(fn ($date) => $date->whereNull('effective_until')->orWhereDate('effective_until', '>=', today()))])
            ->get();
        $active = $groups->where('is_active', true);
        $effectiveFees = $this->effectiveFees($active->pluck('id'));

        return [
            'total_groups' => $groups->count(),
            'active_groups' => $active->count(),
            'units_in_groups' => $active->sum('active_members_count'),
            'monthly_total' => $active->sum(fn (BillingGroup $group) => $group->active_members_count * (float) ($effectiveFees[$group->id] ?? $group->monthly_fee)),
        ];
    }

    private function effectiveFees($groupIds): array
    {
        $histories = \App\Models\BillingGroupRateHistory::query()
            ->whereIn('billing_group_id', $groupIds)
            ->orderBy('effective_from')
            ->orderBy('id')
            ->get()
            ->groupBy('billing_group_id');

        return $histories->mapWithKeys(function ($groupHistories, $groupId) {
            $effective = $groupHistories->filter(fn ($history) => $history->effective_from->lte(today()))->last();
            $selected = $effective ?? $groupHistories->first();

            return [$groupId => (float) $selected->new_fee];
        })->all();
    }
}