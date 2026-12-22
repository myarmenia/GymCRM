# gym_settings integration into tenant+mobile

This merge preserves the tenant, mobile and pagination integrations while adding the gym_settings changes. SEV and SPITAK use their own upstream branch, merge commit and locked dependencies.

## Resulting rules

- Membership plans may restrict sellers using employee UUIDs. NULL preserves the existing plan's legacy seller rules; an empty list blocks sales by managers and sales managers; a populated list allows the listed eligible employees in the plan's gym. Existing plans are not automatically assigned a new seller list.
- In team mode, editing seller assignments uses the existing `membership_plans.manage` permission and module checks. Selling and taking payment still require their independent existing capabilities. A selected commission recipient does not authorize the acting employee to sell a restricted plan.
- Seller and contact-owner lookup uses stored roles scoped to each employee's gym, independently of the viewer's current Spatie team. Commission and contact-owner business classification still includes manager and sales_manager. Employee IDs remain local; allowed seller identities synchronize as UUIDs.
- Contacts owned by a deleted employee remain visible. A sale may transfer that contact group to an eligible recipient in the same gym, preserving original note writers/content and unrelated contacts. SEV synchronizes the reviewed newer ownership versions without silently replacing note content.
- Single-visit membership plans use the new duration handling from gym_settings. Shared customer identity stays read-only in CRM under the merged mobile rule.
- Pagination, action-column placement and permission checks remain in the merged Vue pages, including the separate payment capability on the save button.

## Database change

Both databases need the new additive migration:

`database/migrations/2026_12_21_000000_add_allowed_sellers_to_membership_plans.php`

It adds nullable JSON `allowed_seller_uuids`; it does not backfill grants or change employee assignments. Prepare both schemas before resuming synchronization of the new field. No Composer or npm lock-file changes are introduced by this merge.

On the test servers already converted to gym-specific roles, retain `PERMISSION_TEAMS_ENABLED=true`. This update does not require repeating role publication/assignment bootstrap, resetting role permissions, seeding data or copying local database tables onto a server.

Production readiness must be established from production's own state. A production database still using legacy roles needs its own reviewed paired conversion; the test servers' fingerprints and scripts bound to those fingerprints cannot be reused unchanged.

## Deployment and verification

1. Verify clean checkouts, the intended commits and the actual service configuration. Back up the two server databases and environment files before changes; coordinate maintenance and stop only the relevant application's writers/workers.
2. Build the frontend in each application's normal deployment process. For Docker SEV use the actually deployed Compose file and a new image tag, retaining the previous image. Do not substitute the development Compose file or upgrade MySQL as a side effect.
3. Apply the reviewed migration in each application, verify both schemas and existing permission mode, then reload the affected application's caches/processes and resume the existing workers/scheduler after both sides are ready. Preserve platform-owner/module settings and unrelated SPITAK server projects.
4. Check seller assignment create/edit, allowed and denied direct sales, contact notes for deleted employees, a single-visit sale, independent payment rights and SEV/SPITAK synchronization. New plans with an empty seller selection intentionally block both seller roles until configured.
5. Merge into dev and main only with the reviewed changes and checks retained. Deploy the reviewed main revision; verify any additional commits introduced during those merges before release.

Automated integration validation uses isolated SQLite databases, no network or application volumes, each repository's locked PHP dependencies, both Vite builds, and native SPITAK PHP 8.2 syntax checks. It does not apply migrations to working or production databases or send fiscal/mobile requests.
