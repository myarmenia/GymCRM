# Shared initial gym-role template and independent drafts

The initial settings for each role are the same in every gym. Each gym receives an independent snapshot that it can later customize. There is no shared mutable role configuration across gyms. Platform owner is excluded.

This stage provides the template and isolated draft storage. The [draft editor](GYM_ROLE_EDITOR.md) and [draft synchronization](GYM_ROLE_DRAFT_SYNC.md) are now prepared separately. These features do not copy Spatie roles, assign employees, activate teams or change runtime permissions. Drafts are deliberately separate from the legacy global role tables: creating same-name live roles before updating all legacy readers/writers would be unsafe. The planned team migration remains necessary before cutover. Existing corrected role guards continue to govern business routes.

## Template v1

`config/access_role_template.php` is an explicit versioned template, validated by `GymRoleTemplate`. It is not generated from partial migration candidates. Its grant lists are tested against the reviewed staff rules.

The first complete module is staff. Its eight permissions include separate list/profile access, five management operations and attendance recording. The eight initial gym roles are:

| Role | Initial staff permissions |
| --- | --- |
| super_admin, admin | All eight reviewed staff permissions |
| sales_manager | Profile, create, update, delete, status, role assignment and attendance; no list |
| manager, founder | Profile and attendance |
| accountant, trainer, cleaner | Empty staff permission lists |

Empty lists cover only the reviewed draft scope. They do not remove an employee's current access to other modules or install new restrictions. The template does not issue platform permissions or add existing custom roles. Custom legacy roles and direct grants still need a migration decision. Existing `g_name` delegation metadata is retained as metadata, including `super_admin`'s owner group; it is not an owner-role assignment.

Every permission of a module included in the template must be explicitly reviewed. Adding a new module to the catalog does not add it to this template, enable it, or grant its permissions. Adding a permission to an already reviewed module requires a template review before new initialization. Existing drafts remain stored unchanged, including after a template revision or invalid replacement configuration.

## Preview without writes

SEV:

```sh
docker compose -f compose.yml exec -T app php artisan access:role-template
```

SPITAK:

```sh
php artisan access:role-template
```

Add `--json` for the full snapshot. The command reads configuration only: no migration, draft initialization, employee assignment, live grant or queue job. It works before draft storage is migrated. Reload cached configuration through the normal deployment workflow if it predates this file.

## Draft storage and service

The additive migration creates `gym_role_drafts`: one row per gym containing its own UUID/version, template key/version, guard, reviewed modules/permission scope and role definitions. It starts empty; there is no backfill or gym-created hook. Local preparation, separately in each intended checkout/database:

```sh
php artisan migrate --path=database/migrations/2026_12_07_000000_create_gym_role_drafts_table.php
```

This implementation does not run that command on persistent databases. Normal rollback refuses to delete saved drafts. Export and explicitly resolve that data before any destructive rollback. Soft-deleted gyms retain storage but are unavailable through the service; hard deletion cascades only the deleted gym's draft.

`GymRoleDraftService` supports the localized editor, with HTTP initialization only in SEV:

- `find($actor, $gymId)` reads a saved draft or returns null; it never initializes one.
- `initialize($actor, $gymId)` serializes on the gym and copies the current template only if no draft exists. It never merges, resets or upgrades an existing snapshot. UUID/version and empty manual permission lists are preserved on repeated calls.
- `updatePermissions($actor, $gymId, $expectedVersion, $changes)` changes explicit role lists; omitted roles remain unchanged. The expected aggregate version prevents stale saves (409). Reordering the same permissions and empty patches do not create new versions or audit entries. Actual changes increment version and retain UUID/template provenance.

Reading and editing permissions require a freshly read active local super_admin assigned to the requested gym. Owner is denied those operations. Internal template-only initialization separately allows owner to bootstrap a gym during gym creation; the HTTP editor/initialization endpoints remain super_admin-only. Other roles, foreign gyms, unassigned super_admins, deleted/inactive/revoked/moved accounts and foreign-database model identities are denied. Changes cannot create roles, assign owner, change delegation metadata, or grant platform/unknown/duplicate/out-of-scope permissions. Module settings and runtime grants remain independent of these drafts. A saved draft permission alone does not grant access or replace record/delegation checks.

Initialization and edits have transactional audit records. Audit failure rolls back the entire draft write. Changed drafts emit an event after the outer commit. SEV queues transport under the existing synchronization switch; SPITAK's edits are imported by SEV reconciliation. A subsequent additive migration stores bounded revision history to detect divergent branches. Source/target local numeric IDs are not portable role identities. Initialize once and transfer to the other application: independent initialization in both databases is an identity conflict. See the transport guide for migration order, delivery and conflict limits.

## Next integration

Verify the prepared transport/editor on a staging pair. Then implement/rehearse the planned Spatie role/assignment migration and team context before routing staff operations through `AccessService`. Other modules keep their existing checks until their templates and activation paths are reviewed. Drafts alone do not complete that migration.

## Verification limits

Unit tests check template completeness, roles/guards, platform separation, agreement with actual reviewed staff candidates, and future-module behavior. Service tests exercise three independent gyms, manual customization, template revisions, empty lists, role/gym/status/connection boundaries, stale updates, rejected partial patches, audit rollback and unchanged live role/grant/module data/queues. Migration tests use isolated SQLite databases and cover empty setup, constraints, cascade isolation and refusal to discard saved drafts. MySQL locking/concurrency and production rollout remain unverified.


The initial common template still covers Staff only. The current editor additionally supports explicit review of partner permissions for an existing gym, retaining the stored template provenance and previously saved grants. Opening the editor does not upgrade a saved draft. See [the partner runtime extension](GYM_RUNTIME_ROLE_SYNC.md#partner-module-enforcement-and-permission-scope-extension--2026-12-10).
