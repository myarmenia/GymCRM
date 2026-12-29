# Existing employee aggregates with published gym roles

Follow-up: [ordinary role and employee synchronization](GYM_RUNTIME_ROLE_SYNC.md) adds the reviewed runtime path, atomic editor publication, ordinary SEV delivery and new-account evidence. Working team flags remain disabled. The historical maintenance-only boundary below now applies to the original bootstrap/rehearsal APIs.

Prepared on 2026-12-09 in SEV's existing `UserSyncService`. SEV remains responsible for both synchronization directions; SPITAK does not acquire a synchronizer, worker or new access switch. No persistent migration, role conversion, permission-team activation, environment or frontend change is included.

## Current mode and prepared mode

With `permission.teams=false`, the existing legacy path still checks both databases for unexpected scoped data and uses legacy role identities/pivots. Its profile-image behavior and existing account/dependency creation remain unchanged. The new adapter performs no database queries on this path.

With teams enabled, `ScopedUserSyncAccess` requires coordinated maintenance and an already prepared pair before the existing aggregate handler can proceed. Both applications' writers and workers must be stopped by the future cutover orchestration. Checking SEV's maintenance flag does not stop SPITAK or prove its runtime configuration is ready. This stage does not enable ordinary scoped synchronization while applications are running; the scoped path is for the offline rehearsal/cutover.

The pair requires scoped uniqueness, scope columns and publication storage in both databases. Preflight refuses any direct permission grant, unconverted/foreign/mismatched/orphan assignment, unsupported model/guard, scoped owner or owner combined with gym roles. Legacy global role definitions may remain unassigned. Missing accounts are refused, including missing owner/super-admin accounts; this path does not create users. Moving an employee to another gym is a separate reviewed operation. The selected gym is checked against both accounts in every direction before profile or image writes.

## Definitions before assignments

The employee's actual source assignments are read through shared `ScopedUserRoleTransferService`. Its gym must have a tracked [publication](GYM_ROLE_PUBLICATION.md), and the actual eight role definitions must still match that publication. Source and target publication UUID, version and fingerprint must be identical. Role-definition synchronization must happen explicitly first; the employee handler cannot publish drafts or overwrite target definitions as a side effect. A newer inactive draft does not change the published employee grants.

Roles are resolved by gym UUID + exact role name + guard, never remote numeric IDs or a global same-name fallback. Empty assignment lists, multiple reviewed gym roles, founder, inactive/soft-deleted status and existing global owner assignments are retained. Owner promotion/removal is refused. Existing gym roles, including super_admin, can be transferred between existing same-gym profiles when the source aggregate is newer; originating staff-role changes must still be authorized before synchronization. Packet validity alone is not actor authorization.

## Version decisions and transaction

The original aggregate direction/version rules remain: a higher source version can update the target; an older explicit source conflicts; equal versions compare profile, portable assignments/publication, entry permissions and freezes. Different roles at the same profile version conflict rather than silently replacing assignments. Originating role edits must increment the user aggregate version, as the existing staff update service does.

The target user is locked and its profile/version, prior owner boundary and publication are rechecked before writes. Profile/status/raw password hash, local scoped pivots, role-transfer audit, entry dependencies and trainer freezes are committed together. Audit or later dependency failure rolls everything back on the target connection. Source data is retained. Identical aggregate retries add no writes/audit. Source and target ambient transactions are refused to prevent exporting uncommitted state or holding an outer source transaction over target I/O. This is one atomic target operation, not a distributed transaction across both databases.

The scoped path treats image as part of the versioned profile. A conflict cannot update image separately. Legacy mode retains the existing SPITAK image ownership behavior; live scoped image ownership remains part of the future runtime rollout decision.

Scoped dependency preflight additionally requires entry codes to belong to the selected employee's existing gym, with non-deleted gym/code storage. Existing target codes cannot be borrowed from another gym. Entry-permission and freeze UUID collisions belonging to another employee/model are refused before writes. Missing card dependencies for the same already-existing gym can be created through the existing dependency service. No new gym is inferred for the scoped employee or its card. The legacy dependency behavior is unchanged.

Assignment cache invalidation uses the shared helper's after-commit wildcard invalidation and prepared permission-context relation cleanup. Published definition cache observation remains the separate publication epoch mechanism. Ordinary callers must still use the correct fresh gym/platform context before checking permissions.

## Verification

`ScopedUserSyncTest` exercises the real existing handler with two independent SQLite memory databases and actual prepared migrations/publications. It covers both directions, different local IDs, combined profile/role/card/freeze updates, owner boundaries, founder/cleaner, multiple/empty roles, inactive/deleted status, equal-version conflicts, image retention, draft/publication separation, pair readiness, selected-gym restrictions, foreign/deleted dependencies, audit/late failure rollback and ambient transaction refusal. Existing legacy user-sync tests remain in the selected regression runner.

Run `sh tests/run-access-baseline.sh` for the selected isolated SQLite regressions. Run the following for the complete scoped employee aggregate on a new no-network tmpfs MySQL server with two disposable databases:

```sh
SPORTCRM_MYSQL_TEST_SCRIPT=tests/integration/scoped-user-sync-mysql.php sh tests/run-role-copy-mysql.sh
```

The runner permits only its two known fixture script paths, uses installed local images, exposes no TCP ports and cleans up the temporary server/socket. The fixture validates environment, socket, database allowlist and empty current schema before creating records. It copies neither persistent database data nor environment files. The default runner continues to exercise the prior role-copy/context/assignment/publication scenario.

The selected SEV regression run passed **911 tests with 5682 assertions**, including 47 scoped employee aggregate cases. Disposable MySQL 8.4.11 passed **20 complete employee aggregate checks** across two databases; the default role-copy/context/assignment/publication fixture also passed **69 checks**. Logs: `/tmp/sportcrm-sev-scoped-user-sync-baseline-20261209.log`, `/tmp/sportcrm-sev-scoped-user-sync-mysql-20261209.log`, `/tmp/sportcrm-sev-scoped-user-sync-mysql-baseline-20261209.log`. Full application suites/browser checks were not repeated for this backend-only step; the previously recorded unrelated full-suite failures remain outside this change. SPITAK receives synchronized operating documentation and shared class comment updates only; its executable shared services remain unchanged in this step.

## Remaining rollout work

The [guarded local converter and receipt-bound rollback](GYM_ASSIGNMENT_CONVERSION.md) are now prepared; the disposable two-database fixture performs those conversions before aggregate transport. Full-pair orchestration, restored-data rehearsal, missing/privileged-account review, queued legacy payload handling, remaining raw pivot writers, ordinary runtime/team contexts and business permission enforcement remain required. Automatic published-definition aggregate integration and live scoped account/gym creation are also pending. Keep teams disabled and leave the pending scoped uniqueness/publication/conversion-receipt migrations unexecuted in working databases until the coordinated procedure is complete. This stage does not establish production readiness or production-scale locking/performance.
