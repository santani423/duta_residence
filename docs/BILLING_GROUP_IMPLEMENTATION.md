# Billing Group Management

## Tujuan dan aturan bisnis

Billing Group mengatur tarif IPL khusus untuk sejumlah unit yang bisa berasal dari cluster berbeda. Relasi cluster asli unit tidak berubah. Resolver menggunakan grup aktif hanya jika membership mencakup seluruh bulan tagihan dan terdapat histori tarif yang sudah efektif pada awal bulan tersebut. Unit lain tetap memakai tarif cluster dari jadwal cluster yang berlaku.

Perubahan berlaku untuk tagihan yang dibuat setelah tanggal efektif. Nilai `billings.amount` yang sudah tersimpan tidak dihitung ulang oleh perubahan tarif, membership, approval, maupun proses pembayaran. Membership yang hanya mencakup sebagian bulan tidak mendapat prorata dan menggunakan tarif cluster untuk bulan itu. Special billing tetap menggunakan nominal manual.

## Skema dan ERD

- `billing_groups`: kode unik, nama, tarif bulanan terbaru, deskripsi, status aktif, audit pengguna, timestamps dan soft delete.
- `billing_group_units`: histori interval membership bertanggal; pelepasan menutup `effective_until`, bukan menghapus baris.
- `billing_group_rate_histories`: histori append-only tarif, effective date, alasan dan pengguna yang mengubah.
- `billings`: snapshot tambahan `billing_group_id`, `rate_source`, `base_fee`, `applied_fee`, dan `rate_snapshot` JSON. Data billing lama tidak diubah oleh migrasi.

```mermaid
erDiagram
    CLUSTERS ||--o{ UNITS : contains
    UNITS ||--o{ BILLINGS : billed_for
    BILLING_GROUPS ||--o{ BILLING_GROUP_UNITS : membership_history
    UNITS ||--o{ BILLING_GROUP_UNITS : belongs_over_time
    BILLING_GROUPS ||--o{ BILLING_GROUP_RATE_HISTORIES : rate_history
    BILLINGS }o--o| BILLING_GROUPS : rate_snapshot
```

## Resolusi tarif

`BillingRateResolver` menerima unit dan bulan periode. Untuk tagihan bulanan, implementasi batch memuat jadwal cluster, membership yang mencakup hari pertama sampai akhir bulan, grup aktif, dan tarif histori terakhir yang efektif pada awal bulan. Jika semua syarat grup terpenuhi, tarif grup digunakan. Selain itu tarif cluster menjadi fallback. Untuk generate backdated non-grup, resolver tetap memanggil aturan lama yang mensyaratkan jadwal tarif cluster terkonfigurasi. Snapshot berisi source, ID/kode/nama grup saat dibuat, cluster asal dan tarifnya, tarif yang diterapkan, periode, serta ID membership/histori tarif.

```mermaid
flowchart TD
    A[Unit + periode tagihan] --> B{Membership mencakup satu bulan penuh?}
    B -- Tidak --> C[Tarif cluster efektif]
    B -- Ya --> D{Grup aktif dan histori tarif efektif tersedia?}
    D -- Tidak --> C
    D -- Ya --> E[Tarif Billing Group efektif]
    C --> F[Simpan amount dan rate snapshot]
    E --> F
    F --> G[Approval dan payment memakai amount tersimpan]
```

## Endpoint API

Semua endpoint berada di `/api/v1` dan memakai autentikasi Sanctum serta permission middleware.

