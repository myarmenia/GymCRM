# Gym-role draft synchronization: SEV ↔ SPITAK

This transfers inactive role configuration only. It does not migrate Spatie roles/assignments, issue live permissions or enable teams/modules. The [draft editor](GYM_ROLE_EDITOR.md) is implemented separately. Each package belongs to one gym UUID; numeric gym/draft IDs never cross databases. The package includes all eight role definitions, explicit empty permission lists, reviewed scope, template provenance, stable draft UUID/version and bounded revision history.

SEV orchestrates transport through its existing second-database connection. Actual SEV initialization/edits emit `GymRoleDraftChanged` after the outer commit; a SEV-only listener queues one `SyncAggregateJob` of type `gym_role_draft`, scoped by gym UUID. The job reads the latest committed source. No-op saves/reinitialization, failed validation, audit failures and rollbacks do not queue changes. SPITAK stores the same revisions/events but needs no queue listener or receiving worker. Its edits are imported through the existing gym-scoped SEV reconciliation button, or a manual SEV command. They are not pushed immediately from SPITAK.

## Preparation

Both applications need the shared current model/service/snapshot/event code and these two migrations, in order:

```sh
php artisan migrate --path=database/migrations/2026_12_07_000000_create_gym_role_drafts_table.php
php artisan migrate --path=database/migrations/2026_12_07_000001_add_revision_history_to_gym_role_drafts.php
```

Run separately in each intended **local** checkout/database for rehearsal. This implementation does not run either migration against persistent databases. The first migration creates empty storage; the second adds nullable history without rewriting existing configurations. Rollback refuses to discard saved drafts or recorded history. Rehearse MySQL schema changes and delivery on a restored staging pair before production activation.

The gym must already exist in both databases with the same UUID. Missing gyms are not created as a side effect. The existing `SYNC_ENABLED` setting controls delivery; there is no separate enablement flag. `GYM_ROLE_DRAFT_SYNC_QUEUE` optionally selects a queue (default `default`). Existing Redis workers must listen to that queue. Deploy current worker code and restart workers before emitting the new enum case; older workers cannot deserialize it. No `.env` was changed.

The ordinary dashboard remains usable with an older SPITAK installation that has no draft table: draft discovery returns no records. Once drafts exist, prepare their history migration before transferring them; direct transfers with missing schema raise a retryable error. The global synchronization preflight was not expanded to make all legacy operations depend on this optional draft storage.

## Initialize once, then transfer

For the same gym, initialize in one application and transfer that draft to the other before editing there. Initializing independently on both sides creates different draft identities and is reported as a conflict, even if their starting role lists are equal. Existing snapshots are never reset to the template to reconcile identity differences. Different gyms legitimately have independent UUIDs and settings.

The console template preview remains read-only. There is no mass-initialization command. The editor provides explicit HTTP initialization in SEV only; SPITAK edits received drafts. Transport does not create a default draft for an uninitialized gym or merge in later template changes.

## Manual delivery and recovery

Run from **SEV**, replacing `GYM_UUID` with the shared gym UUID. These commands write configuration to the selected destination:

```sh
php artisan sync:aggregate gym_role_draft GYM_UUID --direction=primary-to-secondary
php artisan sync:aggregate gym_role_draft GYM_UUID --direction=secondary-to-primary
```

The default `--direction=auto` chooses the existing/newer snapshot when it can prove a safe transfer. Explicit directions never overwrite a newer target. Import through the existing dashboard is secondary-to-primary only and scoped to the chosen gym; it does not publish other gyms or push newer SEV data back during that import.

Enabling sync does not backfill old drafts or enqueue unchanged saves. If queue dispatch fails after the local commit, the configuration remains saved; the manual command can resend it. As with existing module transport, no transactional outbox is provided. A successful local save is not proof of remote delivery. Source locks are released before contacting the other database; the target gym/draft is locked and revalidated before one atomic insert/update. Writes use raw target rows so received packages do not emit feedback events, create employee accounts or rewrite live grant tables.

## Conflicts and revision history

For equal versions, equal normalized configuration is unchanged; different configuration is a conflict. A newer version may replace an older one only when its saved history proves that the exact target configuration was its ancestor. Independent changes therefore remain conflicts even if one side has made more edits. Numeric versions alone cannot establish that relationship.

Each local edit records fingerprints of its prior and new configuration, retaining the latest 128 known revisions. Older rows with null history are treated as knowing only their current configuration; no earlier history is invented. The next local edit retains that current state as its ancestor. If the target is older than retained/proven history, transfer reports `revision_history_missing` rather than guessing. Fingerprints include identity/version and role configuration, excluding local IDs/timestamps and ignoring JSON object or permission order.

Invalid configuration/history, unsupported role/guard/scope data, UUID collisions across gyms, independent initialization, divergent branches, missing ancestry and newer targets are not overwritten. Unknown/platform grants are rejected rather than silently filtered. Missing schema, missing destination gym or database failures raise retryable errors; deleted gyms are skipped. There is no force/last-writer-wins option or automatic conflict merge.

Queued jobs use the existing conflict journal and mark resolved records when a later valid transfer is unchanged/completed. Direct console commands print conflicts and exit nonzero but do not themselves journal them. Inspect both saved configurations before deciding a resolution; a conflict-resolution UI is not supplied in this stage. Keep a snapshot of both sides rather than deleting/reinitializing one blindly.

## Verification

Isolated tests exercise two databases with different local gym IDs, actual authorized service edits in both databases, forward/reverse/auto transfer, complete empty-list preservation, repeated/old jobs, conflicts at equal and unequal versions, identity collisions, invalid data/history, bounded history, source-lock release and overtaking target edits, missing/deleted gyms/schema, rollback/retry, dashboard scope, console recovery and unchanged live grants. Real Laravel after-commit delivery is tested using an in-memory database queue with no Redis/network. Tests do not establish production MySQL lock timing or actual Redis delivery.
