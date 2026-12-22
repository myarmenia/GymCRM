# Scoped staff permissions, list and actions

This stage connects the reviewed Staff permissions to HTTP endpoints and Vue actions in SEV and native SPITAK. It is behind the existing `permission.teams` setting. Working applications keep teams disabled. No migration, assignment conversion, publication, environment change, queue operation or served-asset replacement is part of this change.

Follow-up: [ordinary role and employee synchronization](GYM_RUNTIME_ROLE_SYNC.md) now supports reviewed normal-runtime staff writes and editor publication, extends web contexts and connects ordinary delivery. Its runtime contract supersedes the maintenance-only boundary described in this earlier stage. Working configuration remains unchanged.

## Permission contract

| Permission | Scoped behavior |
| --- | --- |
| `staff.view` | Staff list, its filters and sidebar link. Does not grant profile access. |
| `staff.profile.view` | Staff profile and its latest attendance. Does not grant manual attendance writes. |
| `staff.create` | Create form and account creation; assigning the initial roles also requires `staff.roles.assign`. |
| `staff.update` | Edit form and profile changes. Does not imply role or status changes. |
| `staff.roles.assign` | Changed role selections, together with create/update authority and the existing delegation hierarchy. |
| `staff.status.update` | Changing an existing employee's active status, including `/tables/users/{id}/toggle-active`. |
| `staff.delete` | Employee deletion through `/tables/users/{id}`. |
| `staff.attendance.record` | Manual attendance POST. Does not imply permission to open the profile. |

For gym employees, the Staff module must also be enabled for their stored local gym. The default published template preserves the reviewed access: only admin/super_admin have list permission. Publishing an explicit grant to another gym role permits that role to use the specified operation; role names no longer replace the permission check. Existing `g_name` delegation still limits which roles an employee may assign. Global owner may review any existing gym even if Staff is disabled; owner accounts and gym moves remain separate platform operations and are refused by the scoped employee form/actions.

`AccessService::decisions` computes related action flags in one fresh identity/context boundary and reads each module once. There is no cross-request memoization of actor permissions. Staff authority still rejects direct grants, invalid/mixed/unconverted assignments, inactive actors and foreign database identities. Requests cannot select their authority by submitting a gym ID.

## List, contexts and Vue

Staff routes select the authenticated actor's permission context before gym checks and Inertia sharing. This route middleware is a no-op in legacy mode; it is not installed across unrelated business routes in this stage.

The scoped staff repository uses explicit local queries. Gym staff see their stored gym; owner sees all gyms with gym names. Role filtering correlates both role and pivot team IDs with the employee gym and checks the web guard and model type. Global owner labels use only global owner roles/pivots. No ambient team or global same-name fallback is used. Filter choices deduplicate gym role names and exclude owner. Only the existing scalar name/contact/date filters and the explicit role filter are forwarded; arbitrary relation filters cannot run through this endpoint. Invalid array filters return 422.

Returned role labels are display data, not cached authorization relations. Rows with assignments requiring review have no actionable role projection. Per-row view/edit/status/delete flags come from the server, including for owner lists spanning multiple gym namespaces. The create button, attendance controls and sidebar use server decisions in scoped mode; legacy UI behavior is retained.

Edit sends a separate `staffVersion` prop because the User model intentionally hides `version` during serialization. Vue submits it as `staff_version`. This fixes the previous prepared form's missing review version. Role/status controls are disabled independently when the actor has profile edit permission without those additional permissions. Retry of scoped options restores the reviewed employee's selected roles and version.

## Writes and activation boundary

The scoped form writer and the newly scoped generic status/delete/attendance paths still require coordinated maintenance and a local transaction. They use the same conservative lock order, fresh actor/target authorization and explicit gym context; local errors roll back database writes. SEV retains its audit/dispatch behavior, native SPITAK retains its own service/photo/version behavior. No automatic cross-database account creation or synchronization policy is added.

These paths are prepared for isolated rehearsal, not a normal-runtime cutover. Do not enable teams in a working app or remove the maintenance guards to try them. Ordinary publication/assignment synchronization, new-account identity handling, remaining application contexts, queue cutover and restored-data rehearsal still need completion before coordinated activation. Other modules keep their current business authorization.

## Verification

The expanded shared staff suite covers HTTP list/filter/role labels, owner lists across gym namespaces, rejected filter shapes, published view/profile separation, module disablement with owner review, the serialized form version, profile-only edits, independent generic status/delete rights, attendance rights and foreign/unassigned targets. Existing scoped writer and legacy authorization tests remain included.

SEV and native SPITAK selected baselines passed before the final unassigned-target guard: **1055 tests / 6396 assertions** and **702 tests / 4081 assertions**, respectively. Final focused SEV and SPITAK runs include that additional guard: **121 tests / 793 assertions each**. Both Vue production builds and five existing role-loader race/cancellation tests passed using installed dependencies and `/tmp` build outputs. The allowlisted MySQL 8.4.11 staff fixture passed **17 checks** covering correlated list/filter SQL, real account creation, local role IDs, stale review refusal and database-trigger rollback. These are isolated fixtures; they do not replace browser verification or restored-production-data rehearsal.