| Method | Path | Permission | Fungsi |
| --- | --- | --- | --- |
| GET | `/billing-groups` | `billing-groups.view` | List terpaginated, search/status dan summary |
| GET | `/billing-groups/summary` | `billing-groups.view` | Summary total grup, anggota dan tarif bulanan |
| POST | `/billing-groups` | `billing-groups.create` | Buat grup dan histori tarif awal |
| GET | `/billing-groups/{id}` | `billing-groups.view` | Detail grup |
| PUT | `/billing-groups/{id}` | `billing-groups.update` | Ubah kode/nama/deskripsi/status; tarif lewat endpoint khusus |
| DELETE | `/billing-groups/{id}` | `billing-groups.delete` | Deaktivasi tanpa menghapus histori |
| GET | `/billing-groups/{id}/units` | `billing-groups.view` | Histori anggota terpaginated (`current_only=true` untuk anggota aktif) |
| POST | `/billing-groups/{id}/units` | `billing-groups.manage-members` | Assign atomik `{unit_ids: string[], effective_from: YYYY-MM-DD}` |
| DELETE | `/billing-groups/{id}/units/{unitId}` | `billing-groups.manage-members` | Akhiri membership dengan body `{effective_until: YYYY-MM-DD}` |
| POST | `/billing-groups/{id}/transfer-units` | `billing-groups.manage-members` | Transfer atomik `{to_billing_group_id, unit_ids, effective_from}` |
| PUT | `/billing-groups/{id}/rate` | `billing-groups.change-rate` | Jadwalkan `{monthly_fee, effective_from, reason}` |
| GET | `/billing-groups/{id}/rate-histories` | `billing-groups.view-history` | Histori tarif dengan pengguna pengubah |
| GET | `/billing-groups/{id}/activities` | `billing-groups.view-history` | Aktivitas grup dari audit log |
| GET | `/billing-groups/available-units` | `billing-groups.view` atau `billing-groups.manage-members` | Unit tersedia terpaginated berdasarkan search/cluster/block/effective date |

Response memakai bentuk bersama `success`, `message`, `data`, `meta`; paginator menambahkan `current_page`, `per_page`, `total`, dan `last_page`.

## Pengelolaan membership dan tarif

Assign mengunci record unit dan grup dalam transaksi, memeriksa konflik interval, lalu membuat seluruh membership atau membatalkan batch. Remove menyimpan tanggal akhir dan `removed_by`. Transfer menutup membership asal sehari sebelum tanggal efektif baru dan membuat membership tujuan dalam transaksi yang sama. Konflik tanggal efektif ditolak dengan validation error.

Rate change menyimpan nilai lama/baru, tanggal efektif, alasan dan aktor. API menolak tanggal histori duplikat. `monthly_fee` pada master merepresentasikan jadwal terbaru; resolver tetap membaca histori yang efektif untuk periode tagihan.

## Permission

Permission baru: `billing-groups.view`, `.create`, `.update`, `.delete`, `.manage-members`, `.change-rate`, dan `.view-history`. Semuanya tersedia untuk `root`, `super_admin`, `admin_estate`, dan `back_office`; frontend memakai permission yang sama untuk route dan action.

## UI

Halaman `/billing-groups` menyediakan ringkasan grup, pencarian/status, daftar grup, CRUD, detail dengan tab anggota/histori tarif/aktivitas, assign unit lintas cluster dengan pilihan lintas halaman, remove, transfer, dan perubahan tarif bertanggal. UI memakai React Query, API client bersama, Ant Design, komponen header/tabel dan helper error yang sudah ada.

## Migrasi dan menjalankan

```sh
php artisan migrate
php artisan db:seed --class=RolePermissionSeeder
```

Di lingkungan deployment, pastikan backup DB dan cek dukungan driver sebelum migrasi. Foreign key group pada billing memakai `nullOnDelete`, sedangkan grup tidak dihapus permanen melalui endpoint; snapshot JSON pada billing tetap menyimpan identitas historis.

## Testing

```sh
php artisan test tests/Feature/BillingGroupRateResolverTest.php
php artisan test tests/Feature/BillingGroupServiceTest.php
php artisan test tests/Feature/SpecialBillingDescriptionTest.php
php artisan test tests/Feature/BillingApprovalTest.php
cd frontend && npm run lint && npm run build
```

Coverage baru mencakup fallback cluster, grup efektif, membership parsial, grup nonaktif, histori awal/perubahan tarif, konflik membership dan removal historis. Endpoint integration/auth, batch monthly/backdated generation dengan group snapshot, transfer, dan regression suite penuh masih memerlukan validasi tambahan sebelum fitur dapat dinyatakan production-ready.
