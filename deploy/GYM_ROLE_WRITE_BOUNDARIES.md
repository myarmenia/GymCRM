# Legacy role writers and queued user work during cutover

Prepared on 2026-12-09 after the [whole-pair conversion coordinator](GYM_PAIR_CONVERSION.md). This stage adds guards to existing writers and SEV jobs. It does not activate teams, run migrations/seeds, change accounts/permissions, inspect or clear Redis, retry existing jobs, or enable live scoped staff editing.

Follow-up: the [prepared scoped staff form/writer](GYM_SCOPED_STAFF_FORM.md) now provides a separate `withRoles` path for reviewed scoped operations during maintenance. The explicitly legacy `authorizeRoles` API and seed guards below remain protected. Working flags remain false; ordinary runtime/list/other business-reader rollout is still required.

## Audited write paths

| Path | Current behavior / cutover boundary |
| --- | --- |
| SEV and SPITAK `UserService::store/update` | Both call shared `StaffAccessService::authorizeRoles` before writing profiles, images, role pivots, cards or audit/dispatch. That gate now calls `RoleIdentityResolver::assertLegacy`. |
| `RoleSeeder`, `PermissionTableSeeder`, `CreateAdminUserSeeder` | Each checks the same local legacy precondition before the first write. Root `DatabaseSeeder` calls guarded `PermissionTableSeeder` first, so a normal full seed also stops before its child writes. |
| SEV `UserSyncService` legacy role pivots | Existing preflight checks both databases for scoped permission data before profile/dependency writes. The prepared scoped path remains restricted to maintenance, exact tracked publications and existing reconciled accounts. |
| Local converter, scoped assignment transfer, publication/copy services | Internal reviewed offline writers with existing maintenance/team, identity, transaction and fingerprint checks. They are not routed through the legacy form/seed guard. |
| Generic `/tables/...` mutations | Existing allowlist/authorization excludes arbitrary role/permission tables and protects staff/gym/status columns. No new generic role write endpoint was found. |

The shared precondition refuses if `permission.teams` is true **or** any non-NULL scope exists in local roles, model-role pivots or direct-permission pivots. This includes a prepared set of unassigned scoped role copies while a process still has legacy configuration. It does not silently fall back to global roles. A clean legacy database retains existing staff authorization/delegation, seed definitions and queue behavior. The check is not a global write lock; all writers must still be stopped during a coordinated conversion to avoid concurrent check/write races.

The guard intentionally blocks the **entire existing staff save**, including a profile-only edit that would also run `syncRoles`. It raises an exception before writing rather than guessing a role/gym under an inherited Spatie context. `owner` cannot bypass this migration boundary. Existing owner-grant authorization in clean legacy mode is unchanged. This is a temporary protective boundary; the future scoped staff writer must resolve trusted actor/target gym identities, exact published local roles, platform-owner operations, version/audit and authorization coherently before it replaces the guard.

`RoleService`, `RoleRepository`, `Role::scopeAvailableFor` and staff form/filter readers still assume global role names. Business HTTP routes have not been attached to the prepared gym context. Their scoped implementation is still required; this stage does not make them safe to activate by itself. Unrelated profile/deletion/status paths and business module permissions also require the ordinary runtime rollout.

## Existing and new queued user payloads

Only SEV owns synchronization orchestration. Its `SyncAggregateJob` and `ReconcileAggregateTypeJob` now share `ChecksUserRoleMode`:

