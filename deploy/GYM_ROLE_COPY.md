# Scoped role copies: preparation and offline building block

This stage prepares uniqueness for same-name gym roles, a read-only copy plan and an internal initialize-once service. **It does not migrate employee assignments or enable permissions/teams in either application.** There is no HTTP initialization route, apply command, queued copy job, draft-save hook or automatic backfill for live roles. The editor still saves inactive drafts.

## Uniqueness preparation

`2026_12_07_000002_prepare_scoped_role_uniqueness.php` follows the existing nullable `team_id` expansion. It preserves all role IDs, names, delegation groups, grants and pivots. It adds a generated virtual `roles.scope_key = coalesce(team_id, 0)` and a unique index on `scope_key + name + guard_name`, installing it **before** dropping the old name/guard index. Global NULL scope maps to reserved zero, so global role names, including web owner, remain unique. Positive gym IDs permit independent same-name roles. Generated scope keys cannot be supplied or updated as ordinary application data.

The migration expects the reviewed legacy configuration, the original unique index and empty scopes in roles and both assignment tables. Unexpected or partial schema changes cause refusal. Rollback first checks the same empty-scope requirement, restores the old unique index and only then removes the new index/key. Saved scoped data blocks rollback; it is never deleted or unscoped automatically. Existing nullable pivot columns and primary keys are retained; the later assignment/context migration remains separate.

The source migration is supplied in both applications. This implementation has **not** run it on persistent databases. Rehearse in an intended local/staging copy before deployment. It creates no roles by itself and leaves `permission.teams` false. Do not populate team columns or enable team mode just because this migration exists: legacy request/seed/sync writers and team context are not cut over yet. MySQL DDL implicitly commits, so an interrupted ALTER may leave a partial schema; inspect the recorded schema/indexes before recovery rather than rerunning blindly. The disposable MySQL test establishes functional SQL behavior, not locking time on production table sizes.

## Read-only plan

After a gym draft has been saved, preview by its **shared gym UUID**:

```sh
php artisan access:role-copy-plan GYM_UUID
```

For SEV Docker, use `docker compose -f compose.yml exec -T app php artisan access:role-copy-plan GYM_UUID`. The command has no apply option, writes no files/data and sends no jobs. It can report the intended copies before the uniqueness migration (`schema_ready=false`), provided draft/history and scope expansion exist. A successful exit means a plan was generated, not that activation is ready. Missing/corrupt drafts, missing legacy roles and unresolved grants fail explicitly; the current template is never substituted for a saved decision.

The plan contains draft UUID/version, a content fingerprint, portable gym-role identities, local source/copy IDs, delegation metadata, desired grant names and missing permission definitions. It includes no employee profiles, passwords, contact fields or automatic account creation. Local IDs are informational and do not form portable identity or fingerprint. Role ordering is canonical across JSON engines.

The eight saved roles use their explicit draft grants inside the reviewed permission scope. Existing global-role grants outside that scope are retained only when they are already known gym permissions of the web guard. Unknown old names (for example `product-list`), platform grants and other guards require an explicit migration decision and block the plan; nothing is silently dropped or broadly granted. Delegation must match the reviewed draft. Unused/other global roles are not cloned. Direct user grants are untouched and still need separate migration review.

## Internal initialization

`GymRoleCopyService::initialize($gymUuid, $draftUuid, $draftVersion, $fingerprint)` is available only as an internal building block for the **future coordinated cutover**. Current application flows never call it. It refuses normal operation and requires both configured team mode and application maintenance, plus the prepared uniqueness index. These guards do not stop workers/other writers: the later orchestrator must explicitly quiesce them. Do not manually change configuration or maintenance state to invoke the method in a running database pair.

The service locks/rechecks the gym, saved draft and role state inside one transaction. A stale draft identity/version or changed desired configuration invalidates the reviewed fingerprint. It creates missing global permission definitions and eight unassigned scoped roles, with exact reviewed grants and transactional audit. Legacy global roles, employee assignments, direct grants, drafts and module settings are retained. Permission cache invalidation runs after the outer commit; a cache failure after commit does not mean the role transaction was rolled back. A retry must inspect the stored state first.

Repeating an identical initialization returns unchanged without extra rows or audit. Partial copies, custom scoped roles, scoped owners, mismatched delegation or changed copied grants cause refusal. Initialization is not an update/reset command and cannot overwrite manual settings. Applying later draft revisions needs an explicit publication/update lifecycle; this service does not implement it. No role/grant transport is activated; the legacy SEV sync guard rejects populated scopes until the coordinated scoped transport is installed.

## Verification

The access baseline covers SQLite uniqueness/migration/rollback, preserved legacy IDs/grants/pivots, global and per-gym collision handling, saved-draft plans, two-gym isolation, stale/cross-gym plans, JSON order, partial/manual settings, unsupported grants, audit rollback and disabled write guards:

```sh
sh tests/run-access-baseline.sh
```

A standalone rehearsal exercises the actual role/draft migrations and copy service on a fresh **MySQL 8.4** database, including case-insensitive global-owner uniqueness, independent gym names, populated-scope rollback refusal, empty-scope rollback/reapply, two-gym copies and unchanged assignments:

```sh
sh tests/run-role-copy-mysql.sh
```

It uses existing local images (`sportcrm-app:latest`, `mysql:8.4`), never pulls/builds, exposes no ports and disables networking in both containers. Database files live only in tmpfs; containers share only a temporary Unix-socket directory. The application source/vendor are read-only. The runner removes its uniquely named server and temporary files on exit. SPITAK may set `SPORTCRM_TEST_VENDOR` to the matching installed SEV vendor as for the existing baseline runner. This is a minimal fixture, not a rehearsal of all application migrations or production data volumes. Browser behavior is unchanged and was not retested by this backend stage.

Next: coordinated employee/direct-grant migration and team context, scoped transport/account rules, publication updates and a selected staff rollout. These copies alone do not complete activation.
