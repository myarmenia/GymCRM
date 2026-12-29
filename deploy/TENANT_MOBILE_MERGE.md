# SPITAK integration with mobile1

The `tenant+mobile` branch merges `origin/mobile1` into `MultiTenant`.

## Access and customer data

Keep gym-scoped employee roles, permissions, module checks and the generic table model allowlist. Mobile customer tokens identify a Person and must never acquire employee access.

Shared customer identity fields are read-only in CRM; the customer edits their own identity through the mobile profile. Preserve SPITAK photo uploads, UUID-based document folders and reminder controls. Customer type, blocking and entry cards belong to the selected gym. Unlinking a customer retains the shared Person and mobile account; teams-mode restrictions on shared customer deletion remain authoritative.

SPITAK's `mobile1` API retains its existing email login. SEV's `mobile` API includes phone authentication, registration and additional mobile features. This merge does not make those API versions identical or add SEV-only AI/chat/nutrition services to SPITAK.

## Before migrations

1. Review and commit the integration branch, and prepare both applications before paired synchronization resumes.
2. Back up both databases and use the existing coordinated maintenance procedure for applications, queues and scheduler.
3. Run `php artisan people:check-phones` in each installation. Resolve invalid phones and normalized collisions using verified data. Missing legacy phones may remain NULL; do not invent contacts or merge identities automatically.
4. Install the locked dependencies and build assets through the normal deployment process. Review pending migrations in each database. `mobile1` adds the gym-person identity/state migration; SEV's mobile merge adds nine migration files, some of which may already be applied.
5. Apply reviewed migrations to both applications during maintenance, clear cached configuration/routes and restart existing workers only when both schemas are ready. SEV retains control of synchronization; keep SPITAK's own registration authority configuration.
6. Check employee permissions, mobile login for the relevant API version, read-only CRM identity fields, local photo/documents, gym-specific block/cards and UUID-based person/link synchronization.

This document does not authorize production deployment or database migration.
