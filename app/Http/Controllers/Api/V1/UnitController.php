<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Billing;
use App\Models\Cluster;
use App\Models\DiscountRule;
use App\Models\PaymentGatewaySetting;
use App\Models\PropertyType;
use App\Models\Unit;
use App\Services\AuditService;
use App\Services\BillingRateResolver;
use App\Services\ClusterCodeService;
use App\Services\CollectorAssignmentService;
use App\Services\DiscountService;
use App\Services\PenaltyService;
use App\Services\UnitCodeGeneratorService;
use App\Services\UnitOwnershipSyncService;
use App\Services\UnitVaNumberService;
use App\Support\UnitFilters;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UnitController extends Controller
{
    use ApiResponse;

    public function index(Request $request, CollectorAssignmentService $assignmentService)
    {
        $query = Unit::query()
            ->with(['cluster', 'propertyType', 'status', 'occupancy', 'resident'])
            ->search($request->query('search'))
            ->matchingFilters(UnitFilters::from($request))
            ->when($request->query('status_id'), fn ($q, $value) => $q->where('status_id', $value))
            ->when($request->query('property_type_id'), function ($q, $value) {
                $ids = array_values(array_unique(array_map(
                    fn ($id) => PropertyType::normalizeId($id),
                    is_array($value) ? $value : explode(',', $value),
                )));

                return count($ids) > 1 ? $q->whereIn('property_type_id', $ids) : $q->where('property_type_id', $ids[0]);
            })
            ->occupancyStatus($request->query('occupancy_status'))
            ->when($request->query('lot_number'), fn ($q, $value) => $q->where('lot_number', 'like', "%{$value}%"))
            ->when($request->boolean('unassigned'), fn ($q) => $q->whereNull('resident_id'));

        if ($request->user()->hasRole('collector')) {
            $query->whereIn('id', $assignmentService->unitIdsFor($request->user()));
        }

        return $this->paginated($query->orderBy('cluster_id')->orderBy('block')->paginate($request->integer('per_page', 15)));
    }

    /**
     * Daftar blok (unik, terurut) untuk dropdown filter Blok yang bergantung pada Cluster.
     * Kolektor hanya melihat blok dari unit yang ditugaskan kepadanya, sama seperti index().
     */
    public function blocks(Request $request, CollectorAssignmentService $assignmentService)
    {
        $query = Unit::query()
            ->whereNotNull('block')
            ->where('block', '!=', '')
            ->when($request->query('cluster_id'), fn ($q, $value) => $q->where('cluster_id', $value));

        if ($request->user()->hasRole('collector')) {
            $query->whereIn('id', $assignmentService->unitIdsFor($request->user()));
        }

        $blocks = $query->distinct()->pluck('block')
            ->map(fn ($block) => trim($block))
            ->unique(fn ($block) => mb_strtolower($block))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return $this->success($blocks);
    }

    public function store(Request $request, AuditService $auditService, UnitOwnershipSyncService $ownershipSync, UnitCodeGeneratorService $codeGenerator)
    {
        $data = $this->validateUnit($request);
        $data['created_by'] = $request->user()->id;

        if (($data['status_id'] ?? null) === 'AK' && empty($data['handover_date'])) {
            $data['handover_date'] = now()->toDateString();
        }

        // Unit yang langsung dibuat dengan penghuni/customer terkait ditandai Booked, sama
        // seperti saat penghuni ditautkan belakangan (lihat update()).
        if (! empty($data['resident_id'] ?? null)) {
            $data['occupancy_id'] = Unit::OCCUPANCY_BOOKED_ID;
        }

        // Menghasilkan kode unit lalu menyimpannya dikunci per cluster (lihat
        // UnitCodeGeneratorService), tapi tetap dibungkus retry di sini sebagai jaring
        // pengaman kedua: kalau dua request tetap berhasil menghitung nomor urut yang
        // sama (mis. driver DB yang tidak mendukung row lock), unique constraint pada
        // primary key units.id akan menolak insert-nya dan kita coba lagi dengan nomor
        // berikutnya alih-alih gagal total.
        $attempts = 0;

        do {
            $attempts++;

            try {
                $unit = DB::transaction(function () use ($data, $codeGenerator) {
                    $data['id'] = $codeGenerator->generate($data['cluster_id']);

                    return Unit::query()->create($data);
                });
                break;
            } catch (QueryException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }

                // $e->getMessage() also has the full SQL (with every column, "lot_number"
                // included) appended by Laravel for debugging, so it can't be used to tell
                // which constraint failed. The raw driver message in errorInfo[2] only
                // names the columns/index actually violated: SQLite says "UNIQUE constraint
                // failed: units.cluster_id, units.block, units.lot_number" and MySQL's key
                // name is "units_cluster_id_block_lot_number_unique" - both mention
                // "lot_number" only for that composite constraint, never for a plain
                // primary-key (units.id / PRIMARY) collision.
                $driverMessage = $e->errorInfo[2] ?? '';

                if (str_contains($driverMessage, 'lot_number')) {
                    $this->assertLotNumberAvailable($data['cluster_id'], $data['block'], $data['lot_number'], null);

                    throw $e;
                }

                if ($attempts >= 5) {
                    throw $e;
                }
            }
        } while (true);

        $auditService->log('unit_created', 'units', 'CREATE', $unit, [], $unit->toArray());
        $ownershipSync->sync($unit, $auditService);

        return $this->success($unit->load(['cluster', 'status', 'resident']), 'Unit berhasil dibuat.', 201);
    }

    public function show(Request $request, Unit $unit, PenaltyService $penaltyService, CollectorAssignmentService $assignmentService, BillingRateResolver $billingRateResolver)
    {
        if ($request->user()->hasRole('collector')) {
            $assignmentService->assertUnitAssigned($request->user(), $unit->id);
        }

        $unit->load(['cluster', 'propertyType', 'occupancy', 'status', 'resident', 'discountRule', 'billings.status', 'users.roles']);
        $unit->setAttribute('billing_rate', $billingRateResolver->resolve($unit, now()->startOfMonth()));
        $unit->setRelation('billings', $unit->billings->map(fn (Billing $billing) => [
            ...$billing->toArray(),
            'penalty_detail' => $penaltyService->calculateInvoiceTotal($billing->setRelation('unit', $unit)),
        ]));

        return $this->success($unit);
    }

    public function update(Request $request, Unit $unit, AuditService $auditService, UnitOwnershipSyncService $ownershipSync)
    {
        $data = $this->validateUnit($request, $unit);
        $data['updated_by'] = $request->user()->id;

        $activatingUnit = $unit->status_id !== 'AK' && ($data['status_id'] ?? $unit->status_id) === 'AK';

        if ($activatingUnit && empty($data['va_number'] ?? $unit->va_number)) {
            throw ValidationException::withMessages([
                'va_suffix' => ['Nomor virtual account wajib diisi untuk mengaktifkan unit melalui serah terima kunci.'],
            ]);
        }

        if (($data['status_id'] ?? $unit->status_id) === 'AK' && empty($data['handover_date']) && empty($unit->handover_date)) {
            $data['handover_date'] = now()->toDateString();
        }

        // Unit baru saja ditautkan ke seorang penghuni/customer (mis. lewat field "Pemilik /
        // Penghuni" di form edit unit), konsisten dengan alur "Masukan Penghuni" di
        // ResidentController::store(). Bila nomor VA sudah ada, unit langsung aktif (tanpa serah
        // terima terpisah); tanpa VA tetap Booked sampai VA diisi.
        if ($unit->resident_id === null && ! empty($data['resident_id'] ?? null)) {
            $data['occupancy_id'] = Unit::OCCUPANCY_BOOKED_ID;

            if (! empty($data['va_number'] ?? $unit->va_number)) {
                $activation = $unit->activationAttributes();
                $activation['handover_date'] = $data['handover_date'] ?? $activation['handover_date'];
                $data = $activation + $data;
            }
        }

        // Hubungan ke penghuni dilepas: status Booked hanya berlaku selama ada penghuni.
        $releasedResidentIds = [];
        if (array_key_exists('resident_id', $data) && $data['resident_id'] !== $unit->resident_id) {
            $releasedResidentIds[] = $unit->resident_id;

            if (empty($data['resident_id']) && ($data['occupancy_id'] ?? $unit->occupancy_id) === Unit::OCCUPANCY_BOOKED_ID) {
                $data['occupancy_id'] = null;
            }
        }

        $old = $unit->toArray();
        $unit->update($data);
        $auditService->log('unit_updated', 'units', 'UPDATE', $unit, $old, $unit->toArray());
        $ownershipSync->sync($unit, $auditService);
        $ownershipSync->markUnlinked($releasedResidentIds);

        return $this->success($unit->refresh()->load(['cluster', 'status', 'resident']), 'Unit berhasil diperbarui.');
    }

    /**
     * "Masukan Penghuni" dari aksi unit untuk penghuni yang datanya sudah ada: tautkan penghuni
     * ke unit yang dipilih dan simpan nomor VA unit tersebut (wajib, unik). Unit langsung aktif.
     */
    public function assignResident(Request $request, Unit $unit, AuditService $auditService, UnitOwnershipSyncService $ownershipSync, UnitVaNumberService $vaNumbers)
    {
        $data = $request->validate([
            'resident_id' => [
                'required',
                Rule::exists('residents', 'id')->where(fn ($query) => $query->where('is_active', true)->whereNull('deleted_at')),
            ],
            'va_suffix' => ['required', 'string'],
        ], [
            'resident_id.required' => 'Penghuni wajib dipilih.',
            'va_suffix.required' => 'Nomor virtual account wajib diisi.',
        ]);

        if ($unit->resident_id !== null) {
            throw ValidationException::withMessages(['resident_id' => ['Unit ini sudah memiliki penghuni.']]);
        }

        $old = $unit->toArray();
        $unit->update([
            'resident_id' => $data['resident_id'],
            'va_number' => $vaNumbers->compose($data['va_suffix'], $unit),
            'updated_by' => $request->user()->id,
        ] + $unit->activationAttributes());
        $auditService->log('unit_updated', 'units', 'UPDATE', $unit, $old, $unit->toArray());
        $ownershipSync->sync($unit, $auditService);

        return $this->success($unit->refresh()->load(['cluster', 'status', 'resident']), 'Penghuni berhasil ditautkan ke unit.');
    }

    public function destroy(Unit $unit, AuditService $auditService, UnitOwnershipSyncService $ownershipSync)
    {
        $old = $unit->toArray();
        $unit->delete();
        $auditService->log('unit_deleted', 'units', 'DELETE', $unit, $old, []);
        $ownershipSync->markUnlinked([$unit->resident_id, $unit->tenant_resident_id]);

        return $this->success(null, 'Unit berhasil dihapus.');
    }

    public function convertProperty(Request $request, Unit $unit, AuditService $auditService)
    {
        $data = $request->validate([
            'property_type_id' => ['required', Rule::in([PropertyType::BANGUNAN])],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);

        if ($unit->property_type_id !== PropertyType::KAVLING) {
            return $this->error('Hanya unit kavling yang dapat dikonversi menjadi bangunan.', 422);
        }

        $old = $unit->toArray();
        $unit->update([
            'property_type_id' => $data['property_type_id'],
            'handover_date' => now()->toDateString(),
            'notes' => $data['notes'] ?? $unit->notes,
            'updated_by' => $request->user()->id,
        ]);
        $auditService->log('unit_property_converted', 'units', 'CONVERT_PROPERTY', $unit, $old, $unit->toArray());

        return $this->success($unit->refresh(), 'Properti berhasil dikonversi.');
    }

    /** Format nomor VA yang dipakai form unit: prefix (kode bank + kode perusahaan) + nomor unik. */
    public function vaFormat()
    {
        return $this->success([
            'prefix' => PaymentGatewaySetting::current()->vaPrefix(),
            'suffix_length' => PaymentGatewaySetting::VA_SUFFIX_LENGTH,
        ]);
    }

    /** Nomor VA lengkap dari 9 digit input form; prefix dan keunikan dicek di UnitVaNumberService. */
    private function composeVaNumber(Request $request, ?Unit $unit): ?string
    {
        $suffix = trim((string) $request->input('va_suffix', ''));

        return $suffix === '' ? null : app(UnitVaNumberService::class)->compose($suffix, $unit);
    }

    private function validateUnit(Request $request, ?Unit $unit = null): array
    {
        $vaNumber = $this->composeVaNumber($request, $unit);

        if ($request->has('property_type_id')) {
            $request->merge(['property_type_id' => PropertyType::normalizeId($request->input('property_type_id'))]);
        }

        $data = $request->validate([
            'resident_id' => ['nullable', 'exists:residents,id'],
            'cluster_id' => ['required', 'exists:clusters,id'],
            'block' => ['required_without:block_number', 'nullable', 'string', 'max:5'],
            'block_number' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'lot_number' => ['required', 'regex:/^[0-9]{1,10}$/'],
            'property_type_id' => ['required', Rule::in([PropertyType::BANGUNAN, PropertyType::KAVLING, PropertyType::RUKO])],
            'building_area' => ['nullable', 'numeric', 'min:0'],
            'land_area' => ['nullable', 'numeric', 'min:0'],
            'handover_date' => ['nullable', 'date'],
            'occupancy_id' => ['nullable', 'exists:occupancy_statuses,id'],
            'status_id' => ['required', 'exists:resident_statuses,id'],
            'occupancy_role' => ['sometimes', Rule::in(['pemilik', 'penyewa', 'keluarga', 'sementara'])],
            'tenancy_start_date' => ['nullable', 'date'],
            'tenancy_end_date' => ['nullable', 'date'],
            'is_penalty_eligible' => ['sometimes', 'boolean'],
            'is_discount_eligible' => ['sometimes', 'boolean'],
            'discount_rule_id' => ['nullable', 'exists:discount_rules,id'],
            'notes' => ['nullable', 'string'],
        ], [
            'lot_number.regex' => 'Nomor unit harus berupa angka, contoh: 1 (bukan 01 atau 001).',
        ]);

        if ($vaNumber !== null) {
            $data['va_number'] = $vaNumber;
        }

        $data = [...$data, ...$this->resolveBlock($data, $unit)];

        $this->assertLotNumberAvailable($data['cluster_id'], $data['block'], $data['lot_number'], $unit);

        // Memasang aturan diskon ke unit = menerapkan diskon; Admin dibatasi maksimum diskon.
        if (! empty($data['discount_rule_id']) && (int) $data['discount_rule_id'] !== (int) $unit?->discount_rule_id) {
            app(DiscountService::class)->assertRuleWithinAdminLimit(
                $request->user(), DiscountRule::query()->findOrFail($data['discount_rule_id']), 'discount_rule_id'
            );
        }

        return $data;
    }

    /**
     * Blok disimpan sebagai kode gabungan (units.block, mis. "E3") plus nomor blok terpisah
     * (units.block_number), divalidasi terhadap konfigurasi cluster. Unit lama yang kodenya tidak
     * sesuai konfigurasi tetap bisa diedit selama cluster dan bloknya tidak diubah.
     */
    private function resolveBlock(array $data, ?Unit $unit): array
    {
        $unchangedLegacy = $unit
            && ! isset($data['block_number'])
            && $unit->cluster_id === $data['cluster_id']
            && mb_strtolower((string) $unit->block) === mb_strtolower(trim((string) ($data['block'] ?? '')));

        if ($unchangedLegacy) {
            return ['block' => $unit->block, 'block_number' => $unit->block_number];
        }

        return app(ClusterCodeService::class)->resolveBlockInput(
            Cluster::query()->findOrFail($data['cluster_id']),
            $data['block'] ?? null,
            $data['block_number'] ?? null,
        );
    }

    private function assertLotNumberAvailable(string $clusterId, string $block, string $lotNumber, ?Unit $unit): void
    {
        $duplicate = Unit::query()
            ->where('cluster_id', $clusterId)
            ->where('block', $block)
            ->where('lot_number', $lotNumber)
            ->when($unit, fn ($query) => $query->where('id', '!=', $unit->id))
            ->exists();

        if (! $duplicate) {
            return;
        }

        $clusterName = Cluster::query()->whereKey($clusterId)->value('name') ?? $clusterId;

        throw ValidationException::withMessages([
            'lot_number' => ["Unit dengan Blok {$block} Nomor {$lotNumber} sudah terdaftar di Cluster {$clusterName}. Silakan gunakan Blok atau Nomor Unit lain."],
        ]);
    }
}
