# Gym role editor

Only an active **super_admin assigned to that gym** has the localized **Roles and permissions** menu item in SEV and SPITAK. The entry route `/{locale}/access/roles` (`en`, `ru`, `hy`) redirects to their own `/{locale}/gym/{localGymId}/roles`; no other-gym choices are returned. Server checks re-read identity, status, roles and gym. An owner receives 403 for editor reads, initialization and updates, including direct service reads/permission updates and an owner also carrying a legacy super_admin role. Menu hiding is supplementary to these checks.

The owner retains gym creation, module configuration and assigning the initial super_admin through the existing employee flow. Internal template-only initialization remains available to owner during gym creation: it accepts no submitted role grants, preserves existing saved settings and uses a separate authorization method. This does not expose an owner-accessible editor endpoint.

With `PERMISSION_TEAMS_ENABLED=false`, saving retains the inactive draft behavior. After coordinated scoped activation, saving publishes the reviewed permissions in the same local transaction; see [runtime activation and synchronization](GYM_RUNTIME_ROLE_SYNC.md). The editor covers eight gym roles, eight staff permissions, seven customer permissions and four partner permissions; platform owner is excluded. Existing gyms and assignments must not be inferred or converted by opening this page.

## Preparation

Both databases require the draft-storage and revision-history migrations from [the synchronization guide](GYM_ROLE_DRAFT_SYNC.md). No further migration is added by the editor. If storage/history is missing, the editor shows a readiness message with no editable controls; direct writes return 503. Other application screens are not made dependent on the draft table. Cached routes/configuration and frontend assets must be refreshed through the normal deployment workflow after deploying these source files. SEV workers must run the current aggregate enum/handler before queueing changes.

The implementation checks Vue compilation and Vite builds using separate `/tmp` output directories. It does not replace currently served assets or migrate persistent databases. Build/deploy the updated assets normally when preparing a local/staging preview. In particular, SPITAK's Blade layout requests the current page in its Vite manifest; an old manifest cannot serve the new page. HTTP tests isolate Vite with Laravel's test helper; complete asset builds are checked separately.

## First configuration

1. In SEV, sign in as the gym's super_admin and open **Roles and permissions**. The editor uses the assigned gym; owner has no editor access.
2. Review the disabled starting matrix. Opening it creates nothing. Click **Create initial settings** to copy the common template for that gym once. There is no reset-to-template control; repeating the initialization request retains saved manual changes.
3. Edit checkboxes and save the draft. Empty lists are explicit; only changed roles are submitted. Other roles and gyms are preserved. The platform owner and delegation metadata cannot be changed through the request.
4. SEV queues real changes under the existing `SYNC_ENABLED` setting. Successful local save does not confirm delivery. The page states whether SEV synchronization is disabled or queued delivery is used; it does not invent a delivered status.
5. Transfer the initial draft to SPITAK before editing there. SPITAK has the same editor but no HTTP initialization route. Without a received draft it shows the SEV initialization instruction. Once received, its own-gym super_admin can edit it; run the existing gym-scoped SEV synchronization to import SPITAK edits. The page explicitly describes that workflow rather than claiming immediate push delivery.

The common service still supports explicit internal initialization, but the browser creation endpoint exists only in SEV. This avoids accidentally creating unrelated identities in both applications for the same gym. See the transport guide for conflict/recovery limits.

## Stale forms and errors

Writes send the displayed draft UUID and version. Both are checked under the gym/draft transaction lock. A changed version or replaced identity returns a localized JSON 409; no stale changes are applied. The Vue form retains the local selections, disables another stale submission and offers a saved-settings reload. Navigation/reload warns before discarding unsaved selections. A fresh response updates the displayed identity/version and baseline; it does not send unchanged roles on later saves.

Validation failures preserve all saved data. Unknown roles, owner, non-list permission payloads, duplicates, unknown/platform/unreviewed grants are rejected. Corrupt stored configuration is shown as unavailable for review rather than rendered as defaults or overwritten. Network/server failures do not claim that nothing was saved: the page asks to reload before retrying, since a failure after local commit may leave a saved draft with undelivered queue work. HTTP writes use JSON for in-place error handling, including 409, instead of an Inertia error overlay.

## Verification

Shared HTTP tests cover the three locales, read-only GET/preview, owner rejection (including direct writes), preserved owner module access and template initialization, own-gym super_admin, direct-request role denial, query/body scope tampering, partial and explicit-empty saves, preserved live grants, stale/replaced identity, invalid payloads, corrupt data, missing migration, guests and missing/deleted gyms. A SEV-specific HTTP test verifies after-commit queueing and initialization idempotence after a manual edit. JavaScript tests check independent form/baseline arrays, changed-role submission, explicit empty lists and no-op ordering. A browser interaction test has not been performed.


