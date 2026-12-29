# Initial permission transition plan

The existing role tables and nullable team columns do not establish new permission grants. Current local reports show no direct employee grants and empty role-permission lists for the gym-role candidates. Most live capabilities therefore still depend on role checks in the application. Copying those empty lists into new roles and switching authorization would not preserve current access.

`config/access_migration.php` records an initial subset of the current legacy guard rules. `LegacyPermissionPlan` validates these definitions against the complete access catalog and exposes a **read-only draft**. Nothing consumes these definitions for live authorization, permission seeding, assignment, synchronization, middleware or Vue visibility. There is no apply command, new migration or runtime switch in this step.

The subsequent staff-read review explicitly limits the current staff list to owner, super_admin and admin, as requested by the user. That separate server/menu restriction uses the existing role checks; it does not activate the new capability service. Other profile and attendance guards retain their existing role rules.

## Commands

In local SEV:

```sh
docker compose -f compose.yml exec -T app php artisan access:permissions-plan --module=staff
```

In local SPITAK:

```sh
php artisan access:permissions-plan --module=staff
```

Omit `--module=staff` to show all catalog permissions. Add `--json` for machine-readable evidence, constraints and per-role candidates. An unknown module exits with code 2. If a cached configuration predates the new configuration file, reload that configuration using the application's existing deployment workflow.

## Meaning of the output

- `legacy_rule_recorded`: a draft role list tied to named current controller/service methods. Their existence is checked in this application. The original operation's validation, ownership and delegation checks remain necessary. This is evidence for review, not approval to grant the permission or remove a guard.
- `needs_review`: no safe initial role list has been recorded, current read/mutation paths differ, or the referenced legacy handler is unavailable in this application. The candidate list stays empty. It does not mean existing access should be revoked.
- `platform_reserved`: platform permissions stay with owner. They are never included in gym-role candidates. Owner is also excluded from every ordinary gym-role candidate list for separate platform-context handling.

The following draft rules are shared where the referenced methods exist. The table lists gym roles; the existing owner exception is kept separately.

| Capabilities | Candidate gym roles | Constraints to preserve |
| --- | --- | --- |
| Staff list (`staff.view`) | super_admin, admin | Assigned gym; owner may list across gyms; no implicit profile or mutation grant |
| Staff profile (`staff.profile.view`) | super_admin, admin, sales_manager, manager, founder | Assigned gym and target gym; does not grant attendance recording or updates |
| Staff create, update, delete, status, role assignment | super_admin, admin, sales_manager | Assigned gym, owner-account protection; role changes limited by current delegation rules |
| Staff attendance recording | super_admin, admin, sales_manager, manager, founder | Target gym, validated manual time, entry/exit ordering |
| Trainer freeze/cancel | super_admin, admin | Target gym, trainer classification and existing freeze rules |
| Product create/update/delete | super_admin, admin, sales_manager, manager | Target gym and existing product validation |
| Manual finance transactions, reversal, category creation | super_admin, admin, accountant, manager | Target gym, manual ledger/category/reversal validation |
| Salary payout/refund/void/transfer | super_admin, admin, accountant | Target gym, balances, payout/refund/transfer rules |
| Audit reads | super_admin, admin, founder | Gym scope; owner activity remains hidden from non-owners; unassigned non-owners get empty lists |
| Reconciliation | super_admin, admin | Existing global sync switch, assigned-gym scope and batch/conflict behavior; only where the sync controller exists |

SEV currently records 22 gym permission rules, reserves 4 platform permissions and leaves 50 of the 76 catalog permissions needing review. SPITAK records 21 gym rules and leaves 51 pending: it has no SEV reconciliation controller, so that rule remains pending there rather than creating a grant for an absent handler. The shared configuration is intentionally the same in both projects; source availability can make their recorded coverage differ.

Examples requiring explicit review:

- Staff list and profile reads are now explicitly separate: `staff.view` and `staff.profile.view`. All eight staff capabilities have recorded role candidates; that is not yet permission enforcement. Trainer/accountant/cleaner/custom/role-less accounts cannot use the current list, and sales_manager/manager/founder retain profile access in their own gym. Non-owner administrators without a gym cannot list unassigned users. Hidden links do not replace the server guard. Sales-manager updates redirect to the dashboard, and profile pages omit the unavailable list link. Redirect selection re-reads the actor after self role changes.
- Founder can currently record staff attendance but cannot manage staff profiles/roles. The initial draft preserves that actual distinction; it does not reinterpret founder as uniformly read-only.
- Some ledger, report, partner and salary read routes have broader guards than mutation routes. Sidebar visibility alone cannot supply a server permission policy.
- Trainer portal and manual scan also require operational identity and own-data/business rules. A capability grant must not replace those rules.

Custom/unlisted roles receive no inferred candidates. New catalog modules start in `needs_review` until their rules are explicitly reviewed. The plan deliberately does not map legacy `role-*` permissions to platform administration or grant every permission belonging to an enabled module.

## Use before cutover

Review unresolved operations module by module, deciding which existing capabilities need separate permissions or preserved business guards. Keep direct grants and owner accounts separate. Do not pass the candidate lists to `syncPermissions`: this is a partial review, not a complete replacement set. Scoped role identity/synchronization, assignment migration, team context, module initialization and runtime activation remain separate work described in [GYM_ROLE_MIGRATION.md](GYM_ROLE_MIGRATION.md).

The earlier local data comparison found one SEV-only super-admin account. No account was created in SPITAK and no assignment was changed; a permission template must not silently reconcile differing user populations.

## Verification

Unit tests cover complete catalog coverage, unresolved states, platform isolation, unknown/duplicate rules, missing handlers and future modules. Compatibility tests compare candidate role lists with the actual legacy guards for all seeded roles, a custom role and a role-less account, including table mutations, trainer freeze/cancel and the SEV reconciliation guard. Other tests verify both command formats, unchanged persisted grants/settings/live routes, disabled teams and no queued synchronization.

Tests run in isolated no-network containers with SQLite in memory. The new plan has also been rendered by the local SEV Docker command; it did not apply any permission changes.
