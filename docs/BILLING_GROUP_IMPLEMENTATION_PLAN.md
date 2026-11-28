# Billing Group Management: Audit and Implementation Plan

## 1. Project Structure

- Backend: Laravel 13.38, PHP `^8.3`, API routes under `routes/api.php`, controllers in `app/Http/Controllers/Api/V1`, Eloquent models in `app/Models`, and business services in `app/Services`.
- Frontend: React/Vite under `frontend/src`, lazy routes in `routes/AppRoutes.jsx`, permission-aware navigation in `constants/permissions.js`, API client methods in `services/estateApi.js`, and Ant Design UI with shared `ResponsiveTable` and `PageHeader` components.
- Authentication/authorization: Sanctum plus route `permission:` middleware backed by Spatie Permission; role grants are maintained in `database/seeders/RolePermissionSeeder.php`.
- Database engine is selected by Laravel configuration (`DB_CONNECTION`); PHPUnit uses in-memory SQLite. The active deployment engine/version is environment-specific and must be confirmed at deployment.
- Existing API validation is primarily inline with `$request->validate()`. Controllers use shared API response helpers and delegate domain logic to services.

## 2. Relevant Database and Models

- `clusters`: string primary key, `monthly_rate` decimal cache. Effective-dated cluster rates are separately stored in `cluster_rate_schedules`.
- `units`: string primary key, required `cluster_id`, unit status, and owner/resident relations. A unit remains in its source cluster when it joins a billing group.
- `billings`: unit, year/month, stored `amount`, discount/status/approval/payment fields, soft deletes. Non-special unit-period uniqueness is enforced by a later migration; special charges can coexist.
- `payment_transactions` and `billing_payment_transaction` link payments to billings; `payment_allocations` record the amounts applied. Payment flow consumes stored billing amounts.
- No billing-group models, membership records, group-rate histories, or billing rate-source snapshots exist.
- `Billing::amount` is already an immutable-in-practice amount snapshot after creation: approval and payment use stored amounts, not a fresh cluster-rate calculation.

## 3. Relationships

```mermaid
erDiagram
    CLUSTERS ||--o{ UNITS : contains
    UNITS ||--o{ BILLINGS : billed_for
    BILLING_GROUPS ||--o{ BILLING_GROUP_UNITS : has_members
    UNITS ||--o{ BILLING_GROUP_UNITS : membership_history
    BILLING_GROUPS ||--o{ BILLING_GROUP_RATE_HISTORIES : rate_history
    USERS ||--o{ BILLING_GROUPS : audits
    USERS ||--o{ BILLING_GROUP_UNITS : assigns_or_removes
    USERS ||--o{ BILLING_GROUP_RATE_HISTORIES : changes
    BILLINGS }o--|| CLUSTERS : snapshots_source
    BILLINGS }o--o| BILLING_GROUPS : snapshots_override
```

Membership rows are historical and closed with `effective_until`; they are not deleted for ordinary removal. The rate history is the source of effective group rates, including the initial rate at group creation.

## 4. Existing Billing Generation and Payment Flow

- Regular generation: `BillingController::prepareMonthly()` -> `BillingService::prepareMonthly()`. It loads active units, returns existing non-special period bills idempotently, resolves cluster rates in batch with `ClusterRateScheduleService::ratesForClusters()`, applies discounts, then stores new billings.
- Backdated generation: `BillingController::prepareBack()` -> `BillingService::prepareBack()`. It resolves the effective cluster schedule for the requested period, applies the existing discount behavior, and stores the billing.
- Special generation: `BillingService::prepareSpecial()` uses the explicitly supplied amount. It must remain manual and must not silently switch to a group rate.
- Approval: `BillingService::approve()` and `approveBatch()` update approval metadata only; they do not recalculate amount.
- Payment: `PaymentService` allocates stored billings and does not resolve cluster rates.
- Cluster rate lookup uses `ClusterRateScheduleService`, which selects the latest active schedule effective at the billing period. Monthly generation falls back to the cluster's cached rate; backdated generation requires a configured schedule.

## 5. Integration Points and Risks

- Central integration point: `BillingService::prepareMonthly()` and `prepareBack()`. Introduce a `BillingRateResolver` that composes effective membership, effective group-rate history, and existing cluster-rate schedule service.
- Preserve the existing monthly idempotence check and discount calculation. Do not update already-created bills when a group, membership, or rate changes.
- Keep special billing manual. Approval and payment must remain independent of current group configuration.
- Add `billing_group_id`, `rate_source`, `base_fee`, and `rate_snapshot` to bills. The snapshot records source group and cluster identities/names, cluster fee, applied fee, and period so historical display does not rely on current membership or group activity.
- Group rates and membership are effective-dated. A group rate history row is effective from its first day onward until superseded. Membership qualifies only if it covers the full calendar month; partial-month membership falls back to cluster rate (no proration).
- For overlap validation on SQLite/MySQL-compatible schemas, serialize changes by locking the affected unit rows inside a transaction, then perform an application-level date-range overlap check. Retain historical rows and enforce uniqueness/indexes where portable.
- Group delete is deactivation/soft-delete only; rate and member history must remain available to old billing snapshots.
- Existing unit IDs and cluster IDs are strings, not auto-increment integers. API and frontend must use those real IDs.
- Backdated generation semantics are sensitive: use membership and group rate effective for the requested bill period, not membership as of today.
- Bulk monthly resolution must avoid per-unit queries. Fetch candidate memberships and histories in batches and reuse existing batch cluster-rate lookup.
- Permission seeding can grant new permissions to selected established administrative roles, but must not accidentally grant them to customer roles.
- PHPUnit SQLite has an existing seeder/unique-conflict issue observed in unrelated receipt tests; focused feature tests may need targeted factories/fixtures and should report this environment issue separately.

