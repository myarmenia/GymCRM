# Scoped employee-role transfer

`ScopedUserRoleTransferService` is a shared **internal, offline** building block in SEV and SPITAK. It transfers assignments between existing, already-converted accounts by user UUID and gym UUID + exact role name/guard. SEV's existing user aggregate now has a [guarded offline scoped adapter](GYM_SCOPED_USER_SYNC.md) that reconciles existing profiles and invokes it. No HTTP/Artisan apply endpoint, seed or editor-save hook was added. `permission.teams` remains false in both applications; the legacy synchronization path still refuses populated scopes, and the prepared scoped path additionally requires coordinated maintenance and both databases' readiness.

This stage does not migrate legacy assignments, publish role definitions, activate draft settings or change production/local employee access. It adds no migration or environment flag.

## Packet and read-only plan

`snapshot($sourceConnection, $userUuid)` reads one existing account, including inactive/soft-deleted accounts, into `gym_user_roles_v1`. The packet contains only a portable user UUID, profile version/status/gym identity and assigned role definitions. Numeric gym/user/role/permission IDs, profile contacts and credentials are excluded. Explicit empty role/permission lists remain empty. The canonical fingerprint ignores role/permission and JSON object ordering and is independent of local IDs.

Scope columns and generated scoped uniqueness must already be prepared. Roles/pivots must be consistently scoped to the user's existing, non-deleted gym. The eight reviewed web gym roles are supported; founder stays separate from global owner. Unknown/custom/case-variant/other-guard roles, orphan/duplicate/foreign assignments and unknown/platform/other-guard role grants are rejected. Unsupported packet fields/schema versions, including numeric IDs, fail validation.

Every direct user permission blocks snapshot/transfer pending an explicit migration decision. The service neither silently preserves those grants nor drops/translates them. Platform owner is represented by its explicit global identity with `permission_names=null`; global owner permission definitions are outside gym transport. An owner must have only that global assignment and no direct grants.

`plan($targetConnection, $packet)` reads and resolves the target without writing. The account, gym and every requested role must already exist. **No account is created**, including privileged accounts; future account creation rules belong to the aggregate orchestrator. It never guesses a target role from a global or foreign same-name row. Source and target role grants/delegation must agree exactly. A mismatch requires role-definition publication/synchronization first; assignment transfer never rewrites grants to make the check pass.

The target profile UUID, version, gym UUID, activity and deletion state must already match the source packet. The future caller must first choose/reconcile the profile version in its encompassing target transaction. The helper does not decide which database's branch wins and is not an independent role-only last-writer-wins synchronizer. In particular, it must not be queued as an independent delayed packet while profiles/roles change outside aggregate versioning.

The plan contains resolved target IDs, old portable roles, a change indicator and both portable snapshot and **local plan** fingerprints. The local token binds target user/role/gym IDs and observed assignments. Re-run after target changes; a source snapshot fingerprint alone is not an apply token or authorization.

## Guarded internal writer

`apply($targetConnection, $packet, $expectedPlanFingerprint)` requires **team mode and coordinated maintenance**. These checks do not stop workers or other raw writers; the future cutover orchestrator must stop them explicitly and refresh all application processes. Do not toggle configuration or maintenance on a running pair to invoke this helper manually.

The writer takes one explicit target connection, opens a transaction (or a nested savepoint), locks/revalidates the target profile, gym, assignment and role/grant rows, rebuilds the plan and rejects stale review tokens. It replaces only the selected user's role pivots, writing that database's local `role_id` and `team_id`. Other users/model types are retained. Profiles, user versions, direct grants, role definitions/grants, drafts and modules are unchanged. Automatic owner promotion/removal is refused; an existing owner's identical global/null assignment is unchanged.

An actual change writes `user.scoped_roles_transferred` to **the same target connection and transaction**. The audit has a system-transfer marker and null actor ID: an authenticated ID from SEV must not be mistaken for the same numeric employee in SPITAK. Audit failure or outer rollback restores the original pivots. A fresh identical plan is a no-op without another audit. Reusing an old pre-change plan can fail as stale; inspect/replan after any uncertain commit.

The in-process wildcard permission index is invalidated after the outer commit. Role definitions are not changed, so the helper does not delete a persistent global permission cache using the other application's settings. Escaped `User` relations are not refreshed by this raw connection API; the caller must use the prepared permission context/lifecycle boundaries and refresh/restart its models/processes. This helper does not solve concurrent/coroutine authorization isolation.

## Remaining integration

The existing `UserSyncService` now separates its legacy path from an offline scoped path for already-existing same-gym accounts. The prepared adapter requires identical tracked publications, applies profile/assignment/dependency changes and audit in one target transaction, and refuses missing accounts, gym moves, direct grants and owner promotion/removal. Ordinary runtime synchronization, coordinated legacy assignment conversion, complete privileged-account rules, pending legacy queue handling, remaining raw pivot writers and both applications' runtime activation remain required. Originating role edits must still be authorized before aggregate dispatch. A well-formed packet is not actor authorization.

Maintenance-only transfer is deliberately not a live permission-edit workflow. Independent draft branches and role-definition revisions still need their publication/conflict lifecycle. Rehearse the complete pair on restored staging databases before activating business routes or exposing new apply controls.

## Verification

The two-database PHPUnit fixture uses different user/gym/role/permission IDs, same-name roles across gyms and global collisions. It checks forward/reverse transfer, multiple/empty roles, founder/global owner, inactive/deleted/no-role accounts, missing privileged accounts, malformed packets, grant/delegation mismatches, direct grants, stale profile/plan/IDs, atomic target-only audit and nested rollback. Containers have no network and SQLite is in memory. No tests run in the application's working database.

The standalone disposable MySQL 8.4 fixture also exercises actual scoped assignment writes, local pivot IDs, nested rollback, atomic audit, fresh idempotent retries and unchanged profiles/role definitions/grants. Its manual fixture conversion is not a persistent employee migration. These checks do not establish production-scale locking, distributed conflict handling or cutover readiness.

The new shared class has 61 passing PHPUnit cases. The selected regression suites pass **825 tests / 5401 assertions in SEV** and **578 / 3520 in native SPITAK**. Each application's disposable MySQL 8.4.11 fixture passes **54 checks**. New PHP formatting and integration-script syntax checks pass. Full suites and browser interaction were not repeated for this internal, unused building block; prior unrelated full-suite issues remain documented. No persistent database migration/data write, runtime activation, environment or frontend asset change was performed by this stage.