- On construction, user jobs record `userRoleMode=legacy_v1` or `gym_scoped_v1` from the existing `permission.teams` configuration. Other aggregate types retain null and are unaffected.
- A declared nullable property default allows payloads from before this deployment to deserialize. Missing/null mode is treated as legacy, preserving current queues while teams remain disabled.
- Before resolving a handler, touching conflict records, querying reconciliation UUIDs or dispatching child jobs, user work must match the current role mode. Unknown mode values also refuse. Thus an old reconciliation parent cannot manufacture freshly marked children after the switch.
- A cancelled batch still returns before work. Compatible user work follows its existing direction/gym scope; child and next-chunk constructors capture the same current mode. The existing handler reads fresh data rather than transporting old serialized local role IDs.
- A mismatch throws a clear `LogicException`. Existing retry/failure policy remains in effect; failure logging includes `userRoleMode`. There is no silent success, conflict resolution, automatic conversion, queue deletion or forced retry.

The marker identifies a **role mode**, not a signed authorization decision, per-publication revision or deployment journal. It does not prove the remote app's configuration, that a worker restarted or that queues were drained. The underlying handler still performs identity/publication/version/maintenance checks. Direct internal service calls used in an isolated rehearsal are not queued payloads and keep their existing guarded behavior.

## Operational sequence still required

1. Deploy compatible code before changing modes. While teams remain disabled, old unmarked and new legacy-marked user jobs keep working. Do not enqueue scoped work using a manually flipped working configuration.
2. For the eventual cutover, stop both applications' writers, schedulers/integrations and workers. Record pending, reserved/retry/delayed, failed and batch reconciliation work. Decide which legacy work can finish before the frozen snapshot and which needs a fresh reviewed reconciliation afterward. This stage has not read or modified live Redis/failed-job state.
3. Preserve unresolved payloads and their failure evidence. Do not use a blanket queue flush, edit their mode field, or blindly retry a job across the boundary. A mode-mismatched retry will refuse again.
4. Complete scoped staff/forms/readers, ordinary HTTP/worker contexts, live publication transport and first-module permission enforcement. Rehearse these guards and access/rollback on a restored pair, then review the complete deployment/mode/restart sequence. Fresh scoped synchronization is currently an offline maintenance path, not ready for normal workers.
5. If a cutover fails, keep both applications stopped and follow the local receipts / [pair recovery procedure](GYM_PAIR_CONVERSION.md). These guards do not clear history, reverse schema or authorize restoring an older database snapshot.

Working applications remain in legacy mode. There is no new feature flag or migration in this stage. Application changes in SPITAK are limited to five shared guard/service/seeder files, with a shared regression test and runner update. SEV jobs/traits are not copied into SPITAK. Native payroll/mobile/auth/profile-image differences remain intact.

## Verification

Shared `LegacyRoleWriteGuardTest` exercises actual service store/update calls and all three individual/root seed paths against active mode and each possible partial scoped table. It verifies complete profile/definition/grant/pivot/card/freeze/audit state preservation and no dispatch, including owner-initiated calls. It also checks normal legacy seeder idempotence. Existing staff authorization tests retain normal legacy form coverage in both applications.

SEV `UserRoleQueueModeTest` uses actual job serialization/deserialization, including payloads missing the newly declared field. It exercises both switch directions, legacy payload compatibility, unknown modes, both parent/child boundaries and unaffected non-user aggregates. Existing aggregate/reconciliation/routing tests verify normal handling, directions, conflict processing and child/next-chunk dispatch. Tests use SQLite memory and mocked registry/dispatch boundaries; no persistent queues are touched.

SEV's selected regression passed **1017 tests with 6133 assertions**; native SPITAK passed **664 tests with 3818 assertions** using a fresh isolated copy of its own source. This adds 25 shared writer/seed cases and 16 SEV queue-mode cases; the SEV runner also now includes four existing reconciliation-parent tests. PHP formatting and `git diff --check` passed. No full suite, browser interaction, real queue operation or restored-database rehearsal was performed. Existing synthetic MySQL conversion checks were not repeated because this stage reuses the tested legacy preflight queries and adds no new conversion/storage SQL. Logs: `/tmp/sportcrm-sev-role-boundary-baseline-20261209.log`, `/tmp/sportcrm-spitak-role-boundary-baseline-20261209.log`.
