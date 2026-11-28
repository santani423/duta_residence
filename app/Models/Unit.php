<?php

namespace App\Models;

use App\Models\Concerns\HasStringPrimaryKey;
use App\Services\ClusterCodeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Unit extends Model
{
    use HasFactory, HasStringPrimaryKey, SoftDeletes;

    /**
     * property_type_id yang berupa lahan tanpa bangunan (Kavling), dipakai untuk
     * menentukan apakah unit kosong berlabel "Ready Stock" (Bangunan/Ruko) atau
     * "Tanah Kosong" (Kavling) - lihat getOccupancyStatusAttribute().
     */
    public const LAND_PROPERTY_TYPES = [PropertyType::KAVLING];

    public const OCCUPANCY_STATUS_READY_STOCK = 'ready_stock';

    public const OCCUPANCY_STATUS_TANAH_KOSONG = 'tanah_kosong';

    public const OCCUPANCY_STATUS_BOOKED = 'booked';

    public const OCCUPANCY_STATUS_OCCUPIED = 'occupied';

    public const OCCUPANCY_STATUS_LABELS = [
        self::OCCUPANCY_STATUS_READY_STOCK => 'Ready Stock',
        self::OCCUPANCY_STATUS_TANAH_KOSONG => 'Tanah Kosong',
        self::OCCUPANCY_STATUS_BOOKED => 'Booked',
        self::OCCUPANCY_STATUS_OCCUPIED => 'Occupied',
    ];

    /**
     * Nilai occupancy_id (lookup ke tabel occupancy_statuses, bukan accessor
     * occupancy_status di atas) yang dipasang otomatis begitu sebuah Unit berhasil
     * ditautkan ke seorang Resident/customer - lihat ResidentController::store() dan
     * UnitController::update().
     */
    public const OCCUPANCY_BOOKED_ID = '4';

    /** occupancy_id "Dihuni" - dipasang saat unit langsung aktif begitu penghuninya ditautkan. */
    public const OCCUPANCY_OCCUPIED_ID = '1';

    /**
     * Atribut unit yang aktif begitu penghuni ditautkan (tanpa proses serah terima terpisah):
     * status Aktif, occupancy Dihuni, dan tanggal aktif (dasar penagihan IPL) = hari ini
     * kecuali sudah tercatat sebelumnya.
     *
     * @return array{status_id: string, occupancy_id: string, handover_date: mixed}
     */
    public function activationAttributes(): array
    {
        return [
            'status_id' => 'AK',
            'occupancy_id' => self::OCCUPANCY_OCCUPIED_ID,
            'handover_date' => $this->handover_date ?? now()->toDateString(),
        ];
    }

    protected $fillable = [
        'id', 'va_number', 'resident_id', 'tenant_resident_id', 'billing_payer', 'cluster_id', 'block', 'block_number', 'lot_number', 'property_type_id',
        'building_area', 'land_area', 'handover_date', 'occupancy_id', 'status_id',
        'occupancy_role', 'tenancy_start_date', 'tenancy_end_date', 'latitude', 'longitude',
        'is_penalty_eligible', 'is_discount_eligible', 'discount_rule_id', 'notes', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'building_area' => 'decimal:2',
        'land_area' => 'decimal:2',
        'latitude' => 'decimal:7',
        'longitude' => 'decimal:7',
        'handover_date' => 'date',
        'tenancy_start_date' => 'date',
        'tenancy_end_date' => 'date',
        'is_penalty_eligible' => 'boolean',
        'is_discount_eligible' => 'boolean',
        'balance' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        // block tetap menyimpan kode gabungan (mis. "E3"); block_number diturunkan darinya
        // berdasarkan prefix cluster, kecuali diisi eksplisit (lihat UnitController).
        static::saving(function (Unit $unit) {
            if (($unit->isDirty('block') || $unit->isDirty('cluster_id')) && ! $unit->isDirty('block_number')) {
                $unit->block_number = app(ClusterCodeService::class)->blockNumberFor($unit->cluster_id, $unit->block);
            }
        });
    }

    protected $appends = ['deposit_balance', 'occupancy_status', 'occupancy_status_label'];

    public function resident()
    {
        return $this->belongsTo(Resident::class);
    }

    public function tenantResident()
    {
        return $this->belongsTo(Resident::class, 'tenant_resident_id');
    }

    public function cluster()
    {
        return $this->belongsTo(Cluster::class);
    }

    public function discountRule()
    {
        return $this->belongsTo(DiscountRule::class);
    }

    public function propertyType()
    {
        return $this->belongsTo(PropertyType::class);
    }

    public function occupancy()
    {
        return $this->belongsTo(OccupancyStatus::class, 'occupancy_id');
    }

    public function status()
    {
        return $this->belongsTo(ResidentStatus::class, 'status_id');
    }

    public function billings()
    {
        return $this->hasMany(Billing::class);
    }

    public function billingGroupMemberships()
    {
        return $this->hasMany(BillingGroupUnit::class);
    }

    public function billingGroups()
    {
        return $this->belongsToMany(BillingGroup::class, 'billing_group_units')
            ->withPivot(['id', 'effective_from', 'effective_until', 'assigned_by', 'removed_by'])
            ->withTimestamps();
    }

    public function receipts()
    {
        return $this->hasMany(Receipt::class);
    }

    public function installments()
    {
        return $this->hasMany(Installment::class);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function paymentTransactions()
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    public function complaints()
    {
        return $this->hasMany(ResidentComplaint::class);
    }

    public function maintenanceRequests()
    {
        return $this->hasMany(MaintenanceRequest::class);
    }

    public function visits()
    {
        return $this->hasMany(CollectorVisit::class);
    }

    public function paymentPromises()
    {
        return $this->hasMany(PaymentPromise::class);
    }

    public function documents()
    {
        return $this->morphMany(ResidentDocument::class, 'documentable');
    }

    public function vehicles()
    {
        return $this->hasMany(UnitVehicle::class);
    }

    public function occupants()
    {
        return $this->hasMany(UnitOccupant::class);
    }

    public function collectorAssignments()
    {
        return $this->hasMany(CollectorAssignment::class);
    }

    public function collectionLetters()
    {
        return $this->hasMany(CollectionLetter::class);
    }

    public function deposits()
    {
        return $this->hasMany(UnitDeposit::class);
    }

    public function collectionState()
    {
        return $this->hasOne(CollectionAccountState::class);
    }

    public function collectionActivities()
    {
        return $this->hasMany(CollectionActivity::class);
    }

    public function collectionNotes()
    {
        return $this->hasMany(CollectionNote::class);
    }

    /**
     * ID resident yang bertanggung jawab atas tagihan unit (pemilik atau penyewa sesuai
     * billing_payer) - customer pada collection account.
     */
    public function billingPayerResidentId(): ?string
    {
        if ($this->billing_payer === 'penyewa' && $this->tenant_resident_id) {
            return $this->tenant_resident_id;
        }

        return $this->resident_id;
    }

    public function getDepositBalanceAttribute(): float
    {
        return (float) $this->balance;
    }

    /**
     * Apakah unit ini bertipe lahan (Kavling) dan bukan bangunan/ruko.
     */
    public function isLandType(): bool
    {
        return in_array($this->property_type_id, self::LAND_PROPERTY_TYPES, true);
    }

    /**
     * Satu-satunya sumber kebenaran untuk "unit ini punya penghuni aktif atau tidak".
     * status_id = 'AK' adalah konvensi yang sudah dipakai di codebase (lihat
     * SupervisorTunggakanController) untuk menandai unit aktif/dihuni; resident()/
     * tenantResident() otomatis bernilai null kalau resident terkait sudah soft-deleted
     * atau memang belum pernah diisi, jadi penghuni lama/tidak aktif tidak akan
     * dihitung sebagai penghuni aktif (lihat dokumentasi status unit di TECHNICAL_SPEC).
     */
    public function hasActiveResident(): bool
    {
        if ($this->status_id !== 'AK') {
            return false;
        }

        return $this->resident !== null || $this->tenantResident !== null;
    }

    /**
     * Unit sudah ditautkan ke seorang penghuni/customer (occupancy_id = Booked, diset
     * otomatis saat penautan) tapi belum aktif/serah terima kunci. Penghuni yang
     * soft-deleted tidak dihitung, sama seperti hasActiveResident().
     */
    public function isBooked(): bool
    {
        return $this->occupancy_id === self::OCCUPANCY_BOOKED_ID
            && ($this->resident !== null || $this->tenantResident !== null);
    }

    /**
     * Status unit yang dihitung (bukan disimpan) dari tipe unit + ada/tidaknya penghuni
     * aktif, supaya tidak bisa terjadi data tidak konsisten seperti "status Ready Stock
     * tapi sebenarnya sudah ada penghuni". Unit yang sudah ditautkan ke penghuni tapi
     * belum aktif berstatus Booked, bukan lagi Ready Stock/Tanah Kosong.
     */
    public function getOccupancyStatusAttribute(): string
    {
        if ($this->hasActiveResident()) {
            return self::OCCUPANCY_STATUS_OCCUPIED;
        }

        if ($this->isBooked()) {
            return self::OCCUPANCY_STATUS_BOOKED;
        }

        return $this->isLandType() ? self::OCCUPANCY_STATUS_TANAH_KOSONG : self::OCCUPANCY_STATUS_READY_STOCK;
    }

    public function getOccupancyStatusLabelAttribute(): string
    {
        return self::OCCUPANCY_STATUS_LABELS[$this->occupancy_status];
    }

    /**
     * Filter berdasarkan status unit hasil hitungan (bukan kolom tersimpan), dipakai
     * oleh UnitController::index agar filter "Ready Stock/Tanah Kosong/Occupied" di
     * frontend konsisten dengan accessor occupancy_status di atas.
     */
    public function scopeOccupancyStatus(Builder $query, ?string $status): Builder
    {
        return $query->when($status, function (Builder $q) use ($status) {
            $hasResident = fn (Builder $x) => $x->whereHas('resident')->orWhereHas('tenantResident');
            $isOccupied = fn (Builder $inner) => $inner->where('status_id', 'AK')->where($hasResident);
            $isBooked = fn (Builder $inner) => $inner->where('occupancy_id', self::OCCUPANCY_BOOKED_ID)->where($hasResident);

            return match ($status) {
                self::OCCUPANCY_STATUS_OCCUPIED => $q->where($isOccupied),
                self::OCCUPANCY_STATUS_BOOKED => $q->whereNot($isOccupied)->where($isBooked),
                self::OCCUPANCY_STATUS_READY_STOCK => $q
                    ->whereNotIn('property_type_id', self::LAND_PROPERTY_TYPES)
                    ->whereNot($isOccupied)
                    ->whereNot($isBooked),
                self::OCCUPANCY_STATUS_TANAH_KOSONG => $q
                    ->whereIn('property_type_id', self::LAND_PROPERTY_TYPES)
                    ->whereNot($isOccupied)
                    ->whereNot($isBooked),
                default => $q,
            };
        });
    }

    /** Kode gabungan seperti "E3" diarahkan ke cluster + nomor blok yang tepat (E3 = Emerald 48, E7 = Ruko Emerald). */
    private static function codeLookup(?string $term): ?array
    {
        return filled($term) ? app(ClusterCodeService::class)->parse($term) : null;
    }

    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        return $query->when($search, fn (Builder $q) => $q->where(function (Builder $inner) use ($search) {
            $inner->where('id', 'like', "%{$search}%")
                ->when(self::codeLookup($search), fn (Builder $code, array $hit) => $code->orWhere(fn (Builder $pair) => $pair
                    ->where('units.cluster_id', $hit['cluster']->id)->where('units.block_number', $hit['block_number'])))
                ->orWhere('block', 'like', "%{$search}%")
                ->orWhere('lot_number', 'like', "%{$search}%")
                ->orWhere('va_number', 'like', "%{$search}%")
                ->orWhereHas('cluster', fn (Builder $c) => $c->where('name', 'like', "%{$search}%"))
                ->orWhereHas('resident', fn (Builder $c) => $c->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%"));
        }));
    }

    /**
     * Filter bersama Cluster/Blok/Unit/Customer/Alamat (lihat App\Support\UnitFilters). Blok dan
     * ID unit dicocokkan persis tanpa peka huruf besar/kecil (dipilih dari dropdown, jadi "A" tidak
     * boleh ikut menampilkan blok "AA"); Customer dan Alamat berupa pencarian teks bebas.
     */
    public function scopeMatchingFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['cluster_id'] ?? null, fn (Builder $q, $value) => $q->where('units.cluster_id', $value))
            ->when($filters['block'] ?? null, fn (Builder $q, $value) => $q->whereRaw('LOWER(units.block) = ?', [mb_strtolower(trim($value))]))
            ->when($filters['block_number'] ?? null, fn (Builder $q, $value) => $q->where('units.block_number', (int) $value))
            ->when($filters['unit_id'] ?? null, fn (Builder $q, $value) => $q->whereRaw('LOWER(units.id) = ?', [mb_strtolower(trim($value))]))
            ->when($filters['resident_id'] ?? null, fn (Builder $q, $value) => $q->where('units.resident_id', $value))
            ->when($filters['customer'] ?? null, fn (Builder $q, $value) => $q->where(fn (Builder $inner) => $inner
                ->whereHas('resident', fn (Builder $r) => $r->where('name', 'like', "%{$value}%"))
                ->orWhereHas('tenantResident', fn (Builder $r) => $r->where('name', 'like', "%{$value}%"))))
            ->when($filters['address'] ?? null, function (Builder $q, $value) {
                // "A/12", "A-12" atau "A 12" dibaca sebagai Blok A nomor 12.
                $parts = preg_split('/[\s\/\-]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);

                return $q->where(fn (Builder $inner) => $inner
                    ->when(self::codeLookup($value), fn (Builder $code, array $hit) => $code->orWhere(fn (Builder $pair) => $pair
                        ->where('units.cluster_id', $hit['cluster']->id)->where('units.block_number', $hit['block_number'])))
                    ->orWhere('units.block', 'like', "%{$value}%")
                    ->orWhere('units.lot_number', 'like', "%{$value}%")
                    ->orWhereHas('cluster', fn (Builder $c) => $c->where('name', 'like', "%{$value}%"))
                    ->when(count($parts) === 2, fn (Builder $combo) => $combo->orWhere(fn (Builder $pair) => $pair
                        ->where('units.block', 'like', "%{$parts[0]}%")
                        ->where('units.lot_number', 'like', "%{$parts[1]}%"))));
            });
    }
}
