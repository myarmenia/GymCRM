# Prepared gym-specific staff role form and writer

Prepared on 2026-12-09 in SEV and native SPITAK. Staff create/edit now have a separate scoped selection/write path behind the existing `permission.teams` configuration. Working apps keep teams disabled. No persistent migration, configuration change, publication, assignment conversion, seed, queue operation or served-asset replacement was performed.

Follow-up: [scoped staff permissions, list and actions](GYM_STAFF_CAPABILITIES.md) connects Staff capabilities, list/filter queries and UI flags, and exposes the separate employee review version. The earlier implementation details below describe the form preparation stage; the follow-up supersedes its fixed management-role authorization and pending list/attendance work. Runtime activation and ordinary synchronization remain pending.

## Form and authorization

The legacy form continues using its existing role-name/delegation behavior. `StaffAccessService::authorizeRoles` remains an explicitly legacy API with the previous [partial-scope guard](GYM_ROLE_WRITE_BOUNDARIES.md). `UserService::store/update` now use `withRoles`: legacy mode calls that API; scoped mode calls the prepared `ScopedStaffRoleService` before profile, image, role, card, audit or dispatch writes.

In scoped mode an owner creating staff selects an active local gym first. The new authenticated, read-only `GET /{locale}/user/role-options?gym_id=...` returns only that gym's actual tracked publication roles, its publication fingerprint and safe display metadata. This endpoint returns 404 in legacy mode. It never accepts role IDs or permission arrays. A non-owner is authorized from fresh local stored assignments and can choose only their own gym. Cached owner relations, stale actor models, another ambient Spatie team, inactive accounts, direct grants, mixed/unconverted/orphan assignments and foreign-connection identities cannot provide authority.

Owner may select any of the eight published gym roles. Existing `g_name` delegation rules apply to other managers, including admin's existing super-admin delegation group. A current role outside the actor's delegation may be displayed and retained, but cannot be added or removed. A trainer/no-role account is not a staff manager. Founder remains a gym role. Platform owner is never offered as a gym role; promotion/removal or administration of an existing global owner through this scoped staff form is refused and requires a separate platform operation. Existing clean-legacy owner behavior is unchanged.

An existing employee's gym is fixed, including for owner; the form displays its name. A forged gym change also fails server validation before writes. Moving accounts, assignments, cards and synchronization across gyms remains a separate reviewed operation.

Create/edit receive `scopedRoleSelection`, `staffGymId/name`, `selectedRoleNames`, `rolePublication` and localized labels. Stored target roles are read explicitly by gym rather than through the ambient Spatie team. For owner creation, gym changes immediately clear selected roles/publication and disable selection/save while loading. Responses and failures from a previous selection cannot overwrite a newer gym, including clearing the gym or unmounting. Loading failure leaves no valid token and offers retry. The shared MultiSelect adds an optional disabled prop, default false; a gym/publication key resets its internal selected labels. Legacy pages make no new role-options requests.

## Saving reviewed selections

Scoped writes currently require teams, consistent registrar configuration, coordinated maintenance and the existing local UserService transaction. These are rehearsal/offline prerequisites, not runtime activation. The helper cannot prove remote maintenance or stop other writers. It conservatively locks local gyms/drafts/publications, roles/grants, users and assignment/direct pivots in the existing converter order, then rereads authorization and actual publication state.

