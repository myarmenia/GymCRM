# Guarded local employee assignment conversion

Prepared on 2026-12-09 in both applications. `GymRoleAssignmentConversionService` converts one gym's already-reviewed legacy employee role pivots to its existing published gym roles. It is an internal offline writer, with a read-only plan command and a local rollback receipt. This step does not execute persistent migrations/conversions, enable teams, attach business permission middleware or alter the role editor.

## Prerequisites and review

The existing [assignment report](GYM_ASSIGNMENT_PLAN.md) remains available before copies/publications exist. The new conversion plan requires the prepared scope/uniqueness schema, a valid saved draft, complete matching role copies, an exact tracked publication of that draft and the new empty receipt table. It reuses the report's owner, identity, scope and direct-grant blockers rather than inferring new decisions.

`2026_12_09_000001_create_gym_role_assignment_conversions_table.php` creates metadata only: one local receipt per gym, UUID/version/state, checksum and JSON evidence. It creates no role, employee or grant. Saved receipts block migration rollback and hard deletion of the associated gym. This migration has **not** been applied to working databases. Keep the pending scope-uniqueness, publication and conversion-receipt migrations unexecuted until the complete coordinated procedure is ready; do not run a blanket `migrate` as part of this step.

After preparing an isolated rehearsal database, preview without changing data:

```sh
php artisan access:assignment-conversion-plan GYM_UUID
php artisan access:assignment-conversion-plan GYM_UUID --rollback
```

There is deliberately no `--apply`, mutation command, HTTP action, job, seed, editor-save listener or ordinary sync caller for the converter. Plans always report `cutover_ready=false`. A successful preview only establishes a consistent local mapping/receipt at the time of that read.

## Conversion behavior

The internal `convert(gymUuid, expectedPlanFingerprint)` requires team mode and coordinated maintenance. All writers/workers in both applications must be stopped externally; the helper itself checks only its own application's maintenance/configuration and local data. The [prepared SEV pair coordinator](GYM_PAIR_CONVERSION.md) now reviews both databases before invoking these local writers and attempts guarded compensation on failure; it does not stop remote processes or authorize activation. The helper takes conservative local row locks, rebuilds the plan, and refuses stale review fingerprints before writes. These locks cover local gyms/drafts/publications, roles/grants, users, role/direct pivots and receipts. Production-sized lock duration still needs restored-database rehearsal.

Each valid global web role pivot maps to the exact same name/guard under the selected gym UUID. It updates the existing pivot in place, retaining any unrelated pivot metadata. Multiple distinct reviewed roles are preserved, founder remains a gym role, global owner and its null scope remain unchanged, and unassigned users receive no role. Inactive/soft-deleted employees are included without profile/version/status changes. Other gyms' employees and all definitions/grants, direct grants, modules, entry cards and freezes are untouched.

Orphan/foreign/unresolved/mixed/custom/other-guard assignments, extra owner roles and direct grants remain blockers. The converter will not adopt already-scoped employee pivots without its own matching receipt. It does not create missing employees or roles, publish drafts, resolve privileged-account differences or automatically translate unknown permissions.

All selected employee updates, the receipt and a system audit commit in one **local database** transaction. Failure in any update, receipt or audit rolls the operation back. A checked empty gym also receives a receipt without inferred assignments. A fresh identical retry returns unchanged without extra audit. Both SEV and SPITAK run their own local conversions: these transactions are not distributed across databases, and one database's success does not activate the other.

## Receipt and bounded rollback

The receipt is private local review evidence, not a synchronization packet. It binds the physical database/connection fingerprint, gym identity/version, draft/copy fingerprint, publication UUID/version/fingerprint, referenced original/target role definitions and grants, user UUID/local ID/version/gym/status/deletion state and exact original/resulting role IDs/scopes. It contains no employee names, contacts, passwords or documents. Numeric IDs and receipt rows must never be synchronized to the other database.

`rollback(gymUuid, expectedRollbackPlanFingerprint)` also requires maintenance/team mode and locked revalidation. It reverses only the recorded role-pivot updates, then records receipt version 2 (`rolled_back`) and a correctly directed audit atomically. Owner, profiles, definitions and all unrelated data remain unchanged. Receipt version 1 is `converted`; the UUID stays stable. Identical rollback retries do not write another audit row.

Rollback is refused if the observed state has changed: another employee/assignment, profile version/status/gym change, edited legacy or published grants, a newer publication/draft, a direct grant, mismatched database identity or damaged receipt all require explicit review. This prevents rollback from overwriting subsequent access decisions. It is not a general rollback of later application work. Rollback also does not drop schema, remove scoped definitions, change configuration or restart processes. Keep both applications paused until the complete coordinated rollout/recovery procedure verifies the whole pair and restores the intended runtime configuration.

A rolled-back receipt remains as history and is never silently replaced by another conversion. Repeat rehearsals from a restored snapshot; the synthetic tests use an enclosing transaction to restore the entire fixture before a fresh run. No receipt-clearing command is supplied.

## Verification and remaining rollout work

Shared `GymRoleAssignmentConversionTest` exercises the actual converter, command and migrations with SQLite memory: all eight roles, multi-role/inactive/deleted/unassigned users, global owner/other-gym retention, fresh retries, exact rollback/audit direction, profile/definition drift, new publications, stale/cross-gym plans, direct/orphan/mixed/untracked assignments, audit/outer rollback and receipt/schema retention. Native SPITAK runs the same tests with its own application code.

`sh tests/run-role-copy-mysql.sh` now uses the real converter in its disposable MySQL role/context/assignment/publication fixture, including JSON receipt ordering, idempotence, exact rollback and rejection after a new publication. The SEV-only two-database employee transport fixture first converts legacy links in both databases and then exercises the [existing scoped employee aggregate](GYM_SCOPED_USER_SYNC.md):

```sh
SPORTCRM_MYSQL_TEST_SCRIPT=tests/integration/scoped-user-sync-mysql.php sh tests/run-role-copy-mysql.sh
```

These fixtures have no network or persistent application volumes. They do not establish restored production-data compatibility, distributed rollback, production locking/performance or live rollout readiness. The separate [pair coordinator and synthetic failure rehearsal](GYM_PAIR_CONVERSION.md) are now prepared. Missing/privileged-account decisions, restored-data rehearsal, queued legacy payload handling, remaining raw pivot writers, ordinary runtime/team contexts, automatic publication transport integration and the first business permission-enforced module remain required. Working runtime settings and current CRM access stay unchanged.

The selected SEV suite passed **943 tests with 5806 assertions**, including 32 shared conversion cases. Native SPITAK passed **639 tests with 3744 assertions**. Both disposable MySQL 8.4.11 role/conversion fixtures passed **80 checks**; SEV's two-database conversion-then-transport fixture passed **20 employee aggregate checks**. PHP formatting/syntax checks passed. Full application suites and browser interaction were not repeated for this internal/console-only stage; previous unrelated full-suite issues remain outside this change. No persistent database migration/conversion, team-mode activation or served-asset change was performed. Logs: `/tmp/sportcrm-sev-assignment-conversion-baseline-20261209.log`, `/tmp/sportcrm-spitak-assignment-conversion-baseline-20261209.log`, `/tmp/sportcrm-sev-assignment-conversion-mysql-20261209.log`, `/tmp/sportcrm-spitak-assignment-conversion-mysql-20261209.log`, `/tmp/sportcrm-sev-assignment-conversion-transport-mysql-20261209.log`.