The partner extension is available in the same editor; see [the current runtime guide](GYM_RUNTIME_ROLE_SYNC.md#partner-module-enforcement-and-permission-scope-extension--2026-12-10). Merely opening a saved staff-only draft changes nothing. An explicit partner grant/removal expands the reviewed scope while preserving saved staff settings and existing publication ancestry. No automatic template reset or blanket grant occurs.


## Customer permissions and compact role editor — 2026-12-10

The editor now exposes 19 permissions: 8 Staff, 7 Customers and 4 Partners. Each module is a native details/summary accordion section. All checkbox arrays remain mounted when a section is closed; section badges identify pending changes. One sticky save button submits all changed roles, including selections in collapsed sections, with the existing UUID/version guard. Draft, scope, audit and publication changes commit atomically; a stale version or failed publication cannot partially apply one module. The common initial template remains staff-only and no saved grants are reset or enabled automatically.

In scoped mode, `MemberAccessService` supplies list/row capabilities and enforces `members.view`, `members.create`, `members.update`, `members.delete`, `members.block`, `members.visits.record` and `members.notes.create`. Menu visibility, client actions, profile/create/edit endpoints, direct generic deletion, visit recording, manual RFID customer scans, profile notes and document API checks use these decisions. Creation derives its gym from the authenticated employee; submitted gym IDs cannot move a client or attach another gym. Update/block/delete checks are repeated under the person transaction lock. Legacy behavior remains when teams are disabled.

A person is a shared global profile. The agreed rule permits linked gyms, with the corresponding permission, to edit shared profile data and global blocking; these changes affect all linked gyms. A gym employee cannot delete a client linked to multiple gyms, even with `members.delete`. Unrelated gyms are denied. Profile/list/visit relationships, membership filters and entry-card lookup are scoped to the current gym. Editing preserves other gyms' entry-card assignments and activation. Existing business rules for memberships, sales, note ownership and visit limits still apply; other modules' mutation permissions are not introduced by this step. Automatic hardware scanning is unchanged. Manual staff scans require `staff.attendance.record` for that staff record.

Person document listing requires view or update permission and returns current-gym or legacy unscoped files. Native SPITAK keeps its own photo/document upload implementation and UUID directories; new person documents get the acting gym, and deleting another gym's document is denied. SEV retains its existing rule that visitor files are managed in SPITAK. Existing public-storage URLs keep their current behavior.

Verification uses isolated Docker containers without network and temporary SQLite databases, separate SEV/native Vue builds and read-only local HTTP-kernel checks. This change adds no migration, environment flag, blanket permission grant or automatic module activation. Owner enables Customers for each gym; the gym's super_admin selects permissions and uses the one common save button. Existing SEV/SPITAK role publication synchronization transfers the expanded scope and preserves employee assignments. Production is untouched.


## Separate customer list and profile viewing — 2026-12-11

Customer viewing now has two independent permissions: `members.view` controls the list and its sidebar entry; `members.profile.view` controls opening a client profile and its View action. Document listing requires profile viewing or the existing edit permission. The editor exposes 20 permissions in catalog order: eight Staff, eight Customers and four Partners. Armenian permission labels keep the object first and action noun last: `Հաճախորդների ցանկի դիտում` and `Հաճախորդների տվյալների դիտում`. Existing create/update/delete and special actions remain independent.

Previously published customer scopes contain seven permissions and `members.view` meant both list and profile. Until the gym explicitly reviews the new profile permission, runtime checks retain that previous combined access and the editor projects both checkboxes as selected for previously granted roles. This read-only compatibility creates no permission rows or saved grants. The first explicit profile grant/removal expands that gym's reviewed scope to all eight customer permissions and preserves the old access of omitted roles. After publication, only the explicit profile grant controls profile access: leaving list enabled cannot override a profile denial. Draft/publication/history updates and their existing synchronization remain atomic and version guarded.

Stored-draft validation accepts the complete historical seven-permission customer scope without rewriting its bytes, fingerprints or history. Other incomplete scopes remain rejected, and initial-template validation remains strict. Both CRM applications must receive this code before publishing the new permission; SEV queue workers must load the updated catalog. No database schema migration or additional synchronization flag is required. Existing permissions and module switches are not rewritten during deployment.

List responses select only columns displayed in the list; passport/address/password/mobile-token fields are excluded. The visit page likewise returns its displayed identity/contact fields. Profile links in customer actions, creation, visits, contacts, notifications, sales reports and trainer salary screens respect the profile capability. A profile-only user can open an allowed own-gym profile by URL while the list remains unavailable; client creation/update still provide their own independently authorized forms. Previous gym ownership and shared-client edit/block/delete policies remain unchanged.
