# Portable role identity and legacy-sync guard

This stage prepares read-only scoped role/assignment lookup and protects the current SEV user synchronizer from partial team activation. It does **not** create scoped roles, change constraints/pivots, migrate assignments, activate teams, copy role grants or connect draft permissions to staff routes. No migration or environment flag is added.

## Role identity

`GymRoleIdentity` identifies a gym role by **gym UUID + role name + guard**. Only the reviewed `web` guard is supported for future scoped identities. Local gym/role IDs are deliberately absent. The gym UUID is normalized to lowercase. Same-name roles in different gyms have different identities. `founder` is a gym role. Platform `owner` has its own explicit global identity and cannot be constructed as a gym role.

`RoleIdentityResolver::scopedRoleId($connection, $identity)` resolves a prepared identity through the local gym UUID and then the role's local `team_id`. It requires exactly one existing, non-deleted gym and exactly one matching role. It never falls back to another gym, the same numeric ID, a same-name global role or another guard. Role name/guard spelling must match exactly even under case-insensitive database comparison; case variants of the reserved owner name cannot become gym identities. The owner lookup requires a global/null-scoped web owner. Missing/ambiguous matches are errors; no dependent record is created.

`scopedAssignments($connection, $modelId, $modelType, $gymUuid)` reads future scoped assignments into these portable identities. Each gym assignment must have matching role/pivot scope and belong to the explicitly selected gym. Null/inconsistent/foreign contexts, missing roles, duplicate assignments and scoped owner records are rejected. Owner accounts with additional gym roles require an explicit migration decision. Other model types are not included. These methods read raw rows without enabling Spatie teams or changing ambient team context; they are prepared building blocks for the coordinated cutover, **not a new active user-sync mode**.

Direct permission grants, role permission lists, role versions and delegation metadata are not transported by these identity methods. Their migration/synchronization still needs the coordinated implementation described in [GYM_ROLE_MIGRATION.md](GYM_ROLE_MIGRATION.md). A resolvable identity alone is not proof of authorized account creation or permission to assign that role.

## Current SEV user synchronization

SEV still transports legacy global roles by name/guard and retains the existing wire payload/fingerprint format. Its lookup now requires one target role instead of silently keeping one same-name row in a keyed collection. Orphan source assignments and multiple assigned source roles sharing one name/guard are errors instead of silently losing their distinctions. Missing/ambiguous target roles roll back the complete target transaction, including newly created dependencies.

Before processing any direction (`auto`, SEV → SPITAK, SPITAK → SEV), the service checks **both connections**. Enabled `permission.teams` or any non-NULL configured team column in `roles`, `model_has_roles` or `model_has_permissions` stops legacy synchronization with an explicit exception before profile/dependency writes. The target is checked again inside its transaction and role readers/resolvers check their connection. A failed guard leaves the queued aggregate to the existing error/retry workflow; it does not force a downgrade, clear scope or switch modes automatically.

Unmigrated schemas and prepared all-NULL scope columns continue working. The guard is conservative across the complete permission tables, including unrelated users/models, because the database pair must not be partly cut over while legacy writers are running. It reads schema/state on every invocation rather than caching an all-clear across jobs. This adds read queries to user synchronization. It is not a distributed lock: the future migration still requires coordinated writes/queue quiescence and a staging rehearsal; do not populate scopes or enable teams while legacy workers are processing.

SPITAK receives the shared identity/resolver/tests only. No SEV worker or synchronizer is added there. Existing SPITAK request authorization and draft editor behavior are retained. The SEV guard does not protect independent raw pivot writers or old workers; all deployed workers must be refreshed through the normal deployment workflow.

## Verification

Isolated tests exercise two databases with different gym/role IDs, same-name roles in multiple gyms, global/guard collision rejection, owner/founder separation, orphan/duplicate/inconsistent assignments and read-only lookup. SEV integration cases cover all three scoped tables on either connection in all three directions, team activation rejection, transaction rollback and unchanged profile images, dependencies and assignments on failure. The existing both-direction legacy regression still uses different IDs and the real scope-preparation migration.

Run `sh tests/run-access-baseline.sh`. Tests use no-network containers and SQLite in memory. This does not establish MySQL concurrency, deployed-worker compatibility or actual cutover readiness. Live staff access still uses the corrected existing authorization; the editor continues saving inactive drafts.

## Follow-up assignment transfer

The shared [scoped employee-role transfer helper](GYM_SCOPED_ROLE_TRANSFER.md) now builds canonical user/role packets, compares existing target definitions and provides a guarded offline transactional pivot writer with target-local audit. It neither creates accounts nor publishes grants and has no runtime/command/legacy-sync caller. Profile/gym/version/status must already be reconciled; owner promotion/removal and all direct grants require separate explicit handling. The legacy guard described above remains in force. This building block does not complete the aggregate transport or coordinated migration.
