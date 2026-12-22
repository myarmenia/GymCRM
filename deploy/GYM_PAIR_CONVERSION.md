# Coordinated SEV / SPITAK assignment conversion preparation

Prepared on 2026-12-09. SEV now has an internal `GymRolePairConversionService` and a **read-only** `access:pair-conversion-plan` command. It reviews the complete default database and `mysql_second` before either is converted. SPITAK continues to supply the shared local converter and receipt schema; SEV orchestration is not copied into its application.

This is an offline assignment step, not live multi-tenant activation. `cutover_ready` always remains false, including after a successful internal conversion. No working database, migration, configuration, queue, frontend or production deployment was changed by this implementation. Do not run pending migrations or change `permission.teams` in the working apps for this stage.

The follow-up [legacy writer and queued-user boundaries](GYM_ROLE_WRITE_BOUNDARIES.md) now guard old staff saves/seeders and refuse user jobs from another role mode. They do not replace scoped staff/forms/readers or complete ordinary runtime/queue rollout.

## Read-only pair review

From SEV, after the isolated rehearsal copies have the prerequisites described in [local conversion](GYM_ASSIGNMENT_CONVERSION.md):

```sh
php artisan access:pair-conversion-plan
```

The command has no apply option or gym filter. Scope activation affects the entire database, so a single selected gym cannot establish pair readiness. It may also run with teams disabled and without maintenance, but writes nothing. Both connections must exist, use the same driver, identify distinct databases and have no ambient transactions. Separate SQLite memory connections are allowed for tests. Local IDs and receipt connection names remain database-specific.

Each active gym must already have valid saved draft history, exact role copies, the matching tracked publication, scoped uniqueness/assignment columns and receipt storage. All gyms (including tombstones) and all users are compared by UUID. Gym version/deletion state and user version, gym UUID, active/deleted status and semantic role names/guards must match. Inactive, soft-deleted, multi-role, global-owner and unassigned accounts are included. Role/gym/user numeric IDs need not match. The report excludes names, contacts, passwords and identity-document fields; it does not compare those profile contents independently of their version.

Published UUID/version/fingerprint must match for each gym. Each local conversion plan must be valid independently, including owner, orphan/model/guard/scope, direct-grant and exact published-draft checks. Missing employee accounts, including privileged ones, block the whole pair. The coordinator creates no accounts and infers no promotion, deletion, role or permission decision. Reconcile version/profile/assignment differences through a separately reviewed operation before generating a fresh pair plan.

The JSON contains safe inventories, per-gym local review fingerprints/receipt states, blockers and a pair fingerprint. Exit zero means `mapping_ready=true`, not authorization or runtime readiness. Common blockers:

| Code | Review required |
| --- | --- |
| `database_review_failed` | Connection/schema/identity review could not complete for that side. |
| `local_conversion_review_failed` | Inspect that gym with the local assignment/conversion reports. Missing storage/publication, unresolved grants or receipt drift can cause this. |
| `missing_pair_gym`, `missing_pair_user` | Resolve the missing UUID explicitly; the coordinator never creates it. |
| `different_pair_gym`, `different_pair_user` | Reconcile the listed identity's versions/status/gym/roles. |
| `different_pair_publication` | Publish/synchronize the same reviewed role definition first. |
| `partial_or_rolled_back_conversion_requires_recovery` | Review local receipts; do not silently continue or clear history. |

Query/connection exception text is deliberately excluded because it can contain private database/profile values. A side failing review does not prevent read-only review of the other side. The original default connection is restored on every path. Reports are per-database transaction snapshots, not a distributed snapshot; all writers must be stopped before reviewing the final cutover plan.

## Internal execution and failure handling

`convert(expectedPairFingerprint)` has no HTTP, command, worker, registry or editor caller. It requires team mode, local maintenance and a consistent registrar with no inherited gym context. **These checks cannot prove that SPITAK, its scheduler/workers, integrations or other SEV writers are stopped.** Exclusive coordinated maintenance remains an external prerequisite, not a new feature flag.

Before the first write it rebuilds both complete reviews, rejects blockers/stale fingerprints and requires every gym on both sides to be pending. A verified pair whose receipts are all already converted returns unchanged. Mixed/rolled-back states refuse automatic continuation. Execution uses each original reviewed local fingerprint, converts all primary gyms followed by all secondary gyms, and then verifies the whole pair again. Every local converter transaction binds that database's own connection identity and retains its receipt/audit; neither numeric IDs nor receipts cross databases.

