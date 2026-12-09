# Draft role editor

Owner and active, assigned super_admin now have a localized **Roles and permissions** menu item in both applications. The entry route is `/{locale}/access/roles` (`en`, `ru`, `hy`). Owner chooses an existing active gym; super_admin is redirected to their own gym and receives no other-gym choices. The selected editor is `/{locale}/gym/{localGymId}/roles`. Server checks re-read identity, account status, roles and gym assignment; menu visibility is not authorization.

The editor is explicitly a **draft**. Saving it does not change employee access, assign employees, create live Spatie roles, enable teams or enforce modules. The current eight roles and eight reviewed staff permissions are available. Platform owner is excluded. Other modules/custom roles and direct grants are not inferred. The subsequent coordinated role/context migration and runtime activation remain required.

## Preparation

Both databases require the draft-storage and revision-history migrations from [the synchronization guide](GYM_ROLE_DRAFT_SYNC.md). No further migration is added by the editor. If storage/history is missing, the editor shows a readiness message with no editable controls; direct writes return 503. Other application screens are not made dependent on the draft table. Cached routes/configuration and frontend assets must be refreshed through the normal deployment workflow after deploying these source files. SEV workers must run the current aggregate enum/handler before queueing changes.

The implementation checks Vue compilation and Vite builds using separate `/tmp` output directories. It does not replace currently served assets or migrate persistent databases. Build/deploy the updated assets normally when preparing a local/staging preview. In particular, SPITAK's Blade layout requests the current page in its Vite manifest; an old manifest cannot serve the new page. HTTP tests isolate Vite with Laravel's test helper; complete asset builds are checked separately.

## First configuration

1. In SEV, sign in as owner or the gym's super_admin and open **Roles and permissions**. Owner chooses the gym explicitly.
2. Review the disabled starting matrix. Opening it creates nothing. Click **Create initial settings** to copy the common template for that gym once. There is no reset-to-template control; repeating the initialization request retains saved manual changes.
3. Edit checkboxes and save the draft. Empty lists are explicit; only changed roles are submitted. Other roles and gyms are preserved. The platform owner and delegation metadata cannot be changed through the request.
4. SEV queues real changes under the existing `SYNC_ENABLED` setting. Successful local save does not confirm delivery. The page states whether SEV synchronization is disabled or queued delivery is used; it does not invent a delivered status.
5. Transfer the initial draft to SPITAK before editing there. SPITAK has the same editor but no HTTP initialization route. Without a received draft it shows the SEV initialization instruction. Once received, its own-gym super_admin/owner can edit it; run the existing gym-scoped SEV synchronization to import SPITAK edits. The page explicitly describes that workflow rather than claiming immediate push delivery.

The common service still supports explicit internal initialization, but the browser creation endpoint exists only in SEV. This avoids accidentally creating unrelated identities in both applications for the same gym. See the transport guide for conflict/recovery limits.

## Stale forms and errors

Writes send the displayed draft UUID and version. Both are checked under the gym/draft transaction lock. A changed version or replaced identity returns a localized JSON 409; no stale changes are applied. The Vue form retains the local selections, disables another stale submission and offers a saved-settings reload. Navigation/reload warns before discarding unsaved selections. A fresh response updates the displayed identity/version and baseline; it does not send unchanged roles on later saves.

Validation failures preserve all saved data. Unknown roles, owner, non-list permission payloads, duplicates, unknown/platform/unreviewed grants are rejected. Corrupt stored configuration is shown as unavailable for review rather than rendered as defaults or overwritten. Network/server failures do not claim that nothing was saved: the page asks to reload before retrying, since a failure after local commit may leave a saved draft with undelivered queue work. HTTP writes use JSON for in-place error handling, including 409, instead of an Inertia error overlay.

## Verification

Shared HTTP tests cover the three locales, read-only GET/preview, owner selection, own-gym super_admin, direct-request role denial, query/body scope tampering, partial and explicit-empty saves, preserved live grants, stale/replaced identity, invalid payloads, corrupt data, missing migration, guests and missing/deleted gyms. A SEV-specific HTTP test verifies after-commit queueing and initialization idempotence after a manual edit. JavaScript tests check independent form/baseline arrays, changed-role submission, explicit empty lists and no-op ordering. A browser interaction test has not been performed.
