# Preparing gym-specific roles

This step expands the legacy schema and adds a read-only inventory. It does **not** activate Spatie teams, create gym-specific role copies, migrate assignments, map old permissions to new ones, or connect `AccessService` to business endpoints. The same preparation is provided in SEV and SPITAK. No actual application database was migrated by this implementation.

## Current preparation

`2026_12_04_000001_prepare_gym_role_scope_columns.php` adds nullable, indexed `team_id` columns to:

- `roles`;
- `model_has_roles`;
- `model_has_permissions`.

The future team context represents the local gym. Existing rows keep NULL and existing unique/primary keys stay in place. Old code can continue inserting roles and pivots without specifying a team. Role IDs, names, `g_name`, existing role/direct permission grants and user assignments are retained. `permission.teams` remains false. The expansion deliberately does not yet allow duplicate `admin`/`trainer` role names across gyms.

The migration checks all three expected legacy tables before making changes. It refuses to silently adopt a pre-existing `team_id` column. Rollback checks all three tables first and refuses if any scoped data exists, rather than deleting the context of a role or grant. During this preparation no application service writes non-NULL scope values. Do not populate the columns or enable teams until the coordinated cutover is implemented and tested.

For a local database rehearsal, run separately from each checkout with its intended local environment:

```sh
php artisan migrate --path=database/migrations/2026_12_04_000001_prepare_gym_role_scope_columns.php
```

This is an additive schema rehearsal, not a role migration. MySQL ALTER/index creation on the deployed table sizes still requires staging verification; SQLite tests do not establish production locking time or a safe production deployment window.

## Inventory without changing access

Run from either checkout:

```sh
php artisan access:roles-report
```

The command works before or after applying the expansion. It prints JSON and has no apply option. It does not connect to the other application's database, submit jobs, create files, or write grants/settings. A successful exit means the report was generated, not that a team cutover is safe. It refuses an already activated `permission.teams` configuration because its analysis assumes the current legacy schema.

Report fields include:

- Presence of each scope column and the number of already populated scope values. Unexpected populated scope requires investigation.
- Gym-role candidates grouped by shared gym UUID, legacy role name and guard, with local legacy role ID and delegation group. The same global admin assigned in two gyms appears as two candidates; no copies are created.
- Current role permission names/guards and counts of assigned, inactive and soft-deleted users. Historical assignments are inventoried rather than silently discarded. Founder remains a gym role separate from platform owner.
- Platform-owner account count. A web-owner account's assignments, including any additional gym roles, are excluded from gym-copy candidates for deliberate platform-context handling.
- Direct permission assignment count and legacy/other-guard permission definitions that need mapping review. The report does not infer new permissions from a role label or grant all permissions belonging to an enabled module.
- Unassigned users, missing/unmapped/deleted gyms, orphaned assignments, other guards/models and unused global roles. These records need explicit decisions; they are never attached to a guessed default gym.

The report contains role/gym identifiers and aggregate counts, not employee names, emails, passwords, phone numbers or passport fields. Compare SEV and SPITAK candidates using **gym UUID + role name + guard**, not local numeric role/gym IDs. It is an operational inventory across several queries; rerun it against a consistent staging snapshot when reconciling a cutover, rather than treating counts collected during concurrent writes as a migration manifest.

## Remaining work before gym-specific grants can be used

The follow-up [scoped-role uniqueness preparation and copy service](GYM_ROLE_COPY.md) are now implemented separately. A generated scope key preserves global uniqueness while permitting future same-name gym roles. A read-only `access:role-copy-plan GYM_UUID` previews saved decisions; the internal copy initializer has no active caller and requires a future coordinated maintenance/team cutover. No persistent role copies or employee assignments have been created by this implementation.

The shared initial template and independent editable drafts are now prepared separately from live roles; see [GYM_ROLE_TEMPLATE.md](GYM_ROLE_TEMPLATE.md). These drafts let the future editor collect per-gym decisions without activating teams or creating duplicate live role names. They do not replace the identity, assignment and synchronization work below. Initialization copies a template once; it must never reset saved gym customizations.

1. Review the inventory in both applications. Define the new catalog permission grants for each existing role from actual allowed operations. The current eight legacy Spatie permission names do not describe the application's many role-based route/service checks; they cannot alone produce a complete or safe automatic mapping. Separate platform grants from gym grants and retain explicit direct-grant decisions.
2. Complete versioned, scoped role/grant synchronization. [Portable gym-role identity](GYM_ROLE_IDENTITY.md), the [guarded offline assignment transfer helper](GYM_SCOPED_ROLE_TRANSFER.md) and [versioned definition publication/transport with local cache observation](GYM_ROLE_PUBLICATION.md) are prepared. SEV's existing user handler now has an [offline scoped aggregate adapter](GYM_SCOPED_USER_SYNC.md): it requires identical tracked publications and existing same-gym accounts, then commits profile, scoped roles/audit and dependencies together. Publication validates actual definitions/history and refuses conflicts or manual drift. With teams disabled, SEV retains legacy role identity/pivots and rejects partial scope activation; the scoped path additionally requires coordinated maintenance. Automatic publication aggregate integration, coordinated assignment conversion, ordinary runtime activation and complete privileged/account-creation rules remain required. Source/target gym and employee identities map by UUID; repeated names must not collapse into one target role.
3. Review the [read-only employee assignment plan](GYM_ASSIGNMENT_PLAN.md) in each database. It maps exact role identities to the selected gym's copies, keeps owner global and reports direct grants, unresolved/orphan/foreign assignments and partial scope without changing them. The separate [local offline converter](GYM_ASSIGNMENT_CONVERSION.md) now rechecks those mappings against a tracked publication, updates role pivots and audit atomically, and retains a database-bound receipt for guarded rollback. Direct-grant and privileged-account decisions, full-pair coordination and restored staging rehearsal remain required; `cutover_ready` stays false. Disposable MySQL fixtures do not establish production-scale locking or full-app cutover readiness. Preserve legacy links and verify expected access before cutover; owner accounts without a gym must continue managing the platform.
4. Activate team context coherently in both apps. [Explicit gym/platform scopes and lifecycle cleanup](GYM_PERMISSION_CONTEXT.md) are now prepared and tested for HTTP, workers, commands and model caches. The selector alias is not attached to business routes and teams remain disabled. Address queued old payloads, all raw pivot writers and assignment/direct-grant conversion before rollout. Nullable columns or context helpers alone are not sufficient for activation.
5. Review module initialization for existing gyms, preserving every explicit owner choice including false and distinguishing unconfigured gyms. Connect a reviewed first module to the capability service and its record/delegation checks, with server/UI parity and rollback rehearsed, before broader rollout.

Until these steps are implemented, the current routes, corrected authorization, synchronization and owner module screen retain their existing behavior. This preparation adds no runtime switch.

## Verification

Migration tests exercise expansion/rollback with existing permission data, unchanged legacy uniqueness, old pivot inserts, preflight failure and refusal to drop populated scope. Report tests cover shared global roles in different gyms, owner/founder separation, direct grants, inactive/deleted accounts, unmatched assignments, missing/present/populated columns, command output and unchanged storage/queue. An SEV user-sync regression applies the actual expansion to both isolated databases and transfers a user and roles in both directions with different gym/role IDs.

Use `sh tests/run-access-baseline.sh` for the selected regression suite. Tests run in the existing application image without network access, with read-only source, temporary storage/cache and SQLite in memory. They never migrate persistent local/production databases.
