# Access control changes adapted from SEV

This working-tree change adapts the reviewed SEV access-control work to SPITAK. It does not copy SEV's synchronization services, payroll `sync_scope` fields, or the owner module-management screen. No application database has been migrated, no stored role assignment has been changed, and no production deployment has been performed.

## Authorization

- Staff role changes are authorized before profile, password, image, entry-code or role writes. Gym management cannot grant/remove unavailable roles or manage platform-owner accounts. Existing unavailable roles may be retained unchanged. Valid web-role models are passed to Spatie. Service writes are transactional. User creation uses Laravel's log facade and does not log the raw user DTO.
- Generic table mutations use an explicit model/column allowlist, role checks, owner-account protection and gym ownership checks. Shared person/schedule records cannot be globally changed by one gym. Localized routes constrain the model to the resource their ownership middleware checked. SPITAK's existing generic mutation behavior has no SEV audit/sync side effects; those services were not imported.
- Twelve working trainer queries use `trainer` plus the `web` guard instead of role ID `7`. Gym/activity/freeze filters remain local to their original callers. Numeric IDs and stored roles are unchanged.
- `owner` remains platform-level and `founder` remains gym-level. Reviewed entry reports, entry/exit reports, salary payout reads/exports, gym/HDM lists, details, summaries and options are gym-scoped for founder. Unassigned actors are denied reports and gym/HDM lists; activity logs follow the existing empty-list convention. Non-owners do not see owner activity, including historical owner markers.
- Gym create/edit operations and all HDM mutations require owner. This includes the previously broader status/deletion paths. Vue hides unavailable mutation controls and disables founder's HDM form.

SPITAK's existing payroll schema, local mobile behavior, document generation, audit-list presentation and business-specific code are preserved. The existing status/version test now uses a legitimate administrator and gym; its version assertions remain intact.

## Module preparation

`config/access.php` and `AccessCatalog` use the same stable module/permission definitions as SEV: 16 definitions, of which 15 are gym-scoped. The additive migration `2026_12_04_000000_create_gym_modules_table.php` creates the same `gym_modules` schema with UUID/version, gym foreign key, stable module key, boolean setting and unique gym/module pair. It creates no initial settings or grants. Existing gyms and Spatie tables are not changed. Rollback drops only the new module-setting table and its configuration.

`GymModule` and `Gym::moduleSettings()` expose stored configuration. SPITAK's `GymModuleService` is read-only: missing flags are false, platform/unknown keys are not enabled, and every transitive dependency must be enabled. Soft-deleted gyms cannot be read through the service. The application does not enforce these flags yet, so preparing or migrating this storage cannot silently disable existing features.

Management remains in SEV. SPITAK has no new module-management routes, owner form, automatic default grants or sync jobs. Before enforcement, implement explicit module synchronization from the selected authoritative source, mapping gym UUIDs to local IDs, with version/conflict handling and a reviewed initialization for existing gyms. A SEV save does not yet populate SPITAK automatically. Do not enable Spatie teams or module enforcement in either application as part of this port.

## Verification

Tests ran from isolated source copies with networking disabled, temporary storage/cache, and SQLite in memory. The existing test-case refusal to use a persistent DB remains; PHPUnit now forces its testing database/cache configuration. No `.env`, stored SQLite database, upload or application storage was copied into the test source. The test runtime used the existing PHP 8.5.12 image and installed dependency versions matching those reported by SPITAK.

- Authorization/trainer/catalog/migration focused run: 78 tests, 342 assertions passed.
- Generic mutation/founder/module-read/freeze focused run: 78 tests, 727 assertions passed.
- Repeatable regression baseline: 197 tests, 1495 assertions passed.
- Three modified Vue components compiled with the installed Vue SFC compiler. Browser interaction and full SPITAK asset builds were not performed.
- Original full suite: 388 tests, 3944 assertions; 6 errors, 6 failures, 1 risky test.
- Updated full suite: 522 tests, 4884 assertions; the same 6 errors, 6 failures, 1 risky test. Reported failing/risky test names and first messages match after normalizing Mockery's generated class counter.

The pre-existing failures concern guest/membership behavior, contact-note/newcomer sale validation, missing installed Dompdf classes and a turnstile mock argument mismatch. The full suite is not green. MySQL migration/concurrency behavior and the combined SEV/SPITAK synchronization still need staging verification before production rollout.

Run `sh tests/run-access-baseline.sh` with Docker access and the existing `sportcrm-app:latest` image. `SPORTCRM_TEST_IMAGE` may select another already-built compatible image; `SPORTCRM_TEST_VENDOR` may point to matching installed development dependencies. The runner never pulls images, starts Compose services, attaches application volumes, or uses a network.
