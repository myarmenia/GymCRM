# Employee assignment review

`access:assignment-plan GYM_UUID` is a **read-only local report**, available in SEV and SPITAK. It requires the prepared nullable scope columns and a valid saved gym draft, like `access:role-copy-plan`. It works before unassigned role copies are created; in that case target IDs are null and `mapping_ready=false`. It never initializes a draft, role, account, grant or assignment.

```sh
php artisan access:assignment-plan GYM_UUID
```

Use each application's existing PHP/Docker environment. Gym UUIDs are shared across databases; numeric gym, user and role IDs are local. The report contains IDs/UUIDs, role names, account status and deletion timestamps, but no names, contacts or credentials. It must not be exposed as a public HTTP endpoint.

## Mapping rules

Each reviewed global web role maps to the same exact name/guard under the selected gym UUID and the saved draft's role-copy plan. The target must be that gym's copy; there is no fallback to another gym or a same-name global role. Founder maps to founder. The global owner role and its null pivot remain global; owner is never created or assigned by this report.

All users assigned to the selected gym are included, including inactive and soft-deleted accounts. Their status is retained. Users with no role receive no automatic role or permission. Valid already-scoped links are reported separately. Multiple distinct reviewed roles are preserved in the proposal; duplicate logical roles, partial scope on one user, mismatched role/pivot scopes and unreviewed names/guards are blockers.

Platform owners are included in every gym report, even if their profile has a different/missing/deleted gym. Owners with extra roles or direct grants require review. Non-owner accounts with assignments and no existing live gym with a valid unique UUID are also included in every report. A foreign user referencing the selected gym through a role or direct pivot is included and blocked. Orphan user links and unsupported model types appear under `global_blockers`; a gym filter must not hide them. Valid assignments belonging wholly to other live gyms are reviewed in those gyms' reports.

Every direct permission requires an explicit keep/drop/scope decision, including a known gym permission: preserving it automatically could bypass a permission revoked in the role editor. The report classifies gym/platform/unknown/other-guard/orphan grants without changing or translating them. It does not infer decisions from role templates. Unknown legacy role grants can also prevent the underlying role-copy plan; such failures are reported without a template fallback.

Invalid/duplicate user UUIDs block review. A missing privileged account in the other database is not created. This is a **single-database** mapping review, not SEV/SPITAK account reconciliation or synchronization.

## Reading the result

- `users[].roles` contains source local role/pivot scope, proposed target role ID and portable target identity. `would_move` is a proposal, not a completed conversion.
- `users[].blockers` lists review codes; `summary.would_move_role_assignments` counts only users without blockers. A source mapping may be displayed for a blocked user but must never be executed.
- `role_copy_plan.targets_present` requires prepared uniqueness and the complete validated copies. Missing copies keep `mapping_ready=false` even if the proposed identities are clear.
- `mapping_ready=true` means this local snapshot has validated targets and no reported assignment blockers. **`cutover_ready` is always false.** It is not authorization to activate teams or permission enforcement.
- Exit code is zero only when `mapping_ready=true`; otherwise the JSON still explains missing targets/blockers. Invalid input or missing/invalid prerequisites returns a clear error and failure exit.
- `fingerprint` is a deterministic **local review token** including observed local IDs, user UUID/status/gym, mappings/blockers and draft/copy fingerprint. It changes with the observed plan and is not a cross-database sync identity or an executable migration receipt. Re-run the report after creating copies or editing drafts/assignments. Reads are not a locked transaction; a future writer must lock and revalidate independently.

This report has no assignment writer or apply option. A separate [guarded offline converter and receipt rollback](GYM_ASSIGNMENT_CONVERSION.md) now reuse its reviewed mappings after publication/storage prerequisites are met. `permission.teams` stays false in working applications. No business route is switched to the prepared context/capability checks.

## Remaining cutover work

Scoped publication/employee transport and the separate local converter with stopped-writer requirements, locked revalidation, atomic audit and receipt-bound rollback are prepared. Complete the full-pair orchestration, pending legacy payload and privileged-account rules, and explicit direct-grant decisions. Rehearse both applications on restored staging databases before route/context activation and the first permission-enforced module. Existing global role IDs alone must not be used after same-name gym copies exist.

## Verification

The shared PHPUnit cases exercise all eight reviewed roles, owner/founder separation, different gym IDs/copies, inactive/deleted/no-role users, valid converted assignments, mixed/foreign scope, duplicate identities, unknown/case/other-guard roles, direct grants, unresolved gyms, orphan model/user/role/permission links, invalid/duplicate UUIDs, fingerprints, command exits and unchanged storage/queue/configuration. They run in network-isolated containers with SQLite in memory.

The disposable MySQL 8.4 fixture also checks real database mapping before/after the guarded converter, stable/changed fingerprints, owner retention, exact receipt rollback, scope mismatch/direct-grant blocking and unchanged pivots during planning. It does not execute a persistent employee conversion or establish production-scale locking/cutover readiness.

The shared report adds 32 PHPUnit cases. The selected regression suites pass 764 tests / 5283 assertions in SEV and 517 / 3402 in native SPITAK. The standalone fixture passes 41 checks on disposable MySQL 8.4.11. PHP formatting/syntax checks also pass. Full suites and browser interaction were not repeated for this console-only stage; existing unrelated full-suite issues remain recorded in the previous context-stage verification. No persistent migration, data, environment or served-asset change was performed.