The browser submits names plus `role_publication` and, for updates, `staff_version`. These are DTO/request review fields and are **not** new database columns or authorization credentials. A mismatched publication (including another gym's), missing reference, newer employee version, changed actual grants, unpublished roles or invalid/duplicate/nested/numeric names fails before writing. The token binds the entire currently published definition; a newer inactive draft alone does not activate new rights. Grant/delegation checks remain server-side.

Reviewed names resolve to exact local web roles under the chosen gym UUID. The helper replaces only that employee's pivots with those local IDs and explicit `team_id`; it creates no role, definition or grant and never falls back to global same-name roles. A scoped context around the existing callback makes role audit snapshots use the target gym and clears tracked model relations on entry/exit. Context is restored after failure too; wildcard caches are cleared after commit. Role-only changes advance the user aggregate version in both apps. SEV retains its current audit/after-commit dispatch behavior; native SPITAK retains its own upload/storage and service behavior.

Requested entry codes must exist, be undeleted, belong to the employee gym and not be assigned to another employee/model. Existing foreign/deleted/missing-code links or multiple current card links require review before the form changes anything. This prevents profile edits from deactivating a foreign gym's corrupt card reference. Local profile, pivots, version, cards and existing audit stay in the same database transaction; a late database error rolls them back. Native filesystem image writes keep their existing behavior and are not a transactional filesystem rollback mechanism. All access rejection occurs before them.

SEV's ActivityLogService now determines owner metadata from fresh global owner assignments in team mode, so selecting another gym for an audit snapshot does not hide platform ownership. Legacy audit behavior is unchanged.

## Boundaries remaining before activation

- Working team flags stay false and pending migrations remain unexecuted. No new migration or feature flag is needed for this stage. Generated frontend bundles were compiled into `/tmp` only and were not installed as served assets.
- Staff form selection and scoped writes are prepared; staff list/filter repositories, attendance/show readers and other role-based business operations still need ordinary runtime contexts and review. The broad permission-enforced module rollout remains separate; this helper preserves current management/delegation decisions rather than activating the new capability catalog on business routes.
- Existing scoped employee synchronization still requires maintenance, identical tracked publications and **existing** same-gym accounts in both databases. Creating a local employee here does not authorize creating its account in the other database; that case still stops for explicit account-creation/UUID decisions.
- Complete live publication transport, worker/queue cutover handling, platform-owner operations, restored-database rehearsal and the full-pair deployment/restart/access procedure before enabling teams in working systems. Do not switch only one app, bypass the scoped maintenance guard, or delete conversion receipts to try the new form.

## Verification

SEV passed **1046 selected tests with 6268 assertions**; native SPITAK passed **693 tests with 3953 assertions** using a fresh isolated copy of its own code. The 26 shared staff cases exercise actual store/update callbacks, HTTP create/edit/options/save, hierarchy/retention, fresh actor/gym authorization, cached/ambient role confusion, stale publication/profile reviews, invalid/owner names, partial/direct assignment state, card ownership and late rollback/context restoration. Three shared audit cases cover global owner metadata inside a gym context. Existing legacy form/seed/synchronization cases passed in both suites.

The allowlisted SEV `scoped-staff-mysql.php` fixture passed **12 MySQL 8.4.11 checks** on an owned tmpfs database: read-only options, actual local employee creation/role IDs, role-only version advancement, owner audit metadata, stale review refusal and real audit-trigger failure rolling profile/pivots/version back together. It uses the same no-network/no-working-volume runner:

```sh
SPORTCRM_MYSQL_TEST_SCRIPT=tests/integration/scoped-staff-mysql.php sh tests/run-role-copy-mysql.sh
```

Five Node tests cover out-of-order requests/failures, clearing/unmounting and retry/malformed references. SEV and native SPITAK Vite builds passed into separate `/tmp` output directories using existing dependencies. Existing Browserslist age/large-chunk notices were unchanged. PHP formatting, native upload-preservation checks and diff whitespace checks passed. No browser interaction, full application suite, real queue operation or restored-data rehearsal was performed. Logs: `/tmp/sportcrm-sev-scoped-staff-baseline-20261209.log`, `/tmp/sportcrm-spitak-scoped-staff-baseline-20261209.log`, `/tmp/sportcrm-sev-scoped-staff-mysql-20261209.log`, `/tmp/sportcrm-sev-scoped-staff-build-20261209.log`, `/tmp/sportcrm-spitak-scoped-staff-build-20261209.log`.