## 6. Migration Plan

1. Create `billing_groups` with unique code, current displayed monthly fee, status, audit user foreign keys, timestamps, and soft deletes.
2. Create `billing_group_units` with group/unit FKs, effective dates, assigning/removing users, indexes, and overlap checks in the service transaction.
3. Create append-only `billing_group_rate_histories` with old/new fee, effective date, mandatory reason, and changed-by user.
4. Extend `billings` with nullable group/source/snapshot fields; backfill existing records as `rate_source=cluster` only if a safe historical cluster rate can be determined. Do not invent historical values; null snapshots remain valid for legacy bills.
5. Keep `billings.amount` untouched for all existing records.

## 7. Backend API Plan

- Add a `BillingGroupController` and `BillingGroupService`; keep validation and response format consistent with current API conventions.
- Endpoints: list/show/create/update/deactivate groups; list and assign members; close/remove a membership; transfer members; change rate; list rate history; paginated eligible-unit lookup; and group activity/history where the existing audit model supports it.
- Use route permissions for view/create/update/delete/manage-members/change-rate/history and derive audit user IDs from the authenticated request.
- Use `DB::transaction`, row locks, strict date/fee validation, eager-loaded responses, server-side pagination, and informative validation conflict messages.
- Do not expose a hard-delete operation for groups with history.

## 8. Frontend Plan

- Add a lazy Billing Groups page under the existing billing navigation, protected by billing-group permissions.
- Use `PageHeader`, `ResponsiveTable`, Ant Design forms/modals/tabs, `useQuery`/`useMutation`, existing API error helpers, permission checks, and existing table-state patterns.
- Provide listing, search/status filter/pagination, create/edit, detail tabs for overview/members/rate history/activity, membership assignment/removal/transfer, and effective-dated rate change confirmation.
- Add API methods to `estateApi.js`, route/navigation entries, and localized permission labels. Keep selection stable across paginated unit lookup pages.
- Unit detail integration is a follow-up surface after the core group and generation workflows are working; it should consume a backend-resolved rate summary rather than recompute rates in React.

## 9. Potential Conflicts with Existing Features

- Cluster rate schedules remain authoritative for non-group units. Group resolution must fall back through the existing schedule service, not only `clusters.monthly_rate`.
- `ClusterController::update()` also edits the cached monthly rate directly; ensure group work does not change cluster-rate semantics or claim scheduled history that does not exist.
- Special bills have intentional multi-row unit-period semantics and custom amounts; no group override should affect them.
- Discount, penalty eligibility, billing approval, payment allocations, receipts, and payment schemes depend on the persisted amount and should not be reworked.
- Historical reports currently often join a billing to the unit's current cluster. The new billing snapshot supports group-rate provenance, but changing all historical cluster reporting is outside the core rate override unless tests show it is required.

## 10. Files Planned

### Create
- `app/Models/BillingGroup.php`
- `app/Models/BillingGroupUnit.php`
- `app/Models/BillingGroupRateHistory.php`
- `app/Services/BillingRateResolver.php`
- `app/Services/BillingGroupService.php`
- `app/Http/Controllers/Api/V1/BillingGroupController.php`
- Billing group schema/snapshot migrations under `database/migrations/`
- `frontend/src/pages/BillingGroupsPage.jsx`
- Backend feature tests for group lifecycle, rate history, resolution, generation, and authorization
- `docs/BILLING_GROUP_IMPLEMENTATION.md`

### Modify
- `app/Models/Unit.php`, `app/Models/Billing.php`
- `app/Services/BillingService.php`
- `routes/api.php`
- `database/seeders/RolePermissionSeeder.php`
- `frontend/src/services/estateApi.js`
- `frontend/src/routes/AppRoutes.jsx`
- `frontend/src/constants/permissions.js`
- Potentially unit-detail API/page after the core feature is validated

## 11. Validation Plan

- Focused backend tests for effective rates, partial-month fallback, overlapping membership rejection, rate history, monthly/backdated generation, and old billing immutability.
- Existing regression suites: `BackBillingApiTest`, `SpecialBillingDescriptionTest`, `BillingApprovalTest`, and `UnitBillingScopeTest`.
- Frontend validation: `npm run lint` and `npm run build` in `frontend/`.
- Inspect migration execution on the configured test database and ensure the new migration remains portable across the supported Laravel database drivers.
- Run full suites where environment limits allow; distinguish pre-existing fixture/database failures from regressions.