If a later step or final verification fails, execution stops and attempts to reverse only this invocation's completed steps, in reverse order. Each reversal checks the expected receipt UUID and obtains the local guarded rollback plan. A failed call may actually have committed before its response was lost: its receipt must match the original local plan before that step is included in compensation. An unreadable or unexpected result requires review rather than an assumption that nothing committed.

| Result | Operational meaning |
| --- | --- |
| `converted` | All local conversions and final pair review succeeded; runtime is still not ready. |
| `unchanged` | Fresh review proves all conversions already match their local receipts. |
| `failed_rolled_back` | Failure occurred; committed assignment steps were reversed or no step committed. Local receipts/audits remain. Keep both apps stopped. |
| `recovery_required` | At least one result cannot be established or guarded rollback refused. The recovery list identifies the side/gym/receipt. Keep both apps stopped and inspect it. |

This is compensation across independent commits, **not a distributed transaction**. Later user/role/publication changes can legitimately block rollback. A process kill cannot execute the compensation handler; retain command/operator output and inspect all local receipts on restart. There is no durable pair journal, automatic crash-resume, force rollback or receipt deletion command. All-`converted` receipts allow a fresh full verification; mixed and rolled-back receipts require explicit recovery review. Never claim complete rollback from an unreadable database or restart one application alone.

Receipts created from SEV's `mysql_second` are bound to that connection identity. They cannot be rolled back by pretending to be SPITAK's differently named local connection. Use the same coordinator connection/configuration during recovery. Restoring a coordinated database snapshot is a separate operation, and can discard later data; it must not be inferred as authorized from a failed conversion.

## Rehearsal sequence before a real rollout

1. Restore a consistent pair of database copies in a separate environment. Keep its applications, workers, scheduler and external integrations isolated from working systems. Use reviewed, explicit schema preparation only; unrelated pending branch migrations must be assessed separately.
2. Inventory/reconcile gyms, accounts, legacy assignments/direct grants and draft history. Record explicit decisions for missing privileged accounts. Do not assign everything or create privileged users automatically.
3. Prepare exact reviewed publications in both copies under maintenance. Generate both local conversion plans and the whole-pair report; resolve every blocker, then retain the new fingerprints.
4. In a fresh isolated process with both sides' writers stopped, rehearse the internal coordinator. Check each database's local role IDs/scopes, all receipts/audits, global owner, unchanged profiles/definitions and complete-pair verification. Rehearse second-side failure and both successful/refused compensation. Start each new rehearsal from restored copies, retaining the previous evidence.
5. Complete queued legacy payload handling, remaining raw role/permission writers, ordinary HTTP/worker team contexts, publication sync integration and the first permission-enforced business module. Measure lock/migration duration on the restored data. Only after those checks should a separate reviewed rollout procedure cover configuration, deployment/restarts, access smoke checks and reopening both applications.

No restored working/production data was used in this stage. Synthetic fixtures establish the coordinator protocol, not deployed-data compatibility, production locking/performance or full application access behavior. They do not authorize running the internal writer on working data.

## Isolated automated checks

`GymRolePairConversionTest` uses two SQLite memory databases with different local IDs/column ordering. It covers read-only command privacy, whole-pair identity/publication differences, missing privileged users, existing local blockers, stale reviews, configuration/context/transaction guards, partial/crash states, owner/multi-role/inactive/deleted/unassigned preservation, idempotence and failure/ambiguous-commit/guarded recovery.

Run these commands from SEV; SPITAK retains its own existing local-converter tests and MySQL fixture.

```sh
sh tests/run-access-baseline.sh
SPORTCRM_MYSQL_TEST_SCRIPT=tests/integration/pair-conversion-mysql.php sh tests/run-role-copy-mysql.sh
```

The MySQL runner uses existing local images, no network/ports, no persistent application volumes and tmpfs storage. The new allowlisted fixture creates its own two empty databases and resets only those owned fixture databases between scenarios. It exercises actual MySQL conversion/JSON receipts, a real second-database audit trigger failure, exact compensation, missing-account refusal, lost acknowledgement after commit and guarded refusal after a later profile change. It never imports or clears working application data.

SEV's selected regression passed **972 tests with 5977 assertions**, including **29 new pair cases with 171 assertions**. The isolated MySQL 8.4.11 pair fixture passed **27 checks**. New PHP formatting checks and `git diff --check` passed. SPITAK receives documentation only at this stage; its executable code is unchanged from the previously verified 639-test/80-MySQL-check local-converter stage, so those suites were not repeated. No full application suite, browser interaction or restored-data rehearsal was run for this internal/console step. Logs: `/tmp/sportcrm-sev-pair-conversion-baseline-20261209.log` and `/tmp/sportcrm-sev-pair-conversion-mysql-20261209.log`.
