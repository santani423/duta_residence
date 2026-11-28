<?php

namespace Database\Seeders;

use App\Models\BillingGroup;
use App\Models\BillingGroupRateHistory;
use App\Models\BillingGroupUnit;
use App\Models\Unit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BillingGroupSeeder extends Seeder
{
    private const GROUPS = [
        'BG-200' => ['name' => 'IPLK 200 Ribu', 'monthly_fee' => 200000, 'expected_count' => 74],
        'BG-250' => ['name' => 'IPLK 250 Ribu', 'monthly_fee' => 250000, 'expected_count' => 53],
        'BG-300' => ['name' => 'IPLK 300 Ribu', 'monthly_fee' => 300000, 'expected_count' => 47],
        'BG-350' => ['name' => 'IPLK 350 Ribu', 'monthly_fee' => 350000, 'expected_count' => 44],
        'BG-500' => ['name' => 'IPLK 500 Ribu', 'monthly_fee' => 500000, 'expected_count' => 1],
    ];

    public function run(): void
    {
        $sourcePath = base_path('docs/pengelompokan_unit_berdasarkan_nominal_ipkl.md');
        $groups = $this->readSourceGroups($sourcePath);
        $this->validateSourceGroups($groups);

        $allIds = collect($groups)->flatMap(fn (array $group) => $group['unit_ids'])->values();
        $foundIds = Unit::withTrashed()->whereIn('id', $allIds->all())->pluck('id')->map(fn ($id) => (string) $id);
        $missingIds = $allIds->diff($foundIds)->values();
        $foundLookup = array_fill_keys($foundIds->all(), true);
        $availableGroups = collect($groups)->map(fn (array $group) => [
            'unit_ids' => array_values(array_filter($group['unit_ids'], fn (string $unitId) => isset($foundLookup[$unitId]))),
        ])->all();

        if ($missingIds->isNotEmpty()) {
            $this->command?->warn('Laporan: '.$missingIds->count().' ID sumber tidak ditemukan pada primary key units.id; ID tersebut dilewati: '.$missingIds->implode(', '));
        }

        $effectiveFrom = Carbon::now()->addMonthNoOverflow()->startOfMonth()->toDateString();
        $this->command?->info("Memvalidasi dan menyiapkan membership efektif mulai {$effectiveFrom}.");

        DB::transaction(function () use ($availableGroups, $foundIds, $effectiveFrom): void {
            Unit::withTrashed()->whereIn('id', $foundIds->all())->orderBy('id')->lockForUpdate()->get(['id']);
            $groupModels = [];

            foreach ($availableGroups as $code => $data) {
                $group = BillingGroup::withTrashed()->where('code', $code)->first();
                if (! $group) {
                    $group = new BillingGroup(['code' => $code]);
                } elseif ($group->trashed()) {
                    $group->restore();
                }

                $group->fill([
                    'name' => self::GROUPS[$code]['name'],
                    'monthly_fee' => self::GROUPS[$code]['monthly_fee'],
                    'description' => 'Pengelompokan unit berdasarkan nominal IPLK dari dokumen sumber.',
                    'is_active' => true,
                ])->save();
                $groupModels[$code] = $group;
            }

            $this->assertNoConflictingMemberships($availableGroups, $groupModels, $effectiveFrom);

            foreach ($availableGroups as $code => $data) {
                $group = $groupModels[$code];
                $history = BillingGroupRateHistory::query()
                    ->where('billing_group_id', $group->id)
                    ->whereDate('effective_from', $effectiveFrom)
                    ->first();

                if ($history && (float) $history->new_fee !== (float) self::GROUPS[$code]['monthly_fee']) {
                    throw new RuntimeException("Histori tarif {$code} pada {$effectiveFrom} sudah ada dengan nominal berbeda ({$history->new_fee}).");
                }

                if (! $history) {
                    $oldFee = BillingGroupRateHistory::query()
                        ->where('billing_group_id', $group->id)
                        ->whereDate('effective_from', '<', $effectiveFrom)
                        ->orderByDesc('effective_from')
                        ->orderByDesc('id')
                        ->value('new_fee');

                    BillingGroupRateHistory::query()->create([
                        'billing_group_id' => $group->id,
                        'old_fee' => $oldFee,
                        'new_fee' => self::GROUPS[$code]['monthly_fee'],
                        'effective_from' => $effectiveFrom,
                        'reason' => 'Import pengelompokan unit berdasarkan nominal IPLK.',
                        'changed_by' => null,
                    ]);
                }

                $latestFee = BillingGroupRateHistory::query()
                    ->where('billing_group_id', $group->id)
                    ->orderByDesc('effective_from')
                    ->orderByDesc('id')
                    ->value('new_fee');
                if ($latestFee !== null && (float) $group->monthly_fee !== (float) $latestFee) {
                    $group->forceFill(['monthly_fee' => $latestFee])->save();
                }

                $existingIds = BillingGroupUnit::query()
                    ->where('billing_group_id', $group->id)
                    ->whereIn('unit_id', $data['unit_ids'])
                    ->whereDate('effective_from', '<=', $effectiveFrom)
                    ->whereNull('effective_until')
                    ->pluck('unit_id')
                    ->map(fn ($id) => (string) $id)
                    ->all();
                $existingLookup = array_fill_keys($existingIds, true);
                $newMemberships = [];
                $now = now();

                foreach ($data['unit_ids'] as $unitId) {
                    if (isset($existingLookup[$unitId])) {
                        continue;
                    }

                    $newMemberships[] = [
                        'billing_group_id' => $group->id,
                        'unit_id' => $unitId,
                        'effective_from' => $effectiveFrom,
                        'effective_until' => null,
                        'assigned_by' => null,
                        'removed_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($newMemberships, 100) as $chunk) {
                    DB::table('billing_group_units')->insert($chunk);
                }
            }

            $this->validatePersistedGroups($availableGroups, $groupModels, $effectiveFrom);
        });

        $this->command?->info('Billing Group berhasil disinkronkan dari dokumen sumber.');
        foreach (self::GROUPS as $code => $definition) {
            $this->command?->line(sprintf(
                '%s | Rp%s | %d/%d unit dipetakan%s',
                $code,
                number_format($definition['monthly_fee'], 0, ',', '.'),
                count($availableGroups[$code]['unit_ids']),
                $definition['expected_count'],
                count($availableGroups[$code]['unit_ids']) === $definition['expected_count'] ? '' : ' (sebagian ID tidak ditemukan)',
            ));
        }
        $this->command?->info('Total dipetakan: '.$foundIds->count().'/'.$allIds->count().' unit unik; ID tidak ditemukan: '.$missingIds->count().'; ID duplikat: 0.');
    }

    /** @return array<string, array{unit_ids: array<int, string>}> */
    public function readSourceGroups(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("File sumber Billing Group tidak ditemukan: {$path}");
        }

        $groups = [];
        $currentCode = null;
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^###\s+(BG-\d+)\s+/', trim($line), $heading)) {
                $currentCode = $heading[1];
                $groups[$currentCode] = ['unit_ids' => []];
                continue;
            }

            if ($currentCode && preg_match('/^\|\s*(\d+)\s*\|.*\|\s*Rp\s*([\d,]+)\s*\|\s*$/', trim($line), $row)) {
                $unitId = $row[1];
                $nominal = (int) str_replace(',', '', $row[2]);
                if (! isset(self::GROUPS[$currentCode])) {
                    throw new RuntimeException("Kode Billing Group tidak dikenal dalam dokumen sumber: {$currentCode}");
                }
                if ($nominal !== self::GROUPS[$currentCode]['monthly_fee']) {
                    throw new RuntimeException("Nominal ID {$unitId} pada {$currentCode} tidak sesuai definisi group: {$nominal}.");
                }
                $groups[$currentCode]['unit_ids'][] = $unitId;
            }
        }

        return $groups;
    }

    private function validateSourceGroups(array $groups): void
    {
        $missingCodes = array_diff(array_keys(self::GROUPS), array_keys($groups));
        if ($missingCodes) {
            throw new RuntimeException('Kode group tidak ditemukan dalam file sumber: '.implode(', ', $missingCodes));
        }

        $allIds = [];
        $duplicates = [];
        foreach (self::GROUPS as $code => $definition) {
            $ids = $groups[$code]['unit_ids'] ?? [];
            if (count($ids) !== $definition['expected_count']) {
                throw new RuntimeException(sprintf('%s: jumlah sumber %d, target %d.', $code, count($ids), $definition['expected_count']));
            }
            foreach ($ids as $id) {
                if (isset($allIds[$id])) {
                    $duplicates[$id] = true;
                }
                $allIds[$id] = true;
            }
        }

        if ($duplicates) {
            $duplicateIds = array_keys($duplicates);
            $this->command?->error('ID sumber duplikat (tidak akan dipetakan): '.implode(', ', $duplicateIds));
            throw new RuntimeException('Billing Group Seeder dibatalkan karena ID sumber duplikat.');
        }

        if (count($allIds) !== 219) {
            throw new RuntimeException('Jumlah ID sumber unik harus 219, ditemukan '.count($allIds).'.');
        }
    }

    private function assertNoConflictingMemberships(array $groups, array $groupModels, string $effectiveFrom): void
    {
        $targetGroupIds = collect($groupModels)->map(fn (BillingGroup $group) => $group->id)->all();
        $allIds = collect($groups)->flatMap(fn (array $group) => $group['unit_ids'])->all();
        $memberships = BillingGroupUnit::query()
            ->with('billingGroup')
            ->whereIn('unit_id', $allIds)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveFrom))
            ->get();

        foreach ($memberships as $membership) {
            $group = $membership->billingGroup;
            if (! $group || ! $group->is_active || $group->trashed()) {
                continue;
            }

            $matchesTarget = in_array($group->id, $targetGroupIds, true);
            $startsOnOrBeforeSeed = $membership->effective_from->toDateString() <= $effectiveFrom;
            $openEnded = $membership->effective_until === null;
            if ($matchesTarget && $startsOnOrBeforeSeed && $openEnded) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'Membership konflik: unit %s sudah terdaftar pada group %s mulai %s (berakhir %s). Tidak ada perubahan disimpan.',
                $membership->unit_id,
                $group->code,
                $membership->effective_from->toDateString(),
                $membership->effective_until?->toDateString() ?? 'belum berakhir',
            ));
        }
    }

    private function validatePersistedGroups(array $groups, array $groupModels, string $effectiveFrom): void
    {
        foreach (self::GROUPS as $code => $definition) {
            $group = $groupModels[$code];
            $historyFee = BillingGroupRateHistory::query()
                ->where('billing_group_id', $group->id)
                ->whereDate('effective_from', $effectiveFrom)
                ->value('new_fee');
            if ((float) $historyFee !== (float) $definition['monthly_fee']) {
                throw new RuntimeException("Validasi tarif gagal untuk {$code}: histori tarif tidak sesuai target.");
            }

            $expectedIds = collect($groups[$code]['unit_ids'])->sort()->values();
            $actualIds = BillingGroupUnit::query()
                ->where('billing_group_id', $group->id)
                ->whereDate('effective_from', '<=', $effectiveFrom)
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveFrom))
                ->pluck('unit_id')->map(fn ($id) => (string) $id)->sort()->values();

            if ($expectedIds->all() !== $actualIds->all()) {
                throw new RuntimeException(sprintf(
                    'Validasi anggota gagal untuk %s: target %d, aktual %d. Selisih: %s',
                    $code,
                    $expectedIds->count(),
                    $actualIds->count(),
                    $expectedIds->diff($actualIds)->merge($actualIds->diff($expectedIds))->implode(', '),
                ));
            }
        }

        $allIds = collect($groups)->flatMap(fn (array $group) => $group['unit_ids'])->all();
        $activeMembershipCounts = BillingGroupUnit::query()
            ->whereIn('unit_id', $allIds)
            ->whereDate('effective_from', '<=', $effectiveFrom)
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $effectiveFrom))
            ->whereHas('billingGroup', fn ($query) => $query->where('is_active', true))
            ->select('unit_id', DB::raw('COUNT(DISTINCT billing_group_id) as group_count'))
            ->groupBy('unit_id')
            ->havingRaw('COUNT(DISTINCT billing_group_id) > 1')
            ->pluck('group_count', 'unit_id');

        if ($activeMembershipCounts->isNotEmpty()) {
            throw new RuntimeException('Ada unit yang masuk lebih dari satu Billing Group aktif: '.$activeMembershipCounts->keys()->implode(', '));
        }
    }
}
